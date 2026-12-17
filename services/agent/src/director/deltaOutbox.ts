import { chmodSync, closeSync, fsyncSync, mkdirSync, openSync, readdirSync, readFileSync, renameSync, rmSync, writeSync } from "node:fs";
import { join } from "node:path";
import { Redis } from "ioredis";
import { z } from "zod";
import { DirectorDeltaSchema, encodeDelta, type DirectorDelta } from "../contracts/directorDelta.js";
import type { Log } from "../log.js";

// Durable, ordered delivery of Director deltas to `orbit:director:{user_id}` (docs/PROTOCOLS.md
// section 10). Laravel applies a turn's deltas only in exact `seq` order and dead-letters a gap that
// does not fill within five deliveries (L10), so a turn's deltas are written strictly one after the
// other: when a write fails, that delta and every later delta of the same turn wait on disk
// (fsynced, 0600 under a 0700 directory) and are retried in order with backoff, across restarts.
// A retry can repeat an entry that did land; Laravel drops a `seq` it has already applied.

export interface DeltaSink {
  /** XADD one entry with the single field `delta`. */
  write(stream: string, json: string): Promise<void>;
  ping(): Promise<boolean>;
  close(): Promise<void>;
}

export class MemoryDeltaSink implements DeltaSink {
  readonly entries: Array<{ stream: string; delta: string }> = [];
  /** Fails the next n writes (tests). */
  failNext = 0;
  /** Fails every write while true (tests). */
  down = false;
  attempts = 0;

  async write(stream: string, json: string): Promise<void> {
    this.attempts++;
    if (this.down || this.failNext > 0) {
      if (this.failNext > 0) this.failNext--;
      throw new Error("redis unavailable");
    }
    this.entries.push({ stream, delta: json });
  }
  async ping(): Promise<boolean> {
    return !this.down;
  }
  async close(): Promise<void> {}

  deltas(stream?: string): DirectorDelta[] {
    return this.entries
      .filter((e) => stream === undefined || e.stream === stream)
      .map((e) => DirectorDeltaSchema.parse(JSON.parse(e.delta)));
  }
}

export class RedisDeltaSink implements DeltaSink {
  private readonly redis: Redis;

  constructor(url: string, log: Log) {
    // No offline queue: a write while Redis is down fails at once and goes to the outbox.
    this.redis = new Redis(url, { lazyConnect: true, maxRetriesPerRequest: 1, enableOfflineQueue: false });
    this.redis.on("error", (e: Error) => log.warn({ error: e.message }, "redis connection error (director deltas)"));
  }

  async write(stream: string, json: string): Promise<void> {
    if (this.redis.status === "wait" || this.redis.status === "end") await this.redis.connect().catch(() => undefined);
    await this.redis.xadd(stream, "*", "delta", json);
  }

  async ping(): Promise<boolean> {
    try {
      return (await this.redis.ping()) === "PONG";
    } catch {
      return false;
    }
  }

  async close(): Promise<void> {
    this.redis.disconnect();
  }
}

const StoredSchema = z.object({ stream: z.string().startsWith("orbit:director:"), delta: DirectorDeltaSchema, at: z.number() });
type Stored = z.infer<typeof StoredSchema>;

type Item = Stored & { persisted: boolean; settle?: (delivered: boolean) => void };
type Queue = { key: string; items: Item[]; failing: boolean; attempts: number; busy: boolean };

export const DELTA_MAX_AGE_MS = 14 * 24 * 3600 * 1000;
const DEFAULT_DELAYS_MS = [250, 500, 1_000, 2_000, 5_000, 10_000, 30_000];

export type DeltaOutboxOptions = { dir: string; sink: DeltaSink; log: Log; delaysMs?: number[]; now?: () => number };

export class DeltaOutbox {
  private readonly queues = new Map<string, Queue>();
  private readonly timers = new Map<string, NodeJS.Timeout>();
  private readonly idle = new Set<() => void>();
  private closed = false;
  private readonly now: () => number;
  private readonly delays: number[];

  constructor(private readonly o: DeltaOutboxOptions) {
    this.now = o.now ?? Date.now;
    this.delays = o.delaysMs ?? DEFAULT_DELAYS_MS;
    mkdirSync(o.dir, { recursive: true, mode: 0o700 });
    chmodSync(o.dir, 0o700);
  }

  /** Deltas not yet written to Redis. */
  get size(): number {
    let n = 0;
    for (const q of this.queues.values()) n += q.items.length;
    return n;
  }

  /** Deltas waiting on disk because a write failed. */
  get persisted(): number {
    let n = 0;
    for (const q of this.queues.values()) n += q.items.filter((i) => i.persisted).length;
    return n;
  }

  /** Loads deltas an earlier process could not write and sends them in order. */
  boot(): void {
    const loaded: Stored[] = [];
    for (const name of readdirSync(this.o.dir)) {
      if (!name.endsWith(".json")) continue;
      try {
        loaded.push(StoredSchema.parse(JSON.parse(readFileSync(join(this.o.dir, name), "utf8"))));
      } catch (e) {
        this.o.log.error({ file: name, error: (e as Error).message }, "director delta unreadable; left in place");
      }
    }
    loaded.sort((a, b) => (a.delta.turn_id === b.delta.turn_id ? a.delta.seq - b.delta.seq : a.delta.turn_id < b.delta.turn_id ? -1 : 1));
    for (const s of loaded) {
      const q = this.queue(s.stream, s.delta.turn_id);
      if (q.items.some((i) => i.delta.seq === s.delta.seq)) continue;
      q.items.push({ ...s, persisted: true });
      q.failing = true;
    }
    for (const q of this.queues.values()) this.schedule(q, 0);
    if (loaded.length > 0) this.o.log.warn({ deltas: loaded.length }, "director deltas left by an earlier process; sending them");
  }

  /**
   * Queues a delta for its stream. Throws (and queues nothing) when the delta breaks the contract,
   * so a malformed entry never reaches Laravel.
   */
  enqueue(stream: string, delta: DirectorDelta): void {
    if (delta.type === "done" || delta.type === "error") {
      void this.enqueueTerminal(stream, delta);
      return;
    }
    encodeDelta(delta);
    const q = this.queue(stream, delta.turn_id);
    const item: Item = { stream, delta, at: this.now(), persisted: false };
    // Behind a failed write it must survive a restart too.
    if (q.failing) this.tryPersist(item);
    q.items.push(item);
    if (!q.failing) void this.pump(q);
  }

  /**
   * Queues a terminal delta (`done`, `error`). It is written to disk (fsync) **before** the Redis
   * write is attempted, so a crash right after cannot lose the turn's spend report. `onDisk` says
   * whether that worked; when it did not, `delivered` resolves true once Redis took the entry
   * (false if the outbox closed first), and only then is the turn's cost baseline safe to record.
   */
  enqueueTerminal(stream: string, delta: DirectorDelta): { onDisk: boolean; delivered: Promise<boolean> } {
    encodeDelta(delta);
    const q = this.queue(stream, delta.turn_id);
    const item: Item = { stream, delta, at: this.now(), persisted: false };
    const delivered = new Promise<boolean>((resolve) => (item.settle = resolve));
    const onDisk = this.tryPersist(item);
    q.items.push(item);
    if (!q.failing) void this.pump(q);
    return { onDisk, delivered };
  }

  /**
   * Writes a delta to disk without queueing it (a terminal delta held before the start answer
   * was sent). The later enqueue rewrites the same file. False when the write failed.
   */
  persistHeld(stream: string, delta: DirectorDelta): boolean {
    return this.tryPersist({ stream, delta, at: this.now(), persisted: false });
  }

  private tryPersist(item: Item): boolean {
    try {
      this.persist(item);
      return true;
    } catch (e) {
      this.o.log.error(
        { turn_id: item.delta.turn_id, seq: item.delta.seq, error: (e as Error).message },
        "terminal director delta could not be written to disk",
      );
      return false;
    }
  }

  /** Waits until everything queued is written, at most timeoutMs. What is left stays on disk. */
  async drain(timeoutMs: number): Promise<void> {
    if (this.size === 0) return;
    await new Promise<void>((resolve) => {
      const done = (): void => {
        clearTimeout(t);
        this.idle.delete(done);
        resolve();
      };
      const t = setTimeout(done, timeoutMs);
      t.unref();
      this.idle.add(done);
    });
  }

  close(): void {
    this.closed = true;
    for (const t of this.timers.values()) clearTimeout(t);
    this.timers.clear();
    // Whatever is still only in memory is written to disk for the next boot.
    for (const q of this.queues.values()) {
      for (const i of q.items) {
        if (!i.persisted) this.tryPersist(i);
        i.settle?.(false);
      }
    }
  }

  private queue(stream: string, turnId: string): Queue {
    const key = `${stream}|${turnId}`;
    let q = this.queues.get(key);
    if (!q) {
      q = { key, items: [], failing: false, attempts: 0, busy: false };
      this.queues.set(key, q);
    }
    return q;
  }

  private async pump(q: Queue): Promise<void> {
    if (q.busy || this.closed) return;
    q.busy = true;
    try {
      while (q.items.length > 0 && !this.closed) {
        const head = q.items[0] as Item;
        if (this.now() - head.at > DELTA_MAX_AGE_MS) {
          this.o.log.error({ turn_id: head.delta.turn_id, seq: head.delta.seq }, "director delta dropped after the outbox retention");
          this.remove(q, head, false);
          continue;
        }
        try {
          await this.o.sink.write(head.stream, JSON.stringify(head.delta));
        } catch (e) {
          if (!q.failing) {
            q.failing = true;
            for (const i of q.items) if (!i.persisted) this.tryPersist(i);
            this.o.log.warn(
              { turn_id: head.delta.turn_id, seq: head.delta.seq, waiting: q.items.length, error: (e as Error).message },
              "director delta write failed; holding this turn's deltas in the outbox",
            );
          }
          const delay = this.delays[Math.min(q.attempts, this.delays.length - 1)] ?? 30_000;
          q.attempts++;
          this.schedule(q, delay);
          return;
        }
        this.remove(q, head, true);
      }
      if (q.failing)
        this.o.log.info({ queue: q.key.split("|")[1], attempts: q.attempts }, "director deltas delivered after a failed write");
      q.failing = false;
      q.attempts = 0;
      this.queues.delete(q.key);
    } finally {
      q.busy = false;
      if (this.size === 0) for (const done of [...this.idle]) done();
    }
  }

  private remove(q: Queue, item: Item, delivered: boolean): void {
    q.items.shift();
    item.settle?.(delivered);
    if (item.persisted) rmSync(this.path(item), { force: true });
  }

  private schedule(q: Queue, delayMs: number): void {
    if (this.closed) return;
    const old = this.timers.get(q.key);
    if (old) clearTimeout(old);
    const t = setTimeout(() => {
      this.timers.delete(q.key);
      void this.pump(q);
    }, delayMs);
    t.unref();
    this.timers.set(q.key, t);
  }

  private path(i: Stored): string {
    return join(this.o.dir, `${i.delta.turn_id}-${String(i.delta.seq).padStart(6, "0")}.json`);
  }

  /** Atomic, durable write: temp file, fsync, rename, fsync of the directory. */
  private persist(i: Stored & { persisted: boolean }): void {
    const path = this.path(i);
    const tmp = `${path}.tmp`;
    const fd = openSync(tmp, "w", 0o600);
    try {
      writeSync(fd, JSON.stringify({ stream: i.stream, delta: i.delta, at: i.at }));
      fsyncSync(fd);
    } finally {
      closeSync(fd);
    }
    renameSync(tmp, path);
    const dfd = openSync(this.o.dir, "r");
    try {
      fsyncSync(dfd);
    } finally {
      closeSync(dfd);
    }
    i.persisted = true;
  }
}
