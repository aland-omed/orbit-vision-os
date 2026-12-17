import { useEffect, useReducer, useRef } from "react";
import type { EventsState } from "../state/events";
import {
    initialOfficeState,
    type OfficeAction,
    officeReducer,
    type OfficeState,
} from "./officeReducer";

/**
 * Feeds the office reducer from the events provider's state. Two inputs:
 *
 * - every snapshot the provider applies (role states from `run_steps`) re-baselines the office;
 * - every row the events reducer applies, read from its `appliedLog` by serial, so a backfill page
 *   longer than the ledger's display list still reaches the office row by row (the ledger's
 *   `recent` keeps only the newest 50 and would drop lifecycle events).
 *
 * Only rows that arrived over Reverb (`via: "live"`) may animate or be announced; backfilled and
 * history rows apply their state silently. The office reducer is idempotent by `seq`, so a row
 * passed twice is harmless. If the log ever wrapped between two renders, the rows lost were
 * applied by the events reducer and the snapshot re-read it triggers re-baselines the office.
 */
export function useOfficeFromEvents(
    events: EventsState,
): [OfficeState, (action: OfficeAction) => void] {
    const [office, dispatch] = useReducer(officeReducer, initialOfficeState);

    useEffect(() => {
        if (!events.initialized) return;
        dispatch({
            type: "snapshot",
            snapshot: {
                roles: events.roles,
                active_runs: events.activeRuns,
                pending_approvals: events.pendingApprovals,
                last_seq: events.rolesSeq,
            },
        });
    }, [
        events.initialized,
        events.roles,
        events.activeRuns,
        events.pendingApprovals,
        events.rolesSeq,
    ]);

    /** Serial of the last `appliedLog` entry passed on. */
    const consumed = useRef(0);
    useEffect(() => {
        if (!events.initialized) return;
        // The events state was reset (sign-out): start over.
        if (events.appliedSerial < consumed.current) consumed.current = 0;
        for (const entry of events.appliedLog) {
            if (entry.serial <= consumed.current) continue;
            dispatch({
                type: "event",
                row: entry.row,
                animate: entry.via === "live",
            });
        }
        consumed.current = events.appliedSerial;
    }, [events.initialized, events.appliedLog, events.appliedSerial]);

    return [office, dispatch];
}
