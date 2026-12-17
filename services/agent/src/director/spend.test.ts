import { randomUUID } from "node:crypto";
import { existsSync, readdirSync, rmSync, mkdtempSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { afterEach, describe, expect, it } from "vitest";
import { DirectorDeltaSchema, type DirectorDelta } from "../contracts/directorDelta.js";
import { createLogger } from "../log.js";
import { fakeQuery, type FakeTurn } from "../testing/fakeSdk.js";
import { harness, LogCapture, tick, until } from "../testing/harness.js";
import { DeltaOutbox, MemoryDeltaSink } from "./deltaOutbox.js";
import { MemoryDirectorLedger } from "./directorLedger.js";
import { TurnDeltas } from "./turnDeltas.js";

// The Director spend fixes: terminal deltas are durable before they are written to Redis, the cost
// baseline follows only a durable terminal delta, a failed baseline write is retried and then makes
// the next turn's spend unknown, and an interrupted turn never records a baseline.

type H = Awaited<ReturnType<typeof harness>>;
const open: H[] = [];
afterEach(async () => {
  for (const h of open.splice(0)) await h.close();
});
const make = async (o: Parameters<typeof harness>[0]): Promise<H> => {
  const h = await harness(o);
  open.push(h);
  return h;
};
const json = async (res: Response): Promise<Record<string, unknown>> => (await res.json()) as Record<string, unknown>;
const deltas = (h: H, turn: string): DirectorDelta[] =>
  h.deltaSink.entries.map((e) => DirectorDeltaSchema.parse(JSON.parse(e.delta))).filter((d) => d.turn_id === turn);
const terminal = (h: H, turn: string) => deltas(h, turn).find((d) => d.type === "done" || d.type === "error");
const finished = (h: H, turn: string) => until(() => terminal(h, turn) !== undefined);
const replyTurn = (cost: number): FakeTurn => ({ steps: [{ kind: "text", text: "ok" }], costUsd: cost });
const startOne = async (h: H, sessionId: string | null = null): Promise<{ turn: string; session: string }> => {
  const turn = randomUUID();
  const res = await h.startTurn(turn, h.turnBody(turn, sessionId ? { sessionId } : {}));
  const data = (await json(res))["data"] as Record<string, string>;
  return { turn, session: data["session_id"] as string };
};

/** A ledger that logs the order of its calls and can fail baseline writes. */
class SpyLedger extends MemoryDirectorLedger {
  readonly calls: string[] = [];
  failBaselines = 0;
  failAlways = false;
  override recordBaseline(sessionId: string, totalUsd: number): void {
    this.calls.push("baseline");
    if (this.failAlways || this.failBaselines > 0) {
      if (this.failBaselines > 0) this.failBaselines--;
      throw new Error("disk full");
    }
    super.recordBaseline(sessionId, totalUsd);
  }
  override recordBaselineUnknown(sessionId: string): void {
    this.calls.push("unknown");
    super.recordBaselineUnknown(sessionId);
  }
}

/** A sink that records, at each terminal write, whether the delta's file was already on disk. */
class SpySink extends MemoryDeltaSink {
  constructor(
    private readonly dir: () => string,
    private readonly order: string[],
  ) {
    super();
  }
  override async write(stream: string, json: string): Promise<void> {
    const d = DirectorDeltaSchema.parse(JSON.parse(json));
    if (d.type === "done" || d.type === "error") {
      const file = `${d.turn_id}-${String(d.seq).padStart(6, "0")}.json`;
      this.order.push(existsSync(join(this.dir(), file)) ? "terminal-write(file on disk)" : "terminal-write(no file)");
    }
    await super.write(stream, json);
  }
}

describe("terminal deltas are persisted before the Redis write", () => {
  it("writes done and error to the outbox directory (fsync) before the sink is called", async () => {
    const order: string[] = [];
    let state = "";
    const sink = new SpySink(() => join(state, "director-outbox"), order);
    const q = fakeQuery(() => ({ turns: [replyTurn(0.02)] }));
    const h = await make({ queryFn: q, deltaSink: sink });
    state = h.state;
    const { turn } = await startOne(h);
    await finished(h, turn);
    expect(order).toEqual(["terminal-write(file on disk)"]);
    // Delivered: the file is gone again.
    await until(() => readdirSync(join(h.state, "director-outbox")).length === 0);
  });

  it("also for an error terminal (interrupted turn)", async () => {
    const order: string[] = [];
    let state = "";
    const sink = new SpySink(() => join(state, "director-outbox"), order);
    const q = fakeQuery(() => ({ turns: [{ steps: [{ kind: "text", text: "x" }, { kind: "wait" }], costUsd: 0.05 }] }));
    const h = await make({ queryFn: q, deltaSink: sink });
    state = h.state;
    const { turn } = await startOne(h);
    await until(() => deltas(h, turn).length > 0);
    await h.interruptTurn(turn);
    await finished(h, turn);
    expect(order).toEqual(["terminal-write(file on disk)"]);
  });

  it("a terminal delta held before acknowledged() is on disk already, and survives a restart without being sent", () => {
    const dir = mkdtempSync(join(tmpdir(), "orbit-held-"));
    const sink = new MemoryDeltaSink();
    const log = createLogger(new LogCapture());
    const outbox = new DeltaOutbox({ dir, sink, log, delaysMs: [10] });
    const turn = randomUUID();
    const td = new TurnDeltas(outbox, "orbit:director:u1", turn, log, 10);
    td.text("Partial answer.");
    const t = td.end({
      type: "done",
      result: { num_turns: 1, total_cost_usd_estimate: 0.01, model: "claude-opus-5-5", stop_reason: "end_turn" },
    });
    expect(t.durableNow).toBe(true);
    expect(sink.entries).toHaveLength(0); // held: nothing is written before the start answer
    const files = readdirSync(dir).filter((f) => f.endsWith(".json"));
    expect(files).toEqual([`${turn}-000002.json`]); // text is seq 1 (flushed by end), done seq 2
    // The process dies here; the next boot finds the terminal delta.
    const outbox2 = new DeltaOutbox({ dir, sink, log, delaysMs: [10] });
    outbox2.boot();
    expect(outbox2.size).toBe(1);
    outbox.close();
    outbox2.close();
  });

  it("a held terminal delta goes out on release() and its file is removed", async () => {
    const dir = mkdtempSync(join(tmpdir(), "orbit-held-"));
    const sink = new MemoryDeltaSink();
    const log = createLogger(new LogCapture());
    const outbox = new DeltaOutbox({ dir, sink, log });
    const td = new TurnDeltas(outbox, "orbit:director:u1", randomUUID(), log, 10);
    const t = td.end({ type: "error", error: { code: "interrupted", message: "stopped" } });
    td.release();
    await expect(t.durable).resolves.toBe(true);
    await outbox.drain(1_000);
    expect(sink.entries).toHaveLength(1);
    expect(readdirSync(dir).filter((f) => f.endsWith(".json"))).toEqual([]);
    outbox.close();
  });

  it("when the disk write fails, durable resolves only once Redis took the delta", async () => {
    const dir = mkdtempSync(join(tmpdir(), "orbit-nodisk-"));
    const sink = new MemoryDeltaSink();
    const log = createLogger(new LogCapture());
    const outbox = new DeltaOutbox({ dir, sink, log, delaysMs: [20] });
    const td = new TurnDeltas(outbox, "orbit:director:u1", randomUUID(), log, 10);
    td.release();
    rmSync(dir, { recursive: true }); // the outbox directory vanishes: persist() fails
    sink.down = true;
    const t = td.end({ type: "done", result: { num_turns: 1, total_cost_usd_estimate: 0.01, model: null, stop_reason: "end_turn" } });
    expect(t.durableNow).toBe(false);
    let settled = false;
    void t.durable.then(() => (settled = true));
    await tick(80);
    expect(settled).toBe(false);
    sink.down = false;
    await expect(t.durable).resolves.toBe(true);
    expect(sink.entries).toHaveLength(1);
    outbox.close();
  });
});

describe("the cost baseline follows a durable terminal delta", () => {
  it("is written after the terminal delta is on disk, and marked unknown until then", async () => {
    const ledger = new SpyLedger();
    const q = fakeQuery(() => ({ turns: [replyTurn(0.02)] }));
    const sink = new MemoryDeltaSink();
    sink.down = true; // Redis is down: the delta is durable on disk only
    const h = await make({ queryFn: q, directorLedger: ledger, deltaSink: sink, deltaDelaysMs: [30] });
    const { turn, session } = await startOne(h);
    await until(() => h.deltaOutbox.persisted > 0);
    await until(() => ledger.baseline(session) !== undefined);
    expect(ledger.calls).toEqual(["unknown", "baseline"]);
    expect(ledger.baseline(session)).toBeCloseTo(0.02);
    expect(ledger.baselineUnknown(session)).toBe(false);
    expect(terminal(h, turn)).toBeUndefined(); // not in Redis yet, yet the spend is safe on disk
  });

  it("when the disk write fails, waits for Redis before recording the baseline", async () => {
    const ledger = new SpyLedger();
    const order: string[] = [];
    const sink = new (class extends MemoryDeltaSink {
      override async write(stream: string, j: string): Promise<void> {
        await super.write(stream, j);
        if (/"type":"done"/.test(j)) order.push("terminal-written");
      }
    })();
    const q = fakeQuery(() => ({ turns: [replyTurn(0.02)] }));
    const h = await make({ queryFn: q, directorLedger: ledger, deltaSink: sink });
    rmSync(join(h.state, "director-outbox"), { recursive: true });
    const { session } = await startOne(h);
    await until(() => ledger.baseline(session) !== undefined);
    expect(order).toEqual(["terminal-written"]);
    expect(ledger.baseline(session)).toBeCloseTo(0.02);
    expect(ledger.calls.at(-1)).toBe("baseline");
  });

  it("retries a failed baseline write; the next turn still reports only its own spend", async () => {
    const ledger = new SpyLedger();
    ledger.failBaselines = 2;
    const q = fakeQuery(() => ({ turns: [replyTurn(0.01)] }));
    const h = await make({ queryFn: q, directorLedger: ledger });
    const a = await startOne(h);
    await finished(h, a.turn);
    await until(() => ledger.baseline(a.session) !== undefined);
    expect(ledger.calls.filter((c) => c === "baseline")).toHaveLength(3);
    expect(ledger.baselineUnknown(a.session)).toBe(false);
    const b = await startOne(h, a.session);
    await finished(h, b.turn);
    expect(terminal(h, b.turn)).toMatchObject({ type: "done", result: { total_cost_usd_estimate: 0.01 } });
  });

  it("when the baseline cannot be written, the next turn's spend is unknown (no result), not double-counted; the turn after that is known again", async () => {
    const ledger = new SpyLedger();
    ledger.failAlways = true;
    const q = fakeQuery(() => ({ turns: [replyTurn(0.01)] }));
    const h = await make({ queryFn: q, directorLedger: ledger });
    const a = await startOne(h);
    await finished(h, a.turn);
    await until(() => ledger.baselineUnknown(a.session));
    expect(terminal(h, a.turn)).toMatchObject({ type: "done", result: { total_cost_usd_estimate: 0.01 } });

    const b = await startOne(h, a.session);
    await finished(h, b.turn);
    const end = terminal(h, b.turn);
    expect(end).toMatchObject({ type: "done", spend_known: false });
    expect(end && "result" in end ? end.result : undefined).toBeUndefined();
    expect(h.logs.records().some((r) => r["spend_known"] === false)).toBe(true);

    ledger.failAlways = false;
    // Turn b never recorded a baseline either; the ledger is still unknown, so c is also unknown ...
    const c = await startOne(h, a.session);
    await finished(h, c.turn);
    expect(terminal(h, c.turn)).toMatchObject({ type: "done", spend_known: false });
    // ... and now that writes work, c's total (a session running total) became the baseline.
    await until(() => !ledger.baselineUnknown(a.session));
    const d = await startOne(h, a.session);
    await finished(h, d.turn);
    expect(terminal(h, d.turn)).toMatchObject({ type: "done", result: { total_cost_usd_estimate: 0.01 } });
  });
});

describe("interrupted turns", () => {
  it("report their spend but record no baseline; the next turn's spend is unknown", async () => {
    const ledger = new SpyLedger();
    const q = fakeQuery((n) => ({
      turns: [n === 0 ? { steps: [{ kind: "text", text: "x" }, { kind: "wait" }], costUsd: 0.07 } : replyTurn(0.01)],
    }));
    const h = await make({ queryFn: q, directorLedger: ledger });
    const a = await startOne(h);
    await until(() => deltas(h, a.turn).length > 0);
    await h.interruptTurn(a.turn);
    await finished(h, a.turn);
    expect(terminal(h, a.turn)).toMatchObject({
      type: "error",
      error: { code: "interrupted" },
      result: { total_cost_usd_estimate: 0.07 },
    });
    await until(() => h.director.turn(a.turn) === undefined);
    expect(ledger.calls).toEqual(["unknown"]); // no baseline was written
    expect(ledger.baseline(a.session)).toBeUndefined();
    expect(ledger.baselineUnknown(a.session)).toBe(true);

    const b = await startOne(h, a.session);
    await finished(h, b.turn);
    const end = terminal(h, b.turn);
    expect(end).toMatchObject({ type: "done", spend_known: false });
    expect(end && "result" in end ? end.result : undefined).toBeUndefined();
  });
});
