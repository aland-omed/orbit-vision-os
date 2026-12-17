// Director fixtures shaped exactly like Laravel's stored cards and turns (DirectorCardSchema,
// DirectorTurn::present). Used by unit tests only; nothing here reaches the running app.

export const TURN_ID = "d1000000-0000-4000-8000-000000000001";
export const TURN_ID_2 = "d1000000-0000-4000-8000-000000000002";
export const RUN_ID = "7a000000-0000-4000-8000-0000000000b1";
export const STEP_ID = "5e000000-0000-4000-8000-0000000000a1";
export const APPROVAL_ID = "a9000000-0000-4000-8000-0000000000c1";
export const CLIENT_ID = "c0000000-0000-4000-8000-000000000001";
const AT = "2026-11-02T07:05:00.000000Z";

let n = 0;
function cardId(): string {
    n += 1;
    return `ca000000-0000-4000-8000-${String(n).padStart(12, "0")}`;
}

const base = (type: string, tool: string, turnId = TURN_ID) => ({
    card_id: cardId(),
    type,
    turn_id: turnId,
    created_at: AT,
    source: { tool },
});

export function statusCard(turnId = TURN_ID) {
    return {
        ...base("status", "graph_read_roles", turnId),
        roles: [
            {
                key: "researcher",
                name: "Researcher",
                department: "Research & Strategy",
                state: "working",
                active_steps: 1,
            },
            {
                key: "strategist",
                name: "Strategist",
                department: "Research & Strategy",
                state: "idle",
                active_steps: 0,
            },
        ],
        runs_active: 1,
        approvals_waiting: 1,
        ai_paused: false,
        last_seq: 42,
    };
}

export function runCard(turnId = TURN_ID) {
    return {
        ...base("run", "run_create", turnId),
        action: "created",
        run: {
            id: RUN_ID,
            client_id: CLIENT_ID,
            client_name: "Zagros Coffee",
            definition_key: "occasion_brief",
            status: "queued",
            outcome: null,
            created_at: AT,
            steps: [
                {
                    id: STEP_ID,
                    key: "research",
                    role_key: "researcher",
                    status: "queued",
                    attempt: 1,
                    awaiting_approval_kind: null,
                },
            ],
        },
    };
}

export function approvalCard(
    turnId = TURN_ID,
    actions = ["approve", "reject", "revise"],
) {
    return {
        ...base("approval", "approval_request", turnId),
        approval: {
            id: APPROVAL_ID,
            kind: "brief",
            status: "pending",
            run_id: RUN_ID,
            step_id: STEP_ID,
            step_key: "strategy",
            role_key: "strategist",
            client_id: CLIENT_ID,
            client_name: "Zagros Coffee",
            round: 0,
            summary: "Newroz brief: three angles, sources attached.",
            created_at: AT,
        },
        actions,
        reason_codes: [
            "off_brief",
            "wrong_angle",
            "factually_wrong",
            "weak_evidence",
            "off_brand",
            "wrong_timing",
            "cultural_fit",
            "not_needed",
            "other",
        ],
        concepts: null,
        design: null,
    };
}

export const GRAPHIC_ID = "9a000000-0000-4000-8000-0000000000d1";
export const SLIDE_ID = "9a000000-0000-4000-8000-0000000000d2";
export const ASSET_IDS = [1, 2, 3].map((n) => `9a000000-0000-4000-8000-00000000010${n}`);

/** A graphic approval with its design preview: two languages at 1080x1350, one at 1080x1080, QA failed on the logo. */
export function designApprovalCard(
    qa: { status: string; failed: string[] } = { status: "pass", failed: [] },
    turnId = TURN_ID,
) {
    const card = approvalCard(turnId) as Record<string, unknown>;
    return {
        ...card,
        card_id: cardId(),
        approval: { ...(card["approval"] as object), kind: "graphic", step_key: "finalize", role_key: "designer", summary: "Lunch post, two languages." },
        design: {
            artifact_id: GRAPHIC_ID,
            kind: "graphic",
            version: 2,
            title: "Lunch offer",
            caption: "Lunch is served",
            slides: [
                {
                    artifact_id: SLIDE_ID,
                    title: "Lunch offer post",
                    version: 1,
                    template_key: "feed_post_v1",
                    locales: ["ckb", "en"],
                    qa,
                    sizes: [
                        { locale: "ckb", size: "1080x1350", asset_id: ASSET_IDS[0], width_px: 1080, height_px: 1350 },
                        { locale: "en", size: "1080x1350", asset_id: ASSET_IDS[1], width_px: 1080, height_px: 1350 },
                        { locale: "en", size: "1080x1080", asset_id: ASSET_IDS[2], width_px: 1080, height_px: 1080 },
                    ],
                },
            ],
        },
    };
}

export function sourcesCard(turnId = TURN_ID) {
    return {
        ...base("sources", "knowledge_search", turnId),
        refs: [
            {
                kind: "client_profile",
                ref: CLIENT_ID,
                label: "Zagros Coffee profile",
                fetched_at: null,
            },
            {
                kind: "url",
                ref: "https://example.org/newroz",
                label: "Newroz dates",
                fetched_at: AT,
            },
            {
                kind: "url",
                ref: "javascript:alert(1)",
                label: "Not a link",
                fetched_at: null,
            },
        ],
        stub: true,
        note: null,
    };
}

export function alertsCard(turnId = TURN_ID) {
    return {
        ...base("alerts", "alert_list", turnId),
        alerts: [
            {
                kind: "blocker",
                id: "b1000000-0000-4000-8000-000000000001",
                reason_code: "budget",
                run_id: RUN_ID,
                step_id: STEP_ID,
                role_key: "researcher",
                client_id: CLIENT_ID,
                summary: "The step does not fit the remaining budget.",
                created_at: AT,
            },
        ],
        note: null,
    };
}

export const NOT_CONNECTED =
    "The Director is not connected: the agent service has no Anthropic API key, so this message was not sent to a model. Test mode; nothing was answered.";

export function systemCard(
    code = "director_not_connected",
    testMode = true,
    turnId = TURN_ID,
    message = NOT_CONNECTED,
) {
    return {
        ...base("system", "laravel", turnId),
        code,
        message,
        test_mode: testMode,
    };
}

export function turn(overrides: Record<string, unknown> = {}) {
    return {
        id: TURN_ID,
        status: "completed",
        text: "What is everyone working on?",
        attachments: [],
        reply_text: "",
        cards: [],
        error: null,
        created_at: "2026-11-02T07:00:00.000000Z",
        finished_at: "2026-11-02T07:00:05.000000Z",
        ...overrides,
    };
}
