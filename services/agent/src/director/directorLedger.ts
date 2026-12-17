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

// Director turns per `turn_id` (docs/API-CONTRACTS.md section C, `POST /director/turns` and
// `/director/interrupt`), as the step start ledger does for steps:
//
// - a turn whose start was answered is recorded, so a repeat of `director:{turn_id}:start` returns
//   the same session, also after a restart;
// - an interrupt for a turn that never started leaves a tombstone, fsynced before the 404 leaves the
//   process; a later start of that turn is refused with 409 `not_started`; tombstones are kept;
// - per SDK session, the running cost total of its last result. A resumed query() reports the
//   session's earlier spend in `total_cost_usd` (code.claude.com/docs/en/agent-sdk/cost-tracking,
//   "Accumulate costs across multiple calls"), so a turn's own spend is its total minus this
//   baseline.
//
// Append-only JSONL under ORBIT_AGENT_STATE_DIR (0600 in a 0700 directory), compacted on load.

export const RETENTION_MS = 14 * 24 * 3600 * 1000;
export const BASELINE_RETENTION_MS = 365 * 24 * 3600 * 1000;

const RecordSchema = z.discriminatedUnion("kind", [
  z.object({
    kind: z.literal("started"),
    turn_id: z.string(),
    user_id: z.string(),
    session_id: z.string(),
    model: z.string(),
    at: z.number(),
  }),
  z.object({ kind: z.literal("finished"), turn_id: z.string(), at: z.number() }),
  z.object({ kind: z.literal("tombstone"), turn_id: z.string(), at: z.number() }),
  z.object({ kind: z.literal("baseline"), session_id: z.string(), total_usd: z.number().nonnegative(), at: z.number() }),
  // The session's running total is not known to match what a resume will report; cleared by the
  // next baseline.
  z.object({ kind: z.literal("baseline_unknown"), session_id: z.string(), at: z.number() }),
]);
type LedgerRecord = z.infer<typeof RecordSchema>;

export type TurnEntry =
  { state: "started"; user_id: string; session_id: string; model: string; finished: boolean } | { state: "tombstone" };

export interface DirectorLedger {
  get(turnId: string): TurnEntry | undefined;
  recordStarted(turnId: string, userId: string, sessionId: string, model: string): void;
  recordFinished(turnId: string): void;
  recordTombstone(turnId: string): void;
  /** The session's running total after its last reported turn; 0 for a new session. */
  baseline(sessionId: string): number | undefined;
  /** Throws when the record could not be made durable. Clears an unknown mark. */
  recordBaseline(sessionId: string, totalUsd: number): void;
  /**
   * True when the baseline cannot be trusted (an interrupted turn's total may not be in the
   * transcript; a baseline write failed): the next turn's spend is then unknown, not a guess.
   */
  baselineUnknown(sessionId: string): boolean;
  /** Marks the baseline untrusted until the next recordBaseline. In memory even when the write throws. */
  recordBaselineUnknown(sessionId: string): void;
  /** Turns an earlier process started that never finished. */
  unfinishedAtBoot(): string[];
}

export class MemoryDirectorLedger implements DirectorLedger {
  protected readonly turns = new Map<string, TurnEntry>();
  protected readonly baselines = new Map<string, number>();
  protected readonly unknownBaselines = new Set<string>();
  protected readonly orphaned: string[] = [];

  get(turnId: string): TurnEntry | undefined {
    return this.turns.get(turnId);
  }
  recordStarted(turnId: string, userId: string, sessionId: string, model: string): void {
    if (this.turns.get(turnId)?.state === "tombstone") return;
    this.turns.set(turnId, { state: "started", user_id: userId, session_id: sessionId, model, finished: false });
  }
  recordFinished(turnId: string): void {
    const e = this.turns.get(turnId);
    if (e?.state === "started") e.finished = true;
  }
  recordTombstone(turnId: string): void {
    this.turns.set(turnId, { state: "tombstone" });
  }
  baseline(sessionId: string): number | undefined {
    return this.baselines.get(sessionId);
  }
  recordBaseline(sessionId: string, totalUsd: number): void {
    this.baselines.set(sessionId, totalUsd);
    this.unknownBaselines.delete(sessionId);
  }
  baselineUnknown(sessionId: string): boolean {
    return this.unknownBaselines.has(sessionId);
  }
  recordBaselineUnknown(sessionId: string): void {
    this.unknownBaselines.add(sessionId);
  }
  unfinishedAtBoot(): string[] {
    return [...this.orphaned];
  }
}

export class FileDirectorLedger extends MemoryDirectorLedger {
  constructor(
    private readonly path: string,
    now: number = Date.now(),
  ) {
    super();
    mkdirSync(dirname(path), { recursive: true, mode: 0o700 });
    chmodSync(dirname(path), 0o700);
    if (!existsSync(path)) return;
    const kept: LedgerRecord[] = [];
    const latestBaseline = new Map<string, LedgerRecord>();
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
      const rec = r.data;
      if (rec.kind === "baseline" || rec.kind === "baseline_unknown") {
        // The latest of the two per session decides; each replaces the other when compacted.
        if (now - rec.at <= BASELINE_RETENTION_MS) latestBaseline.set(rec.session_id, rec);
        this.apply(rec);
        continue;
      }
      if (rec.kind !== "tombstone" && now - rec.at > RETENTION_MS) continue;
      kept.push(rec);
      this.apply(rec);
    }
    kept.push(...latestBaseline.values());
    for (const [turnId, e] of this.turns) {
      if (e.state === "started" && !e.finished) {
        e.finished = true;
        this.orphaned.push(turnId);
      }
    }
    const tmp = `${path}.tmp`;
    writeFileSync(tmp, kept.map((r) => JSON.stringify(r)).join("\n") + (kept.length ? "\n" : ""), { mode: 0o600 });
    renameSync(tmp, path);
  }

  override recordStarted(turnId: string, userId: string, sessionId: string, model: string): void {
    if (this.get(turnId)?.state === "tombstone") return;
    this.write({ kind: "started", turn_id: turnId, user_id: userId, session_id: sessionId, model, at: Date.now() });
    super.recordStarted(turnId, userId, sessionId, model);
  }
  override recordFinished(turnId: string): void {
    this.write({ kind: "finished", turn_id: turnId, at: Date.now() });
    super.recordFinished(turnId);
  }
  override recordTombstone(turnId: string): void {
    this.write({ kind: "tombstone", turn_id: turnId, at: Date.now() });
    super.recordTombstone(turnId);
  }
  override recordBaseline(sessionId: string, totalUsd: number): void {
    this.write({ kind: "baseline", session_id: sessionId, total_usd: totalUsd, at: Date.now() });
    super.recordBaseline(sessionId, totalUsd);
  }

  override recordBaselineUnknown(sessionId: string): void {
    try {
      this.write({ kind: "baseline_unknown", session_id: sessionId, at: Date.now() });
    } finally {
      super.recordBaselineUnknown(sessionId);
    }
  }

  private apply(r: LedgerRecord): void {
    if (r.kind === "started") super.recordStarted(r.turn_id, r.user_id, r.session_id, r.model);
    else if (r.kind === "finished") super.recordFinished(r.turn_id);
    else if (r.kind === "tombstone") super.recordTombstone(r.turn_id);
    else if (r.kind === "baseline") super.recordBaseline(r.session_id, r.total_usd);
    else super.recordBaselineUnknown(r.session_id);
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
