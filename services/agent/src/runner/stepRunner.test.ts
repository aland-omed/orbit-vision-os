import { randomUUID } from "node:crypto";
import { mkdtempSync, readdirSync, statSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { afterEach, describe, expect, it } from "vitest";
import { StepCompleteSchema } from "../contracts/stepComplete.js";
import { StepFailSchema } from "../contracts/stepFail.js";
import { AgentEventSchema } from "../events/agentEvent.js";
import { consume, type StepRow } from "../testing/consumerRules.js";
import { SERVICE_TOKEN } from "../testing/fakeLaravel.js";
import { envelope, fakeQuery } from "../testing/fakeSdk.js";
import { FAKE_API_KEY, harness, readFixture, tick, until } from "../testing/harness.js";
import { FileStartLedger } from "./startLedger.js";

type H = Awaited<ReturnType<typeof harness>>;
let h: H | null = null;
afterEach(async () => {
  await h?.close();
  h = null;
});

const json = async (res: Response): Promise<Record<string, unknown>> => (await res.json()) as Record<string, unknown>;
const failBody = (hh: H, i = 0) => StepFailSchema.parse(hh.laravel.failures[i]?.body);

describe("POST /steps/start", () => {
  it("starts one query() configured exactly as docs/PRINCIPLES.md section 7 and answers with the SDK session id", async () => {
    const q = fakeQuery({ sessionId: "sess-1", model: "claude-sonnet-5-5" });
    h = await harness({ queryFn: q });
    const step = randomUUID();
    const res = await h.start(step, 1, h.startBody(step));
    expect(res.status).toBe(200);
    expect(await json(res)).toEqual({ ok: true, data: { session_id: "sess-1", model: "claude-sonnet-5-5" } });

    expect(q.calls).toHaveLength(1);
    const call = q.calls[0]!;
    const o = call.options;
    const fixture = readFixture("step_start.json");
    expect(o.tools).toEqual([]);
    expect(Object.keys(o.mcpServers ?? {})).toEqual(["orbit"]);
    expect(o.strictMcpConfig).toBe(true);
    expect(o.env?.ENABLE_CLAUDEAI_MCP_SERVERS).toBe("false");
    expect(o.mcpServers?.["orbit"]).toMatchObject({ type: "sdk", name: "orbit" });
    expect(typeof o.systemPrompt).toBe("string");
    expect(o.model).toBe("claude-sonnet-5-5");
    expect(o.effort).toBe("medium");
    expect(o.maxTurns).toBe(30);
    expect(o.maxBudgetUsd).toBe(4);
    // The SDK validates draft-07 and rejects a newer $schema; Laravel validates the 2020-12 original.
    const { $schema: _dropped, ...rest } = fixture["output_schema"] as Record<string, unknown>;
    expect(o.outputFormat).toEqual({ type: "json_schema", schema: rest });
    expect(o.settingSources).toEqual([]);
    expect(o.permissionMode).toBe("default");
    expect(typeof o.canUseTool).toBe("function");
    expect(o.abortController).toBeInstanceOf(AbortController);
    expect(o.includePartialMessages).toBe(false);
    expect(o.agents).toEqual({});
    expect(o.cwd?.endsWith(`/scratch/${h.runId}`)).toBe(true);
    expect(Object.keys(o.hooks ?? {}).sort()).toEqual([
      "PostToolUse",
      "PostToolUseFailure",
      "PreToolUse",
      "Stop",
      "SubagentStart",
      "SubagentStop",
    ]);
    expect(o.env?.["CLAUDE_CODE_DISABLE_AUTO_MEMORY"]).toBe("1");
    expect(o.env?.["CLAUDE_CODE_DISABLE_BACKGROUND_TASKS"]).toBe("1");
    expect(o.env?.["CLAUDE_AGENT_SDK_DISABLE_BUILTIN_AGENTS"]).toBe("1");
    expect(o.env?.["CLAUDE_CODE_MAX_SUBAGENT_SPAWN_DEPTH"]).toBe("2"); // the researcher; every other role 1
    expect(o.env?.["ANTHROPIC_API_KEY"]).toBe(FAKE_API_KEY);
    expect(o.env?.["HOME"]).toBe(join(h.state, "home"));
    expect(o.env?.["CLAUDE_CONFIG_DIR"]).toBe(join(h.state, "claude-config", `${step}-1`));
    // No other secret reaches the Claude Code subprocess.
    expect(Object.keys(o.env ?? {}).filter((k) => /TOKEN|DATABASE|OPENAI|CODEX|REDIS/.test(k))).toEqual([]);
    // Only documented options (docs/PRINCIPLES.md section 7 list) are set.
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
    // Streaming input (interrupt() needs it); the brief is the first user message.
    expect(call.streaming).toBe(true);
    expect(call.prompt).toContain(String(fixture["brief"]));
    // The 0700 state directories.
    expect(statSync(join(h.state, "home")).mode & 0o777).toBe(0o700);
    expect(statSync(join(h.state, "outbox")).mode & 0o777).toBe(0o700);
  });

  it("offers the Agent tool only when the step declares subagents (tools: [] would hide source_reader)", async () => {
    const q = fakeQuery({ sessionId: "sess-agents", model: "claude-sonnet-5-5" });
    h = await harness({ queryFn: q });
    const step = randomUUID();
    const body = h.startBody(step);
    const withReader = {
      ...body,
      agents: { source_reader: { description: "Reads one page.", prompt: "Read.", tools: ["mcp__orbit__web_fetch"] } },
    };
    expect((await h.start(step, 1, withReader)).status).toBe(200);
    expect(q.calls[0]!.options.tools).toEqual(["Agent"]);
    expect(Object.keys(q.calls[0]!.options.agents ?? {})).toEqual(["source_reader"]);
  });

  it("reports completion with the service token and the step's JWT, in the step_complete shape of the fixture", async () => {
    h = await harness({
      queryFn: fakeQuery({
        sessionId: "sess-2",
        steps: [{ kind: "tool", name: "mcp__orbit__context_read", input: {} }],
        result: { subtype: "success", structured_output: envelope("Three occasions found.") },
      }),
    });
    const step = randomUUID();
    const body = h.startBody(step);
    await h.start(step, 1, body);
    await h.runner.settle();

    expect(h.laravel.completions).toHaveLength(1);
    const req = h.laravel.requests.find((r) => r.path.endsWith("/complete"))!;
    expect(req.auth).toBe(`Bearer ${SERVICE_TOKEN}`);
    expect(req.capability).toBe(body.capability_token);
    expect(req.idempotencyKey).toBe(`step:${step}:complete:sess-2`);
    const payload = StepCompleteSchema.parse(req.body);
    expect(Object.keys(req.body as object).sort()).toEqual(Object.keys(readFixture("step_complete.json")).sort());
    expect(payload.session_id).toBe("sess-2");
    expect(payload.structured_output["summary_for_next_role"]).toBe("Three occasions found.");
    expect(payload.total_cost_usd_estimate).toBeCloseTo(0.0123);
    expect(Object.values(payload.usage ?? {}).every((v) => Number.isInteger(v))).toBe(true);
    // Delivered: nothing left in the outbox.
    expect(h.outbox.size).toBe(0);
  });

  it("is idempotent on the Idempotency-Key: a repeat with a new token returns the same session", async () => {
    const q = fakeQuery({ steps: [{ kind: "wait" }] });
    h = await harness({ queryFn: q });
    const step = randomUUID();
    const [a, b] = await Promise.all([h.start(step, 1, h.startBody(step)), h.start(step, 1, h.startBody(step))]);
    const c = await h.start(step, 1, { step_id: step, garbage: true });
    const ids = await Promise.all([a, b, c].map(async (r) => ((await json(r))["data"] as { session_id: string }).session_id));
    expect(new Set(ids).size).toBe(1);
    expect(q.calls).toHaveLength(1);
    // A repeat whose body names another step is refused.
    expect((await h.start(step, 1, { step_id: randomUUID() })).status).toBe(422);
    expect((await h.start(step, 1, {})).status).toBe(422);
    // A new start_count of the same step row is a new start.
    await h.start(step, 2, h.startBody(step));
    expect(q.calls).toHaveLength(2);
  });

  it("returns the recorded session for a repeat after the session has ended", async () => {
    const q = fakeQuery({ sessionId: "sess-done" });
    h = await harness({ queryFn: q });
    const step = randomUUID();
    await h.start(step, 1, h.startBody(step));
    await h.runner.settle();
    const again = await json(await h.start(step, 1, h.startBody(step)));
    expect(again).toEqual({ ok: true, data: { session_id: "sess-done", model: "claude-sonnet-5-5" } });
    expect(q.calls).toHaveLength(1);
  });

  it("refuses with 409 test_mode and starts nothing without ANTHROPIC_API_KEY", async () => {
    const q = fakeQuery({});
    h = await harness({ queryFn: q, apiKey: null });
    const step = randomUUID();
    const res = await h.start(step, 1, h.startBody(step));
    expect(res.status).toBe(409);
    expect(await json(res)).toMatchObject({ ok: false, error: { code: "test_mode", reason: "no_anthropic_key" } });
    expect(q.calls).toHaveLength(0);
    const health = await json(await h.app.request("/health", { headers: h.auth }));
    expect(health["credentials"]).toEqual({ anthropic: false, openai: false, codex: false });
  });

  it("refuses with 409 test_mode (reason policy_unavailable) while Laravel's policy state is unavailable: no paid session without tools", async () => {
    const q = fakeQuery({});
    h = await harness({ queryFn: q, readiness: { policy: false } });
    const step = randomUUID();
    const res = await h.start(step, 1, h.startBody(step));
    expect(res.status).toBe(409);
    expect(await json(res)).toMatchObject({ error: { code: "test_mode", reason: "policy_unavailable" } });
    expect(q.calls).toHaveLength(0);
    expect(await json(await h.app.request("/health", { headers: h.auth }))).toMatchObject({
      status: "degraded",
      dependencies: { policy: false },
    });
  });

  it("refuses the same way when the step's own token cannot read the policy state", async () => {
    const q = fakeQuery({});
    h = await harness({ queryFn: q, laravel: { policy: "missing" } });
    const step = randomUUID();
    const res = await h.start(step, 1, h.startBody(step));
    expect(await json(res)).toMatchObject({ error: { code: "test_mode", reason: "policy_unavailable" } });
    expect(q.calls).toHaveLength(0);
    // Nothing was recorded: a retry under the same key may start once the state is readable.
    h.laravel.o.policy = { ai_paused: false, client_paused: false, web_domains: [] };
    expect((await h.start(step, 1, h.startBody(step))).status).toBe(200);
  });

  it("answers 503 busy while the event stream or the session store is down", async () => {
    for (const down of [{ redis: false }, { session_store: false }]) {
      const q = fakeQuery({});
      h = await harness({ queryFn: q, readiness: down });
      const step = randomUUID();
      const res = await h.start(step, 1, h.startBody(step));
      expect(res.status).toBe(503);
      expect(await json(res)).toMatchObject({ error: { code: "busy" } });
      expect(q.calls).toHaveLength(0);
      await h.close();
      h = null;
    }
  });

  it("rejects bad input with 422 and starts nothing", async () => {
    const q = fakeQuery({});
    h = await harness({ queryFn: q });
    const step = randomUUID();
    const other = randomUUID();
    const bad = await h.app.request("/steps/start", { method: "POST", headers: { ...h.auth, "idempotency-key": "start-1" }, body: "{}" });
    expect(bad.status).toBe(422);
    expect((await h.start(step, 1, { ...h.startBody(step), brief: "" })).status).toBe(422);
    expect((await h.start(step, 1, h.startBody(other))).status).toBe(422); // body step differs from the key
    const foreign = { ...h.startBody(step), capability_token: h.startBody(other).capability_token };
    expect(await json(await h.start(step, 1, foreign))).toMatchObject({
      error: { code: "invalid_input", message: expect.stringContaining("not issued for this step") },
    });
    const expired = h.startBody(step, { exp: Math.floor(Date.now() / 1000) - 10 });
    expect(await json(await h.start(step, 1, expired))).toMatchObject({
      error: { code: "invalid_input", message: expect.stringContaining("expired") },
    });
    expect(q.calls).toHaveLength(0);
  });

  it("answers 503 busy at the session limit, so Laravel re-queues", async () => {
    h = await harness({ queryFn: fakeQuery({ steps: [{ kind: "wait" }] }), maxSessions: 1 });
    const a = randomUUID();
    const b = randomUUID();
    expect((await h.start(a, 1, h.startBody(a))).status).toBe(200);
    const res = await h.start(b, 1, h.startBody(b));
    expect(res.status).toBe(503);
    expect(await json(res)).toMatchObject({ error: { code: "busy" } });
  });

  it("answers 500 when the SDK fails before init, records nothing, and starts again on the same key", async () => {
    const q = fakeQuery((n) => (n === 0 ? { throwBeforeInit: "spawn failed" } : { sessionId: "sess-retry" }));
    h = await harness({ queryFn: q });
    const step = randomUUID();
    const first = await h.start(step, 1, h.startBody(step));
    expect(first.status).toBe(500);
    expect(h.ledger.get(`${step}:1`)).toBeUndefined();
    await until(() => h!.runner.active === 0);
    const second = await json(await h.start(step, 1, h.startBody(step)));
    expect(second).toMatchObject({ data: { session_id: "sess-retry" } });
  });

  it("answers 500 when no init message arrives in time", async () => {
    h = await harness({ queryFn: fakeQuery({ noInit: true }), startTimeoutMs: 100 });
    const step = randomUUID();
    expect((await h.start(step, 1, h.startBody(step))).status).toBe(500);
  });
});

describe("POST /steps/{id}/interrupt and tombstones", () => {
  it("tombstones a start that was never recorded: 404, then that start is refused with 409 not_started forever", async () => {
    const q = fakeQuery({});
    h = await harness({ queryFn: q });
    const step = randomUUID();
    const res = await h.interrupt(step, 1);
    expect(res.status).toBe(404);
    expect(await json(res)).toMatchObject({ ok: false, error: { code: "not_found" } });
    const start = await h.start(step, 1, h.startBody(step));
    expect(start.status).toBe(409);
    expect(await json(start)).toMatchObject({ error: { code: "not_started" } });
    expect(q.calls).toHaveLength(0);
    expect((await h.interrupt(step, 1)).status).toBe(404);
    // Another start of the same step row is unaffected.
    expect((await h.start(step, 2, h.startBody(step))).status).toBe(200);
  });

  it("aborts a running session (200 aborted) and reports its spend through /fail with reason interrupted", async () => {
    const q = fakeQuery({ sessionId: "sess-int", steps: [{ kind: "wait" }] });
    h = await harness({ queryFn: q });
    const step = randomUUID();
    await h.start(step, 1, h.startBody(step));
    const res = await h.interrupt(step, 1);
    expect(await json(res)).toEqual({ ok: true, data: { state: "aborted" } });
    await h.runner.settle();
    expect(q.calls[0]!.interrupted).toBe(true);
    const fail = failBody(h);
    expect(fail).toMatchObject({ reason: "interrupted", spend_known: true, session_id: "sess-int" });
    expect(fail.total_cost_usd_estimate).toBeGreaterThan(0);
    expect(h.laravel.completions).toHaveLength(0);
    expect(await json(await h.interrupt(step, 1))).toEqual({ ok: true, data: { state: "finished" } });
  });

  it("an interrupt while the start waits for init answers 404 and tombstones it (L7)", async () => {
    const q = fakeQuery({ initDelayMs: 300 });
    h = await harness({ queryFn: q });
    const step = randomUUID();
    const pending = h.start(step, 1, h.startBody(step));
    await tick(20);
    expect((await h.interrupt(step, 1)).status).toBe(404);
    expect((await pending).status).toBe(500);
    expect(await json(await h.start(step, 1, h.startBody(step)))).toMatchObject({ error: { code: "not_started" } });
  });

  it("tombstones a start whose init failed but whose session is still in the map (L1 window)", async () => {
    const q = fakeQuery({ initDelayMs: 150, throwBeforeInit: "boom" });
    h = await harness({ queryFn: q });
    const step = randomUUID();
    const started = h.start(step, 1, h.startBody(step));
    // The session is in the map with no session id while its start is failing.
    await until(() => h!.runner.session(step, 1) !== undefined);
    expect(h.runner.session(step, 1)?.sessionId).toBeNull();
    expect((await h.interrupt(step, 1)).status).toBe(404);
    expect((await started).status).toBe(500);
    expect(h.ledger.get(`${step}:1`)).toEqual({ state: "tombstone" });
  });
});

describe("session end and the report outbox", () => {
  it("stops the session when the heartbeat answers 409 (step no longer running) or 401 (token revoked)", async () => {
    for (const reply of [
      { status: 409, body: { ok: false, data: null, error: { code: "step_not_running", message: "x" } } },
      { status: 401, body: { ok: false, data: null, error: { code: "invalid_token", message: "x" } } },
    ]) {
      const q = fakeQuery({ steps: [{ kind: "wait" }] });
      h = await harness({ queryFn: q, laravel: { heartbeats: [reply] } });
      const step = randomUUID();
      await h.start(step, 1, h.startBody(step));
      await h.runner.settle();
      expect(q.calls[0]!.interrupted).toBe(true);
      expect(failBody(h)).toMatchObject({ reason: "heartbeat_stop", detail: reply.body.error.code });
      expect(h.laravel.requests.filter((r) => r.path.endsWith("/heartbeat"))).toHaveLength(1);
      await h.close();
      h = null;
    }
  });

  it("stops the session at its deadline with reason deadline", async () => {
    h = await harness({ queryFn: fakeQuery({ steps: [{ kind: "wait" }] }) });
    const step = randomUUID();
    await h.start(step, 1, { ...h.startBody(step), limits: { max_turns: 3, max_budget_usd: 0.5, image_budget_usd: 0, deadline_s: 1 } });
    await h.runner.settle();
    expect(failBody(h)).toMatchObject({ reason: "deadline", spend_known: true });
  });

  it("maps SDK error results to distinct failure reasons and never reports success", async () => {
    const cases = [
      ["error_max_budget_usd", "max_budget"],
      ["error_max_turns", "max_turns"],
      ["error_max_structured_output_retries", "structured_output_retries"],
      ["error_during_execution", "execution_error"],
    ] as const;
    for (const [subtype, reason] of cases) {
      h = await harness({ queryFn: fakeQuery({ result: { subtype, errors: ["e1", 42, { x: 1 }] } }) });
      const step = randomUUID();
      await h.start(step, 1, h.startBody(step));
      await h.runner.settle();
      expect(h.laravel.completions).toHaveLength(0);
      // Malformed `errors` entries are dropped, not a crash.
      expect(failBody(h)).toMatchObject({ reason, detail: subtype, spend_known: true, errors: ["e1"] });
      await h.close();
      h = null;
    }
  });

  it("treats success without structured_output as a failure", async () => {
    h = await harness({ queryFn: fakeQuery({ result: { subtype: "success", structured_output: undefined } }) });
    const step = randomUUID();
    await h.start(step, 1, h.startBody(step));
    await h.runner.settle();
    expect(h.laravel.completions).toHaveLength(0);
    expect(failBody(h).reason).toBe("no_structured_output");
  });

  it("an abort with no result message reports spend_known: false", async () => {
    h = await harness({ queryFn: fakeQuery({ ignoreInterrupt: true, steps: [{ kind: "wait" }] }), interruptGraceMs: 50 });
    const step = randomUUID();
    await h.start(step, 1, h.startBody(step));
    await h.interrupt(step, 1);
    await h.runner.settle();
    expect(failBody(h)).toMatchObject({ reason: "interrupted", spend_known: false, total_cost_usd_estimate: 0, model_usage: {} });
  });

  it("a stream that ends without a result reports execution_error with unknown spend", async () => {
    h = await harness({ queryFn: fakeQuery({ noResult: true }) });
    const step = randomUUID();
    await h.start(step, 1, h.startBody(step));
    await h.runner.settle();
    expect(failBody(h)).toMatchObject({ reason: "execution_error", detail: "no_result", spend_known: false });
  });

  it("an SDK that throws mid-session is reported, never crashes the service", async () => {
    h = await harness({ queryFn: fakeQuery({ steps: [{ kind: "throw", message: "socket hang up" }] }) });
    const step = randomUUID();
    await h.start(step, 1, h.startBody(step));
    await h.runner.settle();
    expect(failBody(h)).toMatchObject({ reason: "execution_error", detail: "sdk_threw", spend_known: false, errors: ["socket hang up"] });
  });

  it("keeps the report in the outbox while Laravel has no /fail (404) and delivers it once it answers", async () => {
    h = await harness({ queryFn: fakeQuery({ result: { subtype: "error_max_turns" } }), laravel: { failEndpoint: false } });
    const step = randomUUID();
    await h.start(step, 1, h.startBody(step));
    await h.runner.settle();
    // Never the old /complete {agent_failure} fallback.
    expect(h.laravel.requests.some((r) => r.path.endsWith("/complete"))).toBe(false);
    await until(() => h!.laravel.requests.filter((r) => r.path.endsWith("/fail")).length >= 3);
    expect(h.outbox.size).toBe(1);
    const file = readdirSync(join(h.state, "outbox")).filter((f) => f.endsWith(".json"));
    expect(file).toHaveLength(1);
    expect(statSync(join(h.state, "outbox", file[0]!)).mode & 0o777).toBe(0o600);
    h.laravel.o.failEndpoint = true;
    await until(() => h!.outbox.size === 0, 5_000);
    expect(failBody(h)).toMatchObject({ reason: "max_turns" });
  });

  it("retries the completion while Laravel answers 409 session_pending or 5xx, then delivers once", async () => {
    const pending = { status: 409, body: { ok: false, data: null, error: { code: "session_pending", message: "retry" } } };
    const down = { status: 503, body: { ok: false, data: null, error: { code: "server_error", message: "x" } } };
    h = await harness({ queryFn: fakeQuery({}), laravel: { completeReplies: [pending, down] } });
    const step = randomUUID();
    await h.start(step, 1, h.startBody(step));
    await h.runner.settle();
    await until(() => h!.outbox.size === 0);
    expect(h.laravel.requests.filter((r) => r.path.endsWith("/complete"))).toHaveLength(3);
    expect(h.laravel.completions).toHaveLength(1);
  });

  it("drops a report after a terminal refusal (422) and does not retry it", async () => {
    const refused = { status: 422, body: { ok: false, data: null, error: { code: "invalid_input", message: "x" } } };
    h = await harness({ queryFn: fakeQuery({}), laravel: { completeReplies: [refused] } });
    const step = randomUUID();
    await h.start(step, 1, h.startBody(step));
    await h.runner.settle();
    await tick(200);
    expect(h.laravel.requests.filter((r) => r.path.endsWith("/complete"))).toHaveLength(1);
    expect(h.outbox.size).toBe(0);
  });

  it("an output made only of denial reports is a failure (tools_unavailable), not a completion", async () => {
    const q = fakeQuery({
      steps: [{ kind: "tool", name: "mcp__orbit__graph_read_runs", input: { client_id: randomUUID() } }],
      result: { subtype: "success", structured_output: envelope("Denied.", { open_questions: ["Denied"] }) },
    });
    h = await harness({ queryFn: q });
    const step = randomUUID();
    await h.start(step, 1, h.startBody(step));
    await h.runner.settle();
    expect(h.laravel.completions).toHaveLength(0);
    expect(failBody(h)).toMatchObject({ reason: "tools_unavailable", spend_known: true });
  });

  it("shutdown reports reason shutdown (Laravel records the spend and leaves the step to recovery), never a completion", async () => {
    const q = fakeQuery({ steps: [{ kind: "wait" }] });
    h = await harness({ queryFn: q });
    const step = randomUUID();
    await h.start(step, 1, h.startBody(step));
    h.runner.stopAll();
    await h.runner.settle();
    expect(failBody(h)).toMatchObject({ reason: "shutdown", detail: "service_stopping", spend_known: true });
    expect(h.laravel.completions).toHaveLength(0);
  });
});

describe("restart: ledger replay and held reports", () => {
  it("after a restart a repeat start returns the recorded session, and the dead session is reported as agent_restart from the outbox", async () => {
    const state = mkdtempSync(join(tmpdir(), "orbit-restart-"));
    const ledgerPath = join(state, "starts.jsonl");
    const step = randomUUID();

    // Process 1: the session starts and the process "dies" (nothing is stopped or reported).
    const q1 = fakeQuery({ sessionId: "sess-dead", steps: [{ kind: "wait" }] });
    const first = await harness({ queryFn: q1, stateDir: state, ledger: new FileStartLedger(ledgerPath) });
    const body = first.startBody(step);
    expect((await first.start(step, 1, body)).status).toBe(200);
    expect(readdirSync(join(state, "outbox")).filter((f) => f.endsWith(".json"))).toHaveLength(1); // the held report
    first.outbox.close();

    // Process 2 on the same state dir.
    const q2 = fakeQuery({});
    const ledger2 = new FileStartLedger(ledgerPath);
    expect(ledger2.unfinishedAtBoot()).toEqual([`${step}:1`]);
    h = await harness({ queryFn: q2, stateDir: state, ledger: ledger2, recoveryDelayMs: 50 });
    h.outbox.boot();
    expect(await json(await h.start(step, 1, body))).toEqual({ ok: true, data: { session_id: "sess-dead", model: "claude-sonnet-5-5" } });
    expect(q2.calls).toHaveLength(0);
    expect(await json(await h.interrupt(step, 1))).toEqual({ ok: true, data: { state: "finished" } });
    await until(() => h!.laravel.failures.length === 1);
    expect(failBody(h)).toMatchObject({ reason: "agent_restart", spend_known: false, session_id: "sess-dead" });
    await until(() => h!.outbox.size === 0);

    // Process 1's harness is torn down without reporting anything more.
    q1.calls[0]!.options.abortController?.abort();
    await first.laravel.close();
  });
});

describe("event stream", () => {
  it("emits normalized events that Laravel's consumer accepts, only after the start answer, and before the report", async () => {
    h = await harness({
      queryFn: fakeQuery({
        sessionId: "sess-ev",
        steps: [
          { kind: "tool", name: "mcp__orbit__context_read", input: {} },
          { kind: "subagent", agentType: "source_reader", agentId: "agent-1", phase: "start" },
          { kind: "tool", name: "mcp__orbit__graph_read_runs", input: { client_id: randomUUID() } },
          { kind: "subagent", agentType: "source_reader", agentId: "agent-1", phase: "stop" },
          { kind: "structured", input: envelope("x") },
          { kind: "sleep", ms: 30 },
        ],
      }),
    });
    const step = randomUUID();
    const res = await h.start(step, 1, h.startBody(step));
    expect(h.sink.events).toHaveLength(0);
    expect(res.status).toBe(200);
    await h.runner.settle();

    // StructuredOutput is the SDK's mechanism, not a tool the agent chose: no event.
    expect(h.sink.events.map((e) => e.type)).toEqual(["tool.invoked", "subagent.started", "tool.denied", "subagent.completed"]);
    const row: StepRow = { id: step, run_id: h.runId, role_key: "researcher", session_id: "sess-ev" };
    for (const entry of h.sink.entries) {
      expect(Object.keys(entry)).toEqual(["event"]);
      expect(consume(entry, new Map([[step, row]]))).toEqual({ ok: true });
      AgentEventSchema.parse(JSON.parse(entry.event));
    }
    expect(h.sink.events[0]).toMatchObject({
      actor: "role:researcher",
      source: "agent_sdk_hook",
      run_id: h.runId,
      step_id: step,
      session_id: "sess-ev",
      payload: { tool: "mcp__orbit__context_read", ok: true },
    });
    expect(h.sink.events[2]).toMatchObject({ payload: { tool: "mcp__orbit__graph_read_runs", reason: "client_isolation" } });
    expect(consume(h.sink.entries[0]!, new Map([[step, { ...row, session_id: null }]]))).toMatchObject({ ok: false, retry: true });
    expect(consume(h.sink.entries[0]!, new Map([[step, { ...row, session_id: "other" }]]))).toMatchObject({ ok: false });
    expect(JSON.stringify(h.sink.events)).not.toContain("capability");
    // M4: every event was written before the completion was sent.
    expect(h.sink.writeOrder.at(-1)).toBeLessThan(h.laravel.firstReportAt ?? Number.POSITIVE_INFINITY);
  });
});

describe("logs", () => {
  it("carry run_id, step_id and client_id and never a token, key or URL", async () => {
    h = await harness({ queryFn: fakeQuery({ steps: [{ kind: "tool", name: "mcp__orbit__context_read", input: {} }] }) });
    const step = randomUUID();
    const body = h.startBody(step);
    await h.start(step, 1, body);
    await h.runner.settle();
    const records = h.logs.records().filter((r) => r["step_id"] === step);
    expect(records.length).toBeGreaterThan(2);
    for (const r of records) expect(r).toMatchObject({ run_id: h.runId, client_id: h.clientId, service: "agent" });
    const all = h.logs.lines.join("\n");
    expect(all).not.toContain(body.capability_token);
    expect(all).not.toContain(FAKE_API_KEY);
    expect(all).not.toContain(SERVICE_TOKEN);
  });
});

describe("GET /health", () => {
  it("reports credentials as booleans, session counts and dependency readiness", async () => {
    h = await harness({ queryFn: fakeQuery({ steps: [{ kind: "wait" }] }) });
    const step = randomUUID();
    await h.start(step, 1, h.startBody(step));
    await until(() => h!.runner.active === 1);
    const body = await json(await h.app.request("/health", { headers: h.auth }));
    expect(body).toMatchObject({
      status: "ok",
      service: "agent",
      credentials: { anthropic: true, openai: false, codex: false },
      sessions: { active: 1, max: 3 },
      dependencies: { redis: true, session_store: true, laravel: true, policy: true },
    });
    expect(JSON.stringify(body)).not.toContain(FAKE_API_KEY);
  });
});

describe("foreground helper completion", () => {
  it.each([false, true])("collects every child before completion with reversed order=%s", async (reversed) => {
    const ids = reversed ? ["b", "a"] : ["a", "b"];
    const q = fakeQuery({
      steps: [
        { kind: "subagent", agentType: "source_reader", agentId: "a", phase: "start" },
        { kind: "subagent", agentType: "source_reader", agentId: "b", phase: "start" },
        ...ids.map((id) => ({ kind: "subagent" as const, agentType: "source_reader", agentId: id, phase: "stop" as const })),
        { kind: "subagent", agentType: "source_reader", agentId: "a", phase: "stop" },
      ],
    });
    h = await harness({ queryFn: q });
    const emit = h.sink.emit.bind(h.sink);
    h.sink.emit = async (event) => {
      await new Promise((resolve) => setTimeout(resolve, 5));
      await emit(event);
    };
    const step = randomUUID();
    const body = h.startBody(step);
    body.agents = { source_reader: { description: "Read the source", prompt: "Return only source facts." } };
    await h.start(step, 1, body);
    await h.runner.settle();
    expect(q.calls[0]!.prompt).toContain("Wait for every declared helper");
    expect(h.laravel.completions).toHaveLength(1);
    expect(h.laravel.failures).toHaveLength(0);
  });

  it("rejects a premature SDK success while a child is still active, retaining unknown tail liability", async () => {
    h = await harness({
      queryFn: fakeQuery({
        costUsd: 0.2,
        steps: [{ kind: "subagent", agentType: "source_reader", agentId: "still-running", phase: "start" }],
      }),
    });
    const step = randomUUID();
    await h.start(step, 1, h.startBody(step));
    await h.runner.settle();
    expect(h.laravel.completions).toHaveLength(0);
    expect(failBody(h)).toMatchObject({
      reason: "execution_error",
      detail: "pending_subagents",
      spend_known: false,
      total_cost_usd_estimate: 0.2,
    });
    expect(h.sink.events.filter((e) => e.type === "subagent.completed")).toHaveLength(0);
  });
});

it("does not bless a premature result when its child stops during iterator cleanup", async () => {
  const q = fakeQuery({
    sessionId: "late-stop",
    steps: [{ kind: "subagent", agentType: "source_reader", agentId: "late", phase: "start" }],
  });
  h = await harness({
    queryFn: (params) => {
      const inner = q(params);
      return {
        interrupt: () => inner.interrupt(),
        async *[Symbol.asyncIterator]() {
          try {
            yield* inner;
          } finally {
            const hook = params.options.hooks?.SubagentStop?.[0]?.hooks[0];
            await hook?.(
              {
                hook_event_name: "SubagentStop",
                session_id: "late-stop",
                cwd: "/fixture",
                transcript_path: "",
                agent_id: "late",
                agent_type: "source_reader",
                stop_hook_active: false,
                agent_transcript_path: "",
              },
              undefined,
              { signal: new AbortController().signal },
            );
          }
        },
      };
    },
  });
  const step = randomUUID();
  await h.start(step, 1, h.startBody(step));
  await h.runner.settle();
  expect(h.sink.events.some((e) => e.type === "subagent.completed")).toBe(true);
  expect(h.laravel.completions).toHaveLength(0);
  expect(failBody(h)).toMatchObject({ reason: "execution_error", detail: "pending_subagents", spend_known: false });
});
