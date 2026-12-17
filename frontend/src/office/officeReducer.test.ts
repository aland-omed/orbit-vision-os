import { describe, expect, it } from "vitest";
import type { ActiveRun, EventRow, SnapshotRole } from "../api/schemas";
import {
    initialOfficeState,
    MAX_TRANSITIONS,
    type OfficeAction,
    officeReducer,
    type OfficeSnapshot,
    type OfficeState,
    pendingApprovalCount,
    runWorkingSteps,
    shortToolName,
} from "./officeReducer";

const RUN = "run-1";
const RESEARCH_STEP = "step-research";
const STRATEGY_STEP = "step-strategy";

function role(key: string, over: Partial<SnapshotRole> = {}): SnapshotRole {
    return {
        key,
        name: key,
        department: "Research & Strategy",
        state: "idle",
        active_steps: 0,
        since_seq: null,
        ...over,
    };
}

function run(id: string, over: Partial<ActiveRun> = {}): ActiveRun {
    return {
        id,
        client_id: "client-1",
        definition_key: "occasion_brief",
        status: "running",
        created_at: "2026-11-02T08:00:00Z",
        working_steps: 0,
        current_step: null,
        ...over,
    };
}

function snapshot(over: Partial<OfficeSnapshot> = {}): OfficeSnapshot {
    return {
        roles: [
            role("researcher"),
            role("strategist"),
            role("director", { department: "Management" }),
        ],
        active_runs: [],
        pending_approvals: [],
        last_seq: 10,
        ...over,
    };
}

const ROLE_OF: Record<string, string> = {
    [RESEARCH_STEP]: "researcher",
    [STRATEGY_STEP]: "strategist",
};

function ev(seq: number, type: string, over: Partial<EventRow> = {}): EventRow {
    const stepId =
        over.step_id === undefined
            ? type.startsWith("run.")
                ? null
                : RESEARCH_STEP
            : over.step_id;
    return {
        seq,
        id: `00000000-0000-7000-8000-${String(seq).padStart(12, "0")}`,
        type,
        occurred_at: "2026-11-02T08:00:00Z",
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

function play(state: OfficeState, ...actions: OfficeAction[]): OfficeState {
    return actions.reduce(officeReducer, state);
}

const live = (row: EventRow): OfficeAction => ({
    type: "event",
    row,
    animate: true,
});
const hist = (row: EventRow): OfficeAction => ({ type: "event", row });
const base = (over: Partial<OfficeSnapshot> = {}) =>
    officeReducer(initialOfficeState, {
        type: "snapshot",
        snapshot: snapshot(over),
    });
const stateOf = (s: OfficeState, key: string) =>
    s.roles.find((r) => r.key === key)?.state;
const roleOf = (s: OfficeState, key: string) =>
    s.roles.find((r) => r.key === key);

describe("officeReducer: step lifecycle", () => {
    it("moves a role queued, working, idle with the persisted events only", () => {
        let s = base({ active_runs: [run(RUN)] });
        expect(s.roles.map((r) => r.state)).toEqual(["idle", "idle", "idle"]);

        s = play(s, live(ev(11, "step.queued")));
        expect(stateOf(s, "researcher")).toBe("queued");
        expect(roleOf(s, "researcher")?.active_steps).toBe(1);

        s = play(
            s,
            live(
                ev(12, "step.started", {
                    payload: { session_id: "sess", model: "claude-sonnet-5-5" },
                }),
            ),
        );
        expect(stateOf(s, "researcher")).toBe("working");
        expect(roleOf(s, "researcher")?.since_seq).toBe(12);
        // Nobody else moved.
        expect(stateOf(s, "strategist")).toBe("idle");

        s = play(
            s,
            live(
                ev(13, "step.completed", {
                    payload: { cost: "0.42", turns: 7 },
                }),
            ),
        );
        expect(stateOf(s, "researcher")).toBe("idle");
        expect(roleOf(s, "researcher")?.active_steps).toBe(0);
        // Lifecycle never animates on canvas; only handoffs queue transitions.
        expect(s.transitions).toEqual([]);
    });

    it("shows the tool chip only while its step is running", () => {
        let s = play(
            base(),
            live(ev(11, "step.queued")),
            live(ev(12, "step.started")),
            live(
                ev(13, "tool.invoked", {
                    source: "agent_sdk_hook",
                    payload: {
                        tool: "mcp__orbit__web_fetch",
                        ok: true,
                        duration_ms: 812,
                    },
                }),
            ),
        );
        expect(roleOf(s, "researcher")?.tool).toMatchObject({
            name: "mcp__orbit__web_fetch",
            ok: true,
            seq: 13,
        });
        expect(shortToolName("mcp__orbit__web_fetch")).toBe("web_fetch");

        s = play(s, live(ev(14, "step.completed")));
        expect(roleOf(s, "researcher")?.tool).toBeNull();
        // A late tool event for a finished step does not make an idle role look busy.
        s = play(
            s,
            live(
                ev(15, "tool.invoked", {
                    payload: { tool: "mcp__orbit__artifact_write", ok: true },
                }),
            ),
        );
        expect(stateOf(s, "researcher")).toBe("idle");
        expect(roleOf(s, "researcher")?.tool).toBeNull();
    });

    it("does not count a tool call alone as a status change", () => {
        // Baseline says working (one step); a tool event for that step arrives. Still working.
        const s = play(
            base({
                roles: [
                    role("researcher", {
                        state: "working",
                        active_steps: 1,
                        since_seq: 8,
                    }),
                ],
                active_runs: [run(RUN, { working_steps: 1 })],
            }),
            live(
                ev(11, "tool.invoked", {
                    payload: { tool: "mcp__orbit__context_read", ok: true },
                }),
            ),
        );
        expect(stateOf(s, "researcher")).toBe("working");
        expect(roleOf(s, "researcher")?.since_seq).toBe(8);
    });
});

describe("officeReducer: ordering and duplicates", () => {
    it("ignores a duplicate seq, even with different content", () => {
        const s1 = play(
            base(),
            live(ev(11, "step.queued")),
            live(ev(12, "step.started")),
        );
        const s2 = officeReducer(s1, live(ev(12, "step.started")));
        expect(s2).toBe(s1);
        const s3 = officeReducer(s1, live(ev(12, "step.completed")));
        expect(s3).toBe(s1);
        expect(stateOf(s3, "researcher")).toBe("working");
    });

    it("keeps the newest status when older events arrive late", () => {
        // started (12) before queued (11): still working.
        let s = play(
            base(),
            live(ev(12, "step.started")),
            live(ev(11, "step.queued")),
        );
        expect(stateOf(s, "researcher")).toBe("working");

        // completed (14) before the late started (13): idle, and stays idle.
        s = play(
            base(),
            live(ev(11, "step.queued")),
            live(ev(14, "step.completed")),
            live(ev(13, "step.started")),
        );
        expect(stateOf(s, "researcher")).toBe("idle");
    });

    it("does not animate a handoff that arrives after a newer event", () => {
        const s = play(
            base(),
            hist(ev(11, "step.started")),
            hist(ev(12, "step.queued", { step_id: STRATEGY_STEP })),
            live(ev(14, "step.completed")),
            live(
                ev(13, "handoff.created", {
                    payload: {
                        from_step_id: RESEARCH_STEP,
                        to_step_id: STRATEGY_STEP,
                        summary: "Five occasions",
                    },
                }),
            ),
        );
        expect(s.transitions).toEqual([]);
    });

    it("applies a stub's lifecycle at once and its payload detail when the full row arrives", () => {
        const setup = play(
            base(),
            hist(ev(11, "step.started")),
            hist(ev(12, "step.queued", { step_id: STRATEGY_STEP })),
        );
        const handoff = ev(13, "handoff.created", {
            payload: { from_step_id: RESEARCH_STEP, to_step_id: STRATEGY_STEP },
        });
        let s = officeReducer(
            setup,
            live({ ...handoff, payload: {}, payload_omitted: true }),
        );
        expect(s.transitions).toEqual([]);
        s = officeReducer(s, live(handoff));
        expect(s.transitions).toEqual([
            {
                id: "handoff:13",
                kind: "handoff",
                seq: 13,
                fromRole: "researcher",
                toRole: "strategist",
            },
        ]);
        // A second full copy is a duplicate.
        expect(officeReducer(s, live(handoff))).toBe(s);
    });

    it("ignores an older snapshot and re-baselines on a newer one", () => {
        let s = play(
            base(),
            live(ev(11, "step.queued")),
            live(ev(12, "step.started")),
        );
        const stale = officeReducer(s, {
            type: "snapshot",
            snapshot: snapshot({ last_seq: 9 }),
        });
        expect(stale).toBe(s);

        // The newer snapshot (covering 12) agrees: working; it now describes the role.
        s = officeReducer(s, {
            type: "snapshot",
            snapshot: snapshot({
                last_seq: 12,
                roles: [
                    role("researcher", {
                        state: "working",
                        active_steps: 1,
                        since_seq: 12,
                    }),
                    role("strategist"),
                ],
            }),
        });
        expect(s.baseSeq).toBe(12);
        expect(stateOf(s, "researcher")).toBe("working");
        expect(s.roles.map((r) => r.key)).toEqual(["researcher", "strategist"]);
        s = officeReducer(s, live(ev(13, "step.completed")));
        expect(stateOf(s, "researcher")).toBe("idle");
    });
});

describe("officeReducer: baseline from the snapshot", () => {
    it("returns a working role to idle when its unseen step completes", () => {
        const s = play(
            base({
                roles: [
                    role("researcher", { state: "working", active_steps: 1 }),
                ],
                active_runs: [run(RUN)],
            }),
            live(ev(11, "step.completed")),
        );
        expect(stateOf(s, "researcher")).toBe("idle");
    });

    it("never shows working for a role whose working step finished while another step is unseen", () => {
        // Two open steps at the baseline (one running, one of unknown status). The running one completes.
        const s = play(
            base({
                roles: [
                    role("researcher", { state: "working", active_steps: 2 }),
                ],
                active_runs: [run(RUN)],
            }),
            live(ev(11, "step.completed")),
        );
        expect(stateOf(s, "researcher")).toBe("queued");
        expect(roleOf(s, "researcher")?.active_steps).toBe(1);
    });

    it("does not count a step queued after the snapshot as one of the snapshot's steps", () => {
        const s = play(
            base({
                roles: [
                    role("researcher", { state: "working", active_steps: 1 }),
                ],
                active_runs: [run(RUN)],
            }),
            live(
                ev(11, "step.queued", {
                    step_id: "step-new",
                    role_key: "researcher",
                }),
            ),
        );
        expect(stateOf(s, "researcher")).toBe("working");
        expect(roleOf(s, "researcher")?.active_steps).toBe(2);
    });
});

describe("officeReducer: blocked step", () => {
    it("blocks with a reason, announces it, and recovers to queued then working", () => {
        let s = play(
            base(),
            live(ev(11, "step.queued")),
            live(ev(12, "step.started")),
        );
        s = play(
            s,
            live(
                ev(13, "step.blocked", {
                    payload: { reason_code: "budget", blocker_id: "b-1" },
                }),
            ),
        );
        expect(stateOf(s, "researcher")).toBe("blocked");
        expect(roleOf(s, "researcher")?.blockedReason).toBe("budget");
        expect(roleOf(s, "researcher")?.tool).toBeNull();
        expect(s.announcement).toEqual({
            kind: "blocked",
            seq: 13,
            roleKey: "researcher",
            reason: "budget",
        });

        // Recovery queues a new attempt and closes the interrupted one.
        s = play(
            s,
            live(
                ev(14, "step.recovered", {
                    step_id: "step-research-2",
                    role_key: "researcher",
                    payload: {
                        previous_step_id: RESEARCH_STEP,
                        retry_count: 1,
                    },
                }),
            ),
        );
        expect(stateOf(s, "researcher")).toBe("queued");
        expect(roleOf(s, "researcher")?.blockedReason).toBeNull();
        s = play(
            s,
            live(
                ev(15, "step.started", {
                    step_id: "step-research-2",
                    role_key: "researcher",
                }),
            ),
        );
        expect(stateOf(s, "researcher")).toBe("working");
        expect(roleOf(s, "researcher")?.active_steps).toBe(1);
    });

    it("ranks working over blocked over queued across steps of one role", () => {
        let s = play(
            base(),
            live(
                ev(11, "step.queued", { step_id: "a", role_key: "researcher" }),
            ),
            live(
                ev(12, "step.queued", { step_id: "b", role_key: "researcher" }),
            ),
            live(
                ev(13, "step.blocked", {
                    step_id: "a",
                    role_key: "researcher",
                    payload: { reason_code: "policy" },
                }),
            ),
        );
        expect(stateOf(s, "researcher")).toBe("blocked");
        s = play(
            s,
            live(
                ev(14, "step.started", {
                    step_id: "b",
                    role_key: "researcher",
                }),
            ),
        );
        expect(stateOf(s, "researcher")).toBe("working");
        s = play(
            s,
            live(
                ev(15, "step.completed", {
                    step_id: "b",
                    role_key: "researcher",
                }),
            ),
        );
        expect(stateOf(s, "researcher")).toBe("blocked");
    });
});

describe("officeReducer: handoff", () => {
    const setup = () =>
        play(
            base(),
            live(ev(11, "step.started")),
            live(ev(12, "step.queued", { step_id: STRATEGY_STEP })),
        );

    it("queues one 400 ms dossier transition between the two desks and clears it when played", () => {
        let s = play(
            setup(),
            live(ev(13, "step.completed")),
            live(
                ev(14, "handoff.created", {
                    payload: {
                        from_step_id: RESEARCH_STEP,
                        to_step_id: STRATEGY_STEP,
                        summary: "Five occasions",
                    },
                }),
            ),
        );
        expect(s.transitions).toEqual([
            {
                id: "handoff:14",
                kind: "handoff",
                seq: 14,
                fromRole: "researcher",
                toRole: "strategist",
            },
        ]);
        expect(s.announcement).toEqual({
            kind: "handoff",
            seq: 14,
            fromRole: "researcher",
            toRole: "strategist",
        });
        s = officeReducer(s, { type: "transitionDone", id: "handoff:14" });
        expect(s.transitions).toEqual([]);
        // Unknown ids are a no-op.
        expect(
            officeReducer(s, { type: "transitionDone", id: "handoff:99" }),
        ).toBe(s);
    });

    it("does not animate history rows (already in the ledger at load)", () => {
        const s = play(
            setup(),
            hist(
                ev(13, "handoff.created", {
                    payload: {
                        from_step_id: RESEARCH_STEP,
                        to_step_id: STRATEGY_STEP,
                    },
                }),
            ),
        );
        expect(s.transitions).toEqual([]);
        expect(s.announcement).toBeNull();
    });

    it("accepts role keys in the payload and skips a handoff it cannot place", () => {
        let s = play(
            base(),
            live(
                ev(11, "handoff.created", {
                    step_id: null,
                    payload: { from_role: "researcher", to_role: "strategist" },
                }),
            ),
        );
        expect(s.transitions).toHaveLength(1);
        s = play(
            base(),
            live(
                ev(11, "handoff.created", {
                    step_id: null,
                    role_key: null,
                    payload: {
                        from_step_id: "unknown",
                        to_step_id: "unknown-2",
                    },
                }),
            ),
        );
        expect(s.transitions).toEqual([]);
    });

    it("bounds the queue; the state is already final, so only replays are dropped", () => {
        let s = base();
        for (let i = 0; i < MAX_TRANSITIONS + 3; i++) {
            s = officeReducer(
                s,
                live(
                    ev(20 + i, "handoff.created", {
                        step_id: null,
                        payload: {
                            from_role: "researcher",
                            to_role: "strategist",
                        },
                    }),
                ),
            );
        }
        expect(s.transitions).toHaveLength(MAX_TRANSITIONS);
        expect(s.transitions[0]?.seq).toBe(23);
    });
});

describe("officeReducer: approvals", () => {
    it("shows the badge when requested and clears it when recorded", () => {
        let s = play(
            base(),
            live(ev(11, "step.started", { step_id: STRATEGY_STEP })),
        );
        s = play(
            s,
            live(
                ev(12, "approval.requested", {
                    step_id: STRATEGY_STEP,
                    payload: {
                        approval_id: "ap-1",
                        kind: "plan",
                        subject_type: "artifact",
                        subject_id: "art-1",
                    },
                }),
            ),
        );
        expect(pendingApprovalCount(s)).toBe(1);
        expect(s.approvals["approval:ap-1"]).toMatchObject({
            kind: "plan",
            roleKey: "strategist",
            seq: 12,
        });
        expect(s.announcement).toEqual({
            kind: "approval_requested",
            seq: 12,
            roleKey: "strategist",
        });

        s = play(
            s,
            live(
                ev(13, "approval.recorded", {
                    step_id: STRATEGY_STEP,
                    actor: "user:1",
                    payload: {
                        approval_id: "ap-1",
                        decision: "approved",
                        user: 1,
                    },
                }),
            ),
        );
        expect(pendingApprovalCount(s)).toBe(0);
        expect(s.announcement).toEqual({
            kind: "approval_recorded",
            seq: 13,
            decision: "approved",
        });
    });

    it("stays cleared when the decision arrives before the request", () => {
        const s = play(
            base(),
            live(
                ev(13, "approval.recorded", {
                    payload: { approval_id: "ap-1", decision: "approved" },
                }),
            ),
            live(
                ev(12, "approval.requested", {
                    payload: { approval_id: "ap-1", kind: "plan" },
                }),
            ),
        );
        expect(pendingApprovalCount(s)).toBe(0);
    });

    it("reads snapshot approvals and clears an unidentified one with an unmatched decision", () => {
        let s = base({
            pending_approvals: [
                { id: "ap-7", kind: "concept", run_id: RUN },
                { subject: "no id here" },
            ],
        });
        expect(pendingApprovalCount(s)).toBe(2);
        s = play(
            s,
            live(
                ev(11, "approval.recorded", {
                    payload: { approval_id: "ap-7", decision: "rejected" },
                }),
            ),
        );
        expect(pendingApprovalCount(s)).toBe(1);
        s = play(
            s,
            live(
                ev(12, "approval.recorded", {
                    payload: {
                        approval_id: "ap-unknown",
                        decision: "approved",
                    },
                }),
            ),
        );
        expect(pendingApprovalCount(s)).toBe(0);
    });
});

describe("officeReducer: run completed", () => {
    it("closes every step of the run, clears its approvals and removes the run", () => {
        let s = play(
            base({ active_runs: [run(RUN)] }),
            live(ev(11, "step.queued")),
            live(ev(12, "step.started")),
            live(ev(13, "step.queued", { step_id: STRATEGY_STEP })),
            live(
                ev(14, "approval.requested", {
                    step_id: STRATEGY_STEP,
                    payload: { approval_id: "ap-1", kind: "plan" },
                }),
            ),
        );
        expect(stateOf(s, "researcher")).toBe("working");
        expect(stateOf(s, "strategist")).toBe("queued");
        expect(pendingApprovalCount(s)).toBe(1);

        s = play(s, live(ev(20, "run.completed", { payload: {} })));
        expect(s.roles.map((r) => r.state)).toEqual(["idle", "idle", "idle"]);
        expect(
            s.roles.every((r) => r.active_steps === 0 && r.tool === null),
        ).toBe(true);
        expect(pendingApprovalCount(s)).toBe(0);
        expect(s.activeRuns).toEqual([]);

        // A late lifecycle event of the ended run cannot reopen it.
        s = play(
            s,
            live(
                ev(16, "step.started", {
                    step_id: "late-step",
                    role_key: "researcher",
                }),
            ),
        );
        expect(stateOf(s, "researcher")).toBe("idle");
    });

    it("clears roles the snapshot showed working once every baseline run has ended", () => {
        let s = base({
            roles: [
                role("researcher", { state: "working", active_steps: 1 }),
                role("strategist", { state: "queued", active_steps: 1 }),
            ],
            active_runs: [run(RUN, { working_steps: 1 })],
        });
        expect(stateOf(s, "researcher")).toBe("working");
        s = play(s, live(ev(11, "run.cancelled")));
        expect(stateOf(s, "researcher")).toBe("idle");
        expect(stateOf(s, "strategist")).toBe("idle");
    });

    it("leaves other runs' steps alone", () => {
        const s = play(
            base({ active_runs: [run(RUN), run("run-2")] }),
            live(ev(11, "step.started")),
            live(
                ev(12, "step.started", {
                    step_id: "other",
                    role_key: "strategist",
                    run_id: "run-2",
                }),
            ),
            live(ev(13, "run.completed")),
        );
        expect(stateOf(s, "researcher")).toBe("idle");
        expect(stateOf(s, "strategist")).toBe("working");
        expect(s.activeRuns.map((r) => r.id)).toEqual(["run-2"]);
    });
});

describe("officeReducer: a full W2 sequence", () => {
    it("matches the persisted story and leaves nothing behind", () => {
        const seq: EventRow[] = [
            ev(11, "run.created", { payload: { workflow: "occasion_brief" } }),
            ev(12, "step.queued"),
            ev(13, "step.started"),
            ev(14, "tool.invoked", {
                payload: { tool: "mcp__orbit__web_search", ok: true },
            }),
            ev(15, "step.completed"),
            ev(16, "step.queued", { step_id: STRATEGY_STEP }),
            ev(17, "handoff.created", {
                step_id: null,
                payload: {
                    from_step_id: RESEARCH_STEP,
                    to_step_id: STRATEGY_STEP,
                },
            }),
            ev(18, "step.started", { step_id: STRATEGY_STEP }),
            ev(19, "approval.requested", {
                step_id: STRATEGY_STEP,
                payload: { approval_id: "ap-1", kind: "plan" },
            }),
            ev(20, "approval.recorded", {
                step_id: STRATEGY_STEP,
                payload: { approval_id: "ap-1", decision: "approved" },
            }),
            ev(21, "step.completed", { step_id: STRATEGY_STEP }),
            ev(22, "run.completed"),
        ];
        const states: string[] = [];
        let s = base({ active_runs: [run(RUN)] });
        for (const row of seq) {
            s = officeReducer(s, live(row));
            states.push(
                `${row.seq}:${stateOf(s, "researcher")}/${stateOf(s, "strategist")}/${pendingApprovalCount(s)}`,
            );
        }
        expect(states).toEqual([
            "11:idle/idle/0",
            "12:queued/idle/0",
            "13:working/idle/0",
            "14:working/idle/0",
            "15:idle/idle/0",
            "16:idle/queued/0",
            "17:idle/queued/0",
            "18:idle/working/0",
            "19:idle/working/1",
            "20:idle/working/0",
            "21:idle/idle/0",
            "22:idle/idle/0",
        ]);
        // The handoff, the approval dossier to the owner's desk and the celebration after the run (p5.movement).
        expect(s.transitions.map((t) => t.id)).toEqual([
            "handoff:17",
            "approval:19",
            "celebrate:22",
        ]);
        // The director never did anything and never moved.
        expect(stateOf(s, "director")).toBe("idle");

        // Replaying the same events in reverse order, all at once, ends in the same state.
        let r = base({ active_runs: [run(RUN)] });
        for (const row of [...seq].reverse()) r = officeReducer(r, hist(row));
        expect(r.roles).toEqual(s.roles);
        expect(pendingApprovalCount(r)).toBe(0);
    });
});

describe("officeReducer: events added for p1.office_v0", () => {
    it("step.awaiting_approval: the role goes idle with an 'approval owed' marker, cleared by the decision", () => {
        let s = play(
            base({ active_runs: [run(RUN)] }),
            live(ev(11, "step.queued")),
            live(ev(12, "step.started")),
            live(
                ev(13, "tool.invoked", {
                    payload: { tool: "mcp__orbit__web_search", ok: true },
                }),
            ),
            live(ev(14, "step.completed")),
            live(
                ev(15, "step.awaiting_approval", {
                    payload: { step_id: RESEARCH_STEP, kind: "plan" },
                }),
            ),
        );
        const r = roleOf(s, "researcher");
        expect(r?.state).toBe("idle");
        expect(r?.tool).toBeNull();
        expect(r?.approvalOwed).toBe("plan");
        expect(s.announcement).toEqual({
            kind: "approval_owed",
            seq: 15,
            roleKey: "researcher",
        });
        // Not activity: nothing animates.
        expect(s.transitions).toEqual([]);

        // A decision on that step clears it; a late copy of the request does not bring it back.
        s = play(
            s,
            live(
                ev(16, "approval.recorded", {
                    payload: { decision: "approved" },
                }),
            ),
        );
        expect(roleOf(s, "researcher")?.approvalOwed).toBeNull();
        s = play(
            s,
            hist(
                ev(15, "step.awaiting_approval", {
                    payload: { step_id: RESEARCH_STEP, kind: "plan" },
                }),
            ),
        );
        expect(roleOf(s, "researcher")?.approvalOwed).toBeNull();
    });

    it("step.awaiting_approval alone still closes the step (idle, never working), and the run's end clears the marker", () => {
        let s = play(
            base({ active_runs: [run(RUN)] }),
            live(ev(11, "step.queued")),
            live(ev(12, "step.started")),
            live(
                ev(14, "step.awaiting_approval", {
                    payload: { step_id: RESEARCH_STEP },
                }),
            ),
        );
        expect(stateOf(s, "researcher")).toBe("idle");
        expect(roleOf(s, "researcher")?.approvalOwed).toBe("");
        s = play(s, live(ev(20, "run.cancelled", { payload: {} })));
        expect(roleOf(s, "researcher")?.approvalOwed).toBeNull();
    });

    it("step.recovered: the interrupted attempt closes, its tool chip and blocked marker clear, and a history replay changes nothing", () => {
        const recovered = ev(14, "step.recovered", {
            step_id: "step-research-2",
            role_key: "researcher",
            payload: { previous_step_id: RESEARCH_STEP, retry_count: 1 },
        });
        const s = play(
            base({ active_runs: [run(RUN)] }),
            live(ev(11, "step.queued")),
            live(ev(12, "step.started")),
            live(
                ev(13, "tool.invoked", {
                    payload: { tool: "mcp__orbit__web_fetch" },
                }),
            ),
            live(recovered),
        );
        expect(stateOf(s, "researcher")).toBe("queued");
        expect(roleOf(s, "researcher")?.tool).toBeNull();
        expect(roleOf(s, "researcher")?.active_steps).toBe(1);
        expect(s.steps[RESEARCH_STEP]?.history.at(-1)?.status).toBe(
            "interrupted",
        );
        const again = play(s, hist(recovered));
        expect(again).toBe(s);
    });

    it("run.cancelled: closes running, blocked and queued steps of the run, clears markers, and leaves other runs alone", () => {
        let s = play(
            base({ active_runs: [run(RUN), run("run-2")] }),
            live(ev(11, "step.queued")),
            live(ev(12, "step.started")),
            live(ev(13, "step.queued", { step_id: STRATEGY_STEP })),
            live(
                ev(14, "step.blocked", {
                    step_id: STRATEGY_STEP,
                    payload: { reason_code: "human" },
                }),
            ),
            live(
                ev(15, "step.queued", {
                    run_id: "run-2",
                    step_id: "other-step",
                    role_key: "director",
                }),
            ),
        );
        expect(stateOf(s, "strategist")).toBe("blocked");
        s = play(
            s,
            live(
                ev(16, "run.cancelled", {
                    payload: {
                        cancelled_step_ids: [RESEARCH_STEP, STRATEGY_STEP],
                        interrupted_step_ids: [RESEARCH_STEP],
                        reason: null,
                    },
                }),
            ),
        );
        expect(stateOf(s, "researcher")).toBe("idle");
        expect(stateOf(s, "strategist")).toBe("idle");
        expect(roleOf(s, "strategist")?.blockedReason).toBeNull();
        expect(stateOf(s, "director")).toBe("queued");
        expect(s.activeRuns.map((r) => r.id)).toEqual(["run-2"]);
        // The block walked the strategist to the Director's office; the cancel walked it back. No celebration.
        expect(s.transitions.map((t) => t.id)).toEqual(["walk:14", "walk:16"]);
    });

    it("step.blocked with reason paused shows paused, not an error, and re-queues on resume", () => {
        let s = play(
            base({ active_runs: [run(RUN)] }),
            live(ev(11, "step.queued")),
            live(ev(12, "step.started")),
            live(
                ev(13, "step.blocked", {
                    payload: { reason_code: "paused", blocker_id: "b-1" },
                }),
            ),
        );
        const r = roleOf(s, "researcher");
        expect(r?.state).toBe("blocked");
        expect(r?.paused).toBe(true);
        expect(r?.blockedReason).toBe("paused");
        expect(s.announcement).toMatchObject({
            kind: "blocked",
            reason: "paused",
        });

        // ResumePausedSteps re-queues the step.
        s = play(s, live(ev(14, "step.queued")));
        expect(stateOf(s, "researcher")).toBe("queued");
        expect(roleOf(s, "researcher")?.paused).toBe(false);
    });

    it("paused never hides a real block: one other blocked step keeps the error marker", () => {
        const s = play(
            base({ active_runs: [run(RUN)] }),
            live(ev(11, "step.queued")),
            live(
                ev(12, "step.blocked", {
                    payload: { reason_code: "paused" },
                }),
            ),
            live(
                ev(13, "step.queued", {
                    step_id: "step-research-b",
                    role_key: "researcher",
                }),
            ),
            live(
                ev(14, "step.blocked", {
                    step_id: "step-research-b",
                    role_key: "researcher",
                    payload: { reason_code: "budget" },
                }),
            ),
        );
        expect(stateOf(s, "researcher")).toBe("blocked");
        expect(roleOf(s, "researcher")?.paused).toBe(false);
    });

    it("a late, older block never relabels a newer one", () => {
        const s = play(
            base({ active_runs: [run(RUN)] }),
            live(ev(11, "step.queued")),
            live(
                ev(20, "step.blocked", {
                    payload: { reason_code: "budget" },
                }),
            ),
            live(
                ev(15, "step.blocked", {
                    payload: { reason_code: "paused" },
                }),
            ),
        );
        expect(roleOf(s, "researcher")?.blockedReason).toBe("budget");
        expect(roleOf(s, "researcher")?.paused).toBe(false);
    });

    it("ignores unknown event types safely: no step, no state change, no animation", () => {
        const before = play(
            base({ active_runs: [run(RUN)] }),
            live(ev(11, "step.queued")),
            live(ev(12, "step.started")),
        );
        const s = play(
            before,
            live(
                ev(13, "future.thing", {
                    step_id: "unknown-step",
                    role_key: "strategist",
                    payload: { tool: 42, reason_code: { nested: true } },
                }),
            ),
            live(ev(14, "step.something_new", { payload: {} })),
            live(ev(15, "subagent.started", { payload: { name: "x" } })),
        );
        expect(s.roles).toEqual(before.roles);
        expect(s.steps["unknown-step"]).toBeUndefined();
        expect(s.transitions).toEqual([]);
        expect(s.maxSeq).toBe(15);
        // Still idempotent by seq.
        expect(play(s, live(ev(13, "future.thing")))).toBe(s);
    });
});

describe("runWorkingSteps", () => {
    it("never says a step works after its block, completion or the run's end arrived", () => {
        // The snapshot saw the research step running.
        const r = run(RUN, { working_steps: 1 });
        let s = play(
            base({ active_runs: [r], last_seq: 12 }),
            hist(ev(11, "step.queued")),
            hist(ev(12, "step.started")),
        );
        expect(runWorkingSteps(s, r)).toBe(1);
        s = play(
            s,
            live(
                ev(13, "step.blocked", { payload: { reason_code: "budget" } }),
            ),
        );
        expect(runWorkingSteps(s, r)).toBe(0);

        // A step started after the snapshot counts; the run's end clears everything.
        s = play(
            s,
            live(ev(14, "step.queued", { step_id: STRATEGY_STEP })),
            live(ev(15, "step.started", { step_id: STRATEGY_STEP })),
        );
        expect(runWorkingSteps(s, r)).toBe(1);
        s = play(s, live(ev(16, "run.cancelled", { payload: {} })));
        expect(runWorkingSteps(s, r)).toBe(0);
    });

    it("errs low when a step's status at the snapshot is unknown", () => {
        const r = run(RUN, { working_steps: 1 });
        const s = play(
            base({ active_runs: [r], last_seq: 10 }),
            live(ev(11, "step.completed")),
        );
        expect(runWorkingSteps(s, r)).toBe(0);
    });
});

describe("officeReducer: no animation at or below the mount baseline", () => {
    it("does not animate a row the first snapshot covers, even if marked live", () => {
        const handoff = (seq: number) =>
            ev(seq, "handoff.created", {
                payload: { from_role: "researcher", to_role: "strategist" },
            });
        // Mounted at 10: a live-marked row with seq 9 (or 10) is the past.
        let s = play(base(), live(handoff(9)), live(handoff(10)));
        expect(s.transitions).toEqual([]);
        expect(s.announcement).toBeNull();
        expect(s.mountSeq).toBe(10);
        // A re-read triggered by step.completed (seq 19) can come back at 20 before the live
        // handoff (seq 20) of the same transaction arrives: that handoff still plays.
        s = officeReducer(s, {
            type: "snapshot",
            snapshot: snapshot({ last_seq: 20 }),
        });
        expect(s.mountSeq).toBe(10);
        s = play(s, live(handoff(20)));
        expect(s.transitions.map((t) => t.id)).toEqual(["handoff:20"]);
    });
});
