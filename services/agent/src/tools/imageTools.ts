import { createHash, randomUUID } from "node:crypto";
import { mkdirSync, writeFileSync } from "node:fs";
import { join } from "node:path";
import { z } from "zod";
import { ImageRecordSchema, type ImageRecord } from "../contracts/imageRecord.js";
import { Uuid } from "../contracts/stepStart.js";
import { costUsd, estimateUsd, IMAGE_MODELS, outputTokensPerImage, parseSize, QUALITIES, type Usage } from "../images/cost.js";
import type { EditCall, ImageCall, ImageResult, ImagesClient, InputImage } from "../images/imagesClient.js";
import { pngInfo } from "../images/png.js";
import { canonicalJson } from "./directorTools.js";
import { defineTool, toolError, toolJson, type ToolContext, type ToolSpec } from "./registry.js";

// `image_generate` and `image_edit` (docs/TOOL-PERMISSIONS.md, docs/API-CONTRACTS.md "Image tools").
// The agent service owns the Images API call; Laravel owns permission, budgets, storage and the ledger:
//   1 authorize (Laravel: billing, validation, approved assets, per-step and per-run image budgets)
//   2 fetch reference bytes through the signed URLs Laravel returned
//   3 call the Images API (never retried: it bills)
//   4 record (Laravel: client_assets with provenance, generated_images, one ledger row), idempotent
// The model receives asset ids, never image bytes. Text, logos and layout are composed by the render
// service, never by the image model (docs/PRINCIPLES.md section 9).

/** What the tools need to call the provider; absent on a session means labelled test mode. */
export type ImagesRuntime = {
  client: ImagesClient;
  /** Where the record body is kept if Laravel cannot be reached after a paid call (0700). */
  spoolDir?: string;
};

export const RECORD_RETRY_DELAYS_MS = { current: [250, 1000, 3000] as number[] };

const Size = z.string().refine((s) => parseSize(s) !== null, {
  message:
    "size must be 1024x1024, 1536x1024, 1024x1536 or a custom WxH: both sides multiples of 16, none over 3840, aspect ratio within 3:1, 655,360 to 8,294,400 pixels",
});
const common = {
  prompt: z.string().min(1).max(4000),
  stage: z.enum(["draft", "final"]).describe("draft uses gpt-image-2.5-flare, final uses gpt-image-2.5-sunburst"),
  size: Size,
  quality: z.enum(QUALITIES).default("medium"),
  background: z.enum(["transparent", "opaque", "auto"]).default("auto"),
  n: z.number().int().min(1).max(3).default(1),
  prompt_ref: z.string().min(1).max(200).optional().describe("what the prompt came from, for example design_spec:<id>"),
};

const NOT_CONFIGURED: Record<string, string> = {
  no_openai_key: "no OPENAI_API_KEY is set",
  billing_disabled: "separately billed OpenAI execution is not enabled (ORBIT_BILLABLE_OPENAI_ENABLED, ORBIT_EXECUTION_MODE=api)",
};

const spendGuard = (
  operation: "image.generate" | "image.edit",
  i: { size: string; quality: (typeof QUALITIES)[number]; n: number; prompt: string },
  refs: number,
): number =>
  Number(estimateUsd({ operation, size: i.size, quality: i.quality, n: i.n, promptChars: i.prompt.length, referenceImages: refs }));

export const imageGenerate = defineTool({
  name: "image_generate",
  description:
    "Generate imagery from a text prompt with the OpenAI Images API (draft: gpt-image-2.5-flare, final: gpt-image-2.5-sunburst). " +
    "Returns asset ids of review-pending client assets, never pixels. Imagery only: never ask for text, logos or layout, the render service composes those. " +
    "It spends the step's image budget, which Laravel enforces; in test mode (no key or billing disabled) it answers not_configured and makes no image. " +
    "A moderation_blocked answer must not be retried unchanged.",
  scope: "image:generate",
  shape: common,
  budget: { kind: "image", estimateUsd: (i) => spendGuard("image.generate", i, 0) },
  handler: (i, ctx) => run("image.generate", i, [], undefined, ctx, i),
});

export const imageEdit = defineTool({
  name: "image_edit",
  description:
    "Edit or restyle approved client image assets with the OpenAI Images API. image_asset_ids are approved image assets of this client: " +
    "the first is the image that is edited, the others are references. An optional mask_asset_id (a PNG with an alpha channel, same size as the first image) limits the edit. " +
    "Returns asset ids of review-pending client assets, never pixels. Spends the step's image budget, enforced by Laravel; in test mode it answers not_configured.",
  scope: "image:generate",
  shape: { ...common, image_asset_ids: z.array(Uuid).min(1).max(16), mask_asset_id: Uuid.optional() },
  budget: { kind: "image", estimateUsd: (i) => spendGuard("image.edit", i, i.image_asset_ids.length) },
  handler: (i, ctx) =>
    run(
      "image.edit",
      i,
      i.image_asset_ids.map((x) => x.toLowerCase()),
      i.mask_asset_id?.toLowerCase(),
      ctx,
      i,
    ),
});

type CommonInput = {
  prompt: string;
  stage: "draft" | "final";
  size: string;
  quality: (typeof QUALITIES)[number];
  background: "transparent" | "opaque" | "auto";
  n: number;
  prompt_ref?: string | undefined;
};

const AuthorizeAnswer = z.object({
  estimate_usd: z.string(),
  references: z.array(
    z.object({
      asset_id: z.string(),
      role: z.enum(["image", "mask"]),
      url: z.string(),
      sha256: z.string(),
      mime: z.string(),
      width: z.number(),
      height: z.number(),
    }),
  ),
});
const RecordAnswer = z.object({
  generation_id: z.string(),
  assets: z.array(z.object({ asset_id: z.string(), index: z.number(), width: z.number(), height: z.number(), status: z.string() })),
  usd_estimate: z.string(),
  replayed: z.boolean(),
  budget: z.object({ step_remaining_usd: z.string(), run_remaining_usd: z.string(), over_budget: z.boolean() }),
});

async function run(
  operation: "image.generate" | "image.edit",
  i: CommonInput,
  imageIds: string[],
  maskId: string | undefined,
  ctx: ToolContext,
  whole: unknown,
) {
  const tool = operation === "image.generate" ? "image_generate" : "image_edit";
  const rt = ctx.images;
  if (!rt || !rt.client.status.configured) {
    const reason = rt && !rt.client.status.configured ? rt.client.status.reason : "billing_disabled";
    return toolError(
      "not_configured",
      `LABELLED TEST MODE: image generation is not configured (${NOT_CONFIGURED[reason] ?? reason}). No image was generated and none exists; do not describe or invent one. Report not_configured in image_status when the output schema provides it; otherwise report it in open_questions.`,
    );
  }
  if (!ctx.stepId || !ctx.clientId) return toolError("forbidden", "Image tools run only inside a client step.");
  const model = IMAGE_MODELS[i.stage === "final" ? "final" : "draft"];

  // The call's idempotency key exists before the money is reserved: authorize reserves the estimate under it
  // (atomically, in Laravel), record settles it, and a refused or failed call releases it.
  const canonical = canonicalJson(whole);
  const callId = ctx.callIds?.take(tool, canonical) ?? `x-${randomUUID()}`;
  const key = `image:${ctx.stepId}:${callId}`.slice(0, 255);
  const release = async () => {
    const r = await ctx.api.call("POST", "/images/release", ctx.capabilityToken, { idempotency_key: key });
    if (!r.ok) ctx.log.warn({ tool, code: r.code }, "image reservation could not be released; it expires on its own");
  };

  // 1. Laravel decides whether the call may be made at all.
  const auth = await ctx.api.call("POST", "/images/authorize", ctx.capabilityToken, {
    operation,
    model,
    size: i.size,
    quality: i.quality,
    background: i.background,
    n: i.n,
    prompt_chars: i.prompt.length,
    ...(imageIds.length ? { reference_asset_ids: imageIds } : {}),
    ...(maskId ? { mask_asset_id: maskId } : {}),
    idempotency_key: key,
  });
  if (!auth.ok) return toolError(auth.code, auth.message);
  const authorized = AuthorizeAnswer.safeParse(auth.data);
  if (!authorized.success) {
    await release();
    return toolError("tool_failed", "Laravel's authorize answer did not match the contract; nothing was generated.");
  }

  // 2. Reference bytes, only from Laravel's own signed URLs, checked against the hash Laravel stored.
  const inputs: Array<{ role: "image" | "mask"; file: InputImage }> = [];
  for (const r of authorized.data.references) {
    const got = await ctx.api.fetchSigned(r.url, ctx.capabilityToken);
    if (!got.ok) {
      await release();
      return toolError("reference_unavailable", `Reference asset ${r.asset_id} could not be fetched (${got.code}); nothing was generated.`);
    }
    if (createHash("sha256").update(got.bytes).digest("hex") !== r.sha256) {
      await release();
      return toolError("reference_unavailable", `Reference asset ${r.asset_id} does not match its stored hash; nothing was generated.`);
    }
    inputs.push({ role: r.role, file: { bytes: got.bytes, mime: r.mime, name: `${r.role}-${inputs.length}.png` } });
  }

  // 3. The Images API. One attempt: a retry could bill twice.
  const call: ImageCall = { model, prompt: i.prompt, size: i.size, quality: i.quality, background: i.background, n: i.n };
  let result: ImageResult;
  if (operation === "image.generate") {
    result = await rt.client.generate(call);
  } else {
    const mask = inputs.find((x) => x.role === "mask");
    const edit: EditCall = {
      ...call,
      images: inputs.filter((x) => x.role === "image").map((x) => x.file),
      ...(mask ? { mask: mask.file } : {}),
    };
    result = await rt.client.edit(edit);
  }
  if (!result.ok) {
    await release();
    ctx.log.warn({ tool, code: result.code, model }, "image call failed; nothing billed or recorded");
    return toolError(result.code, `${result.message}${result.details ? ` ${JSON.stringify(result.details)}` : ""}`);
  }

  // 4. Record. From here the money is spent: the images are checked, never dropped silently.
  const infos = result.images.map((b) => pngInfo(b));
  if (infos.some((x) => x === null) || result.images.length !== i.n) {
    ctx.log.error({ tool, model }, "the Images API returned something that is not the requested PNGs; spend unrecorded");
    return toolError("bad_response", "The Images API returned data that is not valid PNG images. Spend, if any, could not be recorded.");
  }
  const usage: Usage = result.usage ?? { input_tokens: Math.ceil(i.prompt.length / 3), output_tokens: estimatedOutput(i) };
  const note = result.usage
    ? "no block returned by the Images API (it returns no per-image flag)"
    : "usage missing from the provider response; cost is the pre-call upper-bound estimate";
  const record: ImageRecord = {
    step_id: ctx.stepId,
    operation,
    provider: "openai",
    model,
    size: i.size,
    quality: i.quality,
    background: i.background,
    images: i.n,
    usage,
    usd_estimate: costUsd(usage),
    moderation: { status: "passed", level: "auto", note },
    prompt: { sha256: createHash("sha256").update(i.prompt).digest("hex"), text: i.prompt, ...(i.prompt_ref ? { ref: i.prompt_ref } : {}) },
    reference_asset_ids: imageIds,
    mask_asset_id: maskId ?? null,
    outputs: result.images.map((b, n) => {
      const info = infos[n];
      return {
        index: n,
        mime: "image/png" as const,
        width: info?.width ?? 0,
        height: info?.height ?? 0,
        sha256: info?.sha256 ?? "",
        data_base64: b.toString("base64"),
      };
    }),
    idempotency_key: key,
  };
  const parsed = ImageRecordSchema.safeParse(record);
  if (!parsed.success) {
    ctx.log.error({ tool, model, issues: parsed.error.issues.length }, "the record body did not match the contract; spend unrecorded");
    return toolError("tool_failed", "The generated images could not be recorded (internal contract error).");
  }

  let rec = await ctx.api.call("POST", "/images/record", ctx.capabilityToken, record, key);
  for (const delay of RECORD_RETRY_DELAYS_MS.current) {
    if (rec.ok || !(rec.status === 0 || rec.status >= 500)) break;
    await new Promise((r) => setTimeout(r, delay));
    rec = await ctx.api.call("POST", "/images/record", ctx.capabilityToken, record, key);
  }
  if (!rec.ok) {
    const spooled = spool(rt, key, record, ctx);
    ctx.log.error(
      { tool, model, idempotency_key: key, usd_estimate: record.usd_estimate, code: rec.code, spooled },
      "paid image call could not be recorded in Laravel",
    );
    return toolError(
      "record_failed",
      `The images were generated (about ${record.usd_estimate} USD) but Laravel did not record them (${rec.code}: ${rec.message}). They are not available as assets.${spooled ? " The record is kept for manual replay." : ""}`,
    );
  }
  const answer = RecordAnswer.safeParse(rec.data);
  if (!answer.success) return toolError("tool_failed", "Laravel's record answer did not match the contract.");
  const a = answer.data;
  return toolJson({
    status: "generated",
    test_mode: false,
    stage: i.stage,
    model,
    operation,
    images: a.assets.map((x) => ({ asset_id: x.asset_id, width: x.width, height: x.height, status: x.status })),
    usd_estimate: a.usd_estimate,
    cost_is_estimate: true,
    budget: a.budget,
    replayed: a.replayed,
    note: "Assets are review_pending client assets (kind generated_image). Compose text, logos and layout with the render service.",
    ...(a.budget.over_budget ? { warning: "The image budget is now exhausted; further image calls are refused by Laravel." } : {}),
  });
}

// Upper bound used only when the provider sent no usage: the estimate's own output tokens.
const estimatedOutput = (i: CommonInput): number => i.n * outputTokensPerImage(i.quality, i.size);

function spool(rt: ImagesRuntime, key: string, record: ImageRecord, ctx: ToolContext): boolean {
  if (!rt.spoolDir) return false;
  try {
    mkdirSync(rt.spoolDir, { recursive: true, mode: 0o700 });
    writeFileSync(join(rt.spoolDir, `${key.replace(/[^A-Za-z0-9:._-]/g, "_")}.json`), JSON.stringify(record), { mode: 0o600 });
    return true;
  } catch (e) {
    ctx.log.error({ error: (e as Error).message }, "image record spool failed");
    return false;
  }
}

export const IMAGE_TOOLS: ToolSpec[] = [imageGenerate, imageEdit];
