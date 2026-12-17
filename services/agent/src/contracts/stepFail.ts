import { z } from "zod";
import { ModelUsageSchema } from "./stepComplete.js";

// POST /internal/v1/steps/{id}/fail (docs/API-CONTRACTS.md section C and C.1). Sent for every step
// session end that is not a valid completion. It carries the same cost fields as step_complete so
// the spend is recorded whatever the outcome (rule 7). Fixture: contracts/fixtures/step_fail.json.

export const FAIL_REASONS = [
  "max_turns", // ResultMessage error_max_turns
  "max_budget", // error_max_budget_usd
  "structured_output_retries", // error_max_structured_output_retries
  "no_structured_output", // success without a structured_output object
  "execution_error", // error_during_execution, or the SDK threw after the session started
  "deadline", // limits.deadline_s elapsed; the session was interrupted
  "interrupted", // Laravel's POST /steps/{id}/interrupt
  "heartbeat_stop", // the heartbeat answered 401, 403 or 409
  "tools_unavailable", // tool calls were denied and none succeeded; the output can only report denials
  // The two below never fail a step: Laravel records the spend and leaves the step to recovery.
  "shutdown", // the agent service was stopped while the session ran
  "agent_restart", // found on boot: the session died with an earlier agent process
] as const;

/** Reasons after which the step is left to Laravel's recovery rather than failed. */
export const RECOVERY_REASONS: readonly FailReason[] = ["shutdown", "agent_restart"];

const Count = z.number().int().nonnegative();

export const StepFailSchema = z.object({
  reason: z.enum(FAIL_REASONS),
  // Short machine-readable detail (the SDK subtype or the heartbeat's error code); never a secret.
  detail: z.string().max(200).nullable(),
  errors: z.array(z.string().max(500)).max(10),
  // false when the session ended without a result message (aborted, crashed): the cost fields are
  // then zero because the spend is unknown, and Laravel must keep the step's reservation open.
  spend_known: z.boolean(),
  usage: z.record(z.string(), Count).optional(),
  model_usage: z.record(z.string().min(1), ModelUsageSchema),
  total_cost_usd_estimate: z.number().nonnegative(),
  num_turns: Count,
  session_id: z.string().regex(/^[A-Za-z0-9._:-]{1,128}$/),
});

export type StepFail = z.infer<typeof StepFailSchema>;
export type FailReason = (typeof FAIL_REASONS)[number];
