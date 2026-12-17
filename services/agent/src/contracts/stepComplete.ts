import { z } from "zod";

// POST /internal/v1/steps/{id}/complete (docs/API-CONTRACTS.md section C). Mirrors
// app/Modules/Shared/Contracts/StepCompletePayload.php; both validate contracts/fixtures/step_complete.json.

const Count = z.number().int().nonnegative();

export const ModelUsageSchema = z.object({
  inputTokens: Count.default(0),
  outputTokens: Count.default(0),
  cacheReadInputTokens: Count.default(0),
  cacheCreationInputTokens: Count.default(0),
  webSearchRequests: Count.default(0),
  costUSD: z.number().nonnegative(),
});

export const StepCompleteSchema = z.object({
  structured_output: z.record(z.string(), z.unknown()),
  usage: z.record(z.string(), Count).optional(),
  model_usage: z.record(z.string().min(1), ModelUsageSchema),
  total_cost_usd_estimate: z.number().nonnegative(),
  num_turns: Count,
  // Becomes part of ledger idempotency keys: same charset as the keys.
  session_id: z.string().regex(/^[A-Za-z0-9._:-]{1,128}$/),
});

export type StepComplete = z.infer<typeof StepCompleteSchema>;
