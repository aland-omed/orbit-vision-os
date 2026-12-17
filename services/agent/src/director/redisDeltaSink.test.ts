import { randomUUID } from "node:crypto";
import { mkdtempSync, readdirSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { Redis } from "ioredis";
import { describe, expect, it } from "vitest";
import { DirectorDeltaSchema, type DirectorDelta } from "../contracts/directorDelta.js";
import { createLogger } from "../log.js";
import { LogCapture, until } from "../testing/harness.js";
import { localEnv } from "../testing/localEnv.js";
import { DeltaOutbox, RedisDeltaSink } from "./deltaOutbox.js";

// The real ioredis sink against the local Docker Redis (services/agent/.env), and against a port
// nothing listens on: a failed XADD must land in the outbox and be delivered later, in order.

const redisUrl = localEnv().redisUrl;
const log = createLogger(new LogCapture());
const delta = (turn: string, seq: number): DirectorDelta => ({ id: randomUUID(), turn_id: turn, seq, type: "text", text: `part ${seq}` });

describe.skipIf(redisUrl === null)("RedisDeltaSink (local Redis)", () => {
  it("writes one stream entry per delta with the single field `delta`, in seq order", async () => {
    const stream = `orbit:director:${randomUUID()}`;
    const sink = new RedisDeltaSink(redisUrl as string, log);
    const reader = new Redis(redisUrl as string);
    try {
      const outbox = new DeltaOutbox({ dir: mkdtempSync(join(tmpdir(), "orbit-redis-delta-")), sink, log });
      const turn = randomUUID();
      for (let seq = 1; seq <= 5; seq++) outbox.enqueue(stream, delta(turn, seq));
      await outbox.drain(3_000);
      const entries = await reader.xrange(stream, "-", "+");
      expect(entries.map(([, fields]) => fields[0])).toEqual(["delta", "delta", "delta", "delta", "delta"]);
      expect(entries.map(([, fields]) => DirectorDeltaSchema.parse(JSON.parse(fields[1] ?? "")).seq)).toEqual([1, 2, 3, 4, 5]);
      expect(entries.every(([, fields]) => fields.length === 2)).toBe(true);
    } finally {
      await reader.del(stream);
      reader.disconnect();
      await sink.close();
    }
  });

  it("keeps deltas on disk while Redis is unreachable and delivers them in order through a working sink after a restart", async () => {
    const dir = mkdtempSync(join(tmpdir(), "orbit-redis-delta-down-"));
    const stream = `orbit:director:${randomUUID()}`;
    const turn = randomUUID();
    const down = new RedisDeltaSink("redis://127.0.0.1:1", log);
    const first = new DeltaOutbox({ dir, sink: down, log, delaysMs: [60_000] });
    for (let seq = 1; seq <= 3; seq++) first.enqueue(stream, delta(turn, seq));
    await until(() => first.persisted === 3, 5_000);
    first.close();
    await down.close();
    expect(readdirSync(dir).filter((f) => f.endsWith(".json"))).toHaveLength(3);

    const sink = new RedisDeltaSink(redisUrl as string, log);
    const reader = new Redis(redisUrl as string);
    try {
      const second = new DeltaOutbox({ dir, sink, log });
      second.boot();
      await until(() => second.size === 0, 5_000);
      const entries = await reader.xrange(stream, "-", "+");
      expect(entries.map(([, f]) => DirectorDeltaSchema.parse(JSON.parse(f[1] ?? "")).seq)).toEqual([1, 2, 3]);
      expect(readdirSync(dir).filter((f) => f.endsWith(".json"))).toHaveLength(0);
    } finally {
      await reader.del(stream);
      reader.disconnect();
      await sink.close();
    }
  });
});
