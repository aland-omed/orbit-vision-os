import type {
    ActiveRun,
    EventRow,
    EventsPage,
    Snapshot,
    SnapshotRole,
} from "../api/schemas";

/**
 * The single events reducer (docs/PROTOCOLS.md section 8). It is fed by three sources:
 *
 * - the office snapshot (role states, active runs, `last_seq`),
 * - backfill pages from `GET /office/events?after=`,
 * - live `office.event` messages from Reverb.
 *
 * Rules it enforces:
 *
 * - Events are applied in `seq` order. Live arrivals that come in while the reducer is not live
 *   (before the snapshot, during backfill, after a reconnect) are buffered and drained in `seq`
 *   order once backfill has caught up, skipping anything backfill already applied.
 * - The buffer is capped. On overflow it is dropped and one more backfill round runs before
 *   going live, so nothing committed is lost (backfill reads every row after the cursor).
 * - Dedupe by `seq`: a `seq` that was already applied is ignored (a full row may still replace a
 *   stub with the same `seq`).
 * - Gaps in `seq` are normal (rolled-back transactions), so the reducer never waits for a
 *   missing `seq`. Because events commit in `seq` order, backfilling after the last applied
 *   `seq` misses nothing.
 * - On reconnect (a new channel subscription) it backfills from the last applied `seq` before
 *   applying live events again.
 * - A broadcast stub (`payload_omitted: true`) is shown at once with its summary and its full row
 *   is fetched by `seq`; the fetched row replaces it. Failures are retried with a delay and the
 *   reason is kept when the reducer gives up.
 * - Role states come only from snapshots (they are derived from `run_steps`, not from events).
 *   An applied event that can change a role marks the roles stale, and the provider re-reads the
 *   snapshot. A snapshot older than the roles already shown is ignored.
 * - A response that does not match the API contract stops the stream (`stalled`) instead of
 *   retrying in a loop; a reload or a new subscription starts it again.
 *
 * The reducer is pure; `EventsProvider` performs the fetches it asks for.
 */

export const RECENT_LIMIT = 50;
export const BUFFER_LIMIT = 500;
export const STUB_MAX_ATTEMPTS = 3;
/** Entries kept in `appliedLog`; far above one backfill page, so the office never misses a row between renders. */
export const APPLIED_LOG_LIMIT = 2000;

/**
 * How an applied row reached the page: over Reverb while the page was open (`live`), from a
 * backfill page or a stub fetch (`backfill`), or as the ledger tail loaded with the page
 * (`history`). Only `live` rows may animate or be announced in the office.
 */
export type ArrivedVia = "live" | "backfill" | "history";

export interface AppliedEntry {
    /** 1, 2, 3, ... in apply order; consumers remember the last serial they read. */
    serial: number;
    row: EventRow;
    via: ArrivedVia;
}

export type SyncPhase =
    "connecting" | "backfilling" | "live" | "offline" | "stalled";
export type ChannelState = "idle" | "subscribed" | "lost";

export interface UnresolvedStub {
    seq: number;
    reason: string;
}

export interface EventsState {
    /** True once the first snapshot has been applied. */
    initialized: boolean;
    phase: SyncPhase;
    channel: ChannelState;
    /** The snapshot cursor at first load; rows above it arrived while the page was open. */
    cursorAtLoad: number | null;
    /** Highest `seq` applied; backfill continues after it. */
    lastSeq: number;
    roles: SnapshotRole[];
    /** `last_seq` of the snapshot the roles came from. */
    rolesSeq: number;
    activeRuns: ActiveRun[];
    /** `pending_approvals` of the snapshot the roles came from (shape fixed by p1.approval). */
    pendingApprovals: unknown[];
    /** Highest applied `seq` of an event that can change roles or runs; above `rolesSeq` = stale. */
    rolesDirtySeq: number;
    /** Highest applied `seq` of an event that can change a top-bar counter. */
    countersDirtySeq: number;
    /** The newest applied events, newest first, unique by `seq`. For display only (the ledger). */
    recent: EventRow[];
    /**
     * Every applied row in apply order, tagged with how it arrived, at most APPLIED_LOG_LIMIT.
     * The office drains it by `serial`; unlike `recent` it never drops a row of a long backfill.
     */
    appliedLog: AppliedEntry[];
    /** Serial of the newest `appliedLog` entry (0 when none). */
    appliedSerial: number;
    /** Live arrivals held while not live, ascending by `seq`, unique by `seq`, at most BUFFER_LIMIT. */
    buffer: EventRow[];
    /** Set when the buffer overflowed; one more backfill round runs before going live. */
    bufferOverflowed: boolean;
    /** Bumped whenever a backfill round is needed; the provider fetches on change. */
    backfillRequest: number;
    /** Bumped when a new round must start even if one is in flight (reconnect). */
    backfillGeneration: number;
    /** Consecutive failed backfill rounds; the provider waits longer after each. */
    backfillFailures: number;
    /** Stubs whose full row is still being fetched, by `seq`, with failed attempts so far. */
    stubs: Record<number, number>;
    /** Stubs whose row could not be fetched, with the last reason; shown with a note. */
    unresolvedStubs: UnresolvedStub[];
    /** Why the stream stopped, when `phase` is `stalled`. */
    stalledReason: string | null;
}

export type EventsAction =
    | { type: "snapshot"; snapshot: Snapshot }
    | { type: "history"; events: EventRow[] }
    | { type: "live"; row: EventRow }
    | { type: "backfillPage"; page: EventsPage; generation: number }
    | { type: "backfillFailed" }
    | { type: "channel"; state: "subscribed" | "lost" }
    | { type: "stubResolved"; row: EventRow }
    | { type: "stubFailed"; seq: number; reason: string }
    /** A live message could not be read; fetch from the cursor instead of trusting it. */
    | { type: "resync" }
    /** A response broke the API contract; retrying would loop on the same answer. */
    | { type: "stalled"; reason: string }
    | { type: "reset" };

export const initialEventsState: EventsState = {
    initialized: false,
    phase: "connecting",
    channel: "idle",
    cursorAtLoad: null,
    lastSeq: 0,
    roles: [],
    rolesSeq: -1,
    activeRuns: [],
    pendingApprovals: [],
    rolesDirtySeq: 0,
    countersDirtySeq: 0,
    recent: [],
    appliedLog: [],
    appliedSerial: 0,
    buffer: [],
    bufferOverflowed: false,
    backfillRequest: 0,
    backfillGeneration: 0,
    backfillFailures: 0,
    stubs: {},
    unresolvedStubs: [],
    stalledReason: null,
};

const ROLE_EVENT =
    /^(step|run|approval|handoff|review|revision|consultation)\./;
const COUNTER_EVENT = /^(step|run|approval|system|publish)\./;

export function isStub(row: EventRow): boolean {
    return row.payload_omitted === true;
}

/** Inserts into the newest-first list, replacing a stub with a full row of the same `seq`. */
function mergeRecent(recent: EventRow[], row: EventRow): EventRow[] {
    const at = recent.findIndex((e) => e.seq === row.seq);
    if (at !== -1) {
        const existing = recent[at];
        if (existing && isStub(existing) && !isStub(row)) {
            const next = recent.slice();
            next[at] = row;
            return next;
        }
        return recent;
    }
    const oldest = recent[recent.length - 1];
    if (recent.length >= RECENT_LIMIT && oldest && row.seq < oldest.seq)
        return recent;
    const next = recent.slice();
    let i = 0;
    while (i < next.length && (next[i]?.seq ?? 0) > row.seq) i++;
    next.splice(i, 0, row);
    return next.length > RECENT_LIMIT ? next.slice(0, RECENT_LIMIT) : next;
}

function addToBuffer(state: EventsState, row: EventRow): EventsState {
    const { buffer } = state;
    const at = buffer.findIndex((e) => e.seq === row.seq);
    if (at !== -1) {
        const existing = buffer[at];
        if (existing && isStub(existing) && !isStub(row)) {
            const next = buffer.slice();
            next[at] = row;
            return { ...state, buffer: next };
        }
        return state;
    }
    if (buffer.length >= BUFFER_LIMIT) {
        // Dropping is safe: backfill reads every committed row after the cursor.
        return { ...state, buffer: [], bufferOverflowed: true };
    }
    return { ...state, buffer: [...buffer, row].sort((a, b) => a.seq - b.seq) };
}

function logApplied(
    state: EventsState,
    row: EventRow,
    via: ArrivedVia,
): EventsState {
    const serial = state.appliedSerial + 1;
    const log = [...state.appliedLog, { serial, row, via }];
    return {
        ...state,
        appliedSerial: serial,
        appliedLog:
            log.length > APPLIED_LOG_LIMIT
                ? log.slice(log.length - APPLIED_LOG_LIMIT)
                : log,
    };
}

/** Applies one row whose `seq` is new (above `lastSeq`) or a late arrival below it. */
function apply(
    state: EventsState,
    row: EventRow,
    via: ArrivedVia,
): EventsState {
    const known = state.recent.find((e) => e.seq === row.seq);
    if (known && !(isStub(known) && !isStub(row))) return state;
    if (row.seq <= state.lastSeq && !known) {
        const oldest = state.recent[state.recent.length - 1];
        // Older than everything still shown and below the cursor: it was already applied once.
        if (
            state.recent.length >= RECENT_LIMIT &&
            oldest &&
            row.seq < oldest.seq
        )
            return state;
    }

    const next: EventsState = {
        ...state,
        recent: mergeRecent(state.recent, row),
    };
    if (row.seq > next.lastSeq) next.lastSeq = row.seq;

    if (isStub(row)) {
        if (next.stubs[row.seq] === undefined)
            next.stubs = { ...next.stubs, [row.seq]: 0 };
    } else if (next.stubs[row.seq] !== undefined) {
        const { [row.seq]: _resolved, ...rest } = next.stubs;
        next.stubs = rest;
    }

    if (ROLE_EVENT.test(row.type) && row.seq > next.rolesDirtySeq)
        next.rolesDirtySeq = row.seq;
    if (COUNTER_EVENT.test(row.type) && row.seq > next.countersDirtySeq)
        next.countersDirtySeq = row.seq;
    return logApplied(next, row, via);
}

function startBackfill(state: EventsState): EventsState {
    return {
        ...state,
        phase: "backfilling",
        stalledReason: null,
        backfillGeneration: state.backfillGeneration + 1,
        backfillRequest: state.backfillRequest + 1,
    };
}

/** After backfill has caught up: apply buffered live rows in `seq` order, then go live. */
function drain(state: EventsState): EventsState {
    let next: EventsState = { ...state, buffer: [] };
    // `apply` ignores rows backfill already applied (dedupe by seq). Buffered rows came over Reverb.
    for (const row of state.buffer) next = apply(next, row, "live");
    next.phase = next.channel === "subscribed" ? "live" : "offline";
    return next;
}

export function eventsReducer(
    state: EventsState,
    action: EventsAction,
): EventsState {
    switch (action.type) {
        case "reset":
            return initialEventsState;

        case "snapshot": {
            const { snapshot } = action;
            if (!state.initialized) {
                // Backfill from the snapshot cursor: anything committed after it is fetched, and live
                // arrivals buffered so far are drained after that.
                return startBackfill({
                    ...state,
                    initialized: true,
                    cursorAtLoad: snapshot.last_seq,
                    lastSeq: snapshot.last_seq,
                    roles: snapshot.roles,
                    rolesSeq: snapshot.last_seq,
                    activeRuns: snapshot.active_runs,
                    pendingApprovals: snapshot.pending_approvals,
                });
            }
            // A later re-read for role states. Never let an older snapshot overwrite newer roles.
            if (snapshot.last_seq < state.rolesSeq) return state;
            return {
                ...state,
                roles: snapshot.roles,
                rolesSeq: snapshot.last_seq,
                activeRuns: snapshot.active_runs,
                pendingApprovals: snapshot.pending_approvals,
            };
        }

        case "history": {
            // The tail of the ledger at load time (rows at or below the snapshot cursor). These are
            // shown only; they do not move the cursor or mark anything stale.
            let next: EventsState = state;
            for (const row of action.events) {
                const recent = mergeRecent(next.recent, row);
                if (recent === next.recent) continue;
                // Logged for the office as history: detail such as block reasons, never animated.
                next = logApplied({ ...next, recent }, row, "history");
            }
            return next;
        }

        case "live": {
            if (!state.initialized || state.phase !== "live")
                return addToBuffer(state, action.row);
            return apply(state, action.row, "live");
        }

        case "backfillPage": {
            if (state.phase === "stalled") return state;
            let next: EventsState = { ...state, backfillFailures: 0 };
            const rows = [...action.page.events].sort((a, b) => a.seq - b.seq);
            for (const row of rows) {
                if (row.seq > next.lastSeq || next.stubs[row.seq] !== undefined)
                    next = apply(next, row, "backfill");
            }
            if (action.page.has_more)
                return { ...next, backfillRequest: next.backfillRequest + 1 };
            if (
                action.generation !== next.backfillGeneration ||
                next.bufferOverflowed
            ) {
                // A reconnect happened while this round was in flight, or live rows were dropped from a
                // full buffer: run another round from here before going live.
                return {
                    ...next,
                    bufferOverflowed: false,
                    backfillRequest: next.backfillRequest + 1,
                };
            }
            return drain(next);
        }

        case "backfillFailed":
            if (state.phase === "stalled") return state;
            // The provider waits longer after each failure before acting on the new request.
            return {
                ...state,
                backfillFailures: state.backfillFailures + 1,
                backfillRequest: state.backfillRequest + 1,
            };

        case "stalled":
            return {
                ...state,
                phase: "stalled",
                stalledReason: action.reason,
                buffer: [],
            };

        case "resync":
            // From live: start a round now. Otherwise (connecting, backfilling, offline) the
            // dropped message may be newer than the round in flight, so one more round runs
            // before going live, exactly as after a buffer overflow.
            if (state.phase === "stalled") return state;
            if (state.initialized && state.phase === "live")
                return startBackfill(state);
            return { ...state, bufferOverflowed: true };

        case "channel": {
            if (action.state === "lost") {
                return {
                    ...state,
                    channel: "lost",
                    phase: state.phase === "live" ? "offline" : state.phase,
                };
            }
            const next: EventsState = { ...state, channel: "subscribed" };
            // A (re)subscription may have missed events published before it; backfill first.
            return next.initialized ? startBackfill(next) : next;
        }

        case "stubResolved": {
            if (state.stubs[action.row.seq] === undefined || isStub(action.row))
                return state;
            // Fetched by seq: its lifecycle already applied from the stub; the detail never animates.
            return apply(state, action.row, "backfill");
        }

        case "stubFailed": {
            const attempts = state.stubs[action.seq];
            if (attempts === undefined) return state;
            if (attempts + 1 >= STUB_MAX_ATTEMPTS) {
                const { [action.seq]: _gone, ...rest } = state.stubs;
                return {
                    ...state,
                    stubs: rest,
                    unresolvedStubs: [
                        ...state.unresolvedStubs,
                        { seq: action.seq, reason: action.reason },
                    ],
                };
            }
            return {
                ...state,
                stubs: { ...state.stubs, [action.seq]: attempts + 1 },
            };
        }
    }
}

/** True when an applied event may have changed role states that the shown snapshot predates. */
export function rolesStale(state: EventsState): boolean {
    return state.initialized && state.rolesDirtySeq > state.rolesSeq;
}
