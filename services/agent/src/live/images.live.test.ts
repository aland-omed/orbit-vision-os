import { createHash, randomUUID } from "node:crypto";
import { mkdirSync, writeFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { deflateSync } from "node:zlib";
import { describe, expect, it } from "vitest";
import type { ImageRecord } from "../contracts/imageRecord.js";
import { estimateUsd } from "../images/cost.js";
import { OpenAiImagesClient } from "../images/imagesClient.js";
import { pngInfo } from "../images/png.js";
import { InternalApi } from "../laravel/internalApi.js";
import { createLogger } from "../log.js";
import { FakeLaravel, makeToken, reply, SERVICE_TOKEN, type Reply } from "../testing/fakeLaravel.js";
import { localEnv } from "../testing/localEnv.js";
import { imageEdit, imageGenerate } from "../tools/imageTools.js";
import type { ToolContext } from "../tools/registry.js";

// @live proofs for p0.images_proof and p3.image_tool: the real Images API through the real tools, against a
// fake Laravel that captures what Laravel would store. Gated by ORBIT_LIVE_TESTS=1, OPENAI_API_KEY and
// ORBIT_BILLABLE_OPENAI_ENABLED=true; the whole file spends at most LIVE_CAP_USD (the running total of the
// pre-call upper-bound estimates is checked before each call; the real cost is far lower).
//
//   ORBIT_LIVE_TESTS=1 npm run proofs -- src/live/images.live.test.ts
//
// Files go to storage/app/orbit/_proof/images/ and a summary to docs/evidence/phase-0/images_proof/live.json.
// Not yet run: no OPENAI_API_KEY / organization verification exists (docs/LIMITATIONS.md).

const LIVE_CAP_USD = 2;
const env = localEnv();
const key = process.env["OPENAI_API_KEY"]?.trim() || null;
const live = process.env["ORBIT_LIVE_TESTS"] === "1" && key !== null && process.env["ORBIT_BILLABLE_OPENAI_ENABLED"] === "true";
let spent = 0;
void env;

const proofDir = fileURLToPath(new URL("../../../../storage/app/orbit/_proof/images/", import.meta.url));
const evidenceDir = fileURLToPath(new URL("../../../../docs/evidence/phase-0/images_proof/", import.meta.url));
const summary: Array<Record<string, unknown>> = [];

function guard(estimate: string): void {
  spent += Number(estimate);
  if (spent > LIVE_CAP_USD) throw new Error(`live cap of ${LIVE_CAP_USD} USD would be passed (${spent.toFixed(4)} USD of estimates)`);
}

/** A 1024x1024 RGBA mask: opaque everywhere except a transparent square in the middle (the edited area). */
function maskPng(size: number): Buffer {
  const rows: Buffer[] = [];
  for (let y = 0; y < size; y++) {
    const row = Buffer.alloc(1 + size * 4, 255);
    row[0] = 0;
    for (let x = 0; x < size; x++) {
      const inside = x > size / 4 && x < (3 * size) / 4 && y > size / 4 && y < (3 * size) / 4;
      row[1 + x * 4 + 3] = inside ? 0 : 255;
    }
    rows.push(row);
  }
  const chunk = (t: string, d: Buffer): Buffer => {
    const len = Buffer.alloc(4);
    len.writeUInt32BE(d.length);
    const body = Buffer.concat([Buffer.from(t), d]);
    const crc = Buffer.alloc(4);
    crc.writeUInt32BE(crc32(body));
    return Buffer.concat([len, body, crc]);
  };
  const ihdr = Buffer.alloc(13);
  ihdr.writeUInt32BE(size, 0);
  ihdr.writeUInt32BE(size, 4);
  ihdr.set([8, 6, 0, 0, 0], 8);
  return Buffer.concat([
    Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]),
    chunk("IHDR", ihdr),
    chunk("IDAT", deflateSync(Buffer.concat(rows))),
    chunk("IEND", Buffer.alloc(0)),
  ]);
}
function crc32(buf: Buffer): number {
  let c = ~0;
  for (const b of buf) {
    c ^= b;
    for (let k = 0; k < 8; k++) c = (c >>> 1) ^ (0xedb88320 & -(c & 1));
  }
  return ~c >>> 0;
}

async function withTools<T>(refs: Map<string, Buffer>, fn: (ctx: ToolContext, captured: ImageRecord[]) => Promise<T>): Promise<T> {
  const captured: ImageRecord[] = [];
  const stepId = randomUUID();
  const runId = randomUUID();
  const clientId = randomUUID();
  const laravel = await new FakeLaravel({
    respond: (r): Reply | null => {
      if (r.path === "/images/authorize") {
        const b = r.body as { reference_asset_ids?: string[]; mask_asset_id?: string };
        const ids = [...(b.reference_asset_ids ?? []), ...(b.mask_asset_id ? [b.mask_asset_id] : [])];
        return reply({
          authorized: true,
          estimate_usd: "0.000000",
          step_remaining_usd: "1.000000",
          run_remaining_usd: "1.000000",
          references: ids.map((id) => {
            const bytes = refs.get(id) as Buffer;
            const info = pngInfo(bytes);
            return {
              asset_id: id,
              role: id === b.mask_asset_id ? "mask" : "image",
              url: `/internal/v1/images/references/${id}?sig=x`,
              sha256: info?.sha256,
              mime: "image/png",
              width: info?.width,
              height: info?.height,
            };
          }),
        });
      }
      const m = /^\/images\/references\/([0-9a-f-]{36})$/.exec(r.path);
      if (m)
        return { status: 200, body: null, raw: { bytes: refs.get(m[1] as string) as Buffer, headers: { "content-type": "image/png" } } };
      if (r.path === "/images/record") {
        captured.push(r.body as ImageRecord);
        return reply(
          {
            generation_id: randomUUID(),
            assets: (r.body as ImageRecord).outputs.map((o) => ({
              asset_id: randomUUID(),
              index: o.index,
              width: o.width,
              height: o.height,
              status: "review_pending",
            })),
            usd_estimate: (r.body as ImageRecord).usd_estimate,
            replayed: false,
            budget: { step_remaining_usd: "1.000000", run_remaining_usd: "1.000000", over_budget: false },
          },
          201,
        );
      }
      return null;
    },
  }).listen();
  try {
    const ctx: ToolContext = {
      api: new InternalApi({ baseUrl: laravel.baseUrl, serviceToken: SERVICE_TOKEN }),
      capabilityToken: makeToken({
        step_id: stepId,
        run_id: runId,
        client_id: clientId,
        role_key: "designer",
        scopes: ["context:read", "image:generate"],
      }),
      runId,
      stepId,
      clientId,
      contextPackId: null,
      log: createLogger(),
      images: { client: new OpenAiImagesClient({ apiKey: key as string }) },
    };
    return await fn(ctx, captured);
  } finally {
    await laravel.close();
  }
}

function save(name: string, record: ImageRecord, tool: string): void {
  mkdirSync(proofDir, { recursive: true });
  record.outputs.forEach((o, i) => {
    const bytes = Buffer.from(o.data_base64, "base64");
    writeFileSync(`${proofDir}${name}-${i}.png`, bytes);
    expect(createHash("sha256").update(bytes).digest("hex")).toBe(o.sha256);
  });
  const { outputs, ...rest } = record;
  summary.push({ proof: name, tool, ...rest, outputs: outputs.map(({ data_base64: _b, ...o }) => o) });
  mkdirSync(evidenceDir, { recursive: true });
  writeFileSync(`${evidenceDir}live.json`, JSON.stringify(summary, null, 2));
}

const call = async (spec: typeof imageGenerate, ctx: ToolContext, input: Record<string, unknown>) => {
  const r = await spec.handler(input, ctx);
  const text = (r.content[0] as { text: string }).text;
  expect(r.isError, text).not.toBe(true);
  return JSON.parse(text) as Record<string, unknown>;
};

describe.skipIf(!live)("@live Images API through image_generate and image_edit", () => {
  const generated = new Map<string, Buffer>();

  for (const [stage, model] of [
    ["draft", "gpt-image-2.5-flare"],
    ["final", "gpt-image-2.5-sunburst"],
  ] as const) {
    it(
      `@live p3.image_tool: image_generate ${stage} uses ${model} and yields a 1024x1024 PNG with a cost row`,
      { timeout: 300_000 },
      async () => {
        guard(estimateUsd({ operation: "image.generate", size: "1024x1024", quality: "low", n: 1, promptChars: 90, referenceImages: 0 }));
        await withTools(new Map(), async (ctx, captured) => {
          const out = await call(imageGenerate, ctx, {
            prompt: "A flat illustration of a ceramic teapot on a plain light background, no text.",
            stage,
            size: "1024x1024",
            quality: "low",
            prompt_ref: "live:p3.image_tool",
          });
          expect(out["model"]).toBe(model);
          const rec = captured[0] as ImageRecord;
          const info = pngInfo(Buffer.from(rec.outputs[0]?.data_base64 ?? "", "base64"));
          expect([info?.width, info?.height]).toEqual([1024, 1024]);
          expect(rec.usage.output_tokens).toBeGreaterThan(0);
          expect(Number(rec.usd_estimate)).toBeGreaterThan(0);
          save(`${stage}-generate`, rec, "image_generate");
          if (stage === "draft") generated.set("teapot", Buffer.from(rec.outputs[0]?.data_base64 ?? "", "base64"));
        });
      },
    );
  }

  it("@live p0.images_proof: image_edit with a reference image and a mask (gpt-image-2.5-flare)", { timeout: 300_000 }, async () => {
    const base = generated.get("teapot");
    if (!base) throw new Error("the draft generation must run first (its output is the edit's reference image)");
    guard(estimateUsd({ operation: "image.edit", size: "1024x1024", quality: "low", n: 1, promptChars: 80, referenceImages: 1 }));
    const imageId = randomUUID();
    const maskId = randomUUID();
    await withTools(
      new Map([
        [imageId, base],
        [maskId, maskPng(1024)],
      ]),
      async (ctx, captured) => {
        const out = await call(imageEdit, ctx, {
          prompt: "Replace the transparent area in the middle with a small potted plant, same flat style, no text.",
          stage: "draft",
          size: "1024x1024",
          quality: "low",
          image_asset_ids: [imageId],
          mask_asset_id: maskId,
          prompt_ref: "live:p0.images_proof",
        });
        expect(out["operation"]).toBe("image.edit");
        const rec = captured[0] as ImageRecord;
        const info = pngInfo(Buffer.from(rec.outputs[0]?.data_base64 ?? "", "base64"));
        expect([info?.width, info?.height]).toEqual([1024, 1024]);
        expect(rec.reference_asset_ids).toEqual([imageId]);
        expect(rec.mask_asset_id).toBe(maskId);
        save("flare-edit", rec, "image_edit");
      },
    );
  });
});

describe.skipIf(live)("@live Images API (skipped)", () => {
  it.skip("skipped: set ORBIT_LIVE_TESTS=1, OPENAI_API_KEY and ORBIT_BILLABLE_OPENAI_ENABLED=true (org verification required for image models)", () =>
    undefined);
});
