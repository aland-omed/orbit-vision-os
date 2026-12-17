import { z } from "zod";

// GET /internal/v1/policy/state (specified in docs/API-CONTRACTS.md section C for p0.policy_gate;
// Laravel has not built it yet). Capability token, scope `context:read` (every step token has it).
// Read by the PreToolUse policy gate for rules 4 and 6 (docs/TOOL-PERMISSIONS.md). Fixture:
// contracts/fixtures/policy_state.json.

const Domain = z
  .string()
  .min(1)
  .max(253)
  .regex(/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/);

export const PolicyStateSchema = z.object({
  /** system_flags.ai_paused */
  ai_paused: z.boolean(),
  /** The token's client is paused (false for a `*` token). */
  client_paused: z.boolean(),
  /** config/orbit/research_sources.php allowlist plus the client's declared domains, lowercased. */
  web_domains: z.array(Domain).max(500),
});

export type PolicyState = z.infer<typeof PolicyStateSchema>;
