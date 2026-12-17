import type { EventRow, SnapshotRole } from "../api/schemas";
import type { OfficeSnapshot } from "./officeReducer";

/**
 * Fixture data for the dev-only office preview and tests: the twelve roles of config/orbit.php
 * and a scripted W2 (occasion brief) event sequence shaped like persisted `events` rows. It is
 * never used by the app itself, which reads the snapshot and events from the API.
 */
export const FIXTURE_ROLES: SnapshotRole[] = [
    ["director", "Agency Director", "Management"],
    ["account_lead", "Account Lead", "Management"],
    ["researcher", "Researcher", "Research & Strategy"],
    ["strategist", "Strategist", "Research & Strategy"],
    ["creative_director", "Creative Director", "Creative"],
    ["writer", "Writer", "Creative"],
    ["localizer", "Localizer", "Creative"],
    ["designer", "Graphic Designer", "Creative"],
    ["reviewer", "Quality Reviewer", "Creative"],
    ["producer", "Producer", "Production"],
    ["ads_analyst", "Ads & Analytics", "Advertising & Analytics"],
    ["template_studio", "Template Studio", "Creative"],
].map(([key, name, department]) => ({
    key: key as string,
    name: name as string,
    department: department as string,
    state: "idle",
    active_steps: 0,
    since_seq: null,
}));

export const FIXTURE_RUN = "01a1fixt-0000-7000-8000-00000000run1";
const STEPS: Record<string, string> = {
    researcher: "01a1fixt-0000-7000-8000-0000000step1",
    strategist: "01a1fixt-0000-7000-8000-0000000step2",
    designer: "01a1fixt-0000-7000-8000-0000000step3",
    writer: "01a1fixt-0000-7000-8000-0000000step4",
    reviewer: "01a1fixt-0000-7000-8000-0000000step5",
};

export function fixtureSnapshot(lastSeq = 100): OfficeSnapshot {
    return {
        roles: FIXTURE_ROLES,
        active_runs: [],
        pending_approvals: [],
        last_seq: lastSeq,
    };
}

function row(
    seq: number,
    type: string,
    role: string | null,
    summary: string,
    payload: Record<string, unknown> = {},
    actor = "system",
): EventRow {
    const stepId = role ? (STEPS[role] ?? null) : null;
    return {
        seq,
        id: `01a1fixt-0000-7000-8000-${String(seq).padStart(12, "0")}`,
        type,
        occurred_at: new Date(
            Date.UTC(2026, 10, 2, 8, 0, seq - 100),
        ).toISOString(),
        run_id: FIXTURE_RUN,
        step_id: stepId,
        role_key: role,
        client_id: "01a1fixt-0000-7000-8000-00000client1",
        actor,
        summary,
        payload,
        source: type === "tool.invoked" ? "agent_sdk_hook" : "laravel",
    };
}

/** A W2 story: research, handoff to strategy, a blocked design step, approval, completion. */
export const FIXTURE_EVENTS: EventRow[] = [
    row(101, "run.created", null, "Run started: occasion_brief", {
        workflow: "occasion_brief",
        trigger: "director",
    }),
    row(102, "step.queued", "researcher", "Research queued", {
        role: "researcher",
        step: "research",
    }),
    row(103, "step.started", "researcher", "Research started", {
        session_id: "sess-fixture-1",
        model: "claude-sonnet-5-5",
    }),
    row(
        104,
        "tool.invoked",
        "researcher",
        "Read the context pack",
        { tool: "mcp__orbit__context_read", ok: true, duration_ms: 41 },
        "role:researcher",
    ),
    row(
        105,
        "tool.invoked",
        "researcher",
        "Searched the web",
        { tool: "mcp__orbit__web_search", ok: true, duration_ms: 812 },
        "role:researcher",
    ),
    row(106, "step.queued", "designer", "Mood board queued", {
        role: "designer",
        step: "moodboard",
    }),
    row(107, "step.blocked", "designer", "Mood board blocked: budget", {
        reason_code: "budget",
        blocker_id: "blk-1",
    }),
    row(108, "step.completed", "researcher", "Research completed", {
        cost: "0.412000",
        turns: 9,
    }),
    row(109, "step.queued", "strategist", "Strategy queued", {
        role: "strategist",
        step: "strategy",
    }),
    row(
        110,
        "handoff.created",
        null,
        "Research handed five occasions to Strategy",
        {
            from_step_id: STEPS.researcher,
            to_step_id: STEPS.strategist,
            summary: "Five occasions with sources",
        },
    ),
    row(111, "step.started", "strategist", "Strategy started", {
        session_id: "sess-fixture-2",
        model: "claude-opus-5-5",
    }),
    row(
        112,
        "tool.invoked",
        "strategist",
        "Read the research artifact",
        { tool: "mcp__orbit__artifact_read", ok: true, duration_ms: 23 },
        "role:strategist",
    ),
    row(
        113,
        "approval.requested",
        "strategist",
        "Strategy plan needs approval",
        {
            approval_id: "ap-fixture-1",
            kind: "plan",
            subject_type: "artifact",
            subject_id: "art-1",
        },
    ),
    row(
        114,
        "approval.recorded",
        "strategist",
        "Plan approved",
        { approval_id: "ap-fixture-1", decision: "approved", user: 1 },
        "user:1",
    ),
    row(115, "step.completed", "strategist", "Strategy completed", {
        cost: "0.903000",
        turns: 6,
    }),
    row(116, "run.completed", null, "Run completed: occasion_brief", {}),
];

/**
 * The Phase 5 story: a writer's step with an artifact and a subagent, a review at the review
 * table, a consultation, a blocked designer sent to the Director's office, a brief to the
 * videographer and a celebrated completion. `assignment.*` is reserved in docs/PROTOCOLS.md (no
 * module records human assignments yet), so this part exists only here and in tests. Start from
 * `fixtureSnapshot(200)`.
 */
export const FIXTURE_EVENTS_P5: EventRow[] = [
    row(201, "step.started", "writer", "Draft started", { model: "claude-sonnet-5-5" }),
    row(202, "artifact.created", "writer", "Draft v1 written", {
        artifact_id: "art-p5-1",
        kind: "script",
        version: 1,
    }),
    row(203, "subagent.started", "writer", "Fact checker started", {
        name: "fact-checker",
        agent_id: "sub-1",
    }, "role:writer"),
    row(204, "review.requested", "reviewer", "Review requested for the draft", {
        review_id: "rv-p5-1",
        maker_role: "writer",
        reviewer_role: "reviewer",
    }),
    row(205, "consultation.requested", "writer", "Writer asked the Strategist", {
        consultation_id: "co-p5-1",
        from_role: "writer",
        to_role: "strategist",
        asking_step_id: STEPS.writer,
    }),
    row(206, "consultation.answered", "strategist", "Strategist answered", {
        consultation_id: "co-p5-1",
        from_role: "writer",
        to_role: "strategist",
        confidence: "high",
    }),
    row(207, "review.completed", "reviewer", "Review completed: pass", {
        review_id: "rv-p5-1",
        verdict: "pass",
        findings: 0,
    }),
    row(208, "step.started", "designer", "Layout started", {}),
    row(209, "step.blocked", "designer", "Layout blocked: budget", {
        reason_code: "budget",
    }),
    row(210, "assignment.created", "producer", "Brief sent to the videographer", {
        assignment_id: "as-p5-1",
        human_role: "videographer",
    }),
    row(211, "subagent.completed", "writer", "Fact checker finished", {
        name: "fact-checker",
        agent_id: "sub-1",
    }, "role:writer"),
    row(212, "step.completed", "writer", "Draft completed", { cost: "0.31", turns: 5 }),
    row(213, "assignment.completed", "producer", "Footage delivered", {
        assignment_id: "as-p5-1",
        human_role: "videographer",
    }),
    row(214, "run.completed", null, "Run completed", { outcome: "approved" }),
];
