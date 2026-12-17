import { z } from "zod";
import { api } from "./http";

// Phase 6 pages (docs/API-CONTRACTS.md "Phase 6 integrations, publishing, metrics, ads, reports").
// Every shape is the stored row as Laravel returns it. `mode: "test"` and `recorded_fixture` are labels the
// pages must show; a test-mode result is never `published`, `applied` or live.

const mode = z.enum(["live", "test"]);
const nullableString = z.string().nullable();

export const PUBLICATION_STATUSES = [
    "pending_approval",
    "scheduled",
    "publishing",
    "published",
    "test_recorded",
    "failed",
    "blocked",
    "rejected",
    "cancelled",
] as const;

export const publicationSchema = z.object({
    id: z.string(),
    artifact_id: z.string(),
    platform: z.string(),
    format: z.string(),
    status: z.string(),
    mode,
    reason: nullableString,
    scheduled_for: z.string(),
    published_at: nullableString,
    external_post_id: nullableString,
    approval_id: nullableString,
    policy_id: nullableString,
    would_send: z.array(z.record(z.string(), z.unknown())).nullable(),
    last_error: nullableString,
});
export type PublicationRow = z.infer<typeof publicationSchema>;

const publicationsSchema = z.object({
    publications: z.array(publicationSchema),
});
export const fetchPublications = (clientId: string) =>
    api(`/clients/${clientId}/publications`, publicationsSchema).then(
        (r) => r.publications,
    );

const approvalDecisionSchema = z.object({
    approval: z.object({
        id: z.string(),
        kind: z.string(),
        subject_type: z.string(),
        subject_id: z.string(),
        status: z.enum(["pending", "approved", "rejected"]),
        decided_at: nullableString,
    }),
});
/** Decides a publish, ad change or report approval once. `idempotencyKey` is owned by the confirmation, so a retry repeats the same key. */
export const decideExternalApproval = (
    approvalId: string,
    decision: "approve" | "reject",
    note: string | null,
    idempotencyKey: string,
) =>
    api(`/approvals/external/${approvalId}`, approvalDecisionSchema, {
        method: "POST",
        body: { decision, ...(note ? { note } : {}) },
        idempotencyKey,
    });

// ---- ads ----------------------------------------------------------------------------------

const campaignSchema = z.object({
    id: z.string(),
    ad_account_id: z.string(),
    name: z.string(),
    status: z.string(),
    daily_budget: z.string(),
    metrics: z.record(z.string(), z.unknown()),
    source: z.string(),
    snapshot_at: z.string(),
});
export type Campaign = z.infer<typeof campaignSchema>;

const adChangeSchema = z.object({
    id: z.string(),
    campaign_id: z.string(),
    kind: z.string(),
    proposed: z.record(z.string(), z.unknown()),
    reason: z.string().nullable(),
    status: z.string(),
    approval_id: nullableString,
    rolls_back_id: nullableString,
    applied_at: nullableString,
    rollback: z.record(z.string(), z.unknown()).nullable(),
    apply_plan: z.array(z.record(z.string(), z.unknown())).nullable(),
    last_error: nullableString,
    mode: mode.nullable(),
});
export type AdChangeRow = z.infer<typeof adChangeSchema>;

const adsSchema = z.object({
    accounts: z.array(
        z.object({
            id: z.string(),
            platform: z.string(),
            name: z.string(),
            currency: z.string(),
            access_tier: z.string(),
            writes_enabled: z.boolean(),
        }),
    ),
    campaigns: z.array(campaignSchema),
    budgets: z.array(
        z.object({
            ad_account_id: z.string(),
            campaign_id: nullableString,
            ceiling_amount: z.string(),
            currency: z.string(),
        }),
    ),
    anomalies: z.array(z.record(z.string(), z.unknown())),
    changes: z.array(adChangeSchema),
    notice: nullableString,
});
export type AdsData = z.infer<typeof adsSchema>;
export const fetchAds = (clientId: string) =>
    api(`/clients/${clientId}/ads`, adsSchema);

const appliedSchema = z.object({
    change: adChangeSchema
        .partial()
        .extend({ id: z.string(), status: z.string() }),
});
export const applyAdChange = (
    clientId: string,
    changeId: string,
    idempotencyKey: string,
) =>
    api(`/clients/${clientId}/ads/changes/${changeId}/apply`, appliedSchema, {
        method: "POST",
        idempotencyKey,
    });

// ---- analytics ----------------------------------------------------------------------------

const analyticsSchema = z.object({
    series: z.array(
        z.object({
            publication_id: z.string(),
            platform: z.string(),
            format: z.string(),
            published_at: nullableString,
            window: z.string(),
            metric: z.string(),
            value: z.number(),
            source: z.string(),
            captured_at: z.string(),
        }),
    ),
    baselines: z.array(
        z.object({
            platform: z.string(),
            format: z.string(),
            metric: z.string(),
            window: z.string(),
            source: z.string(),
            sample_size: z.number(),
            mean: z.number(),
            stddev: z.number(),
            reliable: z.boolean(),
        }),
    ),
    anomalies: z.array(
        z.object({
            publication_id: z.string(),
            metric: z.string(),
            window: z.string(),
            value: z.number(),
            z_score: z.number(),
            direction: z.string(),
            sample_size: z.number(),
            source: z.string(),
        }),
    ),
    sources: z.record(z.string(), z.number()),
    notice: nullableString,
});
export type AnalyticsData = z.infer<typeof analyticsSchema>;
export const fetchAnalytics = (
    clientId: string,
    filters: { platform?: string; format?: string; metric?: string },
) => api(`/clients/${clientId}/analytics`, analyticsSchema, { query: filters });

// ---- reports ------------------------------------------------------------------------------

const reportSchema = z.object({
    id: z.string(),
    month: z.string(),
    status: z.string(),
    approval_id: nullableString,
    pack_path: nullableString,
    pack_hash: nullableString,
    generated_at: z.string(),
    snapshot: z.record(z.string(), z.unknown()).optional(),
    narrative: z
        .object({
            source: z.string(),
            sections: z.array(
                z.object({
                    key: z.string(),
                    text: z.string(),
                    confidence: z.string(),
                }),
            ),
        })
        .optional(),
    confidence_notes: z.array(z.string()).optional(),
    data_sources: z.record(z.string(), z.number()).optional(),
});
export type ReportRow = z.infer<typeof reportSchema>;

export const fetchReports = (clientId: string) =>
    api(
        `/clients/${clientId}/reports`,
        z.object({ reports: z.array(reportSchema) }),
    ).then((r) => r.reports);
export const fetchReport = (clientId: string, reportId: string) =>
    api(
        `/clients/${clientId}/reports/${reportId}`,
        z.object({ report: reportSchema }),
    ).then((r) => r.report);
const oneReport = z.object({ report: reportSchema });
export const buildReport = (clientId: string, month: string) =>
    api(`/clients/${clientId}/reports`, oneReport, {
        method: "POST",
        body: { month },
    }).then((r) => r.report);
export const submitReport = (
    clientId: string,
    reportId: string,
    idempotencyKey: string,
) =>
    api(`/clients/${clientId}/reports/${reportId}/submit`, oneReport, {
        method: "POST",
        idempotencyKey,
    }).then((r) => r.report);
export const exportReportPack = (
    clientId: string,
    reportId: string,
    idempotencyKey: string,
) =>
    api(`/clients/${clientId}/reports/${reportId}/pack`, oneReport, {
        method: "POST",
        idempotencyKey,
    }).then((r) => r.report);
