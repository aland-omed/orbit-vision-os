import { z } from "zod";
import { Uuid } from "../contracts/stepStart.js";

// The capability token's claims (docs/TOOL-PERMISSIONS.md). The agent service cannot verify the
// HS256 signature (the secret lives in Laravel only) and does not need to: Laravel validates the
// token on every internal call. The claims are read here so the policy gate can refuse a tool call
// before it leaves the process (defence in depth) and so logs carry the client id.

export const CapabilityClaimsSchema = z.object({
  iss: z.literal("orbit"),
  aud: z.literal("orbit-internal"),
  run_id: Uuid.nullable().optional(),
  step_id: Uuid.nullable().optional(),
  client_id: z.union([Uuid, z.literal("*")]),
  role_key: z.string().min(1),
  scopes: z.array(z.string().min(1)),
  image_budget_usd: z.coerce.number().nonnegative().optional(),
  exp: z.number().int().positive(),
  // Director turn tokens only (ADR 0013): the user the turn acts for and the turn itself.
  user_id: Uuid.nullable().optional(),
  turn_id: Uuid.nullable().optional(),
});

export type CapabilityClaims = z.infer<typeof CapabilityClaimsSchema>;

export class InvalidCapability extends Error {}

/** Reads the claims without verifying the signature; throws InvalidCapability on any malformation. */
export function readClaims(jwt: string): CapabilityClaims {
  const parts = jwt.split(".");
  if (parts.length !== 3 || !parts[1]) throw new InvalidCapability("capability token is not a JWT");
  let raw: unknown;
  try {
    raw = JSON.parse(Buffer.from(parts[1], "base64url").toString("utf8"));
  } catch {
    throw new InvalidCapability("capability token payload is not JSON");
  }
  const parsed = CapabilityClaimsSchema.safeParse(raw);
  if (!parsed.success) {
    // Field names only: claim values are not logged.
    throw new InvalidCapability(`capability token claims invalid: ${parsed.error.issues.map((i) => i.path.join(".")).join(", ")}`);
  }
  return {
    ...parsed.data,
    run_id: parsed.data.run_id?.toLowerCase() ?? null,
    step_id: parsed.data.step_id?.toLowerCase() ?? null,
    client_id: parsed.data.client_id === "*" ? "*" : parsed.data.client_id.toLowerCase(),
    user_id: parsed.data.user_id?.toLowerCase() ?? null,
    turn_id: parsed.data.turn_id?.toLowerCase() ?? null,
  };
}
