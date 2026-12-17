import {
    createContext,
    type ReactNode,
    useCallback,
    useContext,
    useEffect,
    useRef,
    useState,
} from "react";
import { fetchCounters, setAiPaused as apiSetAiPaused } from "../api/endpoints";
import {
    type CountCounter,
    countCounterSchema,
    type SpendCounter,
    spendCounterSchema,
} from "../api/schemas";

export type Parsed<T> = { ok: true; value: T } | { ok: false };

export interface Counters {
    aiPaused: boolean;
    approvalsWaiting: Parsed<CountCounter>;
    runsActive: Parsed<CountCounter>;
    aiSpend: Parsed<SpendCounter>;
    productionLoad: Parsed<CountCounter>;
}

export interface CountersState {
    /** The last values read, kept when a refresh fails (then `stale` is set). */
    counters: Counters | null;
    /** When the shown values were read. */
    readAt: Date | null;
    /** The last refresh failed: the values are older than they look. */
    stale: boolean;
    error: string | null;
}

function parse<T>(
    schema: {
        safeParse: (
            v: unknown,
        ) => { success: true; data: T } | { success: false };
    },
    value: unknown,
): Parsed<T> {
    const r = schema.safeParse(value);
    return r.success ? { ok: true, value: r.data } : { ok: false };
}

export const COUNTERS_INTERVAL_MS = 30_000;
const EVENT_DEBOUNCE_MS = 300;

/**
 * Top-bar counters from `GET /dashboard/counters`: loaded on mount, every 30 s, and shortly after
 * an applied event that can change one (`dirtySeq` from the events reducer). A failed refresh
 * keeps the last values and marks them stale; it never blanks them or shows them as fresh.
 */
export function useCounters(dirtySeq: number, enabled = true) {
    const [state, setState] = useState<CountersState>({
        counters: null,
        readAt: null,
        stale: false,
        error: null,
    });
    const inFlight = useRef(false);
    const again = useRef(false);
    /** Increments per counters read; `pausedWriteSeq` is the last read started before a pause write answered. */
    const loadSeq = useRef(0);
    const pausedWriteSeq = useRef(0);

    const load = useCallback(async (): Promise<void> => {
        // A refresh asked for while one is running runs once more afterwards, so an event that
        // arrives mid-request is never answered with numbers read before it.
        if (inFlight.current) {
            again.current = true;
            return;
        }
        inFlight.current = true;
        do {
            again.current = false;
            try {
                const startedAt = ++loadSeq.current;
                const raw = await fetchCounters();
                // A read that started before the latest pause/resume answer may predate the write:
                // ignore it and read again.
                if (startedAt <= pausedWriteSeq.current) {
                    again.current = true;
                    continue;
                }
                setState({
                    counters: {
                        aiPaused: raw.ai_paused,
                        approvalsWaiting: parse(countCounterSchema, raw.approvals_waiting),
                        runsActive: parse(countCounterSchema, raw.runs_active),
                        aiSpend: parse(spendCounterSchema, raw.ai_spend),
                        productionLoad: parse(countCounterSchema, raw.production_load),
                    },
                    readAt: new Date(),
                    stale: false,
                    error: null,
                });
            } catch (err) {
                const message = err instanceof Error ? err.message : String(err);
                setState((s) => ({ ...s, stale: s.counters !== null, error: message }));
            }
        } while (again.current);
        inFlight.current = false;
    }, []);

    useEffect(() => {
        if (!enabled) return;
        const first = window.setTimeout(() => void load(), 0);
        const timer = window.setInterval(
            () => void load(),
            COUNTERS_INTERVAL_MS,
        );
        return () => {
            window.clearTimeout(first);
            window.clearInterval(timer);
        };
    }, [load, enabled]);

    useEffect(() => {
        if (dirtySeq === 0 || !enabled) return;
        const timer = window.setTimeout(() => void load(), EVENT_DEBOUNCE_MS);
        return () => window.clearTimeout(timer);
    }, [dirtySeq, load, enabled]);

    /** Owner-only (`control-ai`); the server records `system.ai_paused` / `system.ai_resumed`. */
    const setAiPaused = useCallback(async (paused: boolean) => {
        const result = await apiSetAiPaused(paused);
        // Every read started before this answer is now older than the switch state.
        pausedWriteSeq.current = loadSeq.current;
        setState((s) =>
            s.counters
                ? {
                      ...s,
                      counters: { ...s.counters, aiPaused: result.ai_paused },
                  }
                : s,
        );
        return result.ai_paused;
    }, []);

    return { ...state, reload: load, setAiPaused };
}

export type CountersValue = ReturnType<typeof useCounters>;

const CountersContext = createContext<CountersValue | null>(null);

export function CountersProvider({
    value,
    children,
}: {
    value: CountersValue;
    children: ReactNode;
}) {
    return (
        <CountersContext.Provider value={value}>
            {children}
        </CountersContext.Provider>
    );
}

/** The shell's counters (AI pause state included), or null where no counters are loaded. */
export function useCountersContext(): CountersValue | null {
    return useContext(CountersContext);
}
