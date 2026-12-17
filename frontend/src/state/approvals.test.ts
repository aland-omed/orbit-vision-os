import { describe, expect, it } from "vitest";
import type { EventRow } from "../api/schemas";
import { pendingApprovals, recordedDecisions } from "./approvals";
import { type EventsState, initialEventsState } from "./events";

const A1 = {
    id: "a1",
    kind: "brief",
    run_id: "r1",
    step_id: "s1",
    role_key: "strategist",
    client_id: "c1",
    created_at: "2026-11-02T07:00:00Z",
};

function row(
    seq: number,
    type: string,
    payload: Record<string, unknown>,
    run_id = "r1",
): EventRow {
    return {
        seq,
        id: `e${seq}`,
        type,
        occurred_at: "2026-11-02T07:05:00Z",
        run_id,
        step_id: "s2",
        role_key: "strategist",
        client_id: "c1",
        actor: "system",
        summary: "",
        payload,
        source: "laravel",
    };
}

function state(
    snapshot: unknown[],
    rows: EventRow[],
    rolesSeq = 10,
): EventsState {
    return {
        ...initialEventsState,
        initialized: true,
        rolesSeq,
        pendingApprovals: snapshot,
        appliedLog: rows.map((r, i) => ({
            serial: i + 1,
            row: r,
            via: "live" as const,
        })),
        appliedSerial: rows.length,
    };
}

describe("pending approvals", () => {
    it("reads the snapshot's pending_approvals and skips malformed entries", () => {
        expect(
            pendingApprovals(state([A1, { nope: true }], [])).map((a) => a.id),
        ).toEqual(["a1"]);
    });

    it("applies approval events after the snapshot cursor only", () => {
        const s = state(
            [A1],
            [
                row(9, "approval.recorded", {
                    approval_id: "a1",
                    decision: "approved",
                }),
                row(11, "approval.requested", {
                    approval_id: "a2",
                    kind: "plan",
                }),
            ],
        );
        // seq 9 is at or below the snapshot cursor: already reflected in the snapshot.
        expect(pendingApprovals(s).map((a) => a.id)).toEqual(["a1", "a2"]);
        const later = state(
            [A1],
            [
                row(12, "approval.recorded", {
                    approval_id: "a1",
                    decision: "rejected",
                }),
            ],
        );
        expect(pendingApprovals(later)).toEqual([]);
    });

    it("an ended run takes its approvals with it", () => {
        expect(
            pendingApprovals(state([A1], [row(11, "run.cancelled", {})])),
        ).toEqual([]);
        expect(
            pendingApprovals(
                state([A1], [row(11, "run.completed", {}, "other")]),
            ),
        ).toHaveLength(1);
    });

    it("maps recorded decisions, including the event's `revise`", () => {
        const s = state(
            [],
            [
                row(11, "approval.recorded", {
                    approval_id: "a1",
                    decision: "revise",
                }),
                row(12, "approval.recorded", {
                    approval_id: "a2",
                    decision: "approved",
                }),
            ],
        );
        expect(recordedDecisions(s)).toEqual({
            a1: "revise_requested",
            a2: "approved",
        });
    });
});
