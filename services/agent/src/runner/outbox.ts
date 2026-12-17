import { closeSync, fsyncSync, mkdirSync, openSync, readdirSync, readFileSync, renameSync, rmSync, writeSync, chmodSync } from "node:fs";
import { join } from "node:path";
import { z } from "zod";
import { StepCompleteSchema } from "../contracts/stepComplete.js";
import { StepFailSchema } from "../contracts/stepFail.js";
import type { ApiResult, InternalApi } from "../laravel/internalApi.js";
import type { Log } from "../log.js";

// Durable outbox for step reports (`/complete` and `/fail`, docs/API-CONTRACTS.md section C).
//
// - A report is written to disk (fsync of the file and the directory) before the first attempt, and
//   deleted only when Laravel gives a terminal answer, so a crash, a restart or Laravel being down
//   never loses a spend report (rule 7).
// - When a session's init message arrives, a provisional `agent_restart` report (spend unknown) is
//   held in the outbox. The session's real report replaces it. If the process dies first, the next
//   boot finds the held report and sends it, delayed past Laravel's 120 s recovery window, so the
//   step is recovered rather than failed (docs/API-CONTRACTS.md C.1).
// - Retryable answers: unreachable (0), 5xx, 429, 409 `session_pending`, and 404 (the endpoint may
//   not be deployed yet). Everything else is terminal. A report older than MAX_AGE_MS is dropped
//   with an error log.
//
// Entries hold the step's capability JWT (Laravel needs it on both routes), so the directory is
// 0700 and the files 0600, under ORBIT_AGENT_STATE_DIR.

export const MAX_AGE_MS = 14 * 24 * 3600 * 1000;
export const RECOVERY_DELAY_MS = 150_000;
const DEFAULT_DELAYS_MS = [1_000, 2_000, 5_000, 10_000, 20_000, 30_000, 60_000, 120_000, 300_000];

const EntrySchema = z.discriminatedUnion("kind", [
  z.object({
    kind: z.literal("complete"),
    id: z.string(),
    step_id: z.string(),
    run_id: z.string(),
    client_id: z.string().nullable(),
    capability_token: z.string(),
    payload: StepCompleteSchema,
    created_at: z.number(),
    not_before: z.number().nullable(),
    attempts: z.number(),
  }),
  z.object({
    kind: z.literal("fail"),
    id: z.string(),
    step_id: z.string(),
    run_id: z.string(),
    client_id: z.string().nullable(),
    capability_token: z.string(),
    payload: StepFailSchema,
    created_at: z.number(),
    not_before: z.number().nullable(),
    attempts: z.number(),
  }),
]);
export type OutboxEntry = z.infer<typeof EntrySchema>;

export type OutboxOptions = {
  dir: string;
  api: InternalApi;
  log: Log;
  delaysMs?: number[];
  recoveryDelayMs?: number;
  now?: () => number;
};

export type Delivery = "delivered" | "terminal" | "retrying" | "held";

export function isTerminal(r: ApiResult): boolean {
  if (r.ok) return true;
  if (r.status === 0 || r.status >= 500 || r.status === 429 || r.status === 404) return false;
  if (r.status === 409 && r.code === "session_pending") return false;
  return true;
}

export class ReportOutbox {
  private readonly entries = new Map<string, OutboxEntry>();
  private readonly timers = new Map<string, NodeJS.Timeout>();
  private readonly inFlight = new Set<Promise<unknown>>();
  private closed = false;
  private readonly now: () => number;
  private readonly delays: number[];

  constructor(private readonly o: OutboxOptions) {
    this.now = o.now ?? Date.now;
    this.delays = o.delaysMs ?? DEFAULT_DELAYS_MS;
    mkdirSync(o.dir, { recursive: true, mode: 0o700 });
    chmodSync(o.dir, 0o700);
  }

  /** Entries not yet terminally answered (held ones included). */
  get size(): number {
    return this.entries.size;
  }

  list(): OutboxEntry[] {
    return [...this.entries.values()];
  }

  /** Loads what an earlier process left: held reports become due after the recovery window. */
  boot(): void {
    for (const name of readdirSync(this.o.dir)) {
      if (!name.endsWith(".json")) continue;
      const path = join(this.o.dir, name);
      let entry: OutboxEntry;
      try {
        entry = EntrySchema.parse(JSON.parse(readFileSync(path, "utf8")));
      } catch (e) {
        this.o.log.error({ file: name, error: (e as Error).message }, "outbox entry unreadable; left in place");
        continue;
      }
      if (entry.not_before === null) {
        entry.not_before = this.now() + (this.o.recoveryDelayMs ?? RECOVERY_DELAY_MS);
        this.persist(entry);
        this.o.log.warn(
          {
            run_id: entry.run_id,
            step_id: entry.step_id,
            client_id: entry.client_id,
            report: entry.kind,
            reason: entry.kind === "fail" ? entry.payload.reason : null,
          },
          "session died with an earlier process; reporting it",
        );
      }
      this.entries.set(entry.id, entry);
      this.schedule(entry);
    }
  }

  /** Holds a provisional report on disk without sending it. */
  hold(entry: Omit<OutboxEntry, "created_at" | "not_before" | "attempts">): void {
    const e = { ...entry, created_at: this.now(), not_before: null, attempts: 0 } as OutboxEntry;
    this.persist(e);
    this.entries.set(e.id, e);
  }

  /** Persists a report (replacing a held one with the same id) and makes the first attempt. */
  async put(entry: Omit<OutboxEntry, "created_at" | "not_before" | "attempts">, notBefore?: number): Promise<Delivery> {
    const e = { ...entry, created_at: this.now(), not_before: notBefore ?? this.now(), attempts: 0 } as OutboxEntry;
    this.clearTimer(e.id);
    this.persist(e);
    this.entries.set(e.id, e);
    if (notBefore !== undefined && notBefore > this.now()) {
      this.schedule(e);
      return "retrying";
    }
    return this.attempt(e.id);
  }

  /** Waits for attempts in flight, at most timeoutMs. What is left stays on disk for the next boot. */
  async drain(timeoutMs: number): Promise<void> {
    const all = Promise.allSettled([...this.inFlight]);
    await Promise.race([all, new Promise((r) => setTimeout(r, timeoutMs).unref())]);
  }

  close(): void {
    this.closed = true;
    for (const id of [...this.timers.keys()]) this.clearTimer(id);
  }

  private attempt(id: string): Promise<Delivery> {
    const p = this.send(id);
    this.inFlight.add(p);
    void p.finally(() => this.inFlight.delete(p));
    return p;
  }

  private async send(id: string): Promise<Delivery> {
    const e = this.entries.get(id);
    if (!e) return "delivered";
    if (e.not_before === null) return "held";
    let r: ApiResult;
    try {
      r =
        e.kind === "complete"
          ? await this.o.api.complete(e.step_id, e.capability_token, e.payload)
          : await this.o.api.fail(e.step_id, e.capability_token, e.payload);
    } catch (err) {
      r = { ok: false, status: 0, code: "unreachable", message: (err as Error).message };
    }
    // Replaced meanwhile (a held report overwritten by the real one): the newer entry decides.
    if (this.entries.get(id) !== e) return "retrying";
    if (isTerminal(r)) {
      this.remove(id);
      const level = r.ok ? "info" : "warn";
      this.o.log[level](
        {
          run_id: e.run_id,
          step_id: e.step_id,
          client_id: e.client_id,
          report: e.kind,
          status: r.status,
          code: r.ok ? null : r.code,
          attempts: e.attempts + 1,
          total_cost_usd_estimate: e.payload.total_cost_usd_estimate,
          estimate: true,
        },
        r.ok ? "step reported to Laravel" : "Laravel refused the step report (terminal)",
      );
      return r.ok ? "delivered" : "terminal";
    }
    e.attempts += 1;
    if (this.now() - e.created_at > MAX_AGE_MS) {
      this.remove(id);
      this.o.log.error(
        { run_id: e.run_id, step_id: e.step_id, client_id: e.client_id, report: e.kind, attempts: e.attempts },
        "step report dropped after the outbox retention; its spend is not recorded",
      );
      return "terminal";
    }
    const delay = this.delays[Math.min(e.attempts - 1, this.delays.length - 1)] ?? 300_000;
    e.not_before = this.now() + delay;
    this.persist(e);
    this.o.log.warn(
      {
        run_id: e.run_id,
        step_id: e.step_id,
        client_id: e.client_id,
        report: e.kind,
        status: r.status,
        code: r.ok ? null : r.code,
        attempts: e.attempts,
        retry_in_ms: delay,
      },
      "step report not accepted yet; retrying",
    );
    this.schedule(e);
    return "retrying";
  }

  private schedule(e: OutboxEntry): void {
    if (this.closed || e.not_before === null) return;
    this.clearTimer(e.id);
    const t = setTimeout(
      () => {
        this.timers.delete(e.id);
        void this.attempt(e.id);
      },
      Math.max(0, e.not_before - this.now()),
    );
    t.unref();
    this.timers.set(e.id, t);
  }

  private clearTimer(id: string): void {
    const t = this.timers.get(id);
    if (t) clearTimeout(t);
    this.timers.delete(id);
  }

  private remove(id: string): void {
    this.clearTimer(id);
    this.entries.delete(id);
    rmSync(this.path(id), { force: true });
  }

  private path(id: string): string {
    return join(this.o.dir, `${id.replace(/[^A-Za-z0-9._-]/g, "_")}.json`);
  }

  /** Atomic, durable write: temp file, fsync, rename, fsync of the directory. */
  private persist(e: OutboxEntry): void {
    const path = this.path(e.id);
    const tmp = `${path}.tmp`;
    const fd = openSync(tmp, "w", 0o600);
    try {
      writeSync(fd, JSON.stringify(e));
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
  }
}
