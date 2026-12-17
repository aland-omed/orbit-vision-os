import { z } from "zod";

// Render service API, docs/API-CONTRACTS.md section D.

export const SlotSchema = z.object({
  text: z.string().min(1).max(400),
  lang: z.enum(["ckb", "ar", "en"]),
  dir: z.enum(["rtl", "ltr"]),
});

const Hex = z.string().regex(/^#[0-9a-fA-F]{6}$/);

/** Reserved asset regions and where the logo goes. An image is bound only through `assets` (signed https URLs). */
export const LayoutSchema = z
  .object({ logo_position: z.enum(["start", "end", "center"]), product_slot: z.boolean() })
  .partial()
  .strict();

export const MAX_ASSETS = 4;
/** Largest asset the service will download, whatever the request declares. */
export const MAX_ASSET_BYTES = 20 * 1024 * 1024;
export const ASSET_MIMES = ["image/png", "image/jpeg", "image/webp"] as const;

export const AssetSchema = z
  .object({
    // Names the template region `data-asset-slot="<key>"`.
    key: z.string().regex(/^[a-z][a-z0-9_]{0,31}$/),
    signed_url: z.url({ protocol: /^https$/ }).refine((u) => {
      const url = new URL(u);
      return url.username === "" && url.password === "" && url.hash === "";
    }, "signed_url may not carry credentials or a fragment"),
    sha256: z.string().regex(/^[0-9a-f]{64}$/),
    mime: z.enum(ASSET_MIMES),
    width: z.number().int().min(1).max(8192),
    height: z.number().int().min(1).max(8192),
    byte_length: z.number().int().min(1).max(MAX_ASSET_BYTES),
  })
  .strict();
export type Asset = z.infer<typeof AssetSchema>;

export const ParamsSchema = z
  .object({
    layout: LayoutSchema.optional(),
    colors: z
      .object({ primary: Hex, background: Hex, text: Hex, muted: Hex })
      .partial()
      .strict()
      .optional(),
  })
  .catchall(SlotSchema);

/** About six 1080x1920 outputs at scale 2. Bounds memory per request. */
export const MAX_PIXELS_PER_REQUEST = 50_000_000;

export const SizeSchema = z.object({
  w: z.number().int().min(64).max(4096),
  h: z.number().int().min(64).max(4096),
  scale: z.number().int().min(1).max(3),
});

export const RenderRequestSchema = z
  .object({
    template_key: z.string().regex(/^[a-z0-9_]+$/),
    // A full commit id: abbreviations could resolve to a branch or tag named like a hex prefix.
    template_version: z.string().regex(/^[0-9a-f]{40}$/),
    params: ParamsSchema,
    sizes: z.array(SizeSchema).min(1).max(6),
    locale: z.enum(["ckb", "ar", "en"]),
    dir: z.enum(["rtl", "ltr"]),
    // Images bound into the template's `data-asset-slot` regions (p3.designer). The service fetches each signed https URL
    // itself, from an allowlisted origin only, and refuses bytes that differ from the declared hash, size or type.
    assets: z.array(AssetSchema).max(MAX_ASSETS).default([]),
    // Correlation ids for logs only.
    run_id: z.uuid().optional(),
    step_id: z.uuid().optional(),
    client_id: z.uuid().optional(),
  })
  .strict()
  .refine((r) => new Set(r.assets.map((a) => a.key)).size === r.assets.length, { message: "asset keys must be distinct", path: ["assets"] })
  .refine((r) => r.sizes.reduce((sum, s) => sum + s.w * s.h * s.scale * s.scale, 0) <= MAX_PIXELS_PER_REQUEST, {
    message: `sizes exceed ${MAX_PIXELS_PER_REQUEST} output pixels per request`,
    path: ["sizes"],
  });

export type RenderRequest = z.infer<typeof RenderRequestSchema>;
export type Slot = z.infer<typeof SlotSchema>;

export const PreviewRequestSchema = RenderRequestSchema.refine((r) => r.sizes.length === 1 && r.sizes[0]!.scale === 1, {
  message: "preview takes exactly one size at scale 1",
  path: ["sizes"],
});

export const FontUseSchema = z.object({ family: z.string(), custom: z.boolean(), glyphs: z.number().int() });

export const SlotLayoutSchema = z.object({
  param: z.string(),
  x: z.number(),
  y: z.number(),
  width: z.number(),
  height: z.number(),
  visible: z.boolean(),
  in_viewport: z.boolean(),
  overflows: z.boolean(),
  generated_content: z.boolean(),
  covered: z.boolean(),
});

/** Where a bound asset was drawn (CSS px), so QA can later check the logo hash at its declared position. */
export const BoundAssetSchema = z.object({ key: z.string(), sha256: z.string(), x: z.number(), y: z.number(), width: z.number(), height: z.number() });
export type BoundAsset = z.infer<typeof BoundAssetSchema>;

export const RenderResponseSchema = z.object({
  outputs: z.array(
    z.object({
      size: z.string(),
      width_px: z.number().int(),
      height_px: z.number().int(),
      png_base64: z.string(),
      layout: z.array(SlotLayoutSchema),
      assets: z.array(BoundAssetSchema),
    }),
  ),
  assets: z.array(BoundAssetSchema),
  a11y_text: z.array(z.object({ param: z.string(), text: z.string() })),
  fonts_used: z.array(z.object({ param: z.string(), fonts: z.array(FontUseSchema) })),
  layout: z.array(SlotLayoutSchema),
  warnings: z.array(z.string()),
});

export type RenderResponse = z.infer<typeof RenderResponseSchema>;
