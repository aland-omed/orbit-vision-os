import { z } from "zod";

// POST /internal/v1/images/record (docs/API-CONTRACTS.md, "Image tools"). Mirrors
// app/Modules/Shared/Contracts/ImageRecordPayload.php; both validate contracts/fixtures/image_record.json and
// reject contracts/fixtures/invalid/image_record/*.json.

// Generic UUID shape, matching PHP's Str::isUuid (no version check).
const Uuid = z.string().regex(/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i);
const Sha256 = z.string().regex(/^[0-9a-f]{64}$/);
const Tokens = z.number().int().nonnegative();

export const ImageOutputSchema = z.object({
  index: z.number().int().nonnegative(),
  mime: z.literal("image/png"),
  width: z.number().int().positive(),
  height: z.number().int().positive(),
  sha256: Sha256,
  data_base64: z.string().regex(/^[A-Za-z0-9+/]+={0,2}$/),
});

export const ImageRecordSchema = z
  .object({
    step_id: Uuid,
    operation: z.enum(["image.generate", "image.edit"]),
    provider: z.literal("openai"),
    model: z.enum(["gpt-image-2.5-flare", "gpt-image-2.5-sunburst"]),
    size: z.string().regex(/^\d+x\d+$/),
    quality: z.enum(["low", "medium", "high", "xhigh", "max"]),
    background: z.enum(["transparent", "opaque", "auto"]),
    images: z.number().int().min(1).max(3),
    usage: z.object({
      input_tokens: Tokens,
      output_tokens: Tokens,
      input_text_tokens: Tokens.optional(),
      input_image_tokens: Tokens.optional(),
    }),
    usd_estimate: z.string().regex(/^\d{1,6}(\.\d{1,6})?$/),
    moderation: z.record(z.string(), z.unknown()),
    prompt: z.object({ sha256: Sha256, text: z.string().min(1).max(4000), ref: z.string().min(1).max(200).nullish() }),
    reference_asset_ids: z.array(Uuid).max(16),
    mask_asset_id: Uuid.nullable(),
    outputs: z.array(ImageOutputSchema).min(1).max(3),
    idempotency_key: z.string().regex(/^[A-Za-z0-9:._-]{8,255}$/),
  })
  .refine((r) => r.outputs.length === r.images, { message: "outputs must have exactly `images` entries", path: ["outputs"] });

export type ImageRecord = z.infer<typeof ImageRecordSchema>;
