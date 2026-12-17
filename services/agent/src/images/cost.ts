// Pinned Images API rates and the pre-call estimate (docs/API-CONTRACTS.md, "Image tools"). Mirrors
// app/Modules/Costs/Domain/ImagePricing.php; both are checked against contracts/fixtures/image_estimates.json.
// Rates are USD per million tokens, so tokens times the rate is exactly micro-dollars: integer arithmetic only.
// Everything here is an ESTIMATE (the ledger labels it so): the output-token table is an upper bound, not a measurement.

export const IMAGE_MODELS = { draft: "gpt-image-2.5-flare", final: "gpt-image-2.5-sunburst" } as const;
export type ImageModel = (typeof IMAGE_MODELS)[keyof typeof IMAGE_MODELS];
export const QUALITIES = ["low", "medium", "high", "xhigh", "max"] as const;
export type Quality = (typeof QUALITIES)[number];

const TEXT_INPUT = 5;
const IMAGE_INPUT = 8;
const IMAGE_OUTPUT = 30;
const OUTPUT_TOKENS_1MP: Record<Quality, number> = { low: 272, medium: 1056, high: 4160, xhigh: 6240, max: 8320 };
const TOKENS_PER_REFERENCE = 8000;
const PRESETS = new Set(["1024x1024", "1536x1024", "1024x1536"]);

/** `[width, height]` of a size the tools accept, or null. `auto` is refused: it cannot be estimated. */
export function parseSize(size: string): [number, number] | null {
  const m = /^([1-9]\d{0,4})x([1-9]\d{0,4})$/.exec(size);
  if (!m) return null;
  const w = Number(m[1]);
  const h = Number(m[2]);
  if (PRESETS.has(size)) return [w, h];
  const pixels = w * h;
  if (
    w % 16 !== 0 ||
    h % 16 !== 0 ||
    Math.max(w, h) > 3840 ||
    pixels < 655_360 ||
    pixels > 8_294_400 ||
    Math.max(w, h) > 3 * Math.min(w, h)
  )
    return null;
  return [w, h];
}

export function outputTokensPerImage(quality: Quality, size: string): number {
  const dims = parseSize(size);
  if (!dims) throw new Error(`invalid size ${size}`);
  return Math.floor((OUTPUT_TOKENS_1MP[quality] * dims[0] * dims[1] + 524_288) / 1_048_576);
}

const usd = (micros: number): string => `${Math.floor(micros / 1_000_000)}.${String(micros % 1_000_000).padStart(6, "0")}`;

export type EstimateInput = {
  operation: "image.generate" | "image.edit";
  size: string;
  quality: Quality;
  n: number;
  promptChars: number;
  referenceImages: number;
};

/** Upper-bound cost of a call before it is made, as a six-decimal string. */
export function estimateUsd(i: EstimateInput): string {
  const text = Math.floor((Math.max(1, i.promptChars) + 2) / 3);
  const image = i.operation === "image.edit" ? i.referenceImages * TOKENS_PER_REFERENCE : 0;
  const out = i.n * outputTokensPerImage(i.quality, i.size);
  return usd(text * TEXT_INPUT + image * IMAGE_INPUT + out * IMAGE_OUTPUT);
}

export type Usage = { input_tokens: number; output_tokens: number; input_text_tokens?: number; input_image_tokens?: number };

/** Cost of a finished call. Without the text/image split of the input, every input token is priced at the (higher) image rate. */
export function costUsd(u: Usage): string {
  const split =
    u.input_text_tokens !== undefined &&
    u.input_image_tokens !== undefined &&
    u.input_text_tokens + u.input_image_tokens === u.input_tokens;
  const input = split ? (u.input_text_tokens ?? 0) * TEXT_INPUT + (u.input_image_tokens ?? 0) * IMAGE_INPUT : u.input_tokens * IMAGE_INPUT;
  return usd(input + u.output_tokens * IMAGE_OUTPUT);
}
