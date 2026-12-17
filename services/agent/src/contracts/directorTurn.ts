import { z } from "zod";
import { EffortSchema, Uuid } from "./stepStart.js";

// POST /director/turns and POST /director/interrupt (docs/API-CONTRACTS.md section C). Mirrors
// app/Modules/Shared/Contracts/DirectorTurnStartPayload.php; both read
// contracts/fixtures/director_turn_start.json. The capability token in it is never logged.

export const STREAM_PREFIX = "orbit:director:";

export const DirectorTurnStartSchema = z
  .object({
    user_id: Uuid,
    turn_id: Uuid,
    // The SDK session id stored in director_sessions, null for the user's first turn.
    session_id: z
      .string()
      .regex(/^[A-Za-z0-9._:-]{1,128}$/)
      .nullable(),
    // DirectorController: 1..4000 characters, at most 5 attachments of a known type.
    text: z.string().min(1).max(4000),
    attachments: z.array(z.strictObject({ type: z.enum(["client", "run", "step", "approval"]), id: Uuid })).max(5),
    capability_token: z.string().min(1),
    model: z.string().regex(/^[a-z0-9.-]{1,64}$/),
    effort: EffortSchema,
    limits: z.object({
      max_turns: z.number().int().positive(),
      max_budget_usd: z.number().positive(),
      deadline_s: z.number().int().positive(),
    }),
    stream_key: z.string().min(1),
  })
  // A turn may write only to its own user's stream.
  .refine((b) => b.stream_key === `${STREAM_PREFIX}${b.user_id.toLowerCase()}` || b.stream_key === `${STREAM_PREFIX}${b.user_id}`, {
    message: "stream_key must be orbit:director:{user_id}",
    path: ["stream_key"],
  });

export type DirectorTurnStart = z.infer<typeof DirectorTurnStartSchema>;

export const DirectorInterruptSchema = z.object({ user_id: Uuid, turn_id: Uuid });

const UUID_RE = "([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})";

/** `Idempotency-Key: director:{turn_id}:start`. */
export function parseDirectorStartKey(header: string | undefined): string | null {
  const m = new RegExp(`^director:${UUID_RE}:start$`, "i").exec(header ?? "");
  return m?.[1]?.toLowerCase() ?? null;
}

/** `Idempotency-Key: director:{turn_id}:interrupt`. */
export function parseDirectorInterruptKey(header: string | undefined): string | null {
  const m = new RegExp(`^director:${UUID_RE}:interrupt$`, "i").exec(header ?? "");
  return m?.[1]?.toLowerCase() ?? null;
}
