import { randomUUID } from "node:crypto";
import { existsSync, mkdtempSync, readdirSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { InMemorySessionStore } from "@anthropic-ai/claude-agent-sdk";
import { afterEach, describe, expect, it } from "vitest";
import { DirectorCardSchema } from "../contracts/directorCard.js";
import { DirectorDeltaSchema, MAX_DELTA_BYTES, type DirectorDelta } from "../contracts/directorDelta.js";
import { createLogger } from "../log.js";
import { PostgresSessionStore } from "../sessionStore/postgresSessionStore.js";
import { fakeQuery, type FakeStep, type FakeTurn } from "../testing/fakeSdk.js";
import { makeDirectorToken, SERVICE_TOKEN } from "../testing/fakeLaravel.js";
import { harness, LogCapture, OPEN_POLICY, tick, until } from "../testing/harness.js";
import { localEnv } from "../testing/localEnv.js";
import { DeltaOutbox, MemoryDeltaSink } from "./deltaOutbox.js";
import { FileDirectorLedger } from "./directorLedger.js";

type H = Awaited<ReturnType<typeof harness>>;
const open: H[] = [];
afterEach(async () => {
  for (const h of open.splice(0)) await h.close();
});
const make = async (o: Parameters<typeof harness>[0]): Promise<H> => {
  const h = await harness({ laravel: { clients: [{ id: CLIENT, name: "Rojhalat Kitchen" }], runs: [RUN], approvals: [APPROVAL] }, ...o });
  open.push(h);
  return h;
};
const json = async (res: Response): Promise<Record<string, unknown>> => (await res.json()) as Record<string, unknown>;

const CLIENT = "1f2e3d4c-5b6a-4978-8a9b-0c1d2e3f4a5b";
const RUN = { id: "7e1d2c3b-4a5f-4e6d-8c7b-9a0b1c2d3e4f", client_id: CLIENT, status: "running" };
const APPROVAL = {
  id: "9a3f4e5d-6c7b-4a89-9b0c-1d2e3f4a5b6c",
  status: "pending",
  run_id: RUN.id,
  step_id: "8f2e3d4c-5b6a-4978-8a9b-0c1d2e3f4a5d",
};
const tool = (name: string, input: Record<string, unknown> = {}): FakeStep => ({ kind: "tool", name: `mcp__orbit__${name}`, input });
const text = (t: string): FakeStep => ({ kind: "text", text: t });
const oneTurn = (turn: FakeTurn) => fakeQuery(() => ({ turns: [turn] }));

/** The deltas of one turn on the user's stream, each checked against the contract and the 32 KB limit. */
function deltasOf(h: H, turnId: string, user = h.userId): DirectorDelta[] {
  return h.deltaSink.entries
    .filter((e) => e.stream === h.streamKey(user))
    .map((e) => {
      expect(Buffer.byteLength(e.delta)).toBeLessThanOrEqual(MAX_DELTA_BYTES);
      return DirectorDeltaSchema.parse(JSON.parse(e.delta));
    })
    .filter((d) => d.turn_id === turnId);
}
const terminal = (ds: DirectorDelta[]) => ds.find((d) => d.type === "done" || d.type === "error");
const replyText = (ds: DirectorDelta[]) => ds.map((d) => (d.type === "text" ? d.text : "")).join("");
const finished = (h: H, turnId: string) => until(() => terminal(deltasOf(h, turnId)) !== undefined);
const expectExactSeq = (ds: DirectorDelta[]) => expect(ds.map((d) => d.seq)).toEqual(ds.map((_, i) => i + 1));

describe("POST /director/turns", () => {
  it("runs one query() per turn with the documented options only, streaming input, and answers with the session id", async () => {
    const q = oneTurn({ steps: [text("Hello.")] });
    const h = await make({ queryFn: q });
    const turn = randomUUID();
    const res = await h.startTurn(turn, h.turnBody(turn));
    expect(res.status).toBe(200);
    const body = await json(res);
    const call = q.calls[0]!;
    expect(body).toEqual({ ok: true, data: { turn_id: turn, session_id: call.sessionId, model: "claude-opus-5-5" } });

    const o = call.options;
    expect(call.streaming).toBe(true);
    expect(call.prompt).toBe("What is everyone working on?");
    expect(o.tools).toEqual([]);
    expect(Object.keys(o.mcpServers ?? {})).toEqual(["orbit"]);
    expect(o.strictMcpConfig).toBe(true);
    expect(o.env?.ENABLE_CLAUDEAI_MCP_SERVERS).toBe("false");
    expect(o.model).toBe("claude-opus-5-5");
    expect(o.effort).toBe("high");
    expect(o.maxTurns).toBe(12);
    expect(o.maxBudgetUsd).toBe(1.5);
    expect(o.settingSources).toEqual([]);
    expect(o.permissionMode).toBe("default");
    expect(o.includePartialMessages).toBe(true);
    expect(o.agents).toEqual({});
    expect(o.resume).toBeUndefined();
    expect(o.outputFormat).toBeUndefined();
    expect(o.cwd).toBe(join(h.state, "scratch", "director", h.userId));
    expect(o.env?.["CLAUDE_CODE_DISABLE_AUTO_MEMORY"]).toBe("1");
    expect(o.env?.["CLAUDE_CODE_MAX_SUBAGENT_SPAWN_DEPTH"]).toBe("1");
    expect(Object.keys(o.env ?? {}).filter((k) => /TOKEN|DATABASE|OPENAI|CODEX|REDIS/.test(k))).toEqual([]);
    expect(o.systemPrompt as string).toMatch(/graph_read_roles/);
    expect(o.systemPrompt as string).not.toContain(SERVICE_TOKEN);
    const documented = [
      "tools",
      "mcpServers",
      "strictMcpConfig",
      "agents",
      "hooks",
      "systemPrompt",
      "model",
      "effort",
      "maxTurns",
      "maxBudgetUsd",
      "outputFormat",
      "sessionStore",
      "settingSources",
      "permissionMode",
      "canUseTool",
      "abortController",
      "resume",
      "env",
      "cwd",
      "includePartialMessages",
    ];
    expect(Object.keys(o).filter((k) => !documented.includes(k))).toEqual([]);
    expect("forkSession" in o).toBe(false);
    await finished(h, turn);
  });

  it("streams text deltas in order with exact seq, never thinking, and ends with done carrying the turn's spend", async () => {
    const q = oneTurn({
      steps: [{ kind: "thinking", text: "SECRET-REASONING about the office" }, text("Research is working."), text("Strategy is idle.")],
      costUsd: 0.0421,
    });
    const h = await make({ queryFn: q });
    const turn = randomUUID();
    await h.startTurn(turn, h.turnBody(turn));
    await finished(h, turn);
    const ds = deltasOf(h, turn);
    expectExactSeq(ds);
    expect(replyText(ds)).toBe("Research is working.\n\nStrategy is idle.");
    expect(JSON.stringify(ds)).not.toContain("SECRET-REASONING");
    expect(ds.at(-1)).toMatchObject({
      type: "done",
      result: { total_cost_usd_estimate: 0.0421, model: "claude-opus-5-5", stop_reason: "end_turn" },
    });
    // Only the turn's own stream, nothing else.
    expect(new Set(h.deltaSink.entries.map((e) => e.stream))).toEqual(new Set([h.streamKey()]));
  });

  it("writes no delta before the start answer has been sent", async () => {
    const q = oneTurn({ steps: [text("Quick answer.")] });
    const h = await make({ queryFn: q });
    const turn = randomUUID();
    const res = await h.postTurn(turn, h.turnBody(turn));
    expect(res.status).toBe(200);
    expect(h.deltaSink.entries).toHaveLength(0);
    await finished(h, turn);
    expectExactSeq(deltasOf(h, turn));
  });

  it("splits long narration into deltas of at most 4,000 characters and 32 KB, losing nothing", async () => {
    const long = "ئەمڕۆ لێکۆڵەر کار دەکات 😀 ".repeat(600);
    const q = oneTurn({ steps: [{ kind: "text", text: long, chunk: 997 }] });
    const h = await make({ queryFn: q });
    const turn = randomUUID();
    await h.startTurn(turn, h.turnBody(turn));
    await finished(h, turn);
    const ds = deltasOf(h, turn);
    expectExactSeq(ds);
    expect(replyText(ds)).toBe(long);
    for (const d of ds) if (d.type === "text") expect(Array.from(d.text).length).toBeLessThanOrEqual(4000);
    expect(ds.filter((d) => d.type === "text").length).toBeGreaterThan(5);
  });

  it("returns the same answer for a repeat of the same key and starts nothing twice", async () => {
    const q = oneTurn({ steps: [text("Once.")] });
    const h = await make({ queryFn: q });
    const turn = randomUUID();
    const first = await json(await h.startTurn(turn, h.turnBody(turn)));
    await finished(h, turn);
    const again = await json(await h.postTurn(turn, h.turnBody(turn)));
    expect(again).toEqual(first);
    expect(q.calls).toHaveLength(1);
  });

  it("refuses a body whose turn_id differs from the key, a stream of another user, and a malformed body", async () => {
    const h = await make({ queryFn: oneTurn({}) });
    const turn = randomUUID();
    expect((await h.postTurn(turn, h.turnBody(randomUUID()))).status).toBe(422);
    expect((await h.postTurn(turn, { ...h.turnBody(turn), stream_key: "orbit:director:" + randomUUID() })).status).toBe(422);
    expect((await h.postTurn(turn, { ...h.turnBody(turn), text: "" })).status).toBe(422);
    expect((await h.postTurn(turn, h.turnBody(turn), `step:${turn}:start:1`)).status).toBe(422);
  });

  it("answers 409 session_busy for a second turn of the same user while one streams, not for another user", async () => {
    const q = fakeQuery(() => ({ turns: [{ steps: [{ kind: "wait" }] }] }));
    const h = await make({ queryFn: q });
    const t1 = randomUUID();
    expect((await h.startTurn(t1, h.turnBody(t1))).status).toBe(200);
    const t2 = randomUUID();
    const busy = await h.startTurn(t2, h.turnBody(t2));
    expect(busy.status).toBe(409);
    expect(((await json(busy))["error"] as Record<string, unknown>)["code"]).toBe("session_busy");
    const other = randomUUID();
    const t3 = randomUUID();
    expect((await h.startTurn(t3, h.turnBody(t3, { user: other }))).status).toBe(200);
    await h.interruptTurn(t1);
    await h.interruptTurn(t3, other);
  });
});

describe("one Director session per user, resumed by stored session id", () => {
  it("resumes turn 2 with the session id Laravel stored (never forked), remembers turn 1, and reports only the turn's own spend", async () => {
    const q = fakeQuery((n) => ({
      turns: [
        n === 0
          ? { steps: [tool("graph_read_roles"), text("The researcher is working.")], costUsd: 0.02 }
          : {
              steps: (ctx) => [
                text(
                  ctx.history.some((x) => x.role === "tool" && x.text.includes('"researcher"')) ? "Still as I read earlier." : "I forgot.",
                ),
              ],
              costUsd: 0.03,
            },
      ],
    }));
    const h = await make({ queryFn: q });
    const t1 = randomUUID();
    const a1 = (await json(await h.startTurn(t1, h.turnBody(t1))))["data"] as Record<string, string>;
    await finished(h, t1);
    const t2 = randomUUID();
    const a2 = (await json(await h.startTurn(t2, h.turnBody(t2, { sessionId: a1["session_id"] as string, text: "And now?" }))))[
      "data"
    ] as Record<string, string>;
    await finished(h, t2);

    expect(a2["session_id"]).toBe(a1["session_id"]);
    expect(q.calls[1]?.options.resume).toBe(a1["session_id"]);
    expect("forkSession" in (q.calls[1]?.options ?? {})).toBe(false);
    expect(replyText(deltasOf(h, t2))).toBe("Still as I read earlier.");
    // The resumed call's total includes turn 1 (0.02 + 0.03); the turn reports its own 0.03.
    expect(terminal(deltasOf(h, t1))).toMatchObject({ type: "done", result: { total_cost_usd_estimate: 0.02 } });
    expect(terminal(deltasOf(h, t2))).toMatchObject({ type: "done", result: { total_cost_usd_estimate: 0.03 } });
    // Each turn's seq starts at 1.
    expectExactSeq(deltasOf(h, t2));
  });

  it("gives every turn its own capability token: tools carry the current turn's token, and a token of another turn is refused", async () => {
    const q = fakeQuery(() => ({ turns: [{ steps: [tool("graph_read_roles"), text("ok")] }] }));
    const h = await make({ queryFn: q });
    const t1 = randomUUID();
    const b1 = h.turnBody(t1);
    const a1 = (await json(await h.startTurn(t1, b1)))["data"] as Record<string, string>;
    await finished(h, t1);
    const t2 = randomUUID();
    const b2 = h.turnBody(t2, { sessionId: a1["session_id"] as string });
    await h.startTurn(t2, b2);
    await finished(h, t2);
    const roles = h.laravel.requests.filter((r) => r.path === "/internal/v1/roles");
    expect(roles.map((r) => r.auth)).toEqual([`Bearer ${b1.capability_token}`, `Bearer ${b2.capability_token}`]);

    // Turn 1's token on turn 3, or a token bound to another user, never starts anything.
    const t3 = randomUUID();
    const reused = await h.postTurn(t3, { ...h.turnBody(t3), capability_token: b1.capability_token });
    expect(reused.status).toBe(422);
    const t4 = randomUUID();
    const otherUser = await h.postTurn(t4, {
      ...h.turnBody(t4),
      capability_token: makeDirectorToken({ user_id: randomUUID(), turn_id: t4 }),
    });
    expect(otherUser.status).toBe(422);
    const t5 = randomUUID();
    const stepRole = await h.postTurn(t5, {
      ...h.turnBody(t5),
      capability_token: makeDirectorToken({ user_id: h.userId, turn_id: t5, role_key: "researcher" }),
    });
    expect(stepRole.status).toBe(422);
    expect(q.calls).toHaveLength(2);
  });

  it("resumes from the session store after a restart: a new process and an empty SDK memory, and turn 3 cites turn 1's tool result", async () => {
    const store = new InMemorySessionStore();
    const state = mkdtempSync(join(tmpdir(), "orbit-director-restart-"));
    const ledger = new FileDirectorLedger(join(state, "director.jsonl"));
    const q1 = fakeQuery((n) => ({
      turns: [{ steps: n === 0 ? [tool("graph_read_runs", { run_id: RUN.id }), text("Run read.")] : [text("Noted.")], costUsd: 0.01 }],
    }));
    const h1 = await make({ queryFn: q1, sessionStore: store, stateDir: state, directorLedger: ledger });
    const t1 = randomUUID();
    const s = ((await json(await h1.startTurn(t1, h1.turnBody(t1))))["data"] as Record<string, string>)["session_id"] as string;
    await finished(h1, t1);
    const t2 = randomUUID();
    await h1.startTurn(t2, h1.turnBody(t2, { sessionId: s }));
    await finished(h1, t2);
    await h1.close();
    open.splice(open.indexOf(h1), 1);

    // "Kill and restart": a new service with a fresh fake SDK (no memory), the same store and state dir.
    const q2 = fakeQuery(() => ({
      turns: [
        {
          steps: (ctx) => {
            const earlier = ctx.history.find((x) => x.role === "tool" && x.text.includes(RUN.id));
            return [
              text(
                earlier
                  ? `Per the run I read earlier (run ${RUN.id}), it is ${String((JSON.parse(earlier.text) as { status: string }).status)}.`
                  : "I have no memory.",
              ),
            ];
          },
          costUsd: 0.01,
        },
      ],
    }));
    const h2 = await make({
      queryFn: q2,
      sessionStore: store,
      stateDir: state,
      directorLedger: new FileDirectorLedger(join(state, "director.jsonl")),
    });
    const t3 = randomUUID();
    const user = h1.userId;
    const a3 = (await json(await h2.startTurn(t3, h2.turnBody(t3, { sessionId: s, user }))))["data"] as Record<string, string>;
    await until(() => terminal(deltasOf(h2, t3, user)) !== undefined);
    expect(a3["session_id"]).toBe(s);
    expect(q2.calls[0]?.options.resume).toBe(s);
    expect(q2.calls[0]?.restored.some((x) => x.role === "tool" && x.text.includes(RUN.id))).toBe(true);
    expect(replyText(deltasOf(h2, t3, user))).toBe(`Per the run I read earlier (run ${RUN.id}), it is running.`);
    // The baseline survived the restart: turn 3 reports its own 0.01, not the session's 0.03.
    expect(terminal(deltasOf(h2, t3, user))).toMatchObject({ type: "done", result: { total_cost_usd_estimate: 0.01 } });
  });

  const pg = localEnv().sessionStoreUrl;
  it.skipIf(pg === null)("resumes through the Postgres SessionStore (local Docker database)", async () => {
    const store = new PostgresSessionStore(pg as string);
    try {
      await store.assertRole();
      const q1 = fakeQuery(() => ({ turns: [{ steps: [tool("graph_read_roles"), text("Read.")] }] }));
      const h1 = await make({ queryFn: q1, sessionStore: store });
      const t1 = randomUUID();
      const s = ((await json(await h1.startTurn(t1, h1.turnBody(t1))))["data"] as Record<string, string>)["session_id"] as string;
      await finished(h1, t1);
      const q2 = fakeQuery(() => ({
        turns: [
          {
            steps: (ctx) => [
              text(ctx.history.some((x) => x.text.includes('"strategist"')) ? "Strategist idle, per earlier read." : "none"),
            ],
          },
        ],
      }));
      const h2 = await make({ queryFn: q2, sessionStore: store, stateDir: h1.state });
      const t2 = randomUUID();
      await h2.startTurn(t2, h2.turnBody(t2, { sessionId: s, user: h1.userId }));
      await until(() => terminal(deltasOf(h2, t2, h1.userId)) !== undefined);
      expect(replyText(deltasOf(h2, t2, h1.userId))).toBe("Strategist idle, per earlier read.");
      const rows = await store.load({
        projectKey: join(h1.state, "scratch", "director", h1.userId).replace(/[^A-Za-z0-9]/g, "-"),
        sessionId: s,
      });
      expect(rows?.length).toBeGreaterThan(3);
    } finally {
      await store.close();
    }
  });

  it("fails a resume of a session the store does not know before init, recording nothing", async () => {
    const h = await make({ queryFn: oneTurn({}), sessionStore: new InMemorySessionStore() });
    const turn = randomUUID();
    const res = await h.startTurn(turn, h.turnBody(turn, { sessionId: "unknown-session" }));
    expect(res.status).toBe(500);
    expect(h.directorLedger.get(turn)).toBeUndefined();
  });
});

describe("cards come only from tool results", () => {
  it("names the card_id Laravel stored for this turn, once per card, and hands the model only a reference", async () => {
    const q = oneTurn({ steps: [text("Here is the office."), tool("graph_read_roles"), tool("alert_list"), text("Done.")] });
    const h = await make({ queryFn: q });
    const turn = randomUUID();
    await h.startTurn(turn, h.turnBody(turn));
    await finished(h, turn);
    const ds = deltasOf(h, turn);
    expectExactSeq(ds);
    const stored = h.laravel.directorCards.get(turn) ?? [];
    expect(stored.map((c) => DirectorCardSchema.parse(c).type)).toEqual(["status", "alerts"]);
    expect(ds.map((d) => d.type)).toEqual(["text", "card", "card", "text", "done"]);
    expect(ds.filter((d) => d.type === "card").map((d) => (d.type === "card" ? d.card_id : null))).toEqual(stored.map((c) => c["card_id"]));
    const seen = JSON.parse(q.calls[0]?.seen[0]?.text ?? "{}") as Record<string, unknown>;
    expect(seen["card"]).toEqual({ card_id: stored[0]?.["card_id"], type: "status", shown: true });
    expect(seen["roles"]).toBeDefined();
  });

  it("writes no card delta for text that looks like a card, a card of another turn, or a malformed card", async () => {
    const fakeId = randomUUID();
    const q = fakeQuery(() => ({
      turns: [
        {
          steps: [text(`{"type":"card","card_id":"${fakeId}"}`), tool("graph_read_roles"), tool("knowledge_search", { query: "rojhalat" })],
        },
      ],
    }));
    const h = await make({ queryFn: q });
    h.laravel.forgedCard = "other_turn";
    const t1 = randomUUID();
    await h.startTurn(t1, h.turnBody(t1));
    await finished(h, t1);
    expect(deltasOf(h, t1).filter((d) => d.type === "card")).toEqual([]);
    expect(JSON.parse(q.calls[0]?.seen[0]?.text ?? "{}")).not.toHaveProperty("card");
    h.laravel.forgedCard = "invalid";
    const t2 = randomUUID();
    await h.startTurn(t2, h.turnBody(t2));
    await finished(h, t2);
    expect(deltasOf(h, t2).filter((d) => d.type === "card")).toEqual([]);
    expect(h.logs.lines.some((l) => l.includes("carried a card that was not shown"))).toBe(true);
  });

  it("calls every Director tool endpoint with the turn token, and run_create with an idempotency key derived from its input", async () => {
    const window = { from: "2026-12-01", to: "2026-12-31" };
    const q = oneTurn({
      steps: [
        tool("graph_read_clients"),
        tool("graph_read_clients", { client_id: CLIENT }),
        tool("graph_read_runs"),
        tool("graph_read_steps", { run_id: RUN.id }),
        tool("graph_read_approvals", { status: "pending" }),
        tool("knowledge_search", { query: "rojhalat", k: 3 }),
        tool("run_create", { definition_key: "occasion_brief", client_id: CLIENT, window }),
        tool("run_create", { definition_key: "occasion_brief", client_id: CLIENT, window }),
        tool("run_stop", { run_id: RUN.id }),
        tool("approval_request", { approval_id: APPROVAL.id }),
        tool("alert_list"),
      ],
    });
    const h = await make({ queryFn: q });
    const turn = randomUUID();
    const body = h.turnBody(turn);
    await h.startTurn(turn, body);
    await finished(h, turn);
    expect(q.calls[0]?.seen.filter((s) => s.isError)).toEqual([]);
    const reqs = h.laravel.requests.filter((r) => r.auth === `Bearer ${body.capability_token}`);
    expect(reqs.map((r) => `${r.method} ${r.path}`)).toEqual([
      "GET /internal/v1/clients",
      `GET /internal/v1/clients/${CLIENT}`,
      "GET /internal/v1/runs",
      `GET /internal/v1/steps?run_id=${RUN.id}`,
      "GET /internal/v1/approvals?status=pending",
      "POST /internal/v1/knowledge/search",
      "POST /internal/v1/runs",
      "POST /internal/v1/runs",
      `POST /internal/v1/runs/${RUN.id}/stop`,
      "POST /internal/v1/approvals/request",
      "GET /internal/v1/alerts",
    ]);
    const creates = reqs.filter((r) => r.path === "/internal/v1/runs" && r.method === "POST");
    expect(creates[0]?.idempotencyKey).toMatch(/^run_create:[0-9a-f]{48}$/);
    expect(creates[1]?.idempotencyKey).toBe(creates[0]?.idempotencyKey);
    expect(h.laravel.directorRuns.get(turn)?.size).toBe(1);
    expect(reqs.find((r) => r.path.endsWith("/stop"))?.idempotencyKey).toBe(`run_stop:${RUN.id}`);
    expect(reqs.find((r) => r.path === "/internal/v1/knowledge/search")?.body).toEqual({ query: "rojhalat", filters: {}, k: 3 });
    // Cards: sources, run (created, once: the replay returns the same stored card id each time), run (stopped), approval, alerts.
    expect(deltasOf(h, turn).filter((d) => d.type === "card")).toHaveLength((h.laravel.directorCards.get(turn) ?? []).length);
    // The service token never reaches a tool call.
    expect(reqs.some((r) => r.auth === `Bearer ${SERVICE_TOKEN}`)).toBe(false);
  });
});

describe("policy gate and per-turn limits", () => {
  it("run_create accepts client_onboarding with urls and no window, and omits absent fields from the body", async () => {
    const urls = ["https://example.com/about"];
    const q = oneTurn({ steps: [tool("run_create", { definition_key: "client_onboarding", client_id: CLIENT, urls })] });
    const h = await make({ queryFn: q });
    const turn = randomUUID();
    await h.startTurn(turn, h.turnBody(turn));
    await finished(h, turn);
    expect(q.calls[0]?.seen.filter((s) => s.isError)).toEqual([]);
    const post = h.laravel.requests.find((r) => r.path === "/internal/v1/runs" && r.method === "POST");
    expect(post?.body).toEqual({ definition_key: "client_onboarding", client_id: CLIENT, urls });
  });

  it("run_create refuses more than 5 urls before any request", async () => {
    const urls = Array.from({ length: 6 }, (_, n) => `https://example.com/${n}`);
    const q = oneTurn({ steps: [tool("run_create", { definition_key: "client_onboarding", client_id: CLIENT, urls })] });
    const h = await make({ queryFn: q });
    const turn = randomUUID();
    await h.startTurn(turn, h.turnBody(turn));
    await finished(h, turn);
    expect(q.calls[0]?.seen[0]?.isError).toBe(true);
    expect(h.laravel.requests.some((r) => r.path === "/internal/v1/runs" && r.method === "POST")).toBe(false);
  });

  it("denies the fourth distinct run_create of a turn in the gate (turn_run_limit); a repeat does not count", async () => {
    const run = (day: string) =>
      tool("run_create", { definition_key: "occasion_brief", client_id: CLIENT, window: { from: `2026-12-${day}`, to: "2026-12-31" } });
    const q = oneTurn({ steps: [run("01"), run("02"), run("01"), run("03"), run("04")] });
    const h = await make({ queryFn: q });
    const turn = randomUUID();
    await h.startTurn(turn, h.turnBody(turn));
    await finished(h, turn);
    const seen = q.calls[0]?.seen ?? [];
    expect(seen.map((s) => (s.denied ? "denied" : "ok"))).toEqual(["ok", "ok", "ok", "ok", "denied"]);
    expect(seen[4]?.denied).toMatch(/^Denied \(turn_run_limit\)/);
    expect(h.laravel.directorRuns.get(turn)?.size).toBe(3);
  });

  it("denies tools outside the turn token's scopes and every built-in tool", async () => {
    const q = oneTurn({
      steps: [
        tool("run_create", { definition_key: "occasion_brief", client_id: CLIENT, window: { from: "2026-12-01", to: "2026-12-02" } }),
        { kind: "tool", name: "Bash", input: { command: "env" } },
        tool("context_read"),
      ],
    });
    const h = await make({ queryFn: q });
    const turn = randomUUID();
    await h.startTurn(turn, h.turnBody(turn, { scopes: ["context:read", "graph:read", "knowledge:read"] }));
    await finished(h, turn);
    expect(q.calls[0]?.seen.map((s) => s.denied?.slice(0, 15))).toEqual(["Denied (scope):", "Denied (scope):", "Denied (scope):"]);
    expect(h.laravel.requests.some((r) => r.path === "/internal/v1/runs")).toBe(false);
  });

  it("stops the turn when AI is paused: the gate denies with paused and the turn ends interrupted with its spend", async () => {
    const q = oneTurn({ steps: [tool("graph_read_roles"), { kind: "wait" }] });
    const h = await make({ queryFn: q, laravel: { policy: { ...OPEN_POLICY, ai_paused: true } } });
    const turn = randomUUID();
    // The pre-start check needs a readable state (Laravel itself refuses a turn while paused); the gate denies the tool.
    await h.startTurn(turn, h.turnBody(turn));
    await finished(h, turn);
    expect(q.calls[0]?.seen[0]?.denied).toMatch(/^Denied \(paused\)/);
    expect(terminal(deltasOf(h, turn))).toMatchObject({
      type: "error",
      error: { code: "interrupted" },
      result: { stop_reason: "interrupted" },
    });
  });

  it("stops the turn on Laravel's 409 paused from a write tool", async () => {
    const q = oneTurn({ steps: [tool("approval_request", { approval_id: APPROVAL.id }), { kind: "wait" }] });
    const h = await make({ queryFn: q });
    const turn = randomUUID();
    await h.startTurn(turn, h.turnBody(turn));
    // The gate's cached state says open; Laravel's own check refuses (it is the enforcement point).
    h.laravel.o = { ...h.laravel.o, policy: { ...OPEN_POLICY, ai_paused: true } };
    await finished(h, turn);
    const seen = q.calls[0]?.seen[0];
    const answer = JSON.parse(seen?.text ?? "{}") as { error?: { code?: string } };
    expect(seen?.denied ?? answer.error?.code).toMatch(/paused/);
    expect(terminal(deltasOf(h, turn))).toMatchObject({ type: "error", error: { code: "interrupted" } });
  });

  it("stops the turn when Laravel revokes its token (401) or ends it (409 turn_not_running)", async () => {
    for (const how of ["revoke", "end"] as const) {
      const q = oneTurn({ steps: [{ kind: "sleep", ms: 50 }, tool("graph_read_roles"), { kind: "wait" }] });
      const h = await make({ queryFn: q });
      const turn = randomUUID();
      await h.startTurn(turn, h.turnBody(turn));
      if (how === "revoke") h.laravel.revokedTurns.add(turn);
      else h.laravel.directorTurns.set(turn, "interrupted");
      await finished(h, turn);
      expect(terminal(deltasOf(h, turn))).toMatchObject({ type: "error", error: { code: "interrupted" } });
    }
  });

  it("holds tool calls until the start answer is sent and retries a 409 turn_not_running while Laravel commits the start", async () => {
    const q = oneTurn({ steps: [tool("graph_read_roles"), text("ok")] });
    const h = await make({ queryFn: q });
    const turn = randomUUID();
    h.laravel.turnNotRunningFor = 1;
    await h.startTurn(turn, h.turnBody(turn));
    await finished(h, turn);
    const roles = h.laravel.requests.filter((r) => r.path === "/internal/v1/roles");
    expect(roles).toHaveLength(2);
    expect(q.calls[0]?.seen[0]?.isError).toBe(false);
    expect(terminal(deltasOf(h, turn))?.type).toBe("done");
  });
});

describe("limits per turn", () => {
  it("ends at the deadline with an error delta carrying the spend", async () => {
    const q = oneTurn({ steps: [text("Working on it."), { kind: "wait" }], costUsd: 0.05 });
    const h = await make({ queryFn: q });
    const turn = randomUUID();
    await h.startTurn(turn, h.turnBody(turn, { limits: { deadline_s: 1 } }));
    await until(() => terminal(deltasOf(h, turn)) !== undefined, 4_000);
    const ds = deltasOf(h, turn);
    expectExactSeq(ds);
    expect(terminal(ds)).toMatchObject({
      type: "error",
      error: { code: "deadline" },
      result: { stop_reason: "deadline", total_cost_usd_estimate: 0.05 },
    });
  });

  it("maps the per-turn budget and turn limits to error deltas with their spend", async () => {
    const q = fakeQuery((n) => ({
      turns: [n === 0 ? { steps: [text("a")], costUsd: 2 } : { steps: [text("b")], result: { subtype: "error_max_turns" } }],
    }));
    const h = await make({ queryFn: q });
    const t1 = randomUUID();
    await h.startTurn(t1, h.turnBody(t1));
    await finished(h, t1);
    expect(terminal(deltasOf(h, t1))).toMatchObject({
      type: "error",
      error: { code: "max_budget" },
      result: { stop_reason: "max_budget", total_cost_usd_estimate: 2 },
    });
    const t2 = randomUUID();
    await h.startTurn(t2, h.turnBody(t2));
    await finished(h, t2);
    expect(terminal(deltasOf(h, t2))).toMatchObject({ type: "error", error: { code: "max_turns" }, result: { stop_reason: "max_turns" } });
  });

  it("reports a session that ends without a result as execution_error with no spend", async () => {
    const q = fakeQuery(() => ({ turns: [{ steps: [text("partial"), { kind: "throw", message: "boom" }] }] }));
    const h = await make({ queryFn: q });
    const turn = randomUUID();
    await h.startTurn(turn, h.turnBody(turn));
    await finished(h, turn);
    const end = terminal(deltasOf(h, turn));
    expect(end).toMatchObject({ type: "error", error: { code: "execution_error" } });
    expect(end && "result" in end ? end.result : undefined).toBeUndefined();
  });
});

describe("POST /director/interrupt", () => {
  it("aborts a live turn (200 aborted); its error delta carries the spend; a repeat answers finished", async () => {
    const q = oneTurn({ steps: [text("Looking."), { kind: "wait" }], costUsd: 0.07 });
    const h = await make({ queryFn: q });
    const turn = randomUUID();
    await h.startTurn(turn, h.turnBody(turn));
    await until(() => deltasOf(h, turn).length > 0);
    const res = await h.interruptTurn(turn);
    expect(await json(res)).toEqual({ ok: true, data: { state: "aborted" } });
    await finished(h, turn);
    expect(terminal(deltasOf(h, turn))).toMatchObject({
      type: "error",
      error: { code: "interrupted" },
      result: { stop_reason: "interrupted", total_cost_usd_estimate: 0.07 },
    });
    await until(() => h.director.turn(turn) === undefined);
    expect(await json(await h.interruptTurn(turn))).toEqual({ ok: true, data: { state: "finished" } });
  });

  it("tombstones a turn that never started (404, fsynced) and refuses its later start with 409 not_started, also after a restart", async () => {
    const state = mkdtempSync(join(tmpdir(), "orbit-director-tomb-"));
    const q = oneTurn({});
    const h = await make({ queryFn: q, stateDir: state, directorLedger: new FileDirectorLedger(join(state, "director.jsonl")) });
    const turn = randomUUID();
    const res = await h.interruptTurn(turn);
    expect(res.status).toBe(404);
    const start = await h.startTurn(turn, h.turnBody(turn));
    expect(start.status).toBe(409);
    expect(((await json(start))["error"] as Record<string, unknown>)["code"]).toBe("not_started");
    expect(new FileDirectorLedger(join(state, "director.jsonl")).get(turn)).toEqual({ state: "tombstone" });
    expect(q.calls).toHaveLength(0);
  });

  it("stops and tombstones a turn still waiting for its init message", async () => {
    const q = fakeQuery(() => ({ turns: [{}], initDelayMs: 500 }));
    const h = await make({ queryFn: q });
    const turn = randomUUID();
    const pending = h.startTurn(turn, h.turnBody(turn));
    await until(() => q.calls.length === 1);
    expect((await h.interruptTurn(turn)).status).toBe(404);
    expect((await pending).status).toBe(500);
    expect(h.directorLedger.get(turn)).toEqual({ state: "tombstone" });
  });

  it("does not let one user interrupt another user's turn", async () => {
    const q = oneTurn({ steps: [{ kind: "wait" }] });
    const h = await make({ queryFn: q });
    const turn = randomUUID();
    await h.startTurn(turn, h.turnBody(turn));
    expect((await h.interruptTurn(turn, randomUUID())).status).toBe(404);
    expect(h.director.turn(turn)?.state).toBe("running");
    await h.interruptTurn(turn);
  });

  it("refuses a key that does not match the body", async () => {
    const h = await make({ queryFn: oneTurn({}) });
    const res = await h.app.request("/director/interrupt", {
      method: "POST",
      headers: { ...h.auth, "idempotency-key": `director:${randomUUID()}:interrupt` },
      body: JSON.stringify({ user_id: h.userId, turn_id: randomUUID() }),
    });
    expect(res.status).toBe(422);
  });
});

describe("test mode", () => {
  it("answers 409 test_mode no_anthropic_key without a key and starts nothing", async () => {
    const q = oneTurn({});
    const h = await make({ queryFn: q, apiKey: null });
    const turn = randomUUID();
    const res = await h.startTurn(turn, h.turnBody(turn));
    expect(res.status).toBe(409);
    expect((await json(res))["error"] as Record<string, unknown>).toMatchObject({ code: "test_mode", reason: "no_anthropic_key" });
    expect(q.calls).toHaveLength(0);
    expect(h.deltaSink.entries).toHaveLength(0);
  });

  it("answers 409 test_mode policy_unavailable when Laravel's policy state cannot be read", async () => {
    for (const how of ["probe", "read"] as const) {
      const q = oneTurn({});
      const h =
        how === "probe"
          ? await make({ queryFn: q, readiness: { policy: false } })
          : await make({ queryFn: q, laravel: { policy: "missing" } });
      const turn = randomUUID();
      const res = await h.startTurn(turn, h.turnBody(turn));
      expect(res.status).toBe(409);
      expect((await json(res))["error"] as Record<string, unknown>).toMatchObject({ code: "test_mode", reason: "policy_unavailable" });
      expect(q.calls).toHaveLength(0);
    }
  });

  it("answers 503 busy while Redis or the session store is down, or at the turn limit", async () => {
    const h = await make({ queryFn: oneTurn({}), readiness: { redis: false } });
    const turn = randomUUID();
    expect((await h.startTurn(turn, h.turnBody(turn))).status).toBe(503);
    const h2 = await make({ queryFn: oneTurn({ steps: [{ kind: "wait" }] }), maxDirectorTurns: 1 });
    const t1 = randomUUID();
    await h2.startTurn(t1, h2.turnBody(t1));
    const t2 = randomUUID();
    expect((await h2.startTurn(t2, h2.turnBody(t2, { user: randomUUID() }))).status).toBe(503);
    await h2.interruptTurn(t1);
  });
});

describe("delta outbox", () => {
  it("holds a turn's deltas on disk when Redis writes fail and delivers them in exact seq order once Redis is back", async () => {
    const sink = new MemoryDeltaSink();
    const q = oneTurn({ steps: [text("One. "), tool("graph_read_roles"), text("Two. "), text("Three.")] });
    const h = await make({ queryFn: q, deltaSink: sink, deltaDelaysMs: [30, 30, 30] });
    sink.down = true;
    const turn = randomUUID();
    await h.startTurn(turn, h.turnBody(turn));
    await until(() => h.director.turn(turn) === undefined);
    await until(() => h.deltaOutbox.persisted >= 3);
    const dir = join(h.state, "director-outbox");
    expect(readdirSync(dir).filter((f) => f.endsWith(".json")).length).toBe(h.deltaOutbox.persisted);
    expect(sink.entries).toHaveLength(0);
    sink.down = false;
    await finished(h, turn);
    const ds = deltasOf(h, turn);
    expectExactSeq(ds);
    expect(ds.map((d) => d.type)).toEqual(["text", "card", "text", "done"]);
    await until(() => readdirSync(dir).filter((f) => f.endsWith(".json")).length === 0);
  });

  it("sends deltas an earlier process left on disk after a restart, in order", async () => {
    const dir = mkdtempSync(join(tmpdir(), "orbit-delta-outbox-"));
    const log = createLogger(new LogCapture());
    const down = new MemoryDeltaSink();
    down.down = true;
    const first = new DeltaOutbox({ dir, sink: down, log, delaysMs: [10_000] });
    const turn = randomUUID();
    const stream = `orbit:director:${randomUUID()}`;
    for (let seq = 1; seq <= 3; seq++) first.enqueue(stream, { id: randomUUID(), turn_id: turn, seq, type: "text", text: `part ${seq}` });
    first.enqueue(stream, {
      id: randomUUID(),
      turn_id: turn,
      seq: 4,
      type: "done",
      result: { num_turns: 1, total_cost_usd_estimate: 0.01, model: "claude-opus-5-5", stop_reason: "end_turn" },
    });
    await until(() => first.persisted === 4);
    first.close();

    const sink = new MemoryDeltaSink();
    const second = new DeltaOutbox({ dir, sink, log });
    second.boot();
    await until(() => sink.entries.length === 4);
    expect(sink.deltas(stream).map((d) => d.seq)).toEqual([1, 2, 3, 4]);
    await until(() => readdirSync(dir).filter((f) => f.endsWith(".json")).length === 0);
    expect(existsSync(dir)).toBe(true);
  });

  it("refuses a delta that breaks the contract before it is queued", () => {
    const dir = mkdtempSync(join(tmpdir(), "orbit-delta-outbox-"));
    const outbox = new DeltaOutbox({ dir, sink: new MemoryDeltaSink(), log: createLogger(new LogCapture()) });
    expect(() =>
      outbox.enqueue("orbit:director:x", { id: randomUUID(), turn_id: randomUUID(), seq: 1, type: "text", text: "a".repeat(4001) }),
    ).toThrow();
    expect(outbox.size).toBe(0);
  });
});

describe("shutdown", () => {
  it("stops every live turn with an execution_error delta that carries the spend reported after interrupt()", async () => {
    const q = oneTurn({ steps: [{ kind: "wait" }], costUsd: 0.02 });
    const h = await make({ queryFn: q });
    const turn = randomUUID();
    await h.startTurn(turn, h.turnBody(turn));
    h.director.stopAll();
    await finished(h, turn);
    expect(terminal(deltasOf(h, turn))).toMatchObject({
      type: "error",
      error: { code: "execution_error" },
      result: { total_cost_usd_estimate: 0.02 },
    });
    await tick(10);
  });
});
