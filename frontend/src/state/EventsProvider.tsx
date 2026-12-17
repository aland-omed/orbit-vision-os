import {
    createContext,
    type ReactNode,
    useCallback,
    useContext,
    useEffect,
    useReducer,
    useRef,
    useState,
} from "react";
import { fetchEvents, fetchSnapshot } from "../api/endpoints";
import { ApiError } from "../api/http";
import { eventRowSchema } from "../api/schemas";
import { connectOfficeChannel, reverbConfig } from "../realtime/officeChannel";
import {
    type EventsState,
    eventsReducer,
    initialEventsState,
    RECENT_LIMIT,
    rolesStale,
} from "./events";

/** How the live channel is doing, separate from the reducer's sync phase. */
export type RealtimeStatus =
    "unconfigured" | "connecting" | "subscribed" | "lost" | "auth_failed";

export interface EventsContextValue {
    state: EventsState;
    realtime: RealtimeStatus;
    snapshotError: string | null;
    historyError: boolean;
    retrySnapshot: () => void;
}

const EventsContext = createContext<EventsContextValue | null>(null);

export const RETRY_MS = 2000;
export const MAX_RETRY_MS = 60_000;
const ROLES_DEBOUNCE_MS = 150;

/** 2 s, 4 s, 8 s ... up to a minute. */
export function backoffMs(failures: number): number {
    return failures <= 0
        ? 0
        : Math.min(MAX_RETRY_MS, RETRY_MS * 2 ** (failures - 1));
}

/**
 * Answers that will not change on retry: the server and this build disagree on the contract, or
 * the server refused the request for good (4xx other than 408 and 429, e.g. 403 or 404). Server
 * errors (5xx), timeouts and network failures are retried with backoff.
 */
export function isPermanentError(err: unknown): err is ApiError {
    if (!(err instanceof ApiError)) return false;
    if (err.code === "contract_mismatch") return true;
    return err.status >= 400 && err.status < 500 && err.status !== 408 && err.status !== 429;
}

function reasonOf(err: unknown): string {
    if (err instanceof ApiError) return `${err.code}: ${err.message}`;
    return err instanceof Error ? err.message : String(err);
}

/**
 * Wires the events reducer to its three sources: the office snapshot, backfill pages and the
 * Reverb `office` channel. The reducer decides what is needed (backfill rounds, stub rows, fresh
 * role states); this component only performs those fetches and reports the results back.
 */
export function EventsProvider({ children }: { children: ReactNode }) {
    const [state, dispatch] = useReducer(eventsReducer, initialEventsState);
    const stateRef = useRef(state);
    useEffect(() => {
        stateRef.current = state;
    }, [state]);
    const [realtime, setRealtime] = useState<RealtimeStatus>(() =>
        reverbConfig() ? "connecting" : "unconfigured",
    );
    const [snapshotError, setSnapshotError] = useState<string | null>(null);
    const [historyError, setHistoryError] = useState(false);
    const [snapshotAttempt, setSnapshotAttempt] = useState(0);

    // 1. Live channel. Subscribed first, so nothing published after the snapshot is lost: arrivals
    //    are buffered by the reducer until the snapshot and backfill have caught up.
    useEffect(() => {
        const config = reverbConfig();
        if (!config) return;
        return connectOfficeChannel(config, {
            onEvent: (raw) => {
                const row = eventRowSchema.safeParse(raw);
                if (row.success) dispatch({ type: "live", row: row.data });
                // A malformed broadcast is dropped; a backfill round reads the row from the API.
                else dispatch({ type: "resync" });
            },
            onSubscribed: () => {
                setRealtime("subscribed");
                dispatch({ type: "channel", state: "subscribed" });
            },
            onLost: () => {
                setRealtime("lost");
                dispatch({ type: "channel", state: "lost" });
            },
            onAuthFailed: () => setRealtime("auth_failed"),
        });
    }, []);

    // 2. Snapshot, then the ledger tail at or below its cursor.
    useEffect(() => {
        let cancelled = false;
        fetchSnapshot()
            .then(async (snapshot) => {
                if (cancelled) return;
                setSnapshotError(null);
                dispatch({ type: "snapshot", snapshot });
                if (snapshot.last_seq === 0) return;
                try {
                    // Seqs are unique, so a 500-wide window holds at most 500 rows: one request is enough.
                    const page = await fetchEvents(
                        Math.max(0, snapshot.last_seq - 500),
                        500,
                    );
                    if (cancelled) return;
                    const tail = page.events
                        .filter((e) => e.seq <= snapshot.last_seq)
                        .slice(-RECENT_LIMIT);
                    dispatch({ type: "history", events: tail });
                } catch {
                    if (!cancelled) setHistoryError(true);
                }
            })
            .catch((err: unknown) => {
                if (!cancelled) setSnapshotError(reasonOf(err));
            });
        return () => {
            cancelled = true;
        };
    }, [snapshotAttempt]);

    // Timers survive effect re-runs (a round in flight must still land) but never the provider:
    // on unmount every pending retry is cleared and late answers are ignored.
    const disposed = useRef(false);
    const timers = useRef(new Set<number>());
    const later = useCallback((fn: () => void, ms: number) => {
        const id = window.setTimeout(() => {
            timers.current.delete(id);
            if (!disposed.current) fn();
        }, ms);
        timers.current.add(id);
    }, []);
    const safeDispatch = useCallback((action: Parameters<typeof dispatch>[0]) => {
        if (!disposed.current) dispatch(action);
    }, []);
    useEffect(() => {
        disposed.current = false;
        const pending = timers.current;
        return () => {
            disposed.current = true;
            for (const id of pending) window.clearTimeout(id);
            pending.clear();
        };
    }, []);

    // 3. Backfill rounds requested by the reducer, with exponential backoff after failures and a
    //    terminal stop on errors that retrying cannot fix.
    const backfillInFlight = useRef(false);
    useEffect(() => {
        if (!state.initialized || state.phase !== "backfilling" || backfillInFlight.current) return;
        backfillInFlight.current = true;
        // Leave the in-flight state before dispatching, so the round the answer asks for is not skipped.
        const settle = (action: Parameters<typeof dispatch>[0]) => {
            backfillInFlight.current = false;
            safeDispatch(action);
        };
        const runRound = () => {
            const current = stateRef.current;
            const generation = current.backfillGeneration;
            fetchEvents(current.lastSeq).then(
                (page) => settle({ type: "backfillPage", page, generation }),
                (err: unknown) => settle(isPermanentError(err) ? { type: "stalled", reason: reasonOf(err) } : { type: "backfillFailed" }),
            );
        };
        const delay = backoffMs(state.backfillFailures);
        if (delay === 0) runRound();
        else later(runRound, delay);
    }, [state.backfillRequest, state.initialized, state.phase, state.backfillFailures, later, safeDispatch]);

    // 4. Stub rows: fetch exactly that seq (`after = seq - 1, limit = 1`), waiting longer before
    //    each retry, and passing the reason on when it fails.
    const stubInFlight = useRef(new Set<number>());
    useEffect(() => {
        for (const [key, attempts] of Object.entries(state.stubs)) {
            const seq = Number(key);
            if (stubInFlight.current.has(seq)) continue;
            stubInFlight.current.add(seq);
            // Leave the in-flight set before dispatching, so the next attempt is not skipped.
            const settle = (action: Parameters<typeof dispatch>[0]) => {
                stubInFlight.current.delete(seq);
                safeDispatch(action);
            };
            const attempt = () => {
                fetchEvents(seq - 1, 1).then(
                    (page) => {
                        const row = page.events[0];
                        if (row && row.seq === seq && row.payload_omitted !== true) settle({ type: "stubResolved", row });
                        else settle({ type: "stubFailed", seq, reason: "not_found: the row was not returned by /office/events" });
                    },
                    (err: unknown) => settle({ type: "stubFailed", seq, reason: reasonOf(err) }),
                );
            };
            if (attempts === 0) attempt();
            else later(attempt, backoffMs(attempts));
        }
    }, [state.stubs, later, safeDispatch]);

    // 5. Role states come only from snapshots; re-read when an applied event may have changed them.
    //    A request made while one is in flight is not dropped: when the fetch returns, it runs
    //    again if the roles are still older than the newest role event. Failures back off like
    //    backfill (2 s doubling to 60 s) and retry only while the roles are still stale; an error
    //    that retrying cannot fix stops the stream. Unmount clears the pending retry.
    const stale = rolesStale(state);
    const refreshRoles = useRef<() => void>(() => undefined);
    useEffect(() => {
        let inFlight = false;
        let failures = 0;
        const run = () => {
            if (inFlight || disposed.current) return;
            inFlight = true;
            fetchSnapshot().then(
                (snapshot) => {
                    inFlight = false;
                    failures = 0;
                    safeDispatch({ type: "snapshot", snapshot });
                    if (snapshot.last_seq < stateRef.current.rolesDirtySeq) later(run, ROLES_DEBOUNCE_MS);
                },
                (err: unknown) => {
                    inFlight = false;
                    if (isPermanentError(err)) {
                        safeDispatch({ type: "stalled", reason: reasonOf(err) });
                        return;
                    }
                    failures += 1;
                    if (rolesStale(stateRef.current)) later(run, backoffMs(failures));
                },
            );
        };
        refreshRoles.current = run;
    }, [later, safeDispatch]);
    useEffect(() => {
        if (!stale) return;
        const timer = window.setTimeout(() => refreshRoles.current(), ROLES_DEBOUNCE_MS);
        return () => window.clearTimeout(timer);
    }, [stale, state.rolesDirtySeq]);

    const retrySnapshot = useCallback(
        () => setSnapshotAttempt((n) => n + 1),
        [],
    );

    return (
        <EventsContext.Provider
            value={{
                state,
                realtime,
                snapshotError,
                historyError,
                retrySnapshot,
            }}
        >
            {children}
        </EventsContext.Provider>
    );
}

export function useEvents(): EventsContextValue {
    const value = useContext(EventsContext);
    if (!value) throw new Error("useEvents outside EventsProvider");
    return value;
}

/** For components that also render for roles without office access (no provider mounted). */
export function useEventsOptional(): EventsContextValue | null {
    return useContext(EventsContext);
}
