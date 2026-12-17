import {
  chmodSync,
  closeSync,
  existsSync,
  fsyncSync,
  mkdirSync,
  openSync,
  readFileSync,
  renameSync,
  writeFileSync,
  writeSync,
} from "node:fs";
import { dirname } from "node:path";
import { z } from "zod";

// Starts and tombstones per `(step_id, start_count)` (docs/API-CONTRACTS.md section C).
//
// - A start whose session id was returned is recorded, so a repeat with the same Idempotency-Key
//   gets the same session back, also after a restart of this service.
// - An interrupt for a start that never got a session leaves a tombstone; any later start for that
//   key is refused with 409 `not_started`. Laravel releases the step's reservation only on that
//   404, so tombstones are kept forever and fsynced to disk before the 404 is sent.
//
// The ledger is an append-only JSONL file under ORBIT_AGENT_STATE_DIR (0700; the agent service
// touches no database but the session store, ADR 0002). Started records older than RETENTION_MS
// are dropped on load; tombstones never are.

export const RETENTION_MS = 14 * 24 * 3600 * 1000;

const RecordSchema = z.discriminatedUnion("kind", [
  z.object({ kind: z.literal("started"), key: z.string(), session_id: z.string(), model: z.string(), at: z.number() }),
  z.object({ kind: z.literal("finished"), key: z.string(), at: z.number() }),
  z.object({ kind: z.literal("tombstone"), key: z.string(), at: z.number() }),
]);
type LedgerRecord = z.infer<typeof RecordSchema>;

export type LedgerEntry = { state: "started"; session_id: string; model: string; finished: boolean } | { state: "tombstone" };

export const startKey = (stepId: string, startCount: number): string => `${stepId.toLowerCase()}:${startCount}`;

export interface StartLedger {
  get(key: string): LedgerEntry | undefined;
  recordStarted(key: string, sessionId: string, model: string): void;
  recordFinished(key: string): void;
  recordTombstone(key: string): void;
  /** Starts recorded by an earlier process that never finished. */
  unfinishedAtBoot(): string[];
}

export class MemoryStartLedger implements StartLedger {
  protected readonly entries = new Map<string, LedgerEntry>();
  protected readonly orphaned: string[] = [];

  get(key: string): LedgerEntry | undefined {
    return this.entries.get(key);
  }
  recordStarted(key: string, sessionId: string, model: string): void {
    // A tombstone is final.
    if (this.entries.get(key)?.state === "tombstone") return;
    this.entries.set(key, { state: "started", session_id: sessionId, model, finished: false });
  }
  recordFinished(key: string): void {
    const e = this.entries.get(key);
    if (e?.state === "started") e.finished = true;
  }
  recordTombstone(key: string): void {
    this.entries.set(key, { state: "tombstone" });
  }
  unfinishedAtBoot(): string[] {
    return [...this.orphaned];
  }
}

export class FileStartLedger extends MemoryStartLedger {
  constructor(
    private readonly path: string,
    now: number = Date.now(),
  ) {
    super();
    mkdirSync(dirname(path), { recursive: true, mode: 0o700 });
    chmodSync(dirname(path), 0o700);
    if (!existsSync(path)) return;
    const kept: LedgerRecord[] = [];
    for (const line of readFileSync(path, "utf8").split("\n")) {
      if (line.trim() === "") continue;
      let raw: unknown;
      try {
        raw = JSON.parse(line);
      } catch {
        continue; // a torn last line after a crash
      }
      const r = RecordSchema.safeParse(raw);
      if (!r.success) continue;
      if (r.data.kind !== "tombstone" && now - r.data.at > RETENTION_MS) continue;
      kept.push(r.data);
      this.apply(r.data);
    }
    // A session recorded by an earlier process died with it.
    for (const [key, e] of this.entries) {
      if (e.state === "started" && !e.finished) {
        e.finished = true;
        this.orphaned.push(key);
      }
    }
    // Compact: rewrite only what is still kept.
    const tmp = `${path}.tmp`;
    writeFileSync(tmp, kept.map((r) => JSON.stringify(r)).join("\n") + (kept.length ? "\n" : ""), { mode: 0o600 });
    renameSync(tmp, path);
  }

  override recordStarted(key: string, sessionId: string, model: string): void {
    if (this.get(key)?.state === "tombstone") return;
    this.write({ kind: "started", key, session_id: sessionId, model, at: Date.now() });
    super.recordStarted(key, sessionId, model);
  }
  override recordFinished(key: string): void {
    this.write({ kind: "finished", key, at: Date.now() });
    super.recordFinished(key);
  }
  override recordTombstone(key: string): void {
    // Written and fsynced before the 404 leaves the process.
    this.write({ kind: "tombstone", key, at: Date.now() });
    super.recordTombstone(key);
  }

  private apply(r: LedgerRecord): void {
    if (r.kind === "started") super.recordStarted(r.key, r.session_id, r.model);
    else if (r.kind === "finished") super.recordFinished(r.key);
    else super.recordTombstone(r.key);
  }

  private write(r: LedgerRecord): void {
    const fd = openSync(this.path, "a", 0o600);
    try {
      writeSync(fd, `${JSON.stringify(r)}\n`);
      fsyncSync(fd);
    } finally {
      closeSync(fd);
    }
  }
}
