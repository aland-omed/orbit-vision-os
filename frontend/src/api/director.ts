import { z } from "zod";
import { api } from "./http";
import { roleStateSchema } from "./schemas";

// The Director chat and approvals (docs/API-CONTRACTS.md section A, docs/PROTOCOLS.md sections 7
// and 10). Card schemas mirror Laravel's DirectorCardSchema: no extra keys, bounded strings and
// lists, so a card this build does not understand is reported, never half-rendered.

const uuid = z
    .string()
    .regex(/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/);
const key = z.string().regex(/^[a-z][a-z0-9_]{0,63}$/);
const text = (max: number) => z.string().min(1).max(max);
const count = z.number().int().min(0);
const timestamp = z
    .string()
    .min(20)
    .max(40)
    .regex(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?Z$/);

export const REASON_CODES = [
    "off_brief",
    "wrong_angle",
    "factually_wrong",
    "weak_evidence",
    "off_brand",
    "wrong_timing",
    "cultural_fit",
    "not_needed",
    "other",
] as const;
export const reasonCodeSchema = z.enum(REASON_CODES);
export type ReasonCode = z.infer<typeof reasonCodeSchema>;

export const DECISIONS = ["approve", "reject", "revise"] as const;
export const decisionSchema = z.enum(DECISIONS);
export type Decision = z.infer<typeof decisionSchema>;

export const SYSTEM_CODES = [
    "director_not_connected",
    "agent_unreachable",
    "agent_busy",
    "turn_failed",
    "interrupted",
    "deadline_passed",
    "ai_paused",
    "agency_budget",
    "billing_disabled",
] as const;
export type SystemCode = (typeof SYSTEM_CODES)[number];

const cardBase = {
    card_id: uuid,
    turn_id: uuid,
    created_at: timestamp,
    source: z.strictObject({ tool: text(64) }),
};

export const statusCardSchema = z.strictObject({
    ...cardBase,
    type: z.literal("status"),
    roles: z
        .array(
            z.strictObject({
                key,
                name: text(200),
                department: text(200),
                state: roleStateSchema,
                active_steps: count,
            }),
        )
        .max(20),
    runs_active: count,
    approvals_waiting: count,
    ai_paused: z.boolean(),
    last_seq: count,
});

export const RUN_STATUSES = [
    "queued",
    "running",
    "blocked",
    "awaiting_approval",
    "completed",
    "cancelled",
] as const;
export const STEP_STATUSES = [
    "pending",
    "queued",
    "running",
    "blocked",
    "completed",
    "failed",
    "interrupted",
    "cancelled",
] as const;

export const runCardSchema = z.strictObject({
    ...cardBase,
    type: z.literal("run"),
    action: z.enum(["read", "created", "stopped"]),
    run: z.strictObject({
        id: uuid,
        client_id: uuid.nullable(),
        client_name: text(200).nullable(),
        definition_key: key,
        status: z.enum(RUN_STATUSES),
        outcome: z.enum(["approved", "rejected"]).nullable(),
        created_at: timestamp.nullable(),
        steps: z
            .array(
                z.strictObject({
                    id: uuid,
                    key,
                    role_key: key,
                    status: z.enum(STEP_STATUSES),
                    attempt: z.number().int().min(1),
                    awaiting_approval_kind: key.nullable(),
                }),
            )
            .max(50),
    }),
});

export const APPROVAL_STATUSES = [
    "pending",
    "approved",
    "rejected",
    "revise_requested",
    "cancelled",
] as const;
export type ApprovalStatus = (typeof APPROVAL_STATUSES)[number];

export const approvalCardSchema = z.strictObject({
    ...cardBase,
    type: z.literal("approval"),
    approval: z.strictObject({
        id: uuid,
        kind: key,
        status: z.enum(APPROVAL_STATUSES),
        run_id: uuid,
        step_id: uuid,
        step_key: key,
        role_key: key,
        client_id: uuid.nullable(),
        client_name: text(200).nullable(),
        round: count,
        summary: text(500).nullable(),
        created_at: timestamp.nullable(),
    }),
    actions: z
        .array(decisionSchema)
        .max(3)
        .refine((a) => new Set(a).size === a.length, "actions must be unique"),
    reason_codes: z.array(reasonCodeSchema).max(20),
    /** Concept approvals only: the concepts and what the platform measured (p2.creative_roles). */
    concepts: z
        .strictObject({
            artifact_id: uuid,
            version: z.number().int().min(1),
            items: z
                .array(
                    z.strictObject({
                        id: text(40),
                        title: text(200),
                        hook: text(300).nullable(),
                        similarity: z.number().min(-1).max(1).nullable(),
                        flagged: z.boolean(),
                    }),
                )
                .max(5),
            originality: z.strictObject({
                status: z.enum(["scored", "not_available"]),
                reason: text(300).nullable(),
                window_days: count,
                compared_against: count,
            }),
        })
        .nullable(),
    /**
     * Graphic approvals only (p3.studio_ui): sizes, thumbnails by asset id and QA status. Optional so a card stored before
     * this field existed still parses; Laravel always sends it (null for other kinds).
     */
    design: z
        .strictObject({
            artifact_id: uuid,
            kind: z.enum(["graphic", "carousel"]),
            version: z.number().int().min(1),
            title: text(200),
            caption: text(500).nullable(),
            slides: z
                .array(
                    z.strictObject({
                        artifact_id: uuid,
                        title: text(200),
                        version: z.number().int().min(1),
                        template_key: text(100),
                        locales: z.array(z.enum(["ckb", "ar", "en"])).max(3),
                        qa: z.strictObject({
                            status: z.enum(["pass", "fail", "not_run"]),
                            failed: z.array(key).max(7),
                        }),
                        sizes: z
                            .array(
                                z.strictObject({
                                    locale: z.enum(["ckb", "ar", "en"]),
                                    size: text(20),
                                    asset_id: uuid,
                                    width_px: z.number().int().min(1),
                                    height_px: z.number().int().min(1),
                                }),
                            )
                            .max(24),
                    }),
                )
                .max(12),
        })
        .nullish(),
});
export type ConceptsPreview = NonNullable<
    z.infer<typeof approvalCardSchema>["concepts"]
>;
export type DesignPreview = NonNullable<
    z.infer<typeof approvalCardSchema>["design"]
>;

export const SOURCE_KINDS = [
    "client_profile",
    "fact",
    "source",
    "run",
    "step",
    "approval",
    "event",
    "url",
] as const;

export const sourcesCardSchema = z.strictObject({
    ...cardBase,
    type: z.literal("sources"),
    refs: z
        .array(
            z.strictObject({
                kind: z.enum(SOURCE_KINDS),
                ref: text(500),
                label: text(200),
                fetched_at: timestamp.nullable(),
            }),
        )
        .max(20),
    stub: z.boolean(),
    note: text(500).nullable(),
});

export const alertsCardSchema = z.strictObject({
    ...cardBase,
    type: z.literal("alerts"),
    alerts: z
        .array(
            z.strictObject({
                kind: z.literal("blocker"),
                id: uuid,
                reason_code: key,
                run_id: uuid,
                step_id: uuid,
                role_key: key,
                client_id: uuid.nullable(),
                summary: text(500),
                created_at: timestamp.nullable(),
            }),
        )
        .max(50),
    note: text(500).nullable(),
});

export const systemCardSchema = z.strictObject({
    ...cardBase,
    type: z.literal("system"),
    code: z.enum(SYSTEM_CODES),
    message: text(500),
    test_mode: z.boolean(),
});

export const cardSchema = z.discriminatedUnion("type", [
    statusCardSchema,
    runCardSchema,
    approvalCardSchema,
    sourcesCardSchema,
    alertsCardSchema,
    systemCardSchema,
]);
export type Card = z.infer<typeof cardSchema>;
export type StatusCard = z.infer<typeof statusCardSchema>;
export type RunCard = z.infer<typeof runCardSchema>;
export type ApprovalCard = z.infer<typeof approvalCardSchema>;
export type SourcesCard = z.infer<typeof sourcesCardSchema>;
export type AlertsCard = z.infer<typeof alertsCardSchema>;
export type SystemCard = z.infer<typeof systemCardSchema>;

/** A stored card that failed its schema: kept as a labelled gap, never rendered from guesses. */
export interface UnreadableCard {
    type: "unreadable";
    card_id: string | null;
}

/** Parses one card; a card that does not match is reported, the rest of the turn still renders. */
export function parseCard(raw: unknown): Card | UnreadableCard {
    const parsed = cardSchema.safeParse(raw);
    if (parsed.success) return parsed.data;
    const id =
        typeof raw === "object" &&
        raw !== null &&
        "card_id" in raw &&
        typeof raw.card_id === "string"
            ? raw.card_id
            : null;
    return { type: "unreadable", card_id: id };
}

export const TURN_STATUSES = [
    "starting",
    "running",
    "completed",
    "interrupted",
    "failed",
    "test_mode",
    "unavailable",
] as const;
export const turnStatusSchema = z.enum(TURN_STATUSES);
export type TurnStatus = z.infer<typeof turnStatusSchema>;
export const OPEN_TURN: ReadonlySet<TurnStatus> = new Set([
    "starting",
    "running",
]);

export const ATTACHMENT_TYPES = ["client", "run", "step", "approval"] as const;
export const attachmentSchema = z.strictObject({
    type: z.enum(ATTACHMENT_TYPES),
    id: z.string(),
});
export type Attachment = z.infer<typeof attachmentSchema>;

const turnErrorSchema = z.object({ code: z.string(), message: z.string() });

export const turnSchema = z.object({
    accounting_status: z.enum(["unknown", "estimated", "confirmed", "reconciliation_pending", "not_billable", "not_incurred"]).default("unknown"),
    id: z.string(),
    status: turnStatusSchema,
    text: z.string(),
    attachments: z.preprocess((v) => v ?? [], z.array(attachmentSchema)),
    reply_text: z.preprocess((v) => v ?? "", z.string()),
    /** Parsed one by one in the reducer, so one bad card does not hide the turn. */
    cards: z.preprocess((v) => v ?? [], z.array(z.unknown())),
    error: turnErrorSchema.nullable(),
    created_at: z.string().nullable(),
    finished_at: z.string().nullable(),
    /** Not in the contract yet; when Laravel adds it, live deltas are merged by it exactly. */
    last_delta_seq: z.number().int().min(0).optional(),
});
export type Turn = z.infer<typeof turnSchema>;

export const turnsSchema = z.object({ turns: z.array(turnSchema) });
export const turnResponseSchema = z.object({ turn: turnSchema });

/** `director.delta` on `private-director.{user_id}` (docs/PROTOCOLS.md section 10). */
export const deltaSchema = z.discriminatedUnion("type", [
    z.object({
        turn_id: z.string(),
        seq: z.number().int().positive(),
        type: z.literal("text"),
        text: z.string(),
        part: z.number().int().min(0).optional(),
    }),
    z.object({
        turn_id: z.string(),
        seq: z.number().int().positive().nullable(),
        type: z.literal("card"),
        card: z.unknown().nullable(),
        card_omitted: z.boolean().optional(),
        card_id: z.string().nullable().optional(),
    }),
    z.object({
        turn_id: z.string(),
        seq: z.null().optional(),
        type: z.literal("status"),
        status: turnStatusSchema,
        error: turnErrorSchema.nullable().optional(),
    }),
]);
export type Delta = z.infer<typeof deltaSchema>;

export const TEXT_MAX = 4000;
export const ATTACHMENTS_MAX = 5;
export const NOTE_MAX = 2000;

export const fetchTurns = (limit = 20) =>
    api("/director/turns", turnsSchema, { query: { limit } });

export function startTurn(
    body: { text: string; attachments: Attachment[] },
    idempotencyKey: string,
) {
    return api("/director/turns", turnResponseSchema, {
        method: "POST",
        body,
        idempotencyKey,
    });
}

export const interruptSchema = z.object({
    turn_id: z.string().nullable(),
    status: z.string().nullable(),
    changed: z.boolean(),
});

export function interruptTurn(turnId: string, idempotencyKey: string) {
    return api("/director/interrupt", interruptSchema, {
        method: "POST",
        body: { turn_id: turnId },
        idempotencyKey,
    });
}

export const decisionResultSchema = z.object({
    approval_id: z.string(),
    status: z.enum(["approved", "rejected", "revise_requested"]),
    run_id: z.string(),
    run_status: z.string(),
    run_outcome: z.string().nullable(),
    next_step_id: z.string().nullable(),
});
export type DecisionResult = z.infer<typeof decisionResultSchema>;

export interface DecisionBody {
    approval_id: string;
    decision: Decision;
    note: string | null;
    reason_code: ReasonCode | null;
}

export function decideApproval(body: DecisionBody, idempotencyKey: string) {
    return api("/approvals", decisionResultSchema, {
        method: "POST",
        body,
        idempotencyKey,
    });
}

/** `pending_approvals` of the office snapshot (p1.approval). */
export const pendingApprovalSchema = z.object({
    id: z.string(),
    kind: z.string(),
    run_id: z.string().nullable(),
    step_id: z.string().nullable(),
    role_key: z.string().nullable(),
    client_id: z.string().nullable(),
    created_at: z.string().nullable(),
});
export type PendingApproval = z.infer<typeof pendingApprovalSchema>;

/** Who may decide an approval of a kind (app/Modules/Approvals/Domain/ApprovalPermissions.php). */
export function decidePermission(
    kind: string,
): "approve-creative" | "approve-publish-ads" {
    return kind === "publish" || kind === "ad_change"
        ? "approve-publish-ads"
        : "approve-creative";
}
