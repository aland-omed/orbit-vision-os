import { randomUUID } from "node:crypto";
import { afterAll, beforeAll, describe, expect, it } from "vitest";
import pg from "pg";
import { envelope, fakeQuery } from "../testing/fakeSdk.js";
import { harness } from "../testing/harness.js";
import { localEnv } from "../testing/localEnv.js";
import { PostgresSessionStore } from "./postgresSessionStore.js";

// Runs against the real local Postgres (127.0.0.1:55432) as the restricted `orbit_sessions` role,
// with the URL from services/agent/.env. Every test uses its own projectKey and cleans up.

const { sessionStoreUrl } = localEnv();
const suite = sessionStoreUrl ? describe : describe.skip;

suite("PostgresSessionStore on session_transcripts (real Postgres, orbit_sessions role)", () => {
  let store: PostgresSessionStore;
  const project = `vitest-${randomUUID()}`;

  beforeAll(() => {
    store = new PostgresSessionStore(sessionStoreUrl as string);
  });
  afterAll(async () => {
    const pool = new pg.Pool({
      connectionString: sessionStoreUrl as string,
    });
    await pool.query("delete from session_transcripts where project_key like $1", [`${project}%`]);
    await pool.end();
    await store.close();
  });

  it("connects as a role that can use session_transcripts and nothing else", async () => {
    const pool = new pg.Pool({
      connectionString: sessionStoreUrl as string,
    });
    try {
      const who = await pool.query<{ u: string }>("select current_user as u");
      expect(who.rows[0]?.u).toBe("orbit_sessions");
      await expect(pool.query("select 1 from events limit 1")).rejects.toThrow(/permission denied/);
      await expect(pool.query("select 1 from run_steps limit 1")).rejects.toThrow(/permission denied/);
    } finally {
      await pool.end();
    }
  });

  it("round-trips a transcript: entries come back deep-equal and in append order", async () => {
    const key = { projectKey: project, sessionId: randomUUID() };
    const entries = [
      {
        type: "user",
        uuid: randomUUID(),
        timestamp: "2026-11-02T10:00:00.000Z",
        message: { role: "user", content: "Brief: find occasions" },
      },
      {
        type: "assistant",
        uuid: randomUUID(),
        timestamp: "2026-11-02T10:00:01.000Z",
        message: {
          role: "assistant",
          content: [{ type: "text", text: "سڵاو — ڕۆژ باش" }],
        },
        nested: { z: 1, a: [1, 2, { b: null }] },
      },
    ];
    expect(await store.load(key)).toBeNull();
    await store.append(key, entries.slice(0, 1));
    await store.append(key, entries.slice(1));
    expect(await store.load(key)).toEqual(entries);
  });

  it("dedupes by uuid (retries and replays add nothing) and appends uuid-less entries as they come", async () => {
    const key = { projectKey: project, sessionId: randomUUID() };
    const a = { type: "user", uuid: randomUUID(), n: 1 };
    const b = { type: "assistant", uuid: randomUUID(), n: 2 };
    const title = { type: "custom-title", title: "t" };
    await store.append(key, [a, b]);
    await store.append(key, [a, b, title]); // a retried batch plus a new entry
    await store.append(key, [title, { ...a }]); // uuid-less entries are not deduped
    expect(await store.load(key)).toEqual([a, b, title, title]);
    await store.append(key, [b, b]);
    expect(await store.load(key)).toHaveLength(4);
  });

  it("persists appends to one key in call order (M7), even when issued without awaiting", async () => {
    const key = { projectKey: project, sessionId: randomUUID() };
    const entries = Array.from({ length: 20 }, (_, i) => ({ type: "assistant", uuid: randomUUID(), i }));
    await Promise.all(entries.map((e) => store.append(key, [e])));
    expect(((await store.load(key)) ?? []).map((e) => e["i"])).toEqual(entries.map((e) => e.i));
  });

  it("refuses to run as any role but orbit_sessions (Sec 13)", async () => {
    await expect(store.assertRole()).resolves.toBeUndefined();
    await expect(store.assertRole("orbit_app")).rejects.toThrow(/refusing to start/);
  });

  it("serializes concurrent appends to one key without index collisions", async () => {
    const key = { projectKey: project, sessionId: randomUUID() };
    const batches = Array.from({ length: 8 }, (_, i) =>
      Array.from({ length: 5 }, (_, j) => ({
        type: "assistant",
        uuid: randomUUID(),
        i,
        j,
      })),
    );
    await Promise.all(batches.map((b) => store.append(key, b)));
    const loaded = (await store.load(key)) ?? [];
    expect(loaded).toHaveLength(40);
    // Each batch stays contiguous and in order.
    for (const b of batches) {
      const at = loaded.findIndex((e) => e.uuid === b[0]?.uuid);
      expect(loaded.slice(at, at + 5)).toEqual(b);
    }
  });

  it("keeps subagent transcripts under subpaths, lists sessions and subkeys, and deletes", async () => {
    const sessionId = randomUUID();
    const main = { projectKey: project, sessionId };
    const sub = {
      projectKey: project,
      sessionId,
      subpath: "subagents/agent-1",
    };
    await store.append(main, [{ type: "user", uuid: randomUUID() }]);
    await store.append(sub, [{ type: "assistant", uuid: randomUUID() }]);
    expect(await store.listSubkeys(main)).toEqual(["subagents/agent-1"]);
    const listed = await store.listSessions(project);
    const mine = listed.find((s) => s.sessionId === sessionId);
    expect(mine?.mtime).toBeGreaterThan(Date.now() - 60_000);
    expect(Number.isInteger(mine?.mtime)).toBe(true);
    await store.delete(sub);
    expect(await store.load(sub)).toBeNull();
    expect(await store.load(main)).not.toBeNull();
    await store.append(sub, [{ type: "assistant", uuid: randomUUID() }]);
    await store.delete(main);
    expect(await store.load(main)).toBeNull();
    expect(await store.load(sub)).toBeNull();
  });

  it("is the sessionStore of a step session: the SDK's mirrored entries land in Postgres", async () => {
    const sessionId = randomUUID();
    const transcript = [
      {
        type: "user",
        uuid: randomUUID(),
        message: { role: "user", content: "brief" },
      },
      {
        type: "assistant",
        uuid: randomUUID(),
        message: { role: "assistant", content: "ok" },
      },
    ];
    const q = fakeQuery({
      sessionId,
      transcript,
      result: {
        subtype: "success",
        structured_output: envelope("done"),
      },
    });
    const h = await harness({ queryFn: q, sessionStore: store });
    try {
      const step = randomUUID();
      await h.start(step, 1, h.startBody(step));
      await h.runner.settle();
      expect(q.calls[0]!.options.sessionStore).toBe(store);
      expect(await store.load({ projectKey: "fake-project", sessionId })).toEqual(transcript);
    } finally {
      await h.close();
      await store.delete({ projectKey: "fake-project", sessionId });
    }
  });
});

if (!sessionStoreUrl) {
  describe("PostgresSessionStore", () => {
    it.skip("needs SESSION_STORE_DATABASE_URL in services/agent/.env", () => undefined);
  });
}
