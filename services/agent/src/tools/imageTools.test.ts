import { createHash, randomUUID } from "node:crypto";
import { existsSync, mkdtempSync, readdirSync, readFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { afterEach, describe, expect, it } from "vitest";
import { ImageRecordSchema } from "../contracts/imageRecord.js";
import { OpenAiImagesClient, NotConfiguredImagesClient } from "../images/imagesClient.js";
import { failReply, reply, type FakeLaravelOptions, type Reply } from "../testing/fakeLaravel.js";
import { fakeQuery, type FakeStep } from "../testing/fakeSdk.js";
import { harness } from "../testing/harness.js";
import { RECORD_RETRY_DELAYS_MS, type ImagesRuntime } from "./imageTools.js";

// p3.image_tool: image_generate and image_edit against a fake Laravel and a recorded-provider fixture
// (src/images/fixtures/recorded_generation.json, labelled FIXTURE). The Images API itself is never called.

type H = Awaited<ReturnType<typeof harness>>;
let h: H | null = null;
afterEach(async () => {
  await h?.close();
  h = null;
  RECORD_RETRY_DELAYS_MS.current = [250, 1000, 3000];
});

const fixture = JSON.parse(readFileSync(new URL("../images/fixtures/recorded_generation.json", import.meta.url), "utf8")) as {
  data: Array<{ b64_json: string }>;
};
const blocked = JSON.parse(
  readFileSync(new URL("../images/fixtures/recorded_moderation_blocked.json", import.meta.url), "utf8"),
) as unknown;
const PNG = Buffer.from(fixture.data[0]!.b64_json, "base64");
const SCOPES = ["context:read", "image:generate"];
const tool = (name: string, input: Record<string, unknown>): FakeStep => ({ kind: "tool", name: `mcp__orbit__${name}`, input });
type Json = Record<string, unknown>;
const parsed = (text: string): Json => JSON.parse(text) as Json;
const errCode = (text: string): unknown => (parsed(text)["error"] as Json)["code"];

type Provider = { calls: Array<{ url: string; body: unknown }>; respond: () => Response };
function provider(respond?: () => Response): Provider & { fetchImpl: typeof fetch } {
  const calls: Provider["calls"] = [];
  const respondFn = respond ?? (() => new Response(JSON.stringify(fixture), { status: 200 }));
  const fetchImpl: typeof fetch = (input, init) => {
    const body = init?.body;
    calls.push({
      url: typeof input === "string" ? input : input instanceof URL ? input.href : input.url,
      body:
        body instanceof FormData
          ? Object.fromEntries([...body.keys()].map((k) => [k, body.getAll(k).length]))
          : JSON.parse(typeof body === "string" ? body : "null"),
    });
    return Promise.resolve(respondFn());
  };
  return { calls, respond: respondFn, fetchImpl };
}

const authorizeOk = (refs: unknown[] = [], over: Json = {}) =>
  reply({
    authorized: true,
    estimate_usd: "0.010000",
    step_remaining_usd: "0.900000",
    run_remaining_usd: "2.900000",
    references: refs,
    ...over,
  });
const recordOk = (n = 1) =>
  reply(
    {
      generation_id: randomUUID(),
      assets: Array.from({ length: n }, (_, i) => ({ asset_id: randomUUID(), index: i, width: 24, height: 16, status: "review_pending" })),
      usd_estimate: "0.008420",
      replayed: false,
      budget: { step_remaining_usd: "0.900000", run_remaining_usd: "2.900000", over_budget: false },
    },
    201,
  );

async function run(
  steps: FakeStep[],
  o: { images?: ImagesRuntime | null; laravel?: FakeLaravelOptions; budget?: string; scopes?: string[] } = {},
) {
  const q = fakeQuery({ steps });
  h = await harness({
    queryFn: q,
    laravel: { policy: { ai_paused: false, client_paused: false, web_domains: [] }, ...o.laravel },
    ...(o.images === null ? {} : o.images ? { images: o.images } : {}),
  });
  const step = randomUUID();
  const res = await h.start(
    step,
    1,
    h.startBody(step, { scopes: o.scopes ?? SCOPES, imageBudget: o.budget ?? "1", limits: { image_budget_usd: 1 } }),
  );
  expect(res.status).toBe(200);
  await h.runner.settle();
  return { seen: q.calls[0]!.seen, stepId: step };
}
const reqs = (path: string) => h!.laravel.requests.filter((r) => r.path.startsWith(`/internal/v1${path}`));
const live = (p: Provider & { fetchImpl: typeof fetch }): ImagesRuntime => ({
  client: new OpenAiImagesClient({ apiKey: "sk-test-not-a-real-key", fetchImpl: p.fetchImpl }),
});

describe("test mode", () => {
  it.each([
    ["no runtime", null],
    ["no key", { client: new NotConfiguredImagesClient("no_openai_key") }],
    ["billing disabled", { client: new NotConfiguredImagesClient("billing_disabled") }],
  ])("%s: not_configured, labelled, no Laravel call, no image", async (_name, images) => {
    const { seen } = await run([tool("image_generate", { prompt: "a blue square", stage: "draft", size: "1024x1024" })], { images });
    expect(seen[0]?.isError).toBe(true);
    expect(errCode(seen[0]!.text)).toBe("not_configured");
    expect(seen[0]!.text).toMatch(/LABELLED TEST MODE/);
    expect(seen[0]!.text).not.toMatch(/asset_id|b64|status\\?":\\?"generated/);
    expect(reqs("/images")).toHaveLength(0);
  });
});

describe("image_generate", () => {
  it("authorizes, calls the provider once, records the outputs and returns asset ids only", async () => {
    const p = provider();
    const { seen, stepId } = await run(
      [
        tool("image_generate", {
          prompt: "a blue square",
          stage: "final",
          size: "1024x1024",
          quality: "low",
          prompt_ref: "design_spec:abc",
        }),
      ],
      {
        images: live(p),
        laravel: { respond: (r) => (r.path === "/images/authorize" ? authorizeOk() : r.path === "/images/record" ? recordOk() : null) },
      },
    );

    const authBody = reqs("/images/authorize")[0]?.body as Record<string, unknown>;
    expect(authBody).toEqual({
      operation: "image.generate",
      model: "gpt-image-2.5-sunburst",
      size: "1024x1024",
      quality: "low",
      background: "auto",
      n: 1,
      prompt_chars: 13,
      // The reservation Laravel makes at authorize is keyed like the record that settles it.
      idempotency_key: expect.stringMatching(new RegExp(`^image:${stepId}:toolu_`)),
    });
    expect(reqs("/images/release")).toHaveLength(0);
    expect(p.calls).toHaveLength(1);
    expect(p.calls[0]?.url).toBe("https://api.openai.com/v1/images/generations");
    expect(p.calls[0]?.body).toMatchObject({ model: "gpt-image-2.5-sunburst", output_format: "png", moderation: "auto" });

    const rec = reqs("/images/record");
    expect(rec).toHaveLength(1);
    expect(rec[0]?.idempotencyKey).toMatch(new RegExp(`^image:${stepId}:toolu_`));
    expect(rec[0]?.idempotencyKey).toBe(authBody["idempotency_key"]);
    const body = ImageRecordSchema.parse(rec[0]?.body);
    expect(body).toMatchObject({
      step_id: stepId,
      operation: "image.generate",
      model: "gpt-image-2.5-sunburst",
      usage: { input_tokens: 52, output_tokens: 272, input_text_tokens: 52, input_image_tokens: 0 },
      usd_estimate: "0.008420",
      prompt: { text: "a blue square", ref: "design_spec:abc" },
      idempotency_key: rec[0]?.idempotencyKey,
    });
    expect(body.prompt.sha256).toBe(createHash("sha256").update("a blue square").digest("hex"));
    expect(body.outputs[0]).toMatchObject({ width: 24, height: 16, sha256: createHash("sha256").update(PNG).digest("hex") });
    expect(body.moderation).toMatchObject({ status: "passed", level: "auto" });

    const out = parsed(seen[0]!.text);
    expect(seen[0]?.isError).toBe(false);
    expect(out).toMatchObject({ status: "generated", test_mode: false, model: "gpt-image-2.5-sunburst", cost_is_estimate: true });
    expect(seen[0]!.text).not.toContain(fixture.data[0]!.b64_json);
  });

  it("uses the flare model for drafts and passes n and a custom size through", async () => {
    const p = provider(() => new Response(JSON.stringify({ ...fixture, data: [fixture.data[0], fixture.data[0]] }), { status: 200 }));
    await run([tool("image_generate", { prompt: "p", stage: "draft", size: "2048x1152", n: 2, background: "transparent" })], {
      images: live(p),
      laravel: { respond: (r) => (r.path === "/images/authorize" ? authorizeOk() : r.path === "/images/record" ? recordOk(2) : null) },
    });
    expect(p.calls[0]?.body).toMatchObject({ model: "gpt-image-2.5-flare", size: "2048x1152", n: 2, background: "transparent" });
    expect((reqs("/images/record")[0]?.body as { outputs: unknown[] }).outputs).toHaveLength(2);
  });

  it.each([
    ["n over 3", { n: 4 }],
    ["size auto", { size: "auto" }],
    ["size not a multiple of 16", { size: "1000x1000" }],
    ["unknown stage", { stage: "best" }],
    ["unknown parameter", { moderation: "low" }],
    ["empty prompt", { prompt: "" }],
  ])("refuses %s before any call", async (_n, bad) => {
    const p = provider();
    const { seen } = await run([tool("image_generate", { prompt: "x", stage: "draft", size: "1024x1024", ...bad })], { images: live(p) });
    expect(seen[0]?.isError).toBe(true);
    expect(p.calls).toHaveLength(0);
    expect(reqs("/images")).toHaveLength(0);
  });

  it("the gate denies a call that its estimate says the step cannot afford, before Laravel", async () => {
    const p = provider();
    const { seen } = await run([tool("image_generate", { prompt: "x", stage: "final", size: "1536x1024", quality: "high", n: 3 })], {
      images: live(p),
      budget: "0.05",
    });
    expect(seen[0]?.denied).toContain("budget");
    expect(reqs("/images")).toHaveLength(0);
    expect(p.calls).toHaveLength(0);
  });

  it("is denied without the image:generate scope", async () => {
    const { seen } = await run([tool("image_generate", { prompt: "x", stage: "draft", size: "1024x1024" })], {
      images: live(provider()),
      scopes: ["context:read"],
    });
    expect(seen[0]?.denied).toContain("scope");
  });

  it("Laravel's budget refusal stops the call: the provider is never reached", async () => {
    const p = provider();
    const { seen } = await run([tool("image_generate", { prompt: "x", stage: "draft", size: "1024x1024" })], {
      images: live(p),
      laravel: {
        respond: (r) =>
          r.path === "/images/authorize"
            ? failReply(409, "budget_exceeded", "The step image budget (0.1 USD, 0.1 USD spent) does not cover this call.")
            : null,
      },
    });
    expect(errCode(seen[0]!.text)).toBe("budget_exceeded");
    expect(p.calls).toHaveLength(0);
    expect(reqs("/images/record")).toHaveLength(0);
  });

  it("Laravel's test mode answer reaches the model as not_configured", async () => {
    const p = provider();
    const { seen } = await run([tool("image_generate", { prompt: "x", stage: "draft", size: "1024x1024" })], {
      images: live(p),
      laravel: {
        respond: (r) =>
          r.path === "/images/authorize" ? failReply(409, "not_configured", "Image generation is in labelled test mode") : null,
      },
    });
    expect(errCode(seen[0]!.text)).toBe("not_configured");
    expect(p.calls).toHaveLength(0);
  });

  it("a moderation block is labelled, not recorded and not billed", async () => {
    const p = provider(() => new Response(JSON.stringify(blocked), { status: 400 }));
    const { seen } = await run([tool("image_generate", { prompt: "x", stage: "draft", size: "1024x1024" })], {
      images: live(p),
      laravel: { respond: (r) => (r.path === "/images/authorize" ? authorizeOk() : null) },
    });
    expect(errCode(seen[0]!.text)).toBe("moderation_blocked");
    expect(seen[0]!.text).toMatch(/Do not retry/);
    expect(seen[0]!.text).toContain("violence");
    expect(reqs("/images/record")).toHaveLength(0);
    // Nothing was billed, so the reserved estimate is given back under the same key.
    const authKey = (reqs("/images/authorize")[0]?.body as Record<string, unknown>)["idempotency_key"];
    expect(reqs("/images/release").map((r) => (r.body as Record<string, unknown>)["idempotency_key"])).toEqual([authKey]);
  });

  it("falls back to the labelled upper-bound estimate when the provider sends no usage", async () => {
    const p = provider(() => new Response(JSON.stringify({ ...fixture, usage: undefined }), { status: 200 }));
    await run([tool("image_generate", { prompt: "x", stage: "draft", size: "1024x1024", quality: "low" })], {
      images: live(p),
      laravel: { respond: (r) => (r.path === "/images/authorize" ? authorizeOk() : r.path === "/images/record" ? recordOk() : null) },
    });
    const b = ImageRecordSchema.parse(reqs("/images/record")[0]?.body);
    expect(b.usage.output_tokens).toBe(272);
    expect(String(b.moderation["note"])).toMatch(/usage missing/);
  });

  it("retries the record with the same key, then reports record_failed and keeps the record", async () => {
    RECORD_RETRY_DELAYS_MS.current = [5, 5];
    const spoolDir = join(mkdtempSync(join(tmpdir(), "orbit-spool-")), "spool");
    const p = provider();
    const { seen } = await run([tool("image_generate", { prompt: "x", stage: "draft", size: "1024x1024" })], {
      images: { ...live(p), spoolDir },
      laravel: {
        respond: (r) =>
          r.path === "/images/authorize" ? authorizeOk() : r.path === "/images/record" ? failReply(503, "unavailable", "down") : null,
      },
    });
    const rec = reqs("/images/record");
    expect(rec).toHaveLength(3);
    expect(new Set(rec.map((r) => r.idempotencyKey)).size).toBe(1);
    expect(p.calls).toHaveLength(1);
    expect(errCode(seen[0]!.text)).toBe("record_failed");
    expect(existsSync(spoolDir)).toBe(true);
    expect(readdirSync(spoolDir)).toHaveLength(1);
  });

  it("does not retry a 4xx record", async () => {
    RECORD_RETRY_DELAYS_MS.current = [5, 5];
    const { seen } = await run([tool("image_generate", { prompt: "x", stage: "draft", size: "1024x1024" })], {
      images: live(provider()),
      laravel: {
        respond: (r) =>
          r.path === "/images/authorize"
            ? authorizeOk()
            : r.path === "/images/record"
              ? failReply(409, "step_not_running", "The step is not running.")
              : null,
      },
    });
    expect(reqs("/images/record")).toHaveLength(1);
    expect(errCode(seen[0]!.text)).toBe("record_failed");
    expect(seen[0]!.text).toContain("step_not_running");
  });
});

describe("image_edit", () => {
  const a = randomUUID();
  const m = randomUUID();
  const sha = createHash("sha256").update(PNG).digest("hex");
  const ref = (id: string, role: "image" | "mask", over: Json = {}) => ({
    asset_id: id,
    role,
    url: `/internal/v1/images/references/${id}?step=x&expires=1&signature=abc`,
    sha256: sha,
    mime: "image/png",
    width: 24,
    height: 16,
    ...over,
  });
  const png: Reply = { status: 200, body: null, raw: { bytes: PNG, headers: { "content-type": "image/png" } } };
  const laravel = (refs: unknown[], fetchReply: Reply = png): FakeLaravelOptions => ({
    respond: (r) =>
      r.path === "/images/authorize"
        ? authorizeOk(refs)
        : r.path === "/images/record"
          ? recordOk()
          : r.path.startsWith("/images/references/")
            ? fetchReply
            : null,
  });

  it("fetches the signed references with the step token and sends image[] plus mask", async () => {
    const p = provider();
    const { seen } = await run(
      [tool("image_edit", { prompt: "make it warmer", stage: "final", size: "1024x1024", image_asset_ids: [a], mask_asset_id: m })],
      {
        images: live(p),
        laravel: laravel([ref(a, "image"), ref(m, "mask")]),
      },
    );

    expect(reqs("/images/authorize")[0]?.body).toMatchObject({ operation: "image.edit", reference_asset_ids: [a], mask_asset_id: m });
    const fetches = reqs("/images/references/");
    expect(fetches).toHaveLength(2);
    expect(fetches[0]?.auth).toMatch(/^Bearer /);
    expect(p.calls[0]?.url).toBe("https://api.openai.com/v1/images/edits");
    expect(p.calls[0]?.body).toMatchObject({ "image[]": 1, mask: 1, model: 1 });
    const rec = ImageRecordSchema.parse(reqs("/images/record")[0]?.body);
    expect(rec).toMatchObject({ operation: "image.edit", reference_asset_ids: [a], mask_asset_id: m });
    expect(parsed(seen[0]!.text)["status"]).toBe("generated");
  });

  it("refuses bytes that do not match the hash Laravel stored; the provider is not called", async () => {
    const p = provider();
    const { seen } = await run([tool("image_edit", { prompt: "x", stage: "draft", size: "1024x1024", image_asset_ids: [a] })], {
      images: live(p),
      laravel: laravel([ref(a, "image", { sha256: "0".repeat(64) })]),
    });
    expect(errCode(seen[0]!.text)).toBe("reference_unavailable");
    expect(p.calls).toHaveLength(0);
    expect(reqs("/images/release")).toHaveLength(1);
  });

  it("refuses a signed URL that points outside Laravel", async () => {
    const p = provider();
    const { seen } = await run([tool("image_edit", { prompt: "x", stage: "draft", size: "1024x1024", image_asset_ids: [a] })], {
      images: live(p),
      laravel: laravel([ref(a, "image", { url: "http://169.254.169.254/internal/v1/images/references/x" })]),
    });
    expect(errCode(seen[0]!.text)).toBe("reference_unavailable");
    expect(p.calls).toHaveLength(0);
  });

  it("an unreachable reference stops the call", async () => {
    const p = provider();
    const { seen } = await run([tool("image_edit", { prompt: "x", stage: "draft", size: "1024x1024", image_asset_ids: [a] })], {
      images: live(p),
      laravel: laravel([ref(a, "image")], failReply(403, "forbidden", "expired")),
    });
    expect(errCode(seen[0]!.text)).toBe("reference_unavailable");
    expect(p.calls).toHaveLength(0);
  });

  it("requires at least one asset and refuses more than 16", async () => {
    const p = provider();
    const { seen } = await run(
      [
        tool("image_edit", { prompt: "x", stage: "draft", size: "1024x1024", image_asset_ids: [] }),
        tool("image_edit", {
          prompt: "x",
          stage: "draft",
          size: "1024x1024",
          image_asset_ids: Array.from({ length: 17 }, () => randomUUID()),
        }),
      ],
      { images: live(p) },
    );
    expect(seen.every((s) => s.isError)).toBe(true);
    expect(reqs("/images")).toHaveLength(0);
  });
});
