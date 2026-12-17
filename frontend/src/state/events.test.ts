import { describe, expect, it } from "vitest";
import type { EventRow, Snapshot } from "../api/schemas";
import {
    eventsReducer,
    type EventsAction,
    type EventsState,
    initialEventsState,
    RECENT_LIMIT,
    BUFFER_LIMIT,
    rolesStale,
    STUB_MAX_ATTEMPTS,
} from "./events";

function row(
    seq: number,
    type = "tool.invoked",
    extra: Partial<EventRow> = {},
): EventRow {
    return {
        seq,
        id: `00000000-0000-4000-8000-${String(seq).padStart(12, "0")}`,
        type,
        occurred_at: new Date(Date.UTC(2026, 10, 2, 9, 0, seq)).toISOString(),
        run_id: null,
        step_id: null,
        role_key: "researcher",
        client_id: null,
        actor: "role:researcher",
        summary: `event ${seq}`,
        payload: { n: seq },
        source: "laravel",
        ...extra,
    };
}

function stub(seq: number, type = "tool.invoked"): EventRow {
    return row(seq, type, { payload: {}, payload_omitted: true });
}

function snapshot(
    lastSeq: number,
    state: "idle" | "working" = "idle",
): Snapshot {
    return {
        roles: [
            {
                key: "researcher",
                name: "Researcher",
                department: "Research & Strategy",
                state,
                active_steps: state === "idle" ? 0 : 1,
                since_seq: null,
            },
        ],
        active_runs: [],
        pending_approvals: [],
        last_seq: lastSeq,
    };
}

const page = (events: EventRow[], hasMore = false) => ({
    events,
    last_seq: events.at(-1)?.seq ?? 0,
    has_more: hasMore,
});

function run(
    actions: EventsAction[],
    from: EventsState = initialEventsState,
): EventsState {
    return actions.reduce(eventsReducer, from);
}

/** Subscribed, snapshot at `lastSeq`, first backfill round answered empty: the reducer is live. */
function liveAt(lastSeq: number): EventsState {
    const s = run([
        { type: "channel", state: "subscribed" },
        { type: "snapshot", snapshot: snapshot(lastSeq) },
    ]);
    return eventsReducer(s, {
        type: "backfillPage",
        page: page([]),
        generation: s.backfillGeneration,
    });
}

const seqs = (s: EventsState) => s.recent.map((e) => e.seq);

describe("eventsReducer: snapshot and backfill", () => {
    it("starts a backfill from the snapshot cursor and goes live when it is caught up", () => {
        let s = run([
            { type: "channel", state: "subscribed" },
            { type: "snapshot", snapshot: snapshot(10) },
        ]);
        expect(s.initialized).toBe(true);
        expect(s.phase).toBe("backfilling");
        expect(s.lastSeq).toBe(10);
        const request = s.backfillRequest;

        s = eventsReducer(s, {
            type: "backfillPage",
            page: page([row(11), row(12)], true),
            generation: s.backfillGeneration,
        });
        expect(s.phase).toBe("backfilling");
        expect(s.backfillRequest).toBe(request + 1);
        expect(s.lastSeq).toBe(12);

        s = eventsReducer(s, {
            type: "backfillPage",
            page: page([row(14)]),
            generation: s.backfillGeneration,
        });
        expect(s.phase).toBe("live");
        expect(seqs(s)).toEqual([14, 12, 11]);
    });

    it("goes offline instead of live when backfill finishes without a channel subscription", () => {
        let s = run([{ type: "snapshot", snapshot: snapshot(3) }]);
        s = eventsReducer(s, {
            type: "backfillPage",
            page: page([]),
            generation: s.backfillGeneration,
        });
        expect(s.phase).toBe("offline");
    });

    it("shows history rows without moving the cursor or marking roles stale", () => {
        let s = run([{ type: "snapshot", snapshot: snapshot(20) }]);
        s = eventsReducer(s, {
            type: "history",
            events: [row(18, "step.started"), row(20, "step.completed")],
        });
        expect(seqs(s)).toEqual([20, 18]);
        expect(s.lastSeq).toBe(20);
        expect(rolesStale(s)).toBe(false);
    });

    it("does not re-apply backfill rows at or below the cursor", () => {
        let s = liveAt(10);
        s = eventsReducer(s, { type: "live", row: row(11) });
        s = eventsReducer(s, { type: "channel", state: "subscribed" });
        s = eventsReducer(s, {
            type: "backfillPage",
            page: page([row(11), row(12)]),
            generation: s.backfillGeneration,
        });
        expect(seqs(s)).toEqual([12, 11]);
    });
});

describe("eventsReducer: ordering and buffering", () => {
    it("buffers live arrivals before the snapshot and drains them in seq order after backfill", () => {
        let s = run([
            { type: "channel", state: "subscribed" },
            { type: "live", row: row(13) },
            { type: "live", row: row(11) },
            { type: "live", row: row(12) },
        ]);
        expect(s.buffer.map((e) => e.seq)).toEqual([11, 12, 13]);
        expect(s.recent).toEqual([]);

        s = eventsReducer(s, { type: "snapshot", snapshot: snapshot(10) });
        // Backfill already returns 11 and 12; the buffered copies are skipped, 13 is applied.
        s = eventsReducer(s, {
            type: "backfillPage",
            page: page([row(11), row(12)]),
            generation: s.backfillGeneration,
        });
        expect(s.phase).toBe("live");
        expect(s.buffer).toEqual([]);
        expect(seqs(s)).toEqual([13, 12, 11]);
        expect(s.lastSeq).toBe(13);
    });

    it("shows a buffered row the snapshot already covers without moving the cursor or marking roles stale", () => {
        let s = run([
            { type: "channel", state: "subscribed" },
            { type: "live", row: row(8, "step.started") },
            { type: "snapshot", snapshot: snapshot(10) },
        ]);
        s = eventsReducer(s, {
            type: "backfillPage",
            page: page([]),
            generation: s.backfillGeneration,
        });
        expect(seqs(s)).toEqual([8]);
        expect(s.lastSeq).toBe(10);
        expect(rolesStale(s)).toBe(false);
    });

    it("never waits for a missing seq: gaps are applied straight through", () => {
        let s = liveAt(10);
        s = run(
            [
                { type: "live", row: row(11) },
                { type: "live", row: row(15) },
                { type: "live", row: row(40) },
            ],
            s,
        );
        expect(seqs(s)).toEqual([40, 15, 11]);
        expect(s.lastSeq).toBe(40);
        expect(s.buffer).toEqual([]);
    });

    it("places a late live arrival in seq order without moving the cursor back", () => {
        let s = liveAt(10);
        s = run(
            [
                { type: "live", row: row(12) },
                { type: "live", row: row(11) },
            ],
            s,
        );
        expect(seqs(s)).toEqual([12, 11]);
        expect(s.lastSeq).toBe(12);
    });

    it("keeps only the newest events, newest first", () => {
        let s = liveAt(0);
        for (let i = 1; i <= RECENT_LIMIT + 7; i++)
            s = eventsReducer(s, { type: "live", row: row(i) });
        expect(s.recent).toHaveLength(RECENT_LIMIT);
        expect(s.recent[0]?.seq).toBe(RECENT_LIMIT + 7);
        expect(s.recent.at(-1)?.seq).toBe(8);
        // An old row below everything shown is ignored rather than resurrected.
        s = eventsReducer(s, { type: "live", row: row(3) });
        expect(s.recent.at(-1)?.seq).toBe(8);
    });
});

describe("eventsReducer: dedupe", () => {
    it("ignores a seq it already applied, from any source", () => {
        let s = liveAt(10);
        const first = row(11, "tool.invoked", { summary: "first" });
        s = run(
            [
                { type: "live", row: first },
                {
                    type: "live",
                    row: row(11, "tool.invoked", { summary: "again" }),
                },
            ],
            s,
        );
        s = eventsReducer(s, {
            type: "history",
            events: [row(11, "tool.invoked", { summary: "history" })],
        });
        expect(s.recent).toEqual([first]);
    });

    it("dedupes inside the buffer", () => {
        const s = run([
            { type: "live", row: row(5) },
            { type: "live", row: row(5) },
            { type: "live", row: row(4) },
        ]);
        expect(s.buffer.map((e) => e.seq)).toEqual([4, 5]);
    });
});

describe("eventsReducer: reconnect", () => {
    it("stops applying live rows when the channel is lost and backfills from the last applied seq on resubscribe", () => {
        let s = liveAt(10);
        s = eventsReducer(s, { type: "live", row: row(11) });
        s = eventsReducer(s, { type: "channel", state: "lost" });
        expect(s.phase).toBe("offline");

        const generation = s.backfillGeneration;
        s = eventsReducer(s, { type: "channel", state: "subscribed" });
        expect(s.phase).toBe("backfilling");
        expect(s.backfillGeneration).toBe(generation + 1);
        expect(s.lastSeq).toBe(11);

        // A live row arriving during the backfill is held until backfill catches up.
        s = eventsReducer(s, { type: "live", row: row(16) });
        expect(seqs(s)).toEqual([11]);
        s = eventsReducer(s, {
            type: "backfillPage",
            page: page([row(12), row(14)]),
            generation: s.backfillGeneration,
        });
        expect(s.phase).toBe("live");
        expect(seqs(s)).toEqual([16, 14, 12, 11]);
    });

    it("runs another round when a reconnect happens while a backfill is in flight", () => {
        let s = liveAt(10);
        s = eventsReducer(s, { type: "channel", state: "subscribed" });
        const inFlight = s.backfillGeneration;
        s = eventsReducer(s, { type: "channel", state: "lost" });
        s = eventsReducer(s, { type: "channel", state: "subscribed" });
        const request = s.backfillRequest;

        s = eventsReducer(s, {
            type: "backfillPage",
            page: page([row(11)]),
            generation: inFlight,
        });
        expect(s.phase).toBe("backfilling");
        expect(s.backfillRequest).toBe(request + 1);

        s = eventsReducer(s, {
            type: "backfillPage",
            page: page([row(12)]),
            generation: s.backfillGeneration,
        });
        expect(s.phase).toBe("live");
        expect(seqs(s)).toEqual([12, 11]);
    });

    it("asks for a retry when a backfill request fails", () => {
        let s = run([{ type: "snapshot", snapshot: snapshot(1) }]);
        const request = s.backfillRequest;
        s = eventsReducer(s, { type: "backfillFailed" });
        expect(s.phase).toBe("backfilling");
        expect(s.backfillRequest).toBe(request + 1);
    });
});

describe("eventsReducer: payload_omitted stubs", () => {
    it("shows a stub at once, asks for its row, and replaces it with the fetched row", () => {
        let s = liveAt(10);
        s = eventsReducer(s, { type: "live", row: stub(11) });
        expect(s.stubs).toEqual({ 11: 0 });
        expect(s.recent[0]?.payload_omitted).toBe(true);
        expect(s.lastSeq).toBe(11);

        const full = row(11, "tool.invoked", {
            payload: { big: "x".repeat(10) },
        });
        s = eventsReducer(s, { type: "stubResolved", row: full });
        expect(s.stubs).toEqual({});
        expect(s.recent).toEqual([full]);
    });

    it("lets a backfilled full row replace a buffered or shown stub", () => {
        let s = run([
            { type: "channel", state: "subscribed" },
            { type: "live", row: stub(11) },
            { type: "snapshot", snapshot: snapshot(10) },
        ]);
        s = eventsReducer(s, {
            type: "backfillPage",
            page: page([row(11)]),
            generation: s.backfillGeneration,
        });
        expect(s.recent).toHaveLength(1);
        expect(s.recent[0]?.payload_omitted).toBeUndefined();
        expect(s.stubs).toEqual({});
    });

    it("ignores a stub that repeats a seq already applied in full", () => {
        let s = liveAt(10);
        const full = row(11);
        s = run(
            [
                { type: "live", row: full },
                { type: "live", row: stub(11) },
            ],
            s,
        );
        expect(s.recent).toEqual([full]);
        expect(s.stubs).toEqual({});
    });

    it("gives up after the maximum attempts and keeps the stub marked unresolved", () => {
        let s = liveAt(10);
        s = eventsReducer(s, { type: "live", row: stub(11) });
        for (let i = 0; i < STUB_MAX_ATTEMPTS; i++)
            s = eventsReducer(s, { type: "stubFailed", seq: 11, reason: `network: try ${i}` });
        expect(s.stubs).toEqual({});
        expect(s.unresolvedStubs).toEqual([{ seq: 11, reason: `network: try ${STUB_MAX_ATTEMPTS - 1}` }]);
        expect(s.recent[0]?.payload_omitted).toBe(true);
    });
});

describe("eventsReducer: roles and counters come from snapshots", () => {
    it("never changes a role from an event; it marks roles stale until a newer snapshot arrives", () => {
        let s = liveAt(10);
        s = eventsReducer(s, { type: "live", row: row(11, "step.started") });
        expect(s.roles[0]?.state).toBe("idle");
        expect(rolesStale(s)).toBe(true);

        s = eventsReducer(s, {
            type: "snapshot",
            snapshot: snapshot(11, "working"),
        });
        expect(s.roles[0]?.state).toBe("working");
        expect(rolesStale(s)).toBe(false);
    });

    it("ignores a snapshot older than the roles already shown", () => {
        let s = liveAt(10);
        s = eventsReducer(s, {
            type: "snapshot",
            snapshot: snapshot(12, "working"),
        });
        s = eventsReducer(s, {
            type: "snapshot",
            snapshot: snapshot(11, "idle"),
        });
        expect(s.roles[0]?.state).toBe("working");
        expect(s.rolesSeq).toBe(12);
    });

    it("does not mark roles stale for tool events, but marks counters for system events", () => {
        let s = liveAt(10);
        s = eventsReducer(s, { type: "live", row: row(11, "tool.invoked") });
        expect(rolesStale(s)).toBe(false);
        s = eventsReducer(s, {
            type: "live",
            row: row(12, "system.ai_paused", {
                role_key: null,
                actor: "user:1",
            }),
        });
        expect(s.countersDirtySeq).toBe(12);
        expect(rolesStale(s)).toBe(false);
    });

    it("keeps run activity from the snapshot (working_steps, current_step)", () => {
        let s = liveAt(10);
        const snap = snapshot(11, "working");
        snap.active_runs = [{ id: "r1", client_id: null, definition_key: "occasion_brief", status: "running", created_at: null, working_steps: 1, current_step: { key: "research", role_key: "researcher", status: "running" } }];
        s = eventsReducer(s, { type: "snapshot", snapshot: snap });
        expect(s.activeRuns[0]?.working_steps).toBe(1);
        expect(s.activeRuns[0]?.current_step?.role_key).toBe("researcher");
    });
});

describe("eventsReducer: limits and failures", () => {
    it("caps the buffer and, on overflow, runs one more backfill round instead of going live", () => {
        let s = run([{ type: "channel", state: "subscribed" }]);
        for (let i = 1; i <= BUFFER_LIMIT + 1; i++) s = eventsReducer(s, { type: "live", row: row(100 + i) });
        expect(s.buffer.length).toBeLessThanOrEqual(BUFFER_LIMIT);
        expect(s.bufferOverflowed).toBe(true);

        s = eventsReducer(s, { type: "snapshot", snapshot: snapshot(10) });
        const request = s.backfillRequest;
        s = eventsReducer(s, { type: "backfillPage", page: page([row(11)]), generation: s.backfillGeneration });
        expect(s.phase).toBe("backfilling");
        expect(s.bufferOverflowed).toBe(false);
        expect(s.backfillRequest).toBe(request + 1);

        s = eventsReducer(s, { type: "backfillPage", page: page([row(12)]), generation: s.backfillGeneration });
        expect(s.phase).toBe("live");
    });

    it("counts backfill failures for backoff and resets them on success", () => {
        let s = run([{ type: "snapshot", snapshot: snapshot(1) }]);
        s = run([{ type: "backfillFailed" }, { type: "backfillFailed" }], s);
        expect(s.backfillFailures).toBe(2);
        s = eventsReducer(s, { type: "backfillPage", page: page([]), generation: s.backfillGeneration });
        expect(s.backfillFailures).toBe(0);
    });

    it("stops on a contract error instead of retrying, and restarts on a new subscription", () => {
        let s = run([{ type: "channel", state: "subscribed" }, { type: "snapshot", snapshot: snapshot(1) }]);
        s = eventsReducer(s, { type: "stalled", reason: "contract_mismatch: Unexpected response shape" });
        expect(s.phase).toBe("stalled");
        const request = s.backfillRequest;
        s = eventsReducer(s, { type: "backfillFailed" });
        s = eventsReducer(s, { type: "resync" });
        expect(s.backfillRequest).toBe(request);
        expect(s.phase).toBe("stalled");
        s = eventsReducer(s, { type: "channel", state: "subscribed" });
        expect(s.phase).toBe("backfilling");
        expect(s.stalledReason).toBeNull();
    });

    it("resyncs from live by starting a round; a round already running is not restarted", () => {
        let s = liveAt(5);
        s = eventsReducer(s, { type: "resync" });
        expect(s.phase).toBe("backfilling");
        const generation = s.backfillGeneration;
        s = eventsReducer(s, { type: "resync" });
        expect(s.backfillGeneration).toBe(generation);
    });

    it("does not drop a malformed broadcast while not live: one more round runs before going live", () => {
        let s = run([{ type: "channel", state: "subscribed" }, { type: "snapshot", snapshot: snapshot(5) }]);
        expect(s.phase).toBe("backfilling");
        // The unreadable message may be newer than the round in flight.
        s = eventsReducer(s, { type: "resync" });
        expect(s.bufferOverflowed).toBe(true);
        const request = s.backfillRequest;
        s = eventsReducer(s, { type: "backfillPage", page: page([row(6)]), generation: s.backfillGeneration });
        expect(s.phase).toBe("backfilling");
        expect(s.backfillRequest).toBe(request + 1);
        s = eventsReducer(s, { type: "backfillPage", page: page([row(7)]), generation: s.backfillGeneration });
        expect(s.phase).toBe("live");
        expect(s.recent.map((e) => e.seq)).toEqual([7, 6]);
    });

    it("marks a malformed broadcast before the snapshot too, and ignores it once stalled", () => {
        let s = eventsReducer(initialEventsState, { type: "resync" });
        expect(s.bufferOverflowed).toBe(true);
        s = eventsReducer({ ...s, phase: "stalled" }, { type: "resync" });
        expect(s.phase).toBe("stalled");
    });
});
