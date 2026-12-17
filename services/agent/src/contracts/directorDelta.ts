import { z } from "zod";

// One entry of the Director stream `orbit:director:{user_id}` (docs/PROTOCOLS.md section 10),
// field `delta`. Zod twin of app/Modules/Shared/Contracts/DirectorDeltaPayload.php; both validate
// contracts/fixtures/director_delta*.json and refuse everything under invalid/director_delta/.

const Uuid = z.string().regex(/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i);

/** The `delta` field may be at most this many bytes (security review L9). */
export const MAX_DELTA_BYTES = 32_768;
/** A text delta holds 1 to 4,000 characters (code points, as PHP's mb_strlen counts them). */
export const MAX_TEXT_CHARS = 4_000;

export const STOP_REASONS = ["end_turn", "max_turns", "max_budget", "interrupted", "deadline"] as const;
export type StopReason = (typeof STOP_REASONS)[number];

const codePoints = (s: string): number => {
  let n = 0;
  for (const _ of s) n++;
  return n;
};

export const DeltaResultSchema = z.strictObject({
  num_turns: z.number().int().nonnegative(),
  total_cost_usd_estimate: z.number().min(0).max(1000),
  model: z
    .string()
    .regex(/^[a-z0-9.-]{1,64}$/)
    .nullable(),
  stop_reason: z.enum(STOP_REASONS),
});
export type DeltaResult = z.infer<typeof DeltaResultSchema>;

export const DeltaErrorSchema = z.strictObject({
  code: z.string().regex(/^[a-z][a-z0-9_]{0,63}$/),
  message: z.string().refine((m) => codePoints(m) <= 500, "at most 500 characters"),
});

const head = { id: Uuid, turn_id: Uuid, seq: z.number().int().positive() };

export const DirectorDeltaSchema = z.discriminatedUnion("type", [
  z.strictObject({
    ...head,
    type: z.literal("text"),
    text: z
      .string()
      .min(1)
      .refine((t) => codePoints(t) <= MAX_TEXT_CHARS, `at most ${MAX_TEXT_CHARS} characters`),
  }),
  z.strictObject({ ...head, type: z.literal("card"), card_id: Uuid }),
  z
    .strictObject({ ...head, type: z.literal("done"), result: DeltaResultSchema.optional(), spend_known: z.literal(false).optional() })
    .refine((d) => (d.spend_known === false ? d.result === undefined : d.result !== undefined), "known result or explicit unknown spend"),
  z.strictObject({ ...head, type: z.literal("error"), error: DeltaErrorSchema, result: DeltaResultSchema.optional() }),
]);

export type DirectorDelta = z.infer<typeof DirectorDeltaSchema>;
/** A delta before the writer gives it its id and seq. */
export type DeltaBody =
  | { type: "text"; text: string }
  | { type: "card"; card_id: string }
  | { type: "done"; result?: DeltaResult; spend_known?: false }
  | { type: "error"; error: { code: string; message: string }; result?: DeltaResult };

/** The stream field as written: JSON, at most MAX_DELTA_BYTES. Throws when the delta breaks the contract. */
export function encodeDelta(d: DirectorDelta): string {
  const parsed = DirectorDeltaSchema.parse(d);
  const json = JSON.stringify(parsed);
  if (Buffer.byteLength(json, "utf8") > MAX_DELTA_BYTES) throw new Error(`delta over ${MAX_DELTA_BYTES} bytes`);
  return json;
}

/**
 * Splits narration into text chunks that each fit a text delta: at most `maxChars` code points
 * (never splitting a surrogate pair) and at most MAX_DELTA_BYTES once encoded with the envelope.
 */
export function splitText(text: string, maxChars = 1_000): string[] {
  const limit = Math.min(Math.max(1, maxChars), MAX_TEXT_CHARS);
  // Envelope overhead: id, turn_id, seq and keys stay under 200 bytes; JSON escapes at most 6 bytes per code unit.
  const byteBudget = MAX_DELTA_BYTES - 256;
  const out: string[] = [];
  let chunk = "";
  let chars = 0;
  let bytes = 0;
  for (const cp of text) {
    const b = Buffer.byteLength(JSON.stringify(cp), "utf8") - 2;
    if (chars + 1 > limit || bytes + b > byteBudget) {
      out.push(chunk);
      chunk = "";
      chars = 0;
      bytes = 0;
    }
    chunk += cp;
    chars++;
    bytes += b;
  }
  if (chunk !== "") out.push(chunk);
  return out;
}
