import { z } from "zod";
import { api } from "./http";
import { roleStateSchema } from "./schemas";

// The agent panel's contract: GET /roles/{key}?tab= and POST /roles/{key}/ask
// (docs/API-CONTRACTS.md section A). Types are inferred from the schemas.

export const PANEL_TABS = [
    "now",
    "history",
    "outputs",
    "interactions",
    "cost",
] as const;
export type PanelTab = (typeof PANEL_TABS)[number];

export function isPanelTab(value: unknown): value is PanelTab {
    return (
        typeof value === "string" &&
        (PANEL_TABS as readonly string[]).includes(value)
    );
}

/** Amounts travel as decimal strings (six decimals) so nothing is rounded on the way. */
const decimal = z.string().regex(/^-?\d+(\.\d+)?$/);

/** PHP encodes an empty associative array as `[]`; an empty map is still a map. */
const decimalMap = z.preprocess(
    (v) => (Array.isArray(v) && v.length === 0 ? {} : v),
    z.record(z.string(), decimal),
);

export const panelRoleSchema = z.object({
    key: z.string(),
    name: z.string(),
    department: z.string(),
    model: z.string().nullable(),
    state: roleStateSchema,
    since_seq: z.number().int().nullable(),
    /** Whether "Ask this role" exists for this role (never for director and template_studio). */
    ask: z.object({
        available: z.boolean(),
        /** Fixed list, localized by the panel; null when available. */
        reason_code: z
            .enum([
                "director_session",
                "codex_role",
                "definition_inactive",
                "definition_invalid",
            ])
            .nullable(),
        /** English, for logs only; never shown. */
        reason: z.string().nullable(),
        /** An ask accepted now is blocked in labelled test mode (no Anthropic key). */
        test_mode: z.boolean(),
        /** The dispatcher's readiness check of the agent service. */
        agent: z.enum(["live", "test_mode", "unreachable"]),
    }),
});
export type PanelRole = z.infer<typeof panelRoleSchema>;
export type AskAvailability = PanelRole["ask"];

export const blockerSchema = z.object({
    reason_code: z.string(),
    /** Free-form detail from the `blockers` row: a sentence, or an object such as `{test_mode: true}`. */
    detail: z.unknown(),
});
export type Blocker = z.infer<typeof blockerSchema>;

export const nowStepSchema = z.object({
    step_id: z.string(),
    run_id: z.string(),
    client_id: z.string().nullable(),
    client_name: z.string().nullable(),
    definition_key: z.string(),
    step_key: z.string(),
    status: z.string(),
    attempt: z.number().int().nonnegative(),
    started_at: z.string().nullable(),
    heartbeat_at: z.string().nullable(),
    last_tool: z
        // `ok` is null when the tool event's payload does not say.
        .object({
            tool: z.string(),
            ok: z.boolean().nullable(),
            at: z.string(),
        })
        .nullable(),
    blocker: blockerSchema.nullable(),
    awaiting_approval_kind: z.string().nullable(),
    /** The step's `pending` approval (p1.approval); absent from servers before it, null when none. */
    approval_id: z.string().nullable().optional(),
});
export type NowStep = z.infer<typeof nowStepSchema>;

export const historyStepSchema = z.object({
    step_id: z.string(),
    run_id: z.string(),
    client_name: z.string().nullable(),
    definition_key: z.string(),
    step_key: z.string(),
    status: z.string(),
    attempt: z.number().int().nonnegative(),
    started_at: z.string().nullable(),
    ended_at: z.string().nullable(),
    duration_s: z.number().nonnegative().nullable(),
});
export type HistoryStep = z.infer<typeof historyStepSchema>;

export const outputEntrySchema = z.object({
    step_id: z.string(),
    run_id: z.string(),
    client_name: z.string().nullable(),
    step_key: z.string(),
    completed_at: z.string().nullable(),
    summary_for_next_role: z.string().nullable(),
    /**
     * The envelope's `output` object; when its JSON exceeds 20,480 bytes the server sends that
     * JSON text cut on a UTF-8 boundary, as a string, with `truncated: true`.
     */
    output: z.unknown(),
    truncated: z.boolean(),
});
export type OutputEntry = z.infer<typeof outputEntrySchema>;

export const handoffEntrySchema = z.object({
    id: z.string(),
    direction: z.enum(["in", "out"]),
    other_role: z.string().nullable(),
    step_id: z.string().nullable(),
    run_id: z.string().nullable(),
    summary: z.string().nullable(),
    created_at: z.string(),
    client_id: z.string().nullable(),
    client_name: z.string().nullable(),
    from_step_key: z.string().nullable(),
    to_step_key: z.string().nullable(),
});
export type HandoffEntry = z.infer<typeof handoffEntrySchema>;

export const consultationEntrySchema = z.object({
    id: z.string(),
    direction: z.enum(["in", "out"]),
    other_role: z.string(),
    step_id: z.string().nullable(),
    run_id: z.string().nullable(),
    client_id: z.string().nullable(),
    client_name: z.string().nullable(),
    question: z.string(),
    answer: z.string().nullable(),
    status: z.enum(["requested", "answered", "failed"]),
    cost_usd_estimate: decimal,
    created_at: z.string(),
    answered_at: z.string().nullable(),
});
export type ConsultationEntry = z.infer<typeof consultationEntrySchema>;

export const costRecentSchema = z.object({
    occurred_at: z.string(),
    step_id: z.string().nullable(),
    model: z.string().nullable(),
    usd_estimate: decimal,
});

export const tabDataSchemas = {
    now: z.object({ steps: z.array(nowStepSchema) }),
    history: z.object({
        steps: z.array(historyStepSchema),
        next_before: z.string().nullable(),
    }),
    outputs: z.object({ outputs: z.array(outputEntrySchema) }),
    interactions: z.object({
        handoffs: z.array(handoffEntrySchema),
        consultations: z.array(consultationEntrySchema),
    }),
    cost: z.object({
        estimate: z.literal(true),
        month_usd: decimal,
        today_usd: decimal,
        by_model: decimalMap,
        recent: z.array(costRecentSchema),
    }),
} as const;

export type TabData = {
    [T in PanelTab]: z.infer<(typeof tabDataSchemas)[T]>;
};

export function rolePanelSchema<T extends PanelTab>(tab: T) {
    return z.object({
        role: panelRoleSchema,
        tab: z.literal(tab),
        data: tabDataSchemas[tab],
    });
}
export type RolePanel<T extends PanelTab> = {
    role: PanelRole;
    tab: T;
    data: TabData[T];
};

export interface PanelQuery {
    client?: string | null;
    limit?: number;
    before?: string | null;
    signal?: AbortSignal;
}

export function fetchRolePanel<T extends PanelTab>(
    key: string,
    tab: T,
    query: PanelQuery = {},
): Promise<RolePanel<T>> {
    const options: Parameters<typeof api>[2] = {
        query: {
            tab,
            client: query.client ?? undefined,
            limit: query.limit,
            before: query.before ?? undefined,
        },
    };
    if (query.signal) options.signal = query.signal;
    return api(
        `/roles/${encodeURIComponent(key)}`,
        rolePanelSchema(tab),
        options,
    ) as Promise<RolePanel<T>>;
}

/** One step of this role (`tab=step&step=<id>`): how the panel follows an ask. */
export const roleStepSchema = z.object({
    step_id: z.string(),
    run_id: z.string(),
    client_id: z.string().nullable(),
    client_name: z.string().nullable(),
    definition_key: z.string(),
    step_key: z.string(),
    status: z.string(),
    attempt: z.number().int().nonnegative(),
    started_at: z.string().nullable(),
    heartbeat_at: z.string().nullable(),
    ended_at: z.string().nullable(),
    last_tool: nowStepSchema.shape.last_tool,
    blocker: blockerSchema.nullable(),
    awaiting_approval_kind: z.string().nullable(),
    approval_id: z.string().nullable().optional(),
    /** The newest attempt of the same run and step key (equal to `step_id` when this is it). */
    latest_attempt_step_id: z.string(),
    /** Null until the step completes. */
    summary_for_next_role: z.string().nullable(),
    output: z.unknown(),
    truncated: z.boolean(),
});
export type RoleStep = z.infer<typeof roleStepSchema>;

export const roleStepPanelSchema = z.object({
    role: panelRoleSchema,
    tab: z.literal("step"),
    data: z.object({ step: roleStepSchema }),
});

export function fetchRoleStep(
    key: string,
    stepId: string,
    query: { client?: string | null; signal?: AbortSignal } = {},
) {
    const options: Parameters<typeof api>[2] = {
        query: { tab: "step", step: stepId, client: query.client ?? undefined },
    };
    if (query.signal) options.signal = query.signal;
    return api(
        `/roles/${encodeURIComponent(key)}`,
        roleStepPanelSchema,
        options,
    );
}

export const stopRunSchema = z.object({
    run_id: z.string(),
    status: z.literal("cancelled"),
    changed: z.boolean(),
});

/** `POST /runs/{id}/stop` (control-ai): cancels every open step of the run. */
export function stopRun(runId: string, idempotencyKey: string) {
    return api(`/runs/${encodeURIComponent(runId)}/stop`, stopRunSchema, {
        method: "POST",
        idempotencyKey,
    });
}

export const QUESTION_MAX = 2000;

export const askResultSchema = z.object({
    run_id: z.string(),
    step_id: z.string(),
});
export type AskResult = z.infer<typeof askResultSchema>;

export function askRole(
    key: string,
    body: { question: string; client_id: string },
    idempotencyKey: string,
): Promise<AskResult> {
    return api(`/roles/${encodeURIComponent(key)}/ask`, askResultSchema, {
        method: "POST",
        body,
        idempotencyKey,
    });
}

/** The answer an `ask_{role}` step produces as its structured output. */
export const askAnswerSchema = z.object({
    answer: z.string().min(1),
    sources: z.array(
        z
            .object({
                kind: z.enum([
                    "fact",
                    "source",
                    "artifact",
                    "event",
                    "step",
                    "url",
                ]),
                ref: z.string(),
                fetched_at: z.string().nullish(),
            })
            .loose(),
    ),
    confidence: z.enum(["high", "medium", "low"]),
});
export type AskAnswer = z.infer<typeof askAnswerSchema>;
