import { act, renderHook } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import type { EventRow, Snapshot } from "../api/schemas";
import {
    type EventsAction,
    eventsReducer,
    type EventsState,
    initialEventsState,
    RECENT_LIMIT,
} from "../state/events";
import { useOfficeFromEvents } from "./useOffice";

const RUN = "run-1";

function row(
    seq: number,
    type: string,
    over: Partial<EventRow> = {},
): EventRow {
    return {
        seq,
        id: `ev-${seq}`,
        type,
        occurred_at: "2026-11-02T08:00:00Z",
        run_id: RUN,
        step_id: "step-research",
        role_key: "researcher",
        client_id: "client-1",
        actor: "system",
        summary: type,
        payload: {},
        source: "laravel",
        ...over,
    };
}

const snapshot: Snapshot = {
    roles: [
        {
            key: "researcher",
            name: "Researcher",
            department: "Research & Strategy",
            state: "idle",
            active_steps: 0,
            since_seq: null,
        },
        {
            key: "strategist",
            name: "Strategist",
            department: "Research & Strategy",
            state: "idle",
            active_steps: 0,
            since_seq: null,
        },
    ],
    active_runs: [],
    pending_approvals: [],
    last_seq: 10,
};

const play = (s: EventsState, ...actions: EventsAction[]) =>
    actions.reduce(eventsReducer, s);

/** Snapshot applied, channel subscribed, first (empty) backfill round done: live. */
function liveState(): EventsState {
    const s = play(
        initialEventsState,
        { type: "snapshot", snapshot },
        { type: "channel", state: "subscribed" },
    );
    return play(s, {
        type: "backfillPage",
        page: { events: [], last_seq: 10, has_more: false },
        generation: s.backfillGeneration,
    });
}

function backfill(s: EventsState, events: EventRow[]): EventsState {
    return play(s, {
        type: "backfillPage",
        page: {
            events,
            last_seq: events.at(-1)?.seq ?? s.lastSeq,
            has_more: false,
        },
        generation: s.backfillGeneration,
    });
}

const roleState = (
    office: ReturnType<typeof useOfficeFromEvents>[0],
    key: string,
) => office.roles.find((r) => r.key === key)?.state;

describe("useOfficeFromEvents", () => {
    it("applies every row of a 60-row backfill page, not only the 50 the ledger keeps", () => {
        let events = liveState();
        expect(events.phase).toBe("live");
        events = play(
            events,
            { type: "live", row: row(11, "step.queued") },
            { type: "live", row: row(12, "step.started") },
        );
        const { result, rerender } = renderHook(
            ({ e }) => useOfficeFromEvents(e),
            { initialProps: { e: events } },
        );
        expect(roleState(result.current[0], "researcher")).toBe("working");

        // Reconnect: the page holds the completion first, then 59 tool rows of another role.
        events = play(events, { type: "channel", state: "lost" });
        events = play(events, { type: "channel", state: "subscribed" });
        const page = [
            row(13, "step.completed"),
            ...Array.from({ length: 59 }, (_, i) =>
                row(14 + i, "tool.invoked", {
                    step_id: "step-strategy",
                    role_key: "strategist",
                    payload: { tool: "mcp__orbit__web_fetch" },
                }),
            ),
        ];
        expect(page).toHaveLength(60);
        events = backfill(events, page);
        // The ledger's list no longer holds the completion...
        expect(events.recent).toHaveLength(RECENT_LIMIT);
        expect(events.recent.some((r) => r.seq === 13)).toBe(false);
        act(() => rerender({ e: events }));
        // ...but the office applied it: the researcher is no longer shown working.
        expect(roleState(result.current[0], "researcher")).toBe("idle");
    });

    it("animates and announces only rows that arrived live, never backfilled ones", () => {
        const handoff = (seq: number) =>
            row(seq, "handoff.created", {
                payload: { from_role: "researcher", to_role: "strategist" },
            });
        let events = liveState();
        const { result, rerender } = renderHook(
            ({ e }) => useOfficeFromEvents(e),
            { initialProps: { e: events } },
        );

        // Backfilled after a reconnect: state only, no transition, no announcement.
        events = play(events, { type: "channel", state: "lost" });
        events = play(events, { type: "channel", state: "subscribed" });
        events = backfill(events, [handoff(11)]);
        act(() => rerender({ e: events }));
        expect(result.current[0].transitions).toEqual([]);
        expect(result.current[0].announcement).toBeNull();
        expect(events.appliedLog.at(-1)?.via).toBe("backfill");

        // Live: it plays and is announced.
        events = play(events, { type: "live", row: handoff(12) });
        act(() => rerender({ e: events }));
        expect(result.current[0].transitions.map((t) => t.id)).toEqual([
            "handoff:12",
        ]);
        expect(result.current[0].announcement).toMatchObject({
            kind: "handoff",
            seq: 12,
        });
    });

    it("never animates history rows or rows at or below the snapshot cursor", () => {
        let events = liveState();
        events = play(events, {
            type: "history",
            events: [
                row(9, "handoff.created", {
                    payload: { from_role: "researcher", to_role: "strategist" },
                }),
            ],
        });
        expect(events.appliedLog.at(-1)?.via).toBe("history");
        const { result } = renderHook(() => useOfficeFromEvents(events));
        expect(result.current[0].transitions).toEqual([]);
        expect(result.current[0].announcement).toBeNull();
    });
});
