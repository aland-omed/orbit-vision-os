import { describe, expect, it } from "vitest";
import type { ActiveRun, EventRow, SnapshotRole } from "../api/schemas";
import { thumbOf } from "./art";
import {
    initialOfficeState,
    type OfficeAction,
    officeReducer,
    type OfficeSnapshot,
    type OfficeState,
} from "./officeReducer";

/**
 * p5.movement and p5.flow_replay reducer behavior with event sequences: review table, the
 * Director's office, the owner's desk, consultation lines, human briefs, celebration, subagent
 * markers and artifact thumbnails. Every movement exists only because a persisted event queued it,
 * and only for a live event; history applies the final positions silently.
 */

const RUN = "run-1";
const MAKER_STEP = "step-writer";
const REVIEW_STEP = "step-reviewer";
const DESIGN_STEP = "step-designer";
const ROLE_OF: Record<string, string> = {
    [MAKER_STEP]: "writer",
    [REVIEW_STEP]: "reviewer",
    [DESIGN_STEP]: "designer",
};
const DEPT: Record<string, string> = {
    director: "Management",
    producer: "Production",
};

const roleKeys = [
    "director",
    "writer",
    "designer",
    "reviewer",
    "producer",
    "strategist",
];

function role(key: string): SnapshotRole {
    return {
        key,
        name: key,
        department: DEPT[key] ?? "Creative",
        state: "idle",
        active_steps: 0,
        since_seq: null,
    };
}
const run = (id: string): ActiveRun => ({
    id,
    client_id: "client-1",
    definition_key: "occasion_brief",
    status: "running",
    created_at: "2026-11-02T08:00:00Z",
    working_steps: 0,
    current_step: null,
});
const snapshot = (over: Partial<OfficeSnapshot> = {}): OfficeSnapshot => ({
    roles: roleKeys.map(role),
    active_runs: [run(RUN)],
    pending_approvals: [],
    last_seq: 10,
    ...over,
});

function ev(seq: number, type: string, over: Partial<EventRow> = {}): EventRow {
    const stepId = over.step_id === undefined ? MAKER_STEP : over.step_id;
    return {
        seq,
        id: `00000000-0000-7000-8000-${String(seq).padStart(12, "0")}`,
        type,
        occurred_at: `2026-11-02T08:00:${String(seq % 60).padStart(2, "0")}Z`,
        run_id: RUN,
        step_id: stepId,
        role_key: stepId ? (ROLE_OF[stepId] ?? null) : null,
        client_id: "client-1",
        actor: "system",
        summary: type,
        payload: {},
        source: "laravel",
        ...over,
    };
}
const live = (row: EventRow): OfficeAction => ({
    type: "event",
    row,
    animate: true,
});
const hist = (row: EventRow): OfficeAction => ({ type: "event", row });
const play = (s: OfficeState, ...a: OfficeAction[]) =>
    a.reduce(officeReducer, s);
const base = (over: Partial<OfficeSnapshot> = {}) =>
    officeReducer(initialOfficeState, {
        type: "snapshot",
        snapshot: snapshot(over),
    });
const ids = (s: OfficeState) => s.transitions.map((t) => t.id);
const anchorOf = (s: OfficeState, key: string) => s.figures[key]?.anchor;

describe("review.requested walks maker and reviewer to the review table", () => {
    const requested = (seq: number) =>
        ev(seq, "review.requested", {
            step_id: MAKER_STEP,
            payload: {
                review_id: "rv-1",
                maker_role: "writer",
                reviewer_role: "reviewer",
            },
        });

    it("queues one walk with both movers and puts them on their anchors", () => {
        const s = play(base(), live(requested(11)));
        expect(ids(s)).toEqual(["walk:11"]);
        const walk = s.transitions[0];
        expect(walk?.kind).toBe("walk");
        if (walk?.kind !== "walk") throw new Error("not a walk");
        // The reviewer sits at the review table already, so only the writer has to walk.
        expect(walk.moves).toEqual([
            { role: "writer", from: "seat:writer", to: "review:0" },
        ]);
        expect(anchorOf(s, "writer")).toBe("review:0");
        expect(anchorOf(s, "reviewer")).toBe("seat:reviewer");
        expect(s.figures.writer?.reviewing).toBe(true);
        expect(s.figures.reviewer?.reviewing).toBe(true);
        expect(s.announcement?.kind).toBe("review_requested");
    });

    it("walks a reviewer who sits elsewhere, and walks both back on review.completed", () => {
        let s = play(
            base(),
            live(
                ev(11, "review.requested", {
                    step_id: DESIGN_STEP,
                    payload: {
                        review_id: "rv-2",
                        maker_role: "writer",
                        reviewer_role: "designer",
                    },
                }),
            ),
        );
        expect(anchorOf(s, "writer")).toBe("review:0");
        expect(anchorOf(s, "designer")).toBe("review:1");
        s = play(
            s,
            live(
                ev(12, "review.completed", {
                    step_id: DESIGN_STEP,
                    payload: { review_id: "rv-2", verdict: "pass" },
                }),
            ),
        );
        const back = s.transitions.find((t) => t.id === "walk:12");
        expect(
            back?.kind === "walk" && back.moves.map((m) => m.to).sort(),
        ).toEqual(["seat:designer", "seat:writer"]);
        expect(anchorOf(s, "writer")).toBe("seat:writer");
        expect(s.figures.writer?.reviewing).toBe(false);
    });

    it("a late request after its completion stays closed", () => {
        const s = play(
            base(),
            hist(
                ev(13, "review.completed", { payload: { review_id: "rv-1" } }),
            ),
            hist(requested(12)),
        );
        expect(Object.keys(s.reviews)).toEqual([]);
        expect(anchorOf(s, "writer")).toBe("seat:writer");
    });

    it("history and the mount snapshot never animate", () => {
        const s = play(base(), hist(requested(11)));
        expect(ids(s)).toEqual([]);
        expect(anchorOf(s, "writer")).toBe("review:0");
        // A live event at or below the mount snapshot does not animate either.
        const old = play(base(), live(requested(9)));
        expect(ids(old)).toEqual([]);
    });

    it("ends with the run: the review closes and the figures sit down", () => {
        const s = play(
            base(),
            hist(requested(11)),
            live(ev(12, "run.cancelled", { step_id: null })),
        );
        expect(Object.keys(s.reviews)).toEqual([]);
        expect(anchorOf(s, "writer")).toBe("seat:writer");
        expect(ids(s)).toEqual(["walk:12"]);
    });
});

describe("step.blocked walks the role to the Director's office", () => {
    const started = ev(11, "step.started");
    const blocked = (reason: string) =>
        ev(12, "step.blocked", { payload: { reason_code: reason } });

    it("walks there while blocked and back when it resumes", () => {
        let s = play(base(), live(started), live(blocked("budget")));
        expect(ids(s)).toEqual(["walk:12"]);
        expect(anchorOf(s, "writer")).toBe("director:0");
        s = play(s, live(ev(13, "step.started")));
        expect(anchorOf(s, "writer")).toBe("seat:writer");
        expect(ids(s)).toContain("walk:13");
    });

    it("a pause is not an error: the role stays at its desk", () => {
        const s = play(base(), live(started), live(blocked("paused")));
        expect(anchorOf(s, "writer")).toBe("seat:writer");
        expect(ids(s)).toEqual([]);
    });

    it("assigns distinct slots to several blocked roles", () => {
        const s = play(
            base(),
            live(
                ev(11, "step.blocked", {
                    step_id: MAKER_STEP,
                    payload: { reason_code: "human" },
                }),
            ),
            live(
                ev(12, "step.blocked", {
                    step_id: DESIGN_STEP,
                    payload: { reason_code: "human" },
                }),
            ),
        );
        const slots = [anchorOf(s, "writer"), anchorOf(s, "designer")];
        expect(new Set(slots).size).toBe(2);
        expect(slots.every((a) => a?.startsWith("director:"))).toBe(true);
    });

    it("the baseline snapshot puts an already blocked role there without a walk", () => {
        const roles = roleKeys
            .map(role)
            .map((r) =>
                r.key === "writer"
                    ? { ...r, state: "blocked" as const, active_steps: 1 }
                    : r,
            );
        const s = base({ roles });
        expect(anchorOf(s, "writer")).toBe("director:0");
        expect(ids(s)).toEqual([]);
    });
});

describe("approval.requested lights the owner's desk", () => {
    it("queues a dossier to the owner's desk and the badge count lights it", () => {
        const s = play(
            base(),
            live(
                ev(11, "approval.requested", {
                    payload: { approval_id: "ap-1", kind: "concept" },
                }),
            ),
        );
        expect(ids(s)).toEqual(["approval:11"]);
        const t = s.transitions[0];
        expect(t?.kind === "approval" && t.fromRole).toBe("writer");
        expect(Object.keys(s.approvals)).toEqual(["approval:ap-1"]);
    });
});

describe("consultation.* draws a question line", () => {
    const asked = ev(11, "consultation.requested", {
        step_id: MAKER_STEP,
        payload: {
            consultation_id: "c-1",
            from_role: "writer",
            to_role: "strategist",
            asking_step_id: MAKER_STEP,
        },
    });
    it("queues the ask, keeps the line open and clears it on the answer", () => {
        let s = play(base(), live(asked));
        expect(ids(s)).toEqual(["consult:11"]);
        expect(
            Object.values(s.consultations).map((c) => [c.fromRole, c.toRole]),
        ).toEqual([["writer", "strategist"]]);
        s = play(
            s,
            live(
                ev(12, "consultation.answered", {
                    payload: {
                        consultation_id: "c-1",
                        from_role: "writer",
                        to_role: "strategist",
                    },
                }),
            ),
        );
        expect(s.consultations).toEqual({});
        const answer = s.transitions.find((t) => t.id === "consult:12");
        // The answer travels back: from the consulted role to the asker.
        expect(
            answer?.kind === "consult" && [
                answer.phase,
                answer.fromRole,
                answer.toRole,
            ],
        ).toEqual(["answer", "strategist", "writer"]);
        expect(s.links.find((l) => l.kind === "consultation")?.answered).toBe(
            true,
        );
    });
    it("an answer that arrives first keeps the consultation closed", () => {
        const s = play(
            base(),
            hist(
                ev(12, "consultation.answered", {
                    payload: {
                        consultation_id: "c-1",
                        from_role: "writer",
                        to_role: "strategist",
                    },
                }),
            ),
            hist(asked),
        );
        expect(s.consultations).toEqual({});
    });
});

describe("human assignments animate a brief to the production corner", () => {
    it("sends the brief from the producer and works the human until it completes", () => {
        let s = play(
            base(),
            live(
                ev(11, "assignment.created", {
                    step_id: null,
                    role_key: "producer",
                    payload: {
                        assignment_id: "as-1",
                        human_role: "videographer",
                    },
                }),
            ),
        );
        expect(ids(s)).toEqual(["brief:11"]);
        const t = s.transitions[0];
        expect(t?.kind === "brief" && [t.fromRole, t.human]).toEqual([
            "producer",
            "videographer",
        ]);
        expect(s.humans.videographer.state).toBe("working");
        expect(s.humans.editor.state).toBe("idle");
        s = play(
            s,
            live(
                ev(12, "assignment.completed", {
                    step_id: null,
                    payload: {
                        assignment_id: "as-1",
                        human_role: "videographer",
                    },
                }),
            ),
        );
        expect(s.humans.videographer.state).toBe("idle");
        const cel = s.transitions.find((x) => x.id === "celebrate:12");
        expect(cel?.kind === "celebrate" && cel.humans).toEqual([
            "videographer",
        ]);
    });
    it("ignores an assignment for a person who is not on the team", () => {
        const s = play(
            base(),
            live(
                ev(11, "assignment.created", {
                    step_id: null,
                    payload: { assignment_id: "as-2", human_role: "intern" },
                }),
            ),
        );
        expect(ids(s)).toEqual([]);
        expect(s.humans.videographer.state).toBe("idle");
    });
});

describe("run.completed celebrates the roles that did the work", () => {
    it("celebrates after an approved run and not after a rejection", () => {
        const steps = [
            live(ev(11, "step.started")),
            live(ev(12, "step.started", { step_id: DESIGN_STEP })),
        ];
        const ok = play(
            base(),
            ...steps,
            live(
                ev(13, "run.completed", {
                    step_id: null,
                    payload: { outcome: "approved" },
                }),
            ),
        );
        const cel = ok.transitions.find((t) => t.id === "celebrate:13");
        expect(cel?.kind === "celebrate" && cel.roles).toEqual([
            "designer",
            "writer",
        ]);
        const no = play(
            base(),
            ...steps,
            live(
                ev(13, "run.completed", {
                    step_id: null,
                    payload: { outcome: "rejected" },
                }),
            ),
        );
        expect(no.transitions.some((t) => t.kind === "celebrate")).toBe(false);
    });
    it("replayed history celebrates nothing", () => {
        const s = play(
            base(),
            hist(ev(11, "step.started")),
            hist(ev(13, "run.completed", { step_id: null, payload: {} })),
        );
        expect(s.transitions).toEqual([]);
    });
});

describe("subagent markers and artifact thumbnails", () => {
    it("counts running subagents per role by type and clears them on stop", () => {
        let s = play(
            base(),
            hist(ev(11, "step.started")),
            hist(
                ev(12, "subagent.started", {
                    payload: { name: "market-scanner", agent_id: "a1" },
                }),
            ),
            hist(
                ev(13, "subagent.started", {
                    payload: { name: "market-scanner", agent_id: "a2" },
                }),
            ),
            hist(
                ev(14, "subagent.started", {
                    payload: { name: "fact-checker", agent_id: "a3" },
                }),
            ),
        );
        expect(s.subagents.writer).toEqual({
            count: 3,
            names: [
                { name: "fact-checker", count: 1 },
                { name: "market-scanner", count: 2 },
            ],
        });
        s = play(
            s,
            hist(
                ev(15, "subagent.completed", {
                    payload: { name: "market-scanner", agent_id: "a1" },
                }),
            ),
        );
        expect(s.subagents.writer?.count).toBe(2);
        // The step ends: its subagents are gone even if no stop hook fired.
        s = play(s, hist(ev(16, "step.completed")));
        expect(s.subagents.writer).toBeUndefined();
    });

    it("shows the newest artifact of an open step on the desk, by kind", () => {
        let s = play(
            base(),
            hist(ev(11, "step.started")),
            hist(
                ev(12, "artifact.created", {
                    payload: {
                        artifact_id: "ar-1",
                        kind: "script",
                        version: 1,
                    },
                }),
            ),
        );
        expect(s.thumbs.writer?.kind).toBe("script");
        expect(thumbOf(s.thumbs.writer?.kind ?? null)).toBe("text");
        s = play(
            s,
            hist(
                ev(13, "artifact.versioned", {
                    payload: {
                        artifact_id: "ar-1",
                        kind: "script",
                        version: 2,
                    },
                }),
            ),
        );
        expect(s.thumbs.writer?.version).toBe(2);
        s = play(s, hist(ev(14, "step.completed")));
        expect(s.thumbs.writer).toBeUndefined();
    });

    it("keeps the thumbnail while a completed step owes an approval", () => {
        const s = play(
            base(),
            hist(ev(11, "step.started")),
            hist(
                ev(12, "artifact.created", {
                    payload: {
                        artifact_id: "ar-1",
                        kind: "graphic",
                        version: 1,
                    },
                }),
            ),
            hist(ev(13, "step.completed")),
            hist(
                ev(14, "step.awaiting_approval", {
                    payload: { kind: "graphic" },
                }),
            ),
        );
        expect(thumbOf(s.thumbs.writer?.kind ?? null)).toBe("image");
    });
});

describe("handoff and consultation links for the Flow view", () => {
    it("records handoffs by step for the dependency graph, even in history", () => {
        const s = play(
            base(),
            hist(ev(11, "step.started")),
            hist(
                ev(12, "handoff.created", {
                    step_id: null,
                    payload: {
                        from_step_id: MAKER_STEP,
                        to_step_id: REVIEW_STEP,
                    },
                }),
            ),
        );
        expect(s.links).toEqual([
            expect.objectContaining({
                kind: "handoff",
                fromStep: MAKER_STEP,
                toStep: REVIEW_STEP,
                fromRole: "writer",
            }),
        ]);
    });
});

describe("transitions stay bounded and idempotent", () => {
    it("applies a repeated event once", () => {
        const row = ev(11, "step.blocked", {
            payload: { reason_code: "human" },
        });
        const s = play(base(), live(row), live(row));
        expect(ids(s)).toEqual(["walk:11"]);
    });
});
