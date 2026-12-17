import { randomUUID } from "node:crypto";
import type { HookInput, SyncHookJSONOutput } from "@anthropic-ai/claude-agent-sdk";
import { afterEach, describe, expect, it } from "vitest";
import { z } from "zod";
import type { PolicyState } from "../contracts/policyState.js";
import type { DenialReason } from "../events/agentEvent.js";
import { InternalApi } from "../laravel/internalApi.js";
import { FakeLaravel, makeToken } from "../testing/fakeLaravel.js";
import { envelope, fakeQuery } from "../testing/fakeSdk.js";
import { harness, OPEN_POLICY } from "../testing/harness.js";
import { defaultRegistry, ORBIT_TOOLS } from "../tools/orbitTools.js";
import { defineTool, toolJson, ToolRegistry } from "../tools/registry.js";
import { readClaims } from "./capability.js";
import { clientIds, PolicyGate, PolicyStateSource } from "./gate.js";

const CLIENT = randomUUID();
const OTHER = randomUUID();

// Test-only tool that exercises rule 3 with a simple estimator (the real image tools are in tools/imageTools.test.ts).
const imageTool = defineTool({
  name: "image_probe",
  description: "test",
  scope: "image:generate",
  shape: { client_id: z.string().optional(), n: z.number().int().positive() },
  clientFields: ["client_id"],
  budget: { kind: "image", estimateUsd: (i) => i.n * 0.05 },
  handler: async () => toolJson({}),
});
const registry = new ToolRegistry([...ORBIT_TOOLS, imageTool]);

type GateOpts = { scopes?: string[]; client?: string; policy?: PolicyState | null; imageBudget?: number; agents?: string[]; role?: string };

function gate(o: GateOpts = {}) {
  const denied: Array<{ tool: string; reason: DenialReason }> = [];
  const claims = readClaims(
    makeToken({
      step_id: randomUUID(),
      run_id: randomUUID(),
      client_id: o.client ?? CLIENT,
      role_key: o.role ?? "designer",
      scopes: o.scopes ?? ["context:read", "graph:read", "image:generate", "web:read"],
    }),
  );
  const g = new PolicyGate({
    claims,
    registry,
    agents: o.agents ?? [],
    roleKey: o.role ?? "designer",
    policy: { get: async () => (o.policy === undefined ? OPEN_POLICY : o.policy) },
    imageBudgetUsd: o.imageBudget ?? 0.12,
    onDenied: (tool, reason) => denied.push({ tool, reason }),
  });
  return { g, denied };
}

const pre = (tool_name: string, tool_input: unknown, agent_id?: string): HookInput => ({
  hook_event_name: "PreToolUse",
  tool_name,
  tool_input,
  tool_use_id: randomUUID(),
  session_id: "s",
  transcript_path: "",
  cwd: "",
  ...(agent_id ? { agent_id } : {}),
});
const signal = () => ({ signal: new AbortController().signal });

describe("policy gate allow and deny matrix (docs/TOOL-PERMISSIONS.md)", () => {
  const cases: Array<[string, GateOpts, string, unknown, DenialReason | "allow"]> = [
    // rule 1: scope
    ["in-scope orbit tool", {}, "mcp__orbit__context_read", {}, "allow"],
    ["the SDK's StructuredOutput tool", {}, "StructuredOutput", { summary_for_next_role: "x" }, "allow"],
    ["StructuredOutput while AI is paused", { policy: { ...OPEN_POLICY, ai_paused: true } }, "StructuredOutput", {}, "allow"],
    ["tool outside the token's scopes", { scopes: ["context:read"] }, "mcp__orbit__graph_read_runs", {}, "scope"],
    ["unknown orbit tool", {}, "mcp__orbit__publish_schedule", {}, "scope"],
    ["built-in tool", {}, "Bash", { command: "ls" }, "scope"],
    ["another MCP server", {}, "mcp__evil__context_read", {}, "scope"],
    ["undeclared subagent", {}, "Agent", { subagent_type: "general-purpose" }, "scope"],
    [
      "declared subagent",
      { agents: ["source_reader"] },
      "Agent",
      { subagent_type: "source_reader", description: "d", prompt: "p" },
      "allow",
    ],
    ["declared subagent via legacy Task", { agents: ["source_reader"] }, "Task", { subagent_type: "source_reader" }, "allow"],
    [
      "subagent call with extra input (model override)",
      { agents: ["source_reader"] },
      "Agent",
      { subagent_type: "source_reader", model: "claude-opus-5-5" },
      "scope",
    ],
    [
      "subagent call with run_in_background",
      { agents: ["source_reader"] },
      "Agent",
      { subagent_type: "source_reader", run_in_background: true },
      "scope",
    ],
    // rule 2: client isolation
    ["own client_id", {}, "mcp__orbit__graph_read_runs", { client_id: CLIENT }, "allow"],
    ["own client_id, other case", {}, "mcp__orbit__graph_read_runs", { client_id: CLIENT.toUpperCase() }, "allow"],
    ["another client's id", {}, "mcp__orbit__graph_read_runs", { client_id: OTHER }, "client_isolation"],
    ["another client's id nested", {}, "mcp__orbit__image_probe", { n: 1, filters: { client_id: OTHER } }, "client_isolation"],
    ["another client's id in camelCase", {}, "mcp__orbit__image_probe", { n: 1, filters: { clientId: OTHER } }, "client_isolation"],
    ["another client's id in clientIds", {}, "mcp__orbit__image_probe", { n: 1, q: { clientIds: [CLIENT, OTHER] } }, "client_isolation"],
    ["malformed client_ids", {}, "mcp__orbit__image_probe", { n: 1, q: { client_ids: OTHER } }, "client_isolation"],
    ["non-string client_id", {}, "mcp__orbit__image_probe", { n: 1, client_id: 7 }, "client_isolation"],
    [
      "input nested too deep to check",
      {},
      "mcp__orbit__image_probe",
      { n: 1, a: { b: { c: { d: { e: { f: { g: { h: {} } } } } } } } },
      "client_isolation",
    ],
    ["director * token reads any client", { client: "*" }, "mcp__orbit__graph_read_runs", { client_id: OTHER }, "allow"],
    // rule 6: paused
    ["AI paused", { policy: { ...OPEN_POLICY, ai_paused: true } }, "mcp__orbit__context_read", {}, "paused"],
    ["client paused", { policy: { ...OPEN_POLICY, client_paused: true } }, "mcp__orbit__context_read", {}, "paused"],
    ["policy state unreadable: fail closed", { policy: null }, "mcp__orbit__context_read", {}, "policy_unavailable"],
    // rule 3: image budget
    ["image call within budget", {}, "mcp__orbit__image_probe", { n: 2 }, "allow"],
    ["image call over budget", {}, "mcp__orbit__image_probe", { n: 3 }, "budget"],
    ["image call with no budget", { imageBudget: 0 }, "mcp__orbit__image_probe", { n: 1 }, "budget"],
    ["image call that cannot be estimated", {}, "mcp__orbit__image_probe", { n: "lots" }, "budget"],
    // rule 4: domain policy
    ["allowlisted host", {}, "mcp__orbit__web_fetch", { url: "https://www.rudaw.net/english/news" }, "allow"],
    ["allowlisted apex", {}, "mcp__orbit__web_fetch", { url: "https://gov.krd/" }, "allow"],
    ["explicit default port is not canonical", {}, "mcp__orbit__web_fetch", { url: "https://gov.krd:443/" }, "domain_policy"],
    ["other port", {}, "mcp__orbit__web_fetch", { url: "https://gov.krd:8443/" }, "domain_policy"],
    ["look-alike host", {}, "mcp__orbit__web_fetch", { url: "https://rudaw.net.evil.example/" }, "domain_policy"],
    ["suffix without a dot boundary", {}, "mcp__orbit__web_fetch", { url: "https://notrudaw.net/" }, "domain_policy"],
    ["trailing-dot host", {}, "mcp__orbit__web_fetch", { url: "https://rudaw.net./" }, "domain_policy"],
    ["credentials in the URL", {}, "mcp__orbit__web_fetch", { url: "https://user:pw@rudaw.net/" }, "domain_policy"],
    ["backslash", {}, "mcp__orbit__web_fetch", { url: "https://evil.example\\@rudaw.net/" }, "domain_policy"],
    ["control character", {}, "mcp__orbit__web_fetch", { url: "https://rudaw.net/\tx" }, "domain_policy"],
    ["non-canonical (uppercase host)", {}, "mcp__orbit__web_fetch", { url: "https://RUDAW.net/" }, "domain_policy"],
    ["bare origin without a path (live W2 regression)", {}, "mcp__orbit__web_fetch", { url: "https://gov.krd" }, "allow"],
    ["bare origin with a query is not canonical", {}, "mcp__orbit__web_fetch", { url: "https://gov.krd?x=1" }, "domain_policy"],
    ["bare origin off the allowlist", {}, "mcp__orbit__web_fetch", { url: "https://example.com" }, "domain_policy"],
    ["encoded dot in the authority", {}, "mcp__orbit__web_fetch", { url: "https://rudaw%2enet/" }, "domain_policy"],
    ["IP literal", {}, "mcp__orbit__web_fetch", { url: "http://169.254.169.254/latest/meta-data/" }, "domain_policy"],
    ["non-http scheme", {}, "mcp__orbit__web_fetch", { url: "file:///etc/passwd" }, "domain_policy"],
  ];

  it.each(cases)("%s", async (_name, opts, tool, input, expected) => {
    const { g, denied } = gate(opts);
    const out = (await g.preToolUse(pre(tool, input), undefined, signal())) as SyncHookJSONOutput;
    if (expected === "allow") {
      expect(
        out.hookSpecificOutput && "permissionDecision" in out.hookSpecificOutput ? out.hookSpecificOutput.permissionDecision : undefined,
      ).toBeUndefined();
      expect(denied).toEqual([]);
    } else {
      expect(out.hookSpecificOutput).toMatchObject({
        hookEventName: "PreToolUse",
        permissionDecision: "deny",
        permissionDecisionReason: expect.stringContaining(`(${expected})`),
      });
      expect(denied).toEqual([{ tool, reason: expected }]);
    }
  });

  it("returns the canonical URL as updatedInput for a URL tool", async () => {
    const { g } = gate();
    const out = (await g.preToolUse(
      pre("mcp__orbit__web_fetch", { url: "https://www.rudaw.net/a?b=1" }),
      undefined,
      signal(),
    )) as SyncHookJSONOutput;
    expect(out.hookSpecificOutput).toEqual({ hookEventName: "PreToolUse", updatedInput: { url: "https://www.rudaw.net/a?b=1" } });
  });

  it("rewrites a bare origin to its canonical form for the tool", async () => {
    const { g } = gate();
    const out = (await g.preToolUse(pre("mcp__orbit__web_fetch", { url: "https://gov.krd" }), undefined, signal())) as SyncHookJSONOutput;
    expect(out.hookSpecificOutput).toEqual({ hookEventName: "PreToolUse", updatedInput: { url: "https://gov.krd/" } });
  });

  it("commits image spend once per call, also when the hook and canUseTool both check it", async () => {
    const { g } = gate({ imageBudget: 0.1 });
    const id = "toolu_1";
    expect((await g.check("mcp__orbit__image_probe", { n: 1 }, { toolUseId: id })).allow).toBe(true);
    expect((await g.check("mcp__orbit__image_probe", { n: 1 }, { toolUseId: id })).allow).toBe(true);
    expect(g.imageSpentUsd).toBeCloseTo(0.05);
    expect((await g.check("mcp__orbit__image_probe", { n: 1 }, { toolUseId: "toolu_2" })).allow).toBe(true);
    expect(await g.check("mcp__orbit__image_probe", { n: 1 }, { toolUseId: "toolu_3" })).toMatchObject({
      allow: false,
      reason: "budget",
    });
    expect(g.imageSpentUsd).toBeCloseTo(0.1);
  });

  it("canUseTool runs the full check, including pause and the domain policy", async () => {
    const opts = { ...signal(), toolUseID: "t", requestId: "r" };
    const paused = gate({ policy: { ...OPEN_POLICY, ai_paused: true } });
    expect(await paused.g.canUseTool("mcp__orbit__context_read", {}, opts)).toMatchObject({
      behavior: "deny",
      message: expect.stringContaining("(paused)"),
    });
    const open = gate({ scopes: ["context:read", "web:read"] });
    expect(await open.g.canUseTool("mcp__orbit__context_read", {}, opts)).toEqual({ behavior: "allow", updatedInput: {} });
    expect(await open.g.canUseTool("Write", { file_path: "/x" }, opts)).toMatchObject({ behavior: "deny" });
    expect(await open.g.canUseTool("mcp__orbit__web_fetch", { url: "https://evil.example/" }, opts)).toMatchObject({
      behavior: "deny",
      message: expect.stringContaining("domain_policy"),
    });
    expect(open.denied.map((d) => d.reason)).toEqual(["scope", "domain_policy"]);
  });

  it("limits subagent depth: 1 for every role, 2 for the researcher", async () => {
    const designer = gate({ agents: ["variant_composer"] });
    expect((await designer.g.check("Agent", { subagent_type: "variant_composer" }, { toolUseId: "a" })).allow).toBe(true);
    designer.g.subagentStarted("sub-1");
    expect(await designer.g.check("Agent", { subagent_type: "variant_composer" }, { agentId: "sub-1" })).toMatchObject({
      allow: false,
      reason: "scope",
    });

    const researcher = gate({ role: "researcher", agents: ["source_reader"] });
    expect((await researcher.g.check("Agent", { subagent_type: "source_reader" }, { toolUseId: "a" })).allow).toBe(true);
    researcher.g.subagentStarted("sub-1"); // depth 1
    expect((await researcher.g.check("Agent", { subagent_type: "source_reader" }, { agentId: "sub-1", toolUseId: "b" })).allow).toBe(true);
    researcher.g.subagentStarted("sub-2"); // depth 2
    expect(await researcher.g.check("Agent", { subagent_type: "source_reader" }, { agentId: "sub-2" })).toMatchObject({
      allow: false,
      reason: "scope",
    });
    // An unknown caller counts as the deepest level.
    expect(await researcher.g.check("Agent", { subagent_type: "source_reader" }, { agentId: "unknown" })).toMatchObject({ allow: false });
  });

  it("finds client ids anywhere in the input and refuses what it cannot check", () => {
    expect(clientIds({ a: [{ client_id: "x" }], client_ids: ["y", "z"], b: { c: { clientId: "w" } } })?.sort()).toEqual([
      "w",
      "x",
      "y",
      "z",
    ]);
    expect(clientIds({ client_ids: [1] })).toBeNull();
    expect(clientIds({ client: { name: "kept: not an id key" } })).toEqual([]);
  });
});

describe("policy state source", () => {
  let laravel: FakeLaravel | null = null;
  afterEach(async () => {
    await laravel?.close();
    laravel = null;
  });

  it("reads GET /policy/state with the step token, caches briefly and fails closed when it is missing", async () => {
    laravel = await new FakeLaravel({ policy: OPEN_POLICY }).listen();
    const api = new InternalApi({ baseUrl: laravel.baseUrl, serviceToken: "x".repeat(64) });
    const token = makeToken({ step_id: randomUUID(), run_id: randomUUID(), client_id: CLIENT, role_key: "writer" });
    let now = 0;
    const src = new PolicyStateSource(api, token, 2_000, () => now);
    expect(await src.get()).toEqual(OPEN_POLICY);
    await src.get();
    expect(laravel.requests.filter((r) => r.path === "/internal/v1/policy/state")).toHaveLength(1);
    expect(laravel.requests[0]!.auth).toBe(`Bearer ${token}`);
    now = 2_001;
    laravel.o.policy = { ...OPEN_POLICY, ai_paused: true };
    expect((await src.get())?.ai_paused).toBe(true);
    laravel.o.policy = "missing";
    now = 5_000;
    expect(await src.get()).toBeNull();
    laravel.o.policy = "error";
    now = 9_000;
    expect(await src.get()).toBeNull();
  });
});

describe("policy gate in a step session (p0.policy_gate scripted proof)", () => {
  it("a cross-client read is denied with client_isolation, the model sees why, and the step still completes reporting it", async () => {
    const q = fakeQuery({
      sessionId: "sess-gate",
      steps: [
        { kind: "tool", name: "mcp__orbit__context_read", input: {} },
        { kind: "tool", name: "mcp__orbit__graph_read_runs", input: { client_id: OTHER } },
        { kind: "structured", input: envelope("x") },
      ],
      // What a well-behaved model does with a denial: report it in open_questions.
      result: (seen) => ({
        subtype: "success",
        structured_output: envelope("Could not read the other client's runs.", {
          open_questions: seen.filter((s) => s.denied).map((s) => `Denied: ${s.denied}`),
        }),
      }),
    });
    const h = await harness({ queryFn: q });
    try {
      const step = randomUUID();
      await h.start(step, 1, h.startBody(step));
      await h.runner.settle();
      const seen = q.calls[0]!.seen;
      expect(seen[0]).toMatchObject({ denied: null, isError: false });
      expect(seen[1]!.denied).toContain("(client_isolation)");
      expect(seen[2]).toMatchObject({ name: "StructuredOutput", denied: null });
      // The denied call never reached Laravel.
      expect(h.laravel.requests.some((r) => r.path.startsWith("/internal/v1/runs"))).toBe(false);
      expect(h.sink.events.map((e) => [e.type, e.payload["tool"]])).toEqual([
        ["tool.invoked", "mcp__orbit__context_read"],
        ["tool.denied", "mcp__orbit__graph_read_runs"],
      ]);
      expect(h.sink.events[1]!.payload["reason"]).toBe("client_isolation");
      const done = h.laravel.completions[0]!.body as { structured_output: { open_questions: string[] } };
      expect(done.structured_output.open_questions[0]).toContain("client_isolation");
    } finally {
      await h.close();
    }
  });

  it("while AI is paused every tool is denied, and an output made only of denials is reported as tools_unavailable", async () => {
    const q = fakeQuery({ steps: [{ kind: "tool", name: "mcp__orbit__context_read", input: {} }] });
    const h = await harness({ queryFn: q, laravel: { policy: { ...OPEN_POLICY, ai_paused: true } } });
    try {
      const step = randomUUID();
      // The start itself still works: the pause is a policy answer, not an unreadable state.
      expect((await h.start(step, 1, h.startBody(step))).status).toBe(200);
      await h.runner.settle();
      expect(q.calls[0]!.seen[0]!.denied).toContain("(paused)");
      expect(h.laravel.requests.some((r) => r.path.startsWith("/internal/v1/context"))).toBe(false);
      expect(h.sink.events.map((e) => [e.type, e.payload["reason"]])).toEqual([["tool.denied", "paused"]]);
      expect(h.laravel.completions).toHaveLength(0);
      expect(h.laravel.failures[0]!.body).toMatchObject({ reason: "tools_unavailable", spend_known: true });
    } finally {
      await h.close();
    }
  });

  it("registers only the tools the token's scopes allow on the session's MCP server", () => {
    expect(defaultRegistry().qualifiedNames(["context:read"])).toEqual(["mcp__orbit__context_read"]);
    expect(defaultRegistry().qualifiedNames(["context:read", "graph:read"])).toEqual([
      "mcp__orbit__context_read",
      "mcp__orbit__graph_read_runs",
    ]);
  });
});
