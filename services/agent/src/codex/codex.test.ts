import { execFileSync } from "node:child_process";
import { mkdirSync, mkdtempSync, readdirSync, rmSync, statSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import type { ThreadEvent, ThreadOptions } from "@openai/codex-sdk";
import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { createLogger } from "../log.js";
import { FakeCodexRunner, goodOutput, goodUsage } from "../testing/fakeCodex.js";
import { createCodexApp } from "./app.js";
import { NotConfiguredCodexRunner, SdkCodexRunner, threadOptions, type CodexLike, type CodexRunner } from "./codexRunner.js";
import { CODEX_OUTPUT_SCHEMA, CodexTaskRequestSchema } from "./contracts.js";
import { buildPrompt } from "./prompt.js";
import { CodexWorker } from "./worker.js";
import { CodexEnvSchema, runnerFromEnv } from "./main.js";

const TOKEN = "t".repeat(40);
const TASK = "11111111-1111-4111-8111-111111111111";
const git = (cwd: string, ...a: string[]): string =>
  execFileSync("git", ["-c", "user.name=t", "-c", "user.email=t@t", "-c", "commit.gpgsign=false", ...a], { cwd, encoding: "utf8" }).trim();

let root: string;
let repo: string;
let base: string;
let inputs: string;
let state: string;

beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), "codex-test-"));
  repo = join(root, "repo");
  inputs = join(root, "inputs");
  state = join(root, "state");
  mkdirSync(join(repo, "templates", "demo_feed_v1"), { recursive: true });
  mkdirSync(inputs);
  writeFileSync(join(repo, "templates", "demo_feed_v1", "template.css"), "body{}");
  git(repo, "init", "-q", "-b", "main");
  git(repo, "add", "-A");
  git(repo, "commit", "-q", "-m", "seed");
  base = git(repo, "rev-parse", "HEAD");
  mkdirSync(join(repo, ".worktrees"));
  git(repo, "worktree", "add", "-q", "-b", `task/${TASK}`, join(repo, ".worktrees", TASK), base);
});
afterEach(() => rmSync(root, { recursive: true, force: true }));

const spec = (over: Record<string, unknown> = {}) => ({
  template_key: "demo_feed_v1",
  template_kind: "feed_post",
  languages: ["ckb", "ar", "en"],
  sizes: [[1080, 1080]],
  brand_kit: { colors: { primary: "#112233" }, typography: {}, tone: "warm", languages: ["ckb"], restrictions: [], disclaimers: [] },
  ...over,
});
const request = (over: Record<string, unknown> = {}) => ({
  task_id: TASK,
  kind: "lint",
  template_key: "demo_feed_v1",
  base_commit: base,
  workdir: `.worktrees/${TASK}`,
  spec: spec(),
  ...over,
});

function worker(runner: CodexRunner, extra: { maxThreads?: number; deadlineMs?: number } = {}) {
  const w = new CodexWorker({
    runner,
    log: createLogger(),
    repoRoot: repo,
    inputRoot: inputs,
    resultsDir: join(state, "results"),
    maxThreads: extra.maxThreads ?? 1,
    deadlineMs: extra.deadlineMs ?? 5000,
  });
  const app = createCodexApp({ serviceToken: TOKEN, worker: w, runner, config: { reasoningEffort: "medium" }, maxThreads: 1 });
  const post = (body: unknown, key = `codex:${TASK}`) =>
    app.request("/codex/tasks", {
      method: "POST",
      headers: { authorization: `Bearer ${TOKEN}`, "idempotency-key": key, "content-type": "application/json" },
      body: JSON.stringify(body),
    });
  return { w, app, post };
}
const ok = (final: unknown = goodOutput) => ({
  threadId: "th_1",
  finalResponse: JSON.stringify(final),
  usage: goodUsage,
  filesTouched: ["templates/demo_feed_v1/template.css"],
  error: null,
});

describe("thread options (docs/PRINCIPLES.md section 8)", () => {
  it("are exactly the documented set with sandbox, network and approvals fixed", () => {
    const o = threadOptions({ model: "m1", reasoningEffort: "high" }, "/wt");
    expect(o).toEqual({
      model: "m1",
      sandboxMode: "workspace-write",
      workingDirectory: "/wt",
      skipGitRepoCheck: false,
      modelReasoningEffort: "high",
      networkAccessEnabled: false,
      approvalPolicy: "never",
    });
    expect(threadOptions({ reasoningEffort: "medium" }, "/wt")).not.toHaveProperty("model");
  });

  it("reach the SDK unchanged, with outputSchema and a local_image on the turn", async () => {
    let started: ThreadOptions | undefined;
    let turnOpts: { outputSchema?: unknown } | undefined;
    let turnInput: unknown;
    async function* events(): AsyncGenerator<ThreadEvent> {
      yield { type: "thread.started", thread_id: "th_9" };
      yield { type: "turn.started" };
      yield {
        type: "item.completed",
        item: { id: "1", type: "file_change", status: "completed", changes: [{ path: "templates/a/template.css", kind: "update" }] },
      };
      yield { type: "item.completed", item: { id: "2", type: "agent_message", text: JSON.stringify(goodOutput) } };
      yield { type: "turn.completed", usage: goodUsage };
    }
    const codex: CodexLike = {
      startThread: (o) => {
        started = o;
        return { runStreamed: (input, t) => ((turnInput = input), (turnOpts = t), Promise.resolve({ events: events() })) };
      },
    };
    const out = await new SdkCodexRunner({ reasoningEffort: "medium" }, codex).run(
      { prompt: "p", imagePath: "/x.png", workingDirectory: "/wt" },
      new AbortController().signal,
    );
    expect(started).toMatchObject({
      sandboxMode: "workspace-write",
      approvalPolicy: "never",
      networkAccessEnabled: false,
      skipGitRepoCheck: false,
      workingDirectory: "/wt",
    });
    expect(turnOpts?.outputSchema).toBe(CODEX_OUTPUT_SCHEMA);
    expect(turnInput).toEqual([
      { type: "text", text: "p" },
      { type: "local_image", path: "/x.png" },
    ]);
    expect(out).toMatchObject({ threadId: "th_9", usage: goodUsage, filesTouched: ["templates/a/template.css"], error: null });
  });

  it("the output schema is strict: every property required, no extras", () => {
    const check = (s: { properties: Record<string, unknown>; required: readonly string[]; additionalProperties: boolean }) => {
      expect([...s.required].sort()).toEqual(Object.keys(s.properties).sort());
      expect(s.additionalProperties).toBe(false);
    };
    check(CODEX_OUTPUT_SCHEMA);
    check(CODEX_OUTPUT_SCHEMA.properties.fixture_results.items);
  });
});

describe("configuration: no key or no billing is labelled test mode and never fakes a diff", () => {
  const base = { ORBIT_SERVICE_TOKEN: TOKEN };
  it("answers not_configured without a key", async () => {
    const env = CodexEnvSchema.parse({ ...base, ORBIT_EXECUTION_MODE: "api", ORBIT_BILLABLE_OPENAI_ENABLED: "true", CODEX_API_KEY: "" });
    const runner = runnerFromEnv(env);
    expect(runner.status).toEqual({ configured: false, reason: "no_codex_key" });
    const { post, app } = worker(runner);
    const r = await post(request());
    expect(r.status).toBe(409);
    expect(await r.json()).toMatchObject({ ok: false, error: { code: "not_configured", reason: "no_codex_key", test_mode: true } });
    expect(git(join(repo, ".worktrees", TASK), "status", "--porcelain")).toBe("");
    const h = (await (await app.request("/health", { headers: { authorization: `Bearer ${TOKEN}` } })).json()) as {
      codex: Record<string, unknown>;
    };
    expect(h.codex).toMatchObject({
      ready: false,
      test_mode: true,
      reason: "no_codex_key",
      sandbox: "workspace-write",
      network: false,
      approval: "never",
    });
  });
  it("answers billing_disabled with a key but without the explicit opt-in", async () => {
    const env = CodexEnvSchema.parse({ ...base, CODEX_API_KEY: "sk-test-key" });
    expect(runnerFromEnv(env).status).toEqual({ configured: false, reason: "billing_disabled" });
    expect(readdirSync(inputs)).toEqual([]);
  });
  it("a not-configured runner cannot run at all", async () => {
    await expect(new NotConfiguredCodexRunner("no_codex_key").run()).rejects.toThrow(/not configured/);
  });
});

describe("worker", () => {
  it("requires the service token", async () => {
    const { app } = worker(new FakeCodexRunner(() => ok()));
    expect((await app.request("/codex/tasks", { method: "POST" })).status).toBe(401);
  });

  it("runs a task in its worktree, reports usage from turn.completed and events, and saves the result", async () => {
    const fake = new FakeCodexRunner(() => ok());
    const { post } = worker(fake);
    const r = await post(request());
    expect(r.status).toBe(200);
    const body = (await r.json()) as { data: Record<string, unknown> };
    expect(body.data).toMatchObject({
      task_id: TASK,
      status: "completed",
      thread_id: "th_1",
      model: "fake-codex",
      usage: goodUsage,
      error: null,
      files_touched: ["templates/demo_feed_v1/template.css"],
    });
    expect((body.data.events as { type: string }[]).map((e) => e.type)).toEqual([
      "codex.task.started",
      "codex.file.changed",
      "codex.task.completed",
    ]);
    expect(fake.calls).toHaveLength(1);
    expect(fake.calls[0]?.workingDirectory.endsWith(`.worktrees/${TASK}`)).toBe(true);
    expect(fake.calls[0]?.prompt).toContain("Task: lint");
    expect(statSync(join(state, "results", `${TASK}.json`)).mode & 0o777).toBe(0o600);
  });

  it("a repeat of the key returns the saved result without calling Codex again", async () => {
    const fake = new FakeCodexRunner(() => ok());
    const { post } = worker(fake);
    await post(request());
    const again = await post(request());
    expect(again.status).toBe(200);
    expect(fake.calls).toHaveLength(1);
  });

  it("reports output_invalid with the usage when the final message breaks the schema", async () => {
    const { post } = worker(new FakeCodexRunner(() => ok({ files_changed: "x" })));
    const body = (await (await post(request())).json()) as {
      data: { status: string; usage: unknown; output: unknown; events: { type: string }[] };
    };
    expect(body.data).toMatchObject({ status: "output_invalid", usage: goodUsage, output: null });
    expect(body.data.events.at(-1)?.type).toBe("codex.task.failed");
  });

  it("reports failed with no usage when the turn failed", async () => {
    const { post } = worker(
      new FakeCodexRunner(() => ({ threadId: "t", finalResponse: null, usage: null, filesTouched: [], error: "boom" })),
    );
    const body = (await (await post(request())).json()) as { data: { status: string; usage: unknown; error: string } };
    expect(body.data).toMatchObject({ status: "failed", usage: null, error: "boom" });
  });

  it("aborts the thread at the deadline", async () => {
    const fake = new FakeCodexRunner(
      (_i, signal) =>
        new Promise((resolve) =>
          signal.addEventListener("abort", () =>
            resolve({ threadId: null, finalResponse: null, usage: null, filesTouched: [], error: "deadline" }),
          ),
        ),
    );
    const { post } = worker(fake, { deadlineMs: 30 });
    const body = (await (await post(request())).json()) as { data: { status: string; error: string } };
    expect(body.data).toMatchObject({ status: "failed", error: "deadline" });
  });

  it("refuses a second concurrent task and the same task while running", async () => {
    let release: (o: ReturnType<typeof ok>) => void = () => undefined;
    let enteredRunner: () => void = () => undefined;
    const entered = new Promise<void>((resolve) => {
      enteredRunner = resolve;
    });
    const fake = new FakeCodexRunner(
      () =>
        new Promise((resolve) => {
          release = resolve;
          enteredRunner();
        }),
    );
    const { post } = worker(fake);
    const first = post(request());
    await entered;
    expect((await post(request())).status).toBe(409);
    const other = "22222222-2222-4222-8222-222222222222";
    expect((await post(request({ task_id: other, workdir: `.worktrees/${other}` }), `codex:${other}`)).status).toBe(503);
    release(ok());
    expect((await first).status).toBe(200);
  });

  it("refuses a workdir outside .worktrees, a wrong base commit and a mismatched key", async () => {
    const { post } = worker(new FakeCodexRunner(() => ok()));
    expect((await post(request({ workdir: "../etc" }))).status).toBe(422);
    expect((await post(request({ base_commit: "a".repeat(40) }))).status).toBe(422);
    expect((await post(request(), `codex:${"3".repeat(8)}-3333-4333-8333-333333333333`)).status).toBe(422);
    const missing = "44444444-4444-4444-8444-444444444444";
    expect((await post(request({ task_id: missing, workdir: `.worktrees/${missing}` }), `codex:${missing}`)).status).toBe(422);
  });

  it("refuses a screenshot outside the input root and accepts one inside", async () => {
    const outside = join(root, "shot.png");
    writeFileSync(outside, Buffer.from([0x89, 0x50, 0x4e, 0x47, 1, 2, 3]));
    const inside = join(inputs, "shot.png");
    writeFileSync(inside, Buffer.from([0x89, 0x50, 0x4e, 0x47, 1, 2, 3]));
    const fake = new FakeCodexRunner(() => ok());
    const { post } = worker(fake);
    const finding = { summary: "overlap" };
    expect((await post(request({ kind: "repair", spec: spec({ finding }), screenshot_path: outside }))).status).toBe(422);
    const r = await post(request({ kind: "repair", spec: spec({ finding }), screenshot_path: inside }));
    expect(r.status).toBe(200);
    expect(fake.calls[0]?.imagePath).toMatch(/shot\.png$/);
    expect(fake.calls[0]?.prompt).toContain("<<untrusted-finding field=summary>>\noverlap\n<<end-untrusted-finding field=summary>>");
  });
});

describe("request schema: Codex sees only the brand kit and the design spec", () => {
  it("refuses unknown spec keys, client facts in the brand kit and a repair without evidence", () => {
    expect(CodexTaskRequestSchema.safeParse(request()).success).toBe(true);
    expect(CodexTaskRequestSchema.safeParse(request({ spec: spec({ client_name: "Acme" }) })).success).toBe(false);
    expect(
      CodexTaskRequestSchema.safeParse(request({ spec: spec({ brand_kit: { ...spec().brand_kit, client_facts: [] } }) })).success,
    ).toBe(false);
    expect(CodexTaskRequestSchema.safeParse(request({ client_id: "x" })).success).toBe(false);
    expect(CodexTaskRequestSchema.safeParse(request({ kind: "repair" })).success).toBe(false);
    expect(CodexTaskRequestSchema.safeParse(request({ kind: "variant" })).success).toBe(false);
  });
  it("the prompt holds the spec and nothing else", () => {
    const p = buildPrompt(CodexTaskRequestSchema.parse(request({ kind: "build" })));
    expect(p).toContain("#112233");
    expect(p).toContain("Task: build");
    expect(p).not.toMatch(/api[_-]?key|token|password/i);
  });
});

describe("shared contract fixture", () => {
  it("contracts/fixtures/codex_task.json parses (the PHP side builds the same shape)", async () => {
    const { readFileSync } = await import("node:fs");
    const raw = readFileSync(new URL("../../../../contracts/fixtures/codex_task.json", import.meta.url), "utf8");
    expect(CodexTaskRequestSchema.safeParse(JSON.parse(raw)).success).toBe(true);
  });
});
