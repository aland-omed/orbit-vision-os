import { z } from "zod";
import { api } from "./http";

// Creative Studio quality checks (p3.qa, docs/API-CONTRACTS.md "Phase 3 QA"). Every value comes from persisted rows.

const item = z.record(z.string(), z.unknown());
const check = z.object({
    check_key: z.string(),
    status: z.enum(["pass", "fail", "not_run"]),
    passed: z.boolean().nullable(),
    summary: z.string().nullable(),
    items: z.array(item),
    created_at: z.string().nullable(),
});
export type QaCheckRow = z.infer<typeof check>;

const review = z.object({
    id: z.string(),
    artifact_id: z.string(),
    verdict: z.enum(["pass", "revise", "block"]),
    findings: z.array(z.object({ severity: z.string(), area: z.string(), location: z.string(), issue: z.string(), suggestion: z.string() })),
    checks_run: z.array(z.string()),
    needs_native_review: z.boolean(),
    pixels_seen: z.boolean(),
    created_at: z.string().nullable(),
});

const qaSpec = z.object({
    artifact_id: z.string(),
    title: z.string(),
    version: z.number().int(),
    template_key: z.string(),
    locales: z.array(z.string()),
    checks: z.array(check),
    check_runs: z.array(z.object({ created_at: z.string().nullable(), passed: z.boolean(), failed: z.array(z.string()) })),
    reviews: z.array(review),
});

const qaRun = z.object({
    run_id: z.string(),
    client_id: z.string().nullable(),
    client_name: z.string().nullable(),
    definition_key: z.string(),
    run_status: z.string(),
    specs: z.array(qaSpec),
    graphic: z.object({ artifact_id: z.string(), kind: z.string(), status: z.string(), version: z.number().int(), reviews: z.array(review) }).nullable(),
    revisions: z.array(
        z.object({
            approval_id: z.string(),
            round: z.number().int(),
            status: z.string(),
            reason_code: z.string().nullable(),
            note: z.string().nullable(),
            source: z.enum(["qa", "owner", "pending"]),
            created_at: z.string().nullable(),
            decided_at: z.string().nullable(),
        }),
    ),
});
export type QaRun = z.infer<typeof qaRun>;

export const qaSchema = z.object({ runs: z.array(qaRun), thresholds: z.record(z.string(), z.unknown()), check_keys: z.array(z.string()) });
export const fetchQa = () => api("/studio/qa", qaSchema);
