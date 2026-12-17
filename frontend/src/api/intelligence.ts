import { z } from "zod";
import { api } from "./http";

// Phase 7 intelligence (docs/API-CONTRACTS.md "Phase 7 intelligence"): occasions, radar, lessons, evals and
// cost reconciliation. Every value is a stored row; an unreadable answer is an error, never a guess.

const iso = z.string().nullable();

// ---- Occasions -------------------------------------------------------------------------------

export const TIERS = [
    "international",
    "iraq",
    "krg",
    "religious",
    "commercial",
    "city",
    "client",
] as const;
export type Tier = (typeof TIERS)[number];

const announcement = z.object({
    date: z.string(),
    source_url: z.string(),
    announced_on: z.string(),
    recorded_by: z.string(),
});
const occasionDate = z.object({
    status: z.enum(["confirmed", "tentative", "unknown"]),
    gregorian: z.string().nullable(),
    window: z.array(z.string()).nullable(),
    basis: z.enum(["rule", "hijri_estimate", "announcement"]),
    announcement: announcement.nullable(),
    label: z.string().optional(),
    basis_label: z.string().optional(),
});
export const occasionSchema = z.object({
    id: z.string(),
    tier: z.enum(TIERS),
    name: z.string(),
    client_id: z.string().nullable(),
    date_rule: z.record(z.string(), z.unknown()),
    requires_announcement: z.boolean(),
    source_url: z.string(),
    checked_at: z.string(),
    verified_by: z.string(),
    notes: z.string().nullable(),
    needs_reverification: z.boolean(),
    date: occasionDate,
});
export type Occasion = z.infer<typeof occasionSchema>;

const occasionList = z.object({
    year: z.number().int(),
    registry_empty: z.boolean(),
    occasions: z.array(occasionSchema),
});
export type OccasionList = z.infer<typeof occasionList>;
export const fetchOccasions = (year: number, tier?: Tier) =>
    api("/occasions", occasionList, { query: { year, tier } });

const verificationTasks = z.object({
    tasks: z.array(
        z.object({
            id: z.string(),
            occasion_id: z.string(),
            name: z.string(),
            due_year: z.number().int(),
            opened_at: z.string(),
        }),
    ),
});
export type VerificationTask = z.infer<
    typeof verificationTasks
>["tasks"][number];
export const fetchVerificationTasks = () =>
    api("/occasions/verification-tasks", verificationTasks);

export interface NewOccasion {
    tier: Tier;
    name: string;
    date_rule: Record<string, unknown>;
    requires_announcement: boolean;
    source_url: string;
    notes?: string;
    client_id?: string;
}
const created = z.object({ occasion: occasionSchema });
export const createOccasion = (body: NewOccasion, idempotencyKey?: string) =>
    api("/occasions", created, {
        method: "POST",
        body,
        ...(idempotencyKey ? { idempotencyKey } : {}),
    });
export const verifyOccasion = (
    id: string,
    body: { source_url: string; notes?: string },
    idempotencyKey?: string,
) =>
    api(`/occasions/${id}/verify`, created, {
        method: "POST",
        body,
        ...(idempotencyKey ? { idempotencyKey } : {}),
    });
export const announceOccasion = (
    id: string,
    body: {
        year: number;
        date: string;
        source_url: string;
        announced_on: string;
    },
    idempotencyKey?: string,
) =>
    api(
        `/occasions/${id}/announcements`,
        z.object({ announcement: z.unknown() }),
        { method: "POST", body, ...(idempotencyKey ? { idempotencyKey } : {}) },
    );

// ---- Radar -----------------------------------------------------------------------------------

const evidence = z.object({
    kind: z.string(),
    url: z.string().nullable().optional(),
    title: z.string().nullable().optional(),
    fetched_at: z.string().nullable().optional(),
    trust_tier: z.string().nullable().optional(),
    checked_at: z.string().nullable().optional(),
});
export const opportunitySchema = z.object({
    id: z.string(),
    kind: z.enum(["occasion", "news", "human_capture", "trend"]),
    title: z.string(),
    summary: z.string().nullable(),
    evidence: z.array(evidence),
    scores: z
        .object({
            relevance: z.number(),
            evidence: z.number(),
            timing: z.number(),
            certainty: z.number(),
            classified: z.boolean().optional(),
        })
        .passthrough(),
    total_score: z.number(),
    status: z.enum(["new", "accepted", "dismissed", "expired"]),
    lead_time_days: z.number().nullable(),
    iso_week: z.string(),
    occasion_id: z.string().nullable(),
});
export type Opportunity = z.infer<typeof opportunitySchema>;
const coverage = z.record(
    z.string(),
    z.object({ state: z.string(), reason: z.string().nullable() }),
);
const opportunityList = z.object({
    week: z.string(),
    opportunities: z.array(opportunitySchema),
    coverage,
});
export type OpportunityList = z.infer<typeof opportunityList>;
export const fetchOpportunities = (clientId: string, week?: string) =>
    api(`/clients/${clientId}/opportunities`, opportunityList, {
        query: { week },
    });

const digest = z.object({
    week: z.string(),
    items: z.array(
        z.object({
            opportunity_id: z.string(),
            title: z.string(),
            kind: z.string(),
            total_score: z.number(),
        }),
    ),
    generated_at: z.string(),
});
export type Digest = z.infer<typeof digest>;
/** The stored digest, or null when none exists for the week (404 `no_digest`). */
export async function fetchDigest(
    clientId: string,
    week?: string,
): Promise<Digest | null> {
    try {
        return await api(`/clients/${clientId}/radar/digest`, digest, {
            query: { week },
        });
    } catch (err) {
        if (
            err instanceof Error &&
            "code" in err &&
            (err as { code: string }).code === "no_digest"
        )
            return null;
        throw err;
    }
}
export const decideOpportunity = (
    clientId: string,
    id: string,
    body: { decision: "accept" | "dismiss"; note?: string },
    idempotencyKey?: string,
) =>
    api(
        `/clients/${clientId}/opportunities/${id}/decision`,
        z.object({ opportunity: opportunitySchema }),
        { method: "POST", body, ...(idempotencyKey ? { idempotencyKey } : {}) },
    );

// ---- Lessons ---------------------------------------------------------------------------------

export const candidateSchema = z.object({
    id: z.string(),
    title: z.string(),
    body: z.string(),
    kind: z.enum(["do", "avoid", "observation"]),
    origin: z.enum(["rejections", "model"]),
    evidence: z.array(
        z.object({
            type: z.string(),
            ref: z.string(),
            note: z.string().nullable().optional(),
        }),
    ),
    confidence: z.number(),
    status: z.enum(["candidate", "accepted", "rejected"]),
    decided_by: z.string().nullable(),
    decided_at: iso,
    lesson_id: z.string().nullable(),
});
export type LessonCandidate = z.infer<typeof candidateSchema>;
export const fetchCandidates = (clientId: string) =>
    api(
        `/clients/${clientId}/lesson-candidates`,
        z.object({ candidates: z.array(candidateSchema) }),
    );
const generated = z.object({
    created: z.number().int(),
    refreshed: z.number().int(),
    metrics: z.object({ state: z.string(), reason: z.string() }),
});
export type Generated = z.infer<typeof generated>;
export const generateCandidates = (clientId: string, idempotencyKey?: string) =>
    api(`/clients/${clientId}/lesson-candidates/generate`, generated, {
        method: "POST",
        body: {},
        ...(idempotencyKey ? { idempotencyKey } : {}),
    });
export const promoteCandidate = (
    clientId: string,
    id: string,
    idempotencyKey?: string,
) =>
    api(
        `/clients/${clientId}/lesson-candidates/${id}/accept`,
        z.object({ candidate: candidateSchema, lesson_id: z.string() }),
        {
            method: "POST",
            body: {},
            ...(idempotencyKey ? { idempotencyKey } : {}),
        },
    );
export const rejectCandidate = (
    clientId: string,
    id: string,
    note: string,
    idempotencyKey?: string,
) =>
    api(
        `/clients/${clientId}/lesson-candidates/${id}/reject`,
        z.object({ candidate: candidateSchema }),
        {
            method: "POST",
            body: { note },
            ...(idempotencyKey ? { idempotencyKey } : {}),
        },
    );

// ---- Evals -----------------------------------------------------------------------------------

export const evalRunSchema = z.object({
    id: z.string(),
    role_key: z.string(),
    prompt_version: z.number().int(),
    executor: z.enum(["fake", "agent"]),
    judge: z.string(),
    status: z.string(),
    cases_total: z.number().int(),
    schema_failures: z.number().int(),
    mean_deterministic: z.number().nullable(),
    mean_total: z.number().nullable(),
    cost_usd: z.string(),
    started_at: iso,
    completed_at: iso,
});
export type EvalRun = z.infer<typeof evalRunSchema>;
export const fetchEvalRuns = (role?: string) =>
    api("/evals/runs", z.object({ runs: z.array(evalRunSchema) }), {
        query: { role },
    });
const datasetCounts = z.object({
    counts: z.array(
        z.object({
            role_key: z.string(),
            label: z.string(),
            held_out: z.boolean(),
            cases: z.number().int(),
        }),
    ),
});
export type DatasetCount = z.infer<typeof datasetCounts>["counts"][number];
export const fetchEvalDataset = () => api("/evals/dataset", datasetCounts);
export const buildEvalDataset = (idempotencyKey?: string) =>
    api("/evals/dataset/build", z.unknown(), {
        method: "POST",
        body: {},
        ...(idempotencyKey ? { idempotencyKey } : {}),
    });
export const startEvalRun = (role: string, idempotencyKey?: string) =>
    api("/evals/runs", z.object({ run: evalRunSchema, created: z.boolean() }), {
        method: "POST",
        body: { role, executor: "fake", judge: "none" },
        ...(idempotencyKey ? { idempotencyKey } : {}),
    });
const compare = z.object({
    role_key: z.string(),
    versions: z.array(
        z.object({
            prompt_version: z.number().int(),
            executor: z.enum(["fake", "agent"]),
            comparable: z.boolean(),
            runs: z.number().int(),
            cases: z.number().int(),
            mean_total: z.number().nullable(),
            schema_failure_rate: z.number(),
        }),
    ),
});
export const fetchEvalCompare = (role: string) =>
    api("/evals/compare", compare, { query: { role } });
const reliability = z.object({
    roles: z.array(
        z.object({
            role_key: z.string(),
            steps: z.number().int(),
            schema_failures: z.number().int(),
            budget_overruns: z.number().int(),
            budget_blocks: z.number().int(),
            denials: z.number().int(),
        }),
    ),
});
export const fetchReliability = () => api("/evals/reliability", reliability);

// ---- Cost reconciliation -----------------------------------------------------------------------

export const reconciliationSchema = z.object({
    provider: z.string(),
    period_start: z.string(),
    period_end: z.string(),
    usd_estimate: z.string(),
    usd_reported: z.string().nullable(),
    drift_usd: z.string().nullable(),
    drift_ratio: z.string().nullable(),
    status: z.enum(["reconciled", "drift", "not_configured", "failed"]),
});
export type Reconciliation = z.infer<typeof reconciliationSchema>;
export const fetchReconciliations = () =>
    api(
        "/costs/reconciliations",
        z.object({ reconciliations: z.array(reconciliationSchema) }),
    );
