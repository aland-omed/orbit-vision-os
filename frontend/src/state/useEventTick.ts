import { useEffect, useRef, useState } from "react";
import type { EventRow } from "../api/schemas";
import { useEventsOptional } from "./EventsProvider";

export const PANEL_REFRESH_MS = 400;
/** A steady stream of events still refreshes at least this often (debounce `maxWait`). */
export const PANEL_REFRESH_MAX_WAIT_MS = 2000;

/** Event types after which a role's panel tabs may read differently. */
export function touchesRole(row: EventRow, roleKey: string): boolean {
    const relevant =
        row.type.startsWith("step.") ||
        row.type === "tool.invoked" ||
        row.type === "handoff.created";
    if (!relevant) return false;
    if (row.role_key === roleKey) return true;
    // A handoff is recorded on the sender's step; the receiver's Interactions tab changes too.
    if (row.type === "handoff.created") {
        const p = row.payload;
        return p.to_role === roleKey || p.from_role === roleKey;
    }
    return false;
}

/**
 * A counter that goes up (debounced) after the events reducer applies a row matching `match`.
 * Components refetch from the API when it changes; the rows themselves are never used as data,
 * because the panel shows only what the API reads from Postgres.
 */
export function useEventTick(
    match: ((row: EventRow) => boolean) | null,
    debounceMs = PANEL_REFRESH_MS,
    maxWaitMs = PANEL_REFRESH_MAX_WAIT_MS,
): number {
    const events = useEventsOptional();
    const log = events?.state.appliedLog;
    const serial = events?.state.appliedSerial ?? 0;
    const [tick, setTick] = useState(0);
    const matchRef = useRef(match);
    useEffect(() => {
        matchRef.current = match;
    }, [match]);
    // Only rows applied after this hook mounted count; earlier ones are already in the first read.
    const seen = useRef<number | null>(null);
    const timer = useRef<number | null>(null);
    /** When the first matching row of the pending batch arrived. */
    const firstAt = useRef<number | null>(null);

    useEffect(() => {
        if (seen.current === null || serial < seen.current) {
            seen.current = serial;
            return;
        }
        const fn = matchRef.current;
        let hit = false;
        if (fn && log) {
            for (const entry of log) {
                if (entry.serial > seen.current && fn(entry.row)) {
                    hit = true;
                    break;
                }
            }
        }
        seen.current = serial;
        if (!hit) return;
        const now = Date.now();
        firstAt.current ??= now;
        const delay = Math.max(
            0,
            Math.min(debounceMs, firstAt.current + maxWaitMs - now),
        );
        if (timer.current !== null) window.clearTimeout(timer.current);
        timer.current = window.setTimeout(() => {
            timer.current = null;
            firstAt.current = null;
            setTick((n) => n + 1);
        }, delay);
    }, [log, serial, debounceMs, maxWaitMs]);

    useEffect(
        () => () => {
            if (timer.current !== null) window.clearTimeout(timer.current);
        },
        [],
    );
    return tick;
}
