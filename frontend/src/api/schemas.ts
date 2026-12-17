import { z } from "zod";

// Zod schemas for every /api/v1 response the shell reads (docs/API-CONTRACTS.md section A).
// Types are inferred from the schemas; there are no hand-written contract interfaces.

export const errorSchema = z.object({
    code: z.string(),
    message: z.string(),
    fields: z.record(z.string(), z.array(z.string())).optional(),
    /** Why, as a fixed code the client localizes (409 `ask_unavailable`). */
    reason_code: z.string().optional(),
});

export const envelopeSchema = z.object({
    ok: z.boolean(),
    data: z.unknown(),
    error: errorSchema.nullable().optional(),
});

export const meSchema = z.object({
    id: z.union([z.number(), z.string()]),
    name: z.string(),
    email: z.string(),
    locale: z.string().nullable(),
    role: z.string(),
    permissions: z.array(z.string()),
});
export type Me = z.infer<typeof meSchema>;

/** Decimal amounts travel as strings so no float rounding happens on the way. */
const decimal = z.string().regex(/^-?\d+(\.\d+)?$/);

export const unavailableCounterSchema = z.object({
    available: z.literal(false),
    reason: z.string(),
    /** The plan step that delivers the data, or null when the data exists but cannot be shown. */
    delivered_by: z.string().nullable(),
});
export type UnavailableCounter = z.infer<typeof unavailableCounterSchema>;

export const countCounterSchema = z.union([
    z.object({
        available: z.literal(true),
        value: z.number().int().nonnegative(),
    }),
    unavailableCounterSchema,
]);
export type CountCounter = z.infer<typeof countCounterSchema>;

export const spendCounterSchema = z.union([
    z.object({
        available: z.literal(true),
        today_usd: decimal,
        month_usd: decimal,
        month_budget_usd: decimal,
        estimate: z.literal(true),
    }),
    unavailableCounterSchema,
]);
export type SpendCounter = z.infer<typeof spendCounterSchema>;

/**
 * Counters are parsed one by one: a counter whose shape this build does not know yet is shown as
 * unreadable instead of breaking the whole top bar.
 */
export const countersRawSchema = z.object({
    ai_paused: z.boolean(),
    approvals_waiting: z.unknown(),
    runs_active: z.unknown(),
    ai_spend: z.unknown(),
    production_load: z.unknown(),
});

export const roleStateSchema = z.enum([
    "idle",
    "queued",
    "working",
    "blocked",
    "failed",
]);
export type RoleState = z.infer<typeof roleStateSchema>;

export const snapshotRoleSchema = z.object({
    key: z.string(),
    name: z.string(),
    department: z.string(),
    state: roleStateSchema,
    active_steps: z.number().int().nonnegative(),
    since_seq: z.number().int().nullable(),
});
export type SnapshotRole = z.infer<typeof snapshotRoleSchema>;

export const activeRunSchema = z.object({
    id: z.string(),
    client_id: z.string().nullable(),
    definition_key: z.string(),
    status: z.string(),
    created_at: z.string().nullable(),
    /** Steps of this run that are running now; live activity is shown only when above zero. */
    working_steps: z.number().int().nonnegative(),
    /** The most recent non-terminal step (running first), or null. */
    current_step: z
        .object({ key: z.string(), role_key: z.string(), status: z.string() })
        .nullable(),
});
export type ActiveRun = z.infer<typeof activeRunSchema>;

export const snapshotSchema = z.object({
    roles: z.array(snapshotRoleSchema),
    active_runs: z.array(activeRunSchema),
    pending_approvals: z.array(z.unknown()),
    last_seq: z.number().int().nonnegative(),
});
export type Snapshot = z.infer<typeof snapshotSchema>;

export const eventRowSchema = z.object({
    seq: z.number().int().positive(),
    id: z.string(),
    type: z.string(),
    occurred_at: z.string(),
    run_id: z.string().nullable(),
    step_id: z.string().nullable(),
    role_key: z.string().nullable(),
    client_id: z.string().nullable(),
    actor: z.string(),
    summary: z.string(),
    payload: z.record(z.string(), z.unknown()),
    source: z.string(),
    /** Set on broadcast stubs whose payload was too large to send; the row must be backfilled. */
    payload_omitted: z.boolean().optional(),
});
export type EventRow = z.infer<typeof eventRowSchema>;

export const eventsPageSchema = z.object({
    events: z.array(eventRowSchema),
    last_seq: z.number().int().nonnegative(),
    has_more: z.boolean(),
});
export type EventsPage = z.infer<typeof eventsPageSchema>;

export const clientSchema = z.object({
    updated_at: z.string().optional(),
    id: z.string(),
    name: z.string(),
    slug: z.string().nullable(),
    sector: z.string().nullable(),
    city: z.string().nullable(),
    languages: z.array(z.string()).nullable(),
    status: z.string(),
    timezone: z.string().nullable(),
});
export type Client = z.infer<typeof clientSchema>;
export const clientsSchema = z.array(clientSchema);

export const pauseSchema = z.object({ ai_paused: z.boolean() });

export const costEntrySchema = z.object({
    id: z.union([z.string(), z.number()]),
    occurred_at: z.string(),
    provider: z.string(),
    model: z.string().nullable(),
    operation: z.string().nullable(),
    input_tokens: z.number().nullable(),
    output_tokens: z.number().nullable(),
    cache_read_tokens: z.number().nullable(),
    cache_write_tokens: z.number().nullable(),
    images: z.number().nullable(),
    usd_estimate: decimal,
    usd_reconciled: decimal.nullable(),
    run_id: z.string().nullable(),
    step_id: z.string().nullable(),
    client_id: z.string().nullable(),
});
export type CostEntry = z.infer<typeof costEntrySchema>;

/** PHP encodes an empty associative array as `[]`; an empty map is still a map. */
const decimalMap = z.preprocess((v) => (Array.isArray(v) && v.length === 0 ? {} : v), z.record(z.string(), decimal));

export const costsSchema = z.object({
    estimate: z.literal(true),
    note: z.string(),
    has_more: z.boolean(),
    totals: z.object({
        usd_estimate: decimal,
        by_provider: decimalMap,
        by_client: decimalMap,
    }),
    entries: z.array(costEntrySchema),
});
export type Costs = z.infer<typeof costsSchema>;

/** PHP encodes an empty object as `[]`; an empty record is still a record. */
const emptyObject = (v: unknown) => (Array.isArray(v) && v.length === 0 ? {} : v);

export const runRowSchema = z.object({
    id: z.string(),
    client_id: z.string().nullable(),
    client_name: z.string().nullable(),
    definition_key: z.string(),
    definition_version: z.number(),
    status: z.string(),
    outcome: z.string().nullable(),
    created_at: z.string(),
    started_at: z.string().nullable(),
    finished_at: z.string().nullable(),
    step_count: z.number(),
    budget_usd: decimal.nullable(),
    cost_usd: decimal.nullable(),
});
export type RunRow = z.infer<typeof runRowSchema>;

export const runsPageSchema = z.object({
    runs: z.array(runRowSchema),
    next_before: z.string().nullable(),
});
export type RunsPage = z.infer<typeof runsPageSchema>;

export const runStepSchema = z.object({
    id: z.string(),
    key: z.string(),
    role_key: z.string(),
    status: z.string(),
    attempt: z.number(),
    started_at: z.string().nullable(),
    finished_at: z.string().nullable(),
    turns: z.number(),
    prompt_version: z.string().nullable(),
    accounting_status: z.string().nullable(),
    awaiting_approval_kind: z.string().nullable(),
    parallel_group: z.string().nullable(),
    error: z.unknown(),
    cost_usd: decimal.nullable(),
    max_budget_usd: decimal.nullable(),
    context_pack: z
        .object({
            version: z.number(),
            token_estimate: z.number(),
            included_refs: z.array(z.object({ kind: z.string(), id: z.string() })),
        })
        .nullable(),
});
export type RunStep = z.infer<typeof runStepSchema>;

export const runDetailSchema = z.object({
    run: runRowSchema.extend({ trigger: z.preprocess(emptyObject, z.record(z.string(), z.unknown())) }),
    steps: z.array(runStepSchema),
    tool_executions: z.array(
        z.object({
            seq: z.number(),
            step_id: z.string().nullable(),
            role_key: z.string().nullable(),
            tool: z.string().nullable(),
            ok: z.boolean().nullable(),
            denied: z.boolean(),
            duration_ms: z.number().nullable(),
            reason: z.string().nullable(),
            occurred_at: z.string().nullable(),
        }),
    ),
    events: z.array(
        z.object({
            seq: z.number(),
            type: z.string(),
            occurred_at: z.string().nullable(),
            step_id: z.string().nullable(),
            role_key: z.string().nullable(),
            actor: z.string(),
            summary: z.string(),
        }),
    ),
    events_truncated: z.boolean(),
    consultations: z.array(
        z.object({
            id: z.string(),
            asking_step_id: z.string(),
            consulted_step_id: z.string().nullable(),
            from_role: z.string(),
            to_role: z.string(),
            question: z.string(),
            answer: z.string().nullable(),
            status: z.string(),
            cost_usd: decimal.nullable(),
            created_at: z.string().nullable(),
            answered_at: z.string().nullable(),
        }),
    ),
    costs: z
        .object({
            estimate: z.literal(true),
            total_usd: decimal,
            by_model: decimalMap,
            entries: z.array(
                z.object({
                    occurred_at: z.string().nullable(),
                    step_id: z.string().nullable(),
                    model: z.string().nullable(),
                    operation: z.string().nullable(),
                    usd_estimate: decimal,
                }),
            ),
        })
        .nullable(),
});
export type RunDetail = z.infer<typeof runDetailSchema>;

export const roleVersionSchema = z.object({
    version: z.number(),
    label: z.string(),
    status: z.string(),
    activated_at: z.string(),
    retired_at: z.string().nullable(),
    checksum: z.string(),
    system_prompt: z.string(),
    tools: z.array(z.string()),
    subagents: z.array(z.object({ key: z.string(), model: z.string().nullable() })),
});
export type RoleVersion = z.infer<typeof roleVersionSchema>;

export const roleBudgetSchema = z.object({
    definition_key: z.string(),
    definition_version: z.number(),
    step_key: z.string(),
    model: z.string().nullable(),
    max_turns: z.number().nullable(),
    max_budget_usd: z.string().nullable(),
    image_budget_usd: z.string().nullable(),
});

export const rolesListSchema = z.object({
    roles: z.array(
        z.object({
            key: z.string(),
            name: z.string(),
            department: z.string(),
            kind: z.string(),
            default_model: z.string().nullable(),
            default_effort: z.string().nullable(),
            active_version: z.number().nullable(),
            versions: z.array(roleVersionSchema),
            budgets: z.array(roleBudgetSchema),
        }),
    ),
});
export type RolesList = z.infer<typeof rolesListSchema>;
