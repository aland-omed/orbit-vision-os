import { z } from "zod";
import { api } from "./http";

// Strategy, Concepts review and Script packages (p2.creative_roles, docs/API-CONTRACTS.md
// "Phase 2 creative roles"). Reads only: decisions go through POST /approvals.

const iso = z.string();
const approvalView = z
    .object({
        id: z.string(),
        kind: z.string(),
        status: z.enum(["pending", "approved", "rejected", "revise_requested", "cancelled"]),
        run_id: z.string(),
        step_id: z.string(),
        step_key: z.string(),
        role_key: z.string().nullable(),
        definition_key: z.string().nullable(),
        client_name: z.string().nullable(),
        round: z.number().int(),
        summary: z.string().nullable(),
        created_at: iso.nullable(),
        decision_note: z.string().nullable(),
        reason_code: z.string().nullable(),
    })
    .nullable();
export type StudioApproval = NonNullable<z.infer<typeof approvalView>>;

const artifactBase = {
    artifact_id: z.string(),
    client_id: z.string(),
    client_name: z.string().nullable(),
    run_id: z.string(),
    kind: z.string(),
    title: z.string(),
    status: z.enum(["draft", "pending_approval", "approved", "rejected"]),
    version: z.number().int(),
    lineage_id: z.string(),
    decided_at: iso.nullable(),
    created_at: iso.nullable(),
};

/** PHP encodes an empty JSON object as []; an empty object is still an object. */
const content = z.preprocess((v) => (Array.isArray(v) && v.length === 0 ? {} : v), z.record(z.string(), z.unknown()));

export const strategySchema = z.object({
    strategies: z.array(z.object({ ...artifactBase, content })),
});
export type StrategyList = z.infer<typeof strategySchema>;

export const originalitySchema = z.object({
    status: z.enum(["scored", "not_available"]),
    reason: z.string().nullable(),
    reason_code: z.string().nullable(),
    window_days: z.number().int(),
    compared_against: z.number().int(),
    flag_threshold: z.number(),
    checked_at: iso.nullable(),
});

export const conceptItemSchema = z.object({
    id: z.string(),
    title: z.string(),
    hook: z.string().nullable(),
    big_idea: z.string().nullable(),
    rationale: z.string().nullable(),
    formats: z.array(z.string()),
    risks: z.array(z.string()),
    similarity: z.number().nullable(),
    flagged: z.boolean(),
    nearest: z.object({ artifact_id: z.string(), concept_id: z.string(), title: z.string() }).nullable(),
});
export type ConceptItem = z.infer<typeof conceptItemSchema>;

export const conceptReviewsSchema = z.object({
    reviews: z.array(
        z.object({
            ...artifactBase,
            approval: approvalView,
            items: z.array(conceptItemSchema),
            originality: originalitySchema,
        }),
    ),
});
export type ConceptReviews = z.infer<typeof conceptReviewsSchema>;

export const scriptPackagesSchema = z.object({
    packages: z.array(z.object({ ...artifactBase, approval: approvalView, content })),
});
export type ScriptPackages = z.infer<typeof scriptPackagesSchema>;

export const fetchStrategies = () => api("/studio/strategies", strategySchema);
export const fetchConceptReviews = () => api("/studio/concepts", conceptReviewsSchema);
export const fetchScriptPackages = () => api("/studio/script-packages", scriptPackagesSchema);
