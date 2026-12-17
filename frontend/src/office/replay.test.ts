import { describe, expect, it } from "vitest";
import type { EventRow } from "../api/schemas";
import { FIXTURE_EVENTS, FIXTURE_ROLES, fixtureSnapshot } from "./fixtures";
import { buildFlow } from "./flow";
import {
    initialOfficeState,
    type OfficeState,
    officeReducer,
    pendingApprovalCount,
} from "./officeReducer";
import { dayWindow, ReplayEngine, todayLocal } from "./replay";

/**
 * Replay of the scripted W2 run (the same sequence as the Phase 1 live run: research, handoff,
 * blocked design step, approval, completion) must end where the live office ends and where the
 * snapshot after the run says: every role idle, nothing owed, no run open.
 */

const roleStates = (s: OfficeState) =>
    Object.fromEntries(s.roles.map((r) => [r.key, r.state]));

function live(): OfficeState {
    let s = officeReducer(initialOfficeState, {
        type: "snapshot",
        snapshot: fixtureSnapshot(100),
    });
    for (const row of FIXTURE_EVENTS)
        s = officeReducer(s, { type: "event", row, animate: false });
    return s;
}

describe("ReplayEngine", () => {
    const engine = new ReplayEngine(FIXTURE_EVENTS, FIXTURE_ROLES);

    it("reproduces the live final state and the post-run snapshot", () => {
        const replayed = engine.stateAt(engine.length);
        expect(roleStates(replayed)).toEqual(roleStates(live()));
        // The snapshot the API would answer after the run: all idle, no approvals, no active run.
        const afterRun = officeReducer(initialOfficeState, {
            type: "snapshot",
            snapshot: { ...fixtureSnapshot(116) },
        });
        expect(roleStates(replayed)).toEqual(roleStates(afterRun));
        expect(pendingApprovalCount(replayed)).toBe(0);
        expect(replayed.figures).toEqual(live().figures);
    });

    it("scrubbing to any point equals applying the events up to it, forwards or backwards", () => {
        const direct = (n: number) => {
            let s = officeReducer(initialOfficeState, {
                type: "snapshot",
                snapshot: { ...fixtureSnapshot(100), roles: FIXTURE_ROLES },
            });
            for (const row of FIXTURE_EVENTS.slice(0, n))
                s = officeReducer(s, { type: "event", row });
            return s;
        };
        for (const n of [0, 5, 9, 13, 16, 7, 12, 0, 16]) {
            const a = engine.stateAt(n);
            const b = direct(n);
            expect(roleStates(a), `at ${n}`).toEqual(roleStates(b));
            expect(pendingApprovalCount(a), `approvals at ${n}`).toBe(
                pendingApprovalCount(b),
            );
        }
    });

    it("mid-run shows the blocked designer at the Director's office and the owed approval", () => {
        // After seq 113 (approval.requested): strategist working, designer blocked, one approval.
        const s = engine.stateAt(13);
        expect(roleStates(s).designer).toBe("blocked");
        expect(s.figures.designer?.anchor.startsWith("director:")).toBe(true);
        expect(pendingApprovalCount(s)).toBe(1);
    });

    it("play animates only the event just applied; a scrub animates nothing", () => {
        expect(engine.stateAt(10, false).transitions).toEqual([]);
        const played = engine.stateAt(10, true);
        expect(played.transitions.map((t) => t.id)).toEqual(["handoff:110"]);
    });

    it("is idempotent and orders by seq whatever the page order", () => {
        const shuffled = new ReplayEngine(
            [...FIXTURE_EVENTS].reverse().concat(FIXTURE_EVENTS),
            FIXTURE_ROLES,
        );
        expect(shuffled.length).toBe(FIXTURE_EVENTS.length);
        expect(roleStates(shuffled.stateAt(shuffled.length))).toEqual(
            roleStates(engine.stateAt(engine.length)),
        );
    });

    it("has a clock from the last applied event and an empty day is just the idle office", () => {
        expect(engine.clockAt(0)).toBeNull();
        expect(engine.clockAt(3)).toBe(FIXTURE_EVENTS[2]?.occurred_at);
        const empty = new ReplayEngine([], FIXTURE_ROLES);
        expect(empty.length).toBe(0);
        expect(empty.stateAt(0).roles.every((r) => r.state === "idle")).toBe(
            true,
        );
    });
});

describe("day window", () => {
    it("spans one local day", () => {
        const w = dayWindow("2026-11-02");
        expect(w).not.toBeNull();
        const ms =
            new Date(w?.to ?? 0).getTime() - new Date(w?.from ?? 0).getTime();
        // 23 to 25 hours across daylight saving.
        expect(ms).toBeGreaterThanOrEqual(23 * 3600_000);
        expect(ms).toBeLessThanOrEqual(25 * 3600_000);
        expect(dayWindow("nonsense")).toBeNull();
        expect(todayLocal(new Date(2026, 10, 3))).toBe("2026-11-03");
    });
});

describe("Flow graph", () => {
    it("lays out known steps by handoff depth with handoff and consultation edges", () => {
        let s = officeReducer(initialOfficeState, {
            type: "snapshot",
            snapshot: {
                ...fixtureSnapshot(100),
                active_runs: [
                    {
                        id: "run-flow",
                        client_id: null,
                        definition_key: "occasion_brief",
                        status: "running",
                        created_at: null,
                        working_steps: 1,
                        current_step: {
                            key: "strategy",
                            role_key: "strategist",
                            status: "running",
                        },
                    },
                ],
            },
        });
        const mk = (
            seq: number,
            type: string,
            step: string | null,
            role: string | null,
            payload = {},
        ) => ({
            ...FIXTURE_EVENTS[0],
            seq,
            id: `flow-${seq}`,
            type,
            run_id: "run-flow",
            step_id: step,
            role_key: role,
            payload,
        });
        for (const row of [
            mk(101, "step.started", "s-research", "researcher"),
            mk(102, "step.queued", "s-strategy", "strategist"),
            mk(103, "handoff.created", null, null, {
                from_step_id: "s-research",
                to_step_id: "s-strategy",
            }),
            mk(104, "consultation.requested", "s-strategy", "strategist", {
                consultation_id: "c1",
                from_role: "strategist",
                to_role: "researcher",
                asking_step_id: "s-strategy",
            }),
        ] as EventRow[]) {
            s = officeReducer(s, { type: "event", row });
        }
        const g = buildFlow(s);
        expect(g.runs).toHaveLength(1);
        const run = g.runs[0];
        const research = run?.nodes.find((n) => n.id === "s-research");
        const strategy = run?.nodes.find((n) => n.id === "s-strategy");
        expect(research?.layer).toBe(0);
        expect(strategy?.layer).toBe(1);
        expect(strategy?.x).toBeGreaterThan(research?.x ?? Infinity);
        expect(run?.edges.map((e) => e.kind).sort()).toEqual([
            "consultation",
            "handoff",
        ]);
        // A run that ended leaves the graph.
        s = officeReducer(s, {
            type: "event",
            row: mk(110, "run.completed", null, null, {}) as EventRow,
        });
        expect(buildFlow(s).runs).toHaveLength(0);
    });

    it("shows the snapshot's current step when no event named a step", () => {
        const s = officeReducer(initialOfficeState, {
            type: "snapshot",
            snapshot: {
                ...fixtureSnapshot(100),
                active_runs: [
                    {
                        id: "run-x",
                        client_id: null,
                        definition_key: "weekly_radar",
                        status: "blocked",
                        created_at: null,
                        working_steps: 0,
                        current_step: {
                            key: "scan",
                            role_key: "researcher",
                            status: "blocked",
                        },
                    },
                ],
            },
        });
        const g = buildFlow(s);
        expect(g.runs[0]?.nodes).toHaveLength(1);
        expect(g.runs[0]?.nodes[0]).toMatchObject({
            roleKey: "researcher",
            state: "blocked",
            stepKey: "scan",
        });
    });
});
