import type { EventRow, SnapshotRole } from "../api/schemas";
import {
    initialOfficeState,
    type OfficeSnapshot,
    type OfficeState,
    officeReducer,
} from "./officeReducer";

/**
 * Replay of a day of recorded events through the same reducer as the live office (p5.flow_replay).
 *
 * - The baseline is "every role idle, no runs, nothing pending", the state before the day's first
 *   event, and the events are applied in `seq` order exactly as they were recorded. A replay that
 *   starts at a day boundary therefore needs the day to start with no open run; a run that began
 *   the evening before shows only the events of the replayed day (the reducer treats an unknown
 *   step as existing), which the scrubber's banner states.
 * - There is no network access in here. The page loads the day's events once, then this engine
 *   answers every scrub and every play tick from memory.
 * - Checkpoints every `STRIDE` events make scrubbing backwards cost at most `STRIDE` reductions.
 */

const STRIDE = 25;

export function idleSnapshot(
    roles: { key: string; name: string; department: string }[],
    lastSeq: number,
): OfficeSnapshot {
    const idle: SnapshotRole[] = roles.map((r) => ({
        key: r.key,
        name: r.name,
        department: r.department,
        state: "idle",
        active_steps: 0,
        since_seq: null,
    }));
    return {
        roles: idle,
        active_runs: [],
        pending_approvals: [],
        last_seq: lastSeq,
    };
}

export class ReplayEngine {
    readonly events: EventRow[];
    private readonly base: OfficeState;
    private readonly checkpoints = new Map<number, OfficeState>();

    constructor(
        events: EventRow[],
        roles: { key: string; name: string; department: string }[],
    ) {
        // Idempotent by seq and in recorded order, whatever order the pages arrived in.
        const bySeq = new Map<number, EventRow>();
        for (const e of events) bySeq.set(e.seq, e);
        this.events = [...bySeq.values()].sort((a, b) => a.seq - b.seq);
        const first = this.events[0]?.seq ?? 1;
        this.base = officeReducer(initialOfficeState, {
            type: "snapshot",
            snapshot: idleSnapshot(roles, first - 1),
        });
        this.checkpoints.set(0, this.base);
    }

    get length(): number {
        return this.events.length;
    }

    /**
     * The office after the first `count` events (0 = before the day). `animate` queues the
     * transitions of the last event only, for play; a scrub passes false and queues nothing.
     */
    stateAt(count: number, animate = false): OfficeState {
        const target = Math.max(
            0,
            Math.min(this.events.length, Math.floor(count)),
        );
        let start = target - (target % STRIDE);
        while (start > 0 && !this.checkpoints.has(start)) start -= STRIDE;
        let state = this.checkpoints.get(start) ?? this.base;
        for (let i = start; i < target; i++) {
            const row = this.events[i];
            if (!row) continue;
            // The last event may animate (play); everything before it is history.
            const live = animate && i === target - 1;
            state = officeReducer(state, { type: "event", row, animate: live });
            if ((i + 1) % STRIDE === 0 && !live && !this.checkpoints.has(i + 1))
                this.checkpoints.set(i + 1, state);
        }
        return state;
    }

    /** `occurred_at` of the last applied event (the replay clock), null before the first. */
    clockAt(count: number): string | null {
        const applied = Math.min(this.events.length, count);
        return applied < 1
            ? null
            : (this.events[applied - 1]?.occurred_at ?? null);
    }
}

/** Local-day window `[from, to)` as ISO instants for `GET /office/events?from=&to=`. */
export function dayWindow(day: string): { from: string; to: string } | null {
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(day);
    if (!m) return null;
    const start = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
    const end = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]) + 1);
    if (Number.isNaN(start.getTime())) return null;
    return { from: start.toISOString(), to: end.toISOString() };
}

/** Today's local date as `YYYY-MM-DD`. */
export function todayLocal(now: Date = new Date()): string {
    const p = (n: number) => String(n).padStart(2, "0");
    return `${now.getFullYear()}-${p(now.getMonth() + 1)}-${p(now.getDate())}`;
}
