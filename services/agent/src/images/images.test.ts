import { readFileSync } from "node:fs";
import { createServer, type Server } from "node:http";
import type { AddressInfo } from "node:net";
import { afterEach, describe, expect, it } from "vitest";
import { ImageRecordSchema } from "../contracts/imageRecord.js";
import { costUsd, estimateUsd, outputTokensPerImage, parseSize, type Quality } from "./cost.js";
import { imagesClientFromEnv, NotConfiguredImagesClient, OpenAiImagesClient } from "./imagesClient.js";
import { pngInfo } from "./png.js";

const fixture = (name: string): Record<string, unknown> =>
  JSON.parse(readFileSync(new URL(`./fixtures/${name}`, import.meta.url), "utf8")) as Record<string, unknown>;
const shared = JSON.parse(readFileSync(new URL("../../../../contracts/fixtures/image_estimates.json", import.meta.url), "utf8")) as {
  cases: Array<{
    operation: "image.generate" | "image.edit";
    size: string;
    quality: Quality;
    n: number;
    prompt_chars: number;
    reference_images: number;
    output_tokens: number;
    usd: string;
  }>;
  cost_cases: Array<{
    usage: { input_tokens: number; output_tokens: number; input_text_tokens?: number; input_image_tokens?: number };
    usd: string;
  }>;
};

describe("cost and size rules (shared with Laravel's ImagePricing)", () => {
  it("matches every shared estimate case", () => {
    for (const c of shared.cases) {
      expect(
        estimateUsd({
          operation: c.operation,
          size: c.size,
          quality: c.quality,
          n: c.n,
          promptChars: c.prompt_chars,
          referenceImages: c.reference_images,
        }),
      ).toBe(c.usd);
      expect(c.n * outputTokensPerImage(c.quality, c.size)).toBe(c.output_tokens);
    }
  });

  it("matches every shared cost case; an unsplit input is priced at the image rate", () => {
    for (const c of shared.cost_cases) expect(costUsd(c.usage)).toBe(c.usd);
    expect(costUsd({ input_tokens: 1000, output_tokens: 0 })).toBe("0.008000");
  });

  it("accepts presets and documented custom sizes and refuses the rest", () => {
    expect(parseSize("1024x1536")).toEqual([1024, 1536]);
    expect(parseSize("2048x1152")).toEqual([2048, 1152]);
    for (const bad of ["auto", "1000x1000", "3856x1024", "4096x2160", "3840x1008", "512x512", "0x1024", "1024"])
      expect(parseSize(bad), bad).toBeNull();
  });
});

describe("the recorded-provider fixture", () => {
  it("is labelled as a fixture and decodes to a PNG", () => {
    const f = fixture("recorded_generation.json");
    expect(String(f["_fixture"])).toMatch(/^FIXTURE, NOT A REAL PROVIDER RECORDING/);
    const data = f["data"] as Array<{ b64_json: string }>;
    expect(pngInfo(Buffer.from(data[0]!.b64_json, "base64"))).toMatchObject({ width: 24, height: 16 });
  });
});

describe("OpenAiImagesClient against a local stand-in for the Images API", () => {
  let server: Server | null = null;
  afterEach(() => new Promise<void>((r) => (server ? server.close(() => r()) : r())));

  async function stand(reply: (path: string) => { status: number; body: unknown }) {
    const seen: Array<{ path: string; contentType: string; auth: string; body: Buffer }> = [];
    server = createServer((req, res) => {
      const chunks: Buffer[] = [];
      req.on("data", (c: Buffer) => chunks.push(c));
      req.on("end", () => {
        seen.push({
          path: req.url ?? "",
          contentType: String(req.headers["content-type"]),
          auth: String(req.headers["authorization"]),
          body: Buffer.concat(chunks),
        });
        const r = reply(req.url ?? "");
        res.writeHead(r.status, { "content-type": "application/json" });
        res.end(JSON.stringify(r.body));
      });
    });
    await new Promise<void>((r) => server?.listen(0, "127.0.0.1", r));
    const client = new OpenAiImagesClient({
      apiKey: "sk-test-not-a-real-key",
      baseUrl: `http://127.0.0.1:${(server.address() as AddressInfo).port}/v1`,
    });
    return { seen, client };
  }

  const call = {
    model: "gpt-image-2.5-flare",
    prompt: "a blue square",
    size: "1024x1024",
    quality: "low",
    background: "transparent",
    n: 1,
  } as const;

  it("sends only documented generation parameters and parses images and usage", async () => {
    const { seen, client } = await stand(() => ({ status: 200, body: fixture("recorded_generation.json") }));
    const r = await client.generate(call);

    expect(seen[0]?.path).toBe("/v1/images/generations");
    expect(seen[0]?.auth).toBe("Bearer sk-test-not-a-real-key");
    expect(JSON.parse(seen[0]!.body.toString())).toEqual({
      model: "gpt-image-2.5-flare",
      prompt: "a blue square",
      n: 1,
      size: "1024x1024",
      quality: "low",
      background: "transparent",
      output_format: "png",
      moderation: "auto",
    });
    expect(r.ok && r.usage).toEqual({ input_tokens: 52, output_tokens: 272, input_text_tokens: 52, input_image_tokens: 0 });
    expect(r.ok && pngInfo(r.images[0]!)).toMatchObject({ width: 24, height: 16 });
  });

  it("sends an edit as multipart with image[] files and the mask, and nothing undocumented", async () => {
    const { seen, client } = await stand(() => ({ status: 200, body: fixture("recorded_generation.json") }));
    const png = Buffer.from((fixture("recorded_generation.json")["data"] as Array<{ b64_json: string }>)[0]!.b64_json, "base64");
    await client.edit({
      ...call,
      model: "gpt-image-2.5-sunburst",
      images: [
        { bytes: png, mime: "image/png", name: "image-0.png" },
        { bytes: png, mime: "image/png", name: "image-1.png" },
      ],
      mask: { bytes: png, mime: "image/png", name: "mask.png" },
    });

    expect(seen[0]?.path).toBe("/v1/images/edits");
    expect(seen[0]?.contentType).toMatch(/^multipart\/form-data; boundary=/);
    const text = seen[0]!.body.toString("latin1");
    const names = [...text.matchAll(/; name="([^"]+)"/g)].map((m) => m[1]);
    expect(names.sort()).toEqual([
      "background",
      "image[]",
      "image[]",
      "mask",
      "model",
      "moderation",
      "n",
      "output_format",
      "prompt",
      "quality",
      "size",
    ]);
    expect(text).toContain("gpt-image-2.5-sunburst");
  });

  it("labels a moderation block and does not call it a generic failure", async () => {
    const { client } = await stand(() => ({ status: 400, body: fixture("recorded_moderation_blocked.json") }));
    const r = await client.generate(call);
    expect(r).toMatchObject({ ok: false, code: "moderation_blocked", details: { moderation_stage: "input", categories: ["violence"] } });
    expect(!r.ok && r.message).toMatch(/Do not retry/);
  });

  it.each([
    [429, "rate_limited"],
    [401, "auth_failed"],
    [403, "auth_failed"],
    [500, "provider_error"],
    [400, "invalid_request"],
  ])("maps HTTP %i to %s and never retries a paid call", async (status, code) => {
    const { seen, client } = await stand(() => ({ status, body: { error: { message: "nope", code: "x" } } }));
    expect(await client.generate(call)).toMatchObject({ ok: false, code });
    expect(seen).toHaveLength(1);
  });

  it("refuses a 200 whose image count differs from n", async () => {
    const { client } = await stand(() => ({ status: 200, body: fixture("recorded_generation.json") }));
    expect(await client.generate({ ...call, n: 2 })).toMatchObject({ ok: false, code: "bad_response" });
  });
});

describe("test mode", () => {
  const base = { ORBIT_EXECUTION_MODE: "api", ORBIT_BILLABLE_OPENAI_ENABLED: true, OPENAI_API_KEY: "sk-x" };
  it("is configured only with the key, the billing flag and api mode", () => {
    expect(imagesClientFromEnv(base).status).toEqual({ configured: true });
    expect(imagesClientFromEnv({ ...base, OPENAI_API_KEY: undefined }).status).toEqual({ configured: false, reason: "no_openai_key" });
    expect(imagesClientFromEnv({ ...base, ORBIT_BILLABLE_OPENAI_ENABLED: false }).status).toEqual({
      configured: false,
      reason: "billing_disabled",
    });
    expect(imagesClientFromEnv({ ...base, ORBIT_EXECUTION_MODE: "subscription_only" }).status).toEqual({
      configured: false,
      reason: "billing_disabled",
    });
  });

  it("a not-configured client never returns an image", async () => {
    const c = new NotConfiguredImagesClient("no_openai_key");
    const r = await c.generate();
    expect(r.ok).toBe(false);
  });
});

describe("the record contract", () => {
  it("rejects a record whose outputs do not match images", () => {
    const f = JSON.parse(readFileSync(new URL("../../../../contracts/fixtures/image_record.json", import.meta.url), "utf8")) as Record<
      string,
      unknown
    >;
    expect(ImageRecordSchema.safeParse({ ...f, images: 2 }).success).toBe(false);
  });
});
