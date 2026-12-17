import { randomUUID } from "node:crypto";
import { Redis } from "ioredis";
import { describe, expect, it } from "vitest";
import { createLogger } from "../log.js";
import { consume } from "../testing/consumerRules.js";
import { localEnv } from "../testing/localEnv.js";
import { clampSummary, stepEvent } from "./agentEvent.js";
import { GatedEmitter, MemoryEventSink, RedisEventSink } from "./sink.js";

const ctx = {
  run_id: randomUUID(),
  step_id: randomUUID(),
  session_id: "sess-r",
  role_key: "writer",
};

describe("event envelope", () => {
  it("caps summaries at 200 characters on a code point boundary", () => {
    expect(Array.from(clampSummary("ڕ".repeat(300)))).toHaveLength(200);
    expect(clampSummary("   ")).toBe("event");
  });

  it("refuses a payload that is not an object", () => {
    expect(() => stepEvent(ctx, "tool.invoked", "x", [] as unknown as Record<string, unknown>)).toThrow();
  });
});

describe("gated emitter", () => {
  it("holds events until the start answer is sent, then writes them in order", async () => {
    const sink = new MemoryEventSink();
    const g = new GatedEmitter(sink);
    g.emit(stepEvent(ctx, "tool.invoked", "a", { tool: "a" }));
    g.emit(stepEvent(ctx, "tool.invoked", "b", { tool: "b" }));
    await g.drain();
    expect(sink.events).toHaveLength(0);
    g.release();
    g.emit(stepEvent(ctx, "tool.invoked", "c", { tool: "c" }));
    await g.drain();
    expect(sink.events.map((e) => e.payload["tool"])).toEqual(["a", "b", "c"]);
  });
});

const { redisUrl } = localEnv();
(redisUrl ? describe : describe.skip)("RedisEventSink (real local Redis)", () => {
  it("XADDs one entry per event with the single field `event`, which the consumer rules accept", async () => {
    // A private stream: entries on the real `orbit:events` would reach Laravel's consumer.
    const stream = `orbit:events:vitest:${randomUUID()}`;
    const sink = new RedisEventSink(redisUrl as string, createLogger(), stream);
    const reader = new Redis(redisUrl as string);
    try {
      const e = stepEvent(ctx, "tool.denied", "graph_read_runs denied: client_isolation", {
        tool: "mcp__orbit__graph_read_runs",
        reason: "client_isolation",
      });
      await sink.emit(e);
      expect(await sink.ping()).toBe(true);
      const entries = await reader.xrange(stream, "-", "+");
      expect(entries).toHaveLength(1);
      const [, fields] = entries[0]!;
      expect(fields).toEqual(["event", JSON.stringify(e)]);
      const row = {
        id: ctx.step_id,
        run_id: ctx.run_id,
        role_key: "writer",
        session_id: "sess-r",
      };
      expect(consume({ event: fields[1]! }, new Map([[ctx.step_id, row]]))).toEqual({ ok: true });
    } finally {
      await reader.del(stream);
      reader.disconnect();
      await sink.close();
    }
  });
});
