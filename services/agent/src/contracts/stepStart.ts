import { z } from "zod";

// POST /steps/start (docs/API-CONTRACTS.md section C). Mirrors
// app/Modules/Shared/Contracts/StepStartPayload.php; both validate contracts/fixtures/step_start.json.

/** Generic UUID shape, matching PHP's Str::isUuid (no version check). */
export const Uuid = z.string().regex(/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i);

/** The SDK's EffortLevel. */
export const EffortSchema = z.enum(["low", "medium", "high", "xhigh", "max"]);

/** Only documented AgentDefinition fields (docs/AGENTS.md); tools must be orbit tools. */
export const AgentDefinitionSchema = z.strictObject({
  description: z.string().min(1),
  prompt: z.string().min(1),
  tools: z.array(z.string().regex(/^mcp__orbit__[a-z][a-z0-9_]*$/)).optional(),
  model: z.string().min(1).optional(),
  maxTurns: z.number().int().positive().optional(),
  effort: EffortSchema.optional(),
});

export const StepStartSchema = z
  .object({
    run_id: Uuid,
    step_id: Uuid,
    // EventData.php's role_key rule: the events this step emits must be recordable.
    role_key: z.string().regex(/^[a-z_]{1,64}$/),
    model: z.string().min(1),
    effort: EffortSchema,
    prompt_version: z.string().min(1).nullable(),
    // The prompt version's text, null exactly when prompt_version is (p1.roles_v0).
    system_prompt: z.string().min(1).nullable(),
    capability_token: z.string().min(1),
    context_pack_id: Uuid,
    brief: z.string().min(1),
    output_schema: z.record(z.string(), z.unknown()),
    limits: z.object({
      max_turns: z.number().int().positive(),
      max_budget_usd: z.number().positive(),
      image_budget_usd: z.number().nonnegative(),
      deadline_s: z.number().int().positive(),
    }),
    agents: z.record(z.string().regex(/^[a-z][a-z0-9_]{0,63}$/), AgentDefinitionSchema),
  })
  .refine((s) => (s.system_prompt === null) === (s.prompt_version === null), {
    path: ["system_prompt"],
    message: "set exactly when prompt_version is set",
  });

export type StepStart = z.infer<typeof StepStartSchema>;

/** `Idempotency-Key: step:{step_id}:start:{start_count}`; the start is keyed on this, never the body. */
export function parseStartKey(header: string | undefined): { stepId: string; startCount: number } | null {
  const m = /^step:([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}):start:([1-9][0-9]{0,8})$/i.exec(header ?? "");
  return m?.[1] && m[2] ? { stepId: m[1].toLowerCase(), startCount: Number(m[2]) } : null;
}

/** `Idempotency-Key: step:{step_id}:interrupt:{start_count}`. */
export function parseInterruptKey(header: string | undefined): { stepId: string; startCount: number } | null {
  const m = /^step:([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}):interrupt:([1-9][0-9]{0,8})$/i.exec(header ?? "");
  return m?.[1] && m[2] ? { stepId: m[1].toLowerCase(), startCount: Number(m[2]) } : null;
}

export const InterruptBodySchema = z.object({
  start_count: z.number().int().positive(),
});
