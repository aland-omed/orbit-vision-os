import { randomUUID } from "node:crypto";
import { afterEach, describe, expect, it } from "vitest";
import { failReply, reply, type FakeLaravelOptions } from "../testing/fakeLaravel.js";
import { fakeQuery, type FakeStep } from "../testing/fakeSdk.js";
import { harness } from "../testing/harness.js";
import { RenderAnswerSchema } from "./renderTools.js";

// p3.designer: render_compose and render_preview against a fake Laravel. The render service is never reached from
// this process: the agent sends only a design_spec artifact id, Laravel builds the request.

type H = Awaited<ReturnType<typeof harness>>;
let h: H | null = null;
afterEach(async () => {
  await h?.close();
  h = null;
});

const tool = (name: string, input: Record<string, unknown>): FakeStep => ({ kind: "tool", name: `mcp__orbit__${name}`, input });
type Json = Record<string, unknown>;
const parsed = (text: string): Json => JSON.parse(text) as Json;
const errCode = (text: string): unknown => (parsed(text)["error"] as Json)["code"];
const SPEC = randomUUID();

const job = (over: Json = {}) => ({
  job_id: randomUUID(),
  design_spec_id: randomUUID(),
  mode: "compose",
  locale: "ckb",
  status: "succeeded",
  outputs: [{ size: "1080x1080@2", asset_id: randomUUID(), width_px: 2160, height_px: 2160, sha256: "a".repeat(64) }],
  a11y_text: [{ param: "headline", text: "سڵاو" }],
  warnings: [],
  assets_bound: [],
  error_code: null,
  error: null,
  duration_ms: 812,
  ...over,
});
const answer = (jobs: Json[], replayed = false) => reply({ jobs, replayed });

async function run(steps: FakeStep[], o: { laravel?: FakeLaravelOptions; scopes?: string[] } = {}) {
  const q = fakeQuery({ steps });
  h = await harness({ queryFn: q, laravel: { policy: { ai_paused: false, client_paused: false, web_domains: [] }, ...o.laravel } });
  const step = randomUUID();
  const res = await h.start(step, 1, h.startBody(step, { scopes: o.scopes ?? ["context:read", "render:use"] }));
  expect(res.status).toBe(200);
  await h.runner.settle();
  return { seen: q.calls[0]!.seen, stepId: step };
}
const reqs = (path: string) => h!.laravel.requests.filter((r) => r.path.startsWith(`/internal/v1${path}`));

describe("render_compose", () => {
  it("sends only the artifact id with a per-call key, and returns asset ids, warnings and the accessibility text", async () => {
    const { seen } = await run([tool("render_compose", { artifact_id: SPEC, locale: "ckb" })], {
      laravel: { respond: (r) => (r.path === "/render/compose" ? answer([job({ warnings: ["slot body overflows its box"] })]) : null) },
    });

    const calls = reqs("/render/compose");
    expect(calls).toHaveLength(1);
    expect(calls[0]?.body).toEqual({ artifact_id: SPEC, locale: "ckb" });
    expect(calls[0]?.idempotencyKey).toMatch(/^render:toolu_/);
    const out = parsed(seen[0]!.text);
    expect(seen[0]?.isError).toBe(false);
    expect(out).toMatchObject({ status: "composed", replayed: false });
    const jobs = RenderAnswerSchema.shape.jobs.parse(out["jobs"]);
    expect(jobs[0]?.outputs[0]?.asset_id).toBeTruthy();
    expect(jobs[0]?.warnings).toEqual(["slot body overflows its box"]);
    expect(String(out["note"])).toMatch(/defect to fix in a new spec version/);
    // No pixels reach the model.
    expect(seen[0]!.text).not.toMatch(/png_base64|data:image/);
  });

  it("never forwards text, commit, size-free assets or URLs a model adds, and refuses malformed ids, sizes and locales", async () => {
    const { seen } = await run(
      [
        tool("render_compose", {
          artifact_id: SPEC,
          text: "Buy now",
          template_version: "a".repeat(40),
          assets: [{ key: "logo", signed_url: "https://x.example/a.png" }],
        }),
        tool("render_compose", { artifact_id: "not-a-uuid" }),
        tool("render_compose", { artifact_id: SPEC, size: "huge" }),
        tool("render_compose", { artifact_id: SPEC, locale: "fr" }),
      ],
      { laravel: { respond: (r) => (r.path === "/render/compose" ? answer([job()]) : null) } },
    );
    // Whatever the model adds, Laravel receives the artifact id alone: the spec decides everything else.
    expect(reqs("/render/compose").map((r) => r.body)).toEqual([{ artifact_id: SPEC }]);
    expect(seen.map((s) => s.isError)).toEqual([false, true, true, true]);
    // The SDK validates the Zod shape first; its refusal is an error result, not a call.
    expect(seen.slice(1).every((s) => /invalid|error/i.test(s.text))).toBe(true);
  });

  it("a repeated identical call in one session keeps its own key per tool_use and is replayed by Laravel", async () => {
    const { seen } = await run([tool("render_compose", { artifact_id: SPEC }), tool("render_compose", { artifact_id: SPEC })], {
      laravel: { respond: (r) => (r.path === "/render/compose" ? answer([job()]) : null) },
    });
    const keys = reqs("/render/compose").map((r) => r.idempotencyKey);
    expect(keys).toHaveLength(2);
    expect(new Set(keys).size).toBe(2);
    expect(seen.every((s) => !s.isError)).toBe(true);
  });

  it("answers render_failed with the reasons when no locale produced an output, and never says it was composed", async () => {
    const failed = job({
      status: "failed",
      outputs: [],
      error_code: "integrity_failed",
      error: "rendered text of slot headline differs from the input",
      a11y_text: [],
    });
    const { seen } = await run([tool("render_compose", { artifact_id: SPEC })], {
      laravel: { respond: (r) => (r.path === "/render/compose" ? answer([failed]) : null) },
    });

    expect(seen[0]?.isError).toBe(true);
    expect(errCode(seen[0]!.text)).toBe("render_failed");
    expect(seen[0]!.text).toContain("integrity_failed");
    expect(seen[0]!.text).toMatch(/do not describe a graphic that does not exist/);
    expect(seen[0]!.text).not.toContain("composed");
  });

  it("returns a partial result when only some locales failed", async () => {
    const { seen } = await run([tool("render_compose", { artifact_id: SPEC })], {
      laravel: {
        respond: (r) =>
          r.path !== "/render/compose"
            ? null
            : answer([job(), job({ locale: "ar", status: "failed", outputs: [], error_code: "render_unavailable", error: "unreachable" })]),
      },
    });
    expect(seen[0]?.isError).toBe(false);
    const jobs = (parsed(seen[0]!.text)["jobs"] as Array<{ status: string }>).map((j) => j.status);
    expect(jobs).toEqual(["succeeded", "failed"]);
  });

  it("passes Laravel's refusals to the model with their code", async () => {
    const { seen } = await run([tool("render_compose", { artifact_id: SPEC }), tool("render_compose", { artifact_id: randomUUID() })], {
      laravel: {
        respond: (r) =>
          r.path !== "/render/compose"
            ? null
            : (r.body as Json)["artifact_id"] === SPEC
              ? failReply(409, "limit_reached", "This step has used its 40 render calls.")
              : failReply(404, "not_found", "No design spec artifact with that id exists in this run."),
      },
    });
    expect(seen.map((s) => errCode(s.text))).toEqual(["limit_reached", "not_found"]);
  });

  it("treats an answer that does not match the contract as nothing rendered", async () => {
    const { seen } = await run([tool("render_compose", { artifact_id: SPEC })], {
      laravel: { respond: (r) => (r.path === "/render/compose" ? reply({ jobs: [{ status: "succeeded" }] }) : null) },
    });
    expect(errCode(seen[0]!.text)).toBe("tool_failed");
    expect(seen[0]!.text).toMatch(/treat nothing as rendered/);
  });

  it("is denied without the render:use scope, before Laravel", async () => {
    const { seen } = await run([tool("render_compose", { artifact_id: SPEC })], { scopes: ["context:read", "image:generate"] });
    expect(seen[0]?.denied).toContain("scope");
    expect(reqs("/render")).toHaveLength(0);
  });
});

describe("render_preview", () => {
  it("calls the preview endpoint and labels the output a draft", async () => {
    const { seen } = await run([tool("render_preview", { artifact_id: SPEC, locale: "en", size: "1080x1350" })], {
      laravel: { respond: (r) => (r.path === "/render/preview" ? answer([job({ mode: "preview", locale: "en" })]) : null) },
    });
    expect(reqs("/render/preview")[0]?.body).toEqual({ artifact_id: SPEC, locale: "en", size: "1080x1350" });
    expect(reqs("/render/compose")).toHaveLength(0);
    const out = parsed(seen[0]!.text);
    expect(out["status"]).toBe("previewed");
    expect(String(out["note"])).toMatch(/not deliverables/);
  });
});
