import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { fetchEventsWindow } from "../api/endpoints";
import type { EventRow } from "../api/schemas";
import { useI18n } from "../i18n/i18n";
import { type OfficeState, officeReducer } from "./officeReducer";
import { dayWindow, ReplayEngine, todayLocal } from "./replay";

/** Milliseconds between events while a replay plays. */
export const REPLAY_STEP_MS = 800;

export type ReplayPhase = "idle" | "loading" | "error" | "ready";

export interface ReplayControls {
    phase: ReplayPhase;
    day: string;
    setDay: (day: string) => void;
    load: () => void;
    engine: ReplayEngine | null;
    /** Events applied so far (0 = before the day's first event). */
    index: number;
    seek: (index: number) => void;
    playing: boolean;
    setPlaying: (playing: boolean) => void;
    /** The office at `index`; its transitions are the last played event's. */
    office: OfficeState | null;
    transitionDone: (id: string) => void;
}

/**
 * Loads a day of events once (`GET /office/events?from=&to=`, read-only, `view-office`) and then
 * serves every scrub and play tick from memory: no request is made while playing.
 */
export function useReplay(
    roles: { key: string; name: string; department: string }[],
): ReplayControls {
    const [day, setDay] = useState(todayLocal);
    const [phase, setPhase] = useState<ReplayPhase>("idle");
    const [engine, setEngine] = useState<ReplayEngine | null>(null);
    const [index, setIndex] = useState(0);
    const [playing, setPlaying] = useState(false);
    const [office, setOffice] = useState<OfficeState | null>(null);
    const abort = useRef<AbortController | null>(null);
    const rolesRef = useRef(roles);
    useEffect(() => {
        rolesRef.current = roles;
    }, [roles]);

    useEffect(() => () => abort.current?.abort(), []);

    const load = useCallback(() => {
        const window = dayWindow(day);
        if (!window) return;
        abort.current?.abort();
        const ctl = new AbortController();
        abort.current = ctl;
        setPhase("loading");
        setPlaying(false);
        void (async () => {
            const rows: EventRow[] = [];
            let after = 0;
            try {
                for (;;) {
                    const page = await fetchEventsWindow(
                        window.from,
                        window.to,
                        after,
                        ctl.signal,
                    );
                    rows.push(...page.events);
                    if (!page.has_more || page.last_seq <= after) break;
                    after = page.last_seq;
                }
            } catch {
                if (!ctl.signal.aborted) setPhase("error");
                return;
            }
            if (ctl.signal.aborted) return;
            const e = new ReplayEngine(rows, rolesRef.current);
            setEngine(e);
            setIndex(0);
            setOffice(e.stateAt(0));
            setPhase("ready");
        })();
    }, [day]);

    const seek = useCallback(
        (next: number) => {
            if (!engine) return;
            const i = Math.max(0, Math.min(engine.length, Math.floor(next)));
            setIndex(i);
            // A scrub is history: it changes the picture without queueing a walk.
            setOffice(engine.stateAt(i, false));
        },
        [engine],
    );

    useEffect(() => {
        if (!playing || !engine) return;
        const timer = window.setInterval(() => {
            setIndex((i) => {
                if (i >= engine.length) {
                    setPlaying(false);
                    return i;
                }
                const next = i + 1;
                setOffice(engine.stateAt(next, true));
                return next;
            });
        }, REPLAY_STEP_MS);
        return () => window.clearInterval(timer);
    }, [playing, engine]);

    const transitionDone = useCallback((id: string) => {
        setOffice((o) =>
            o ? officeReducer(o, { type: "transitionDone", id }) : o,
        );
    }, []);

    return {
        phase,
        day,
        setDay,
        load,
        engine,
        index,
        seek,
        playing,
        setPlaying,
        office,
        transitionDone,
    };
}

/** The replay controls: day, load, play and pause, a scrubber over the day's events and a clock. */
export function ReplayBar({
    replay,
    onExit,
}: {
    replay: ReplayControls;
    onExit: () => void;
}) {
    const { t, formatDateTime } = useI18n();
    const { phase, engine, index } = replay;
    const clock = useMemo(
        () => (engine ? engine.clockAt(index) : null),
        [engine, index],
    );
    const last = engine && index > 0 ? engine.events[index - 1] : null;
    return (
        <section
            aria-label={t("office.replay.title")}
            className="flex flex-col gap-2 rounded-card border border-signal/40 bg-surface p-3"
            data-testid="replay-bar"
            data-phase={phase}
        >
            <p
                className="text-12 font-medium text-signal"
                data-testid="replay-banner"
            >
                {t("office.replay.banner")}
            </p>
            <div className="flex flex-wrap items-end gap-3">
                <label className="flex flex-col gap-1 text-12 text-ink-3">
                    {t("office.replay.day")}
                    <input
                        type="date"
                        value={replay.day}
                        onChange={(e) => replay.setDay(e.target.value)}
                        className="rounded-chip border border-line-strong bg-canvas px-2 py-1 text-13 text-ink-1 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-accent"
                        data-testid="replay-day"
                    />
                </label>
                <button
                    type="button"
                    onClick={replay.load}
                    disabled={phase === "loading"}
                    className="rounded-chip border border-line-strong px-3 py-1.5 text-13 text-ink-1 transition-colors duration-(--dur-standard) ease-orbit hover:bg-raised focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-accent disabled:text-ink-3"
                    data-testid="replay-load"
                >
                    {t("office.replay.load")}
                </button>
                <button
                    type="button"
                    onClick={onExit}
                    className="ms-auto rounded-chip border border-line-strong px-3 py-1.5 text-13 text-ink-1 transition-colors duration-(--dur-standard) ease-orbit hover:bg-raised focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-accent"
                    data-testid="replay-exit"
                >
                    {t("office.replay.exit")}
                </button>
            </div>
            {phase === "loading" && (
                <p className="text-13 text-ink-3" role="status">
                    {t("office.replay.loading")}
                </p>
            )}
            {phase === "error" && (
                <p className="text-13 text-danger" role="alert">
                    {t("office.replay.error")}
                </p>
            )}
            {phase === "ready" && engine && engine.length === 0 && (
                <p className="text-13 text-ink-3" data-testid="replay-empty">
                    {t("office.replay.empty")}
                </p>
            )}
            {phase === "ready" && engine && engine.length > 0 && (
                <div className="flex flex-wrap items-center gap-3">
                    <button
                        type="button"
                        onClick={() => {
                            if (!replay.playing && index >= engine.length)
                                replay.seek(0);
                            replay.setPlaying(!replay.playing);
                        }}
                        className="rounded-chip border border-line-strong px-3 py-1.5 text-13 text-ink-1 transition-colors duration-(--dur-standard) ease-orbit hover:bg-raised focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-accent"
                        data-testid="replay-play"
                        aria-pressed={replay.playing}
                    >
                        {replay.playing
                            ? t("office.replay.pause")
                            : t("office.replay.play")}
                    </button>
                    <input
                        type="range"
                        min={0}
                        max={engine.length}
                        value={index}
                        onChange={(e) => {
                            replay.setPlaying(false);
                            replay.seek(Number(e.target.value));
                        }}
                        aria-label={t("office.replay.scrub")}
                        aria-valuetext={t("office.replay.position", {
                            index: String(index),
                            total: String(engine.length),
                        })}
                        className="min-w-48 flex-1 accent-(--accent) focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent"
                        data-testid="replay-scrubber"
                    />
                    <output
                        className="text-12 text-ink-2 tabular-nums"
                        data-testid="replay-position"
                    >
                        {t("office.replay.position", {
                            index: String(index),
                            total: String(engine.length),
                        })}
                    </output>
                    <span className="text-12 text-ink-3">
                        {t("office.replay.clock")}{" "}
                        <time
                            dateTime={clock ?? undefined}
                            className="text-ink-1 tabular-nums"
                            data-testid="replay-clock"
                        >
                            <bdi>{clock ? formatDateTime(clock) : "–"}</bdi>
                        </time>
                    </span>
                    {last && (
                        <span
                            className="min-w-0 truncate text-12 text-ink-3"
                            data-testid="replay-last"
                            title={last.summary}
                        >
                            <code dir="ltr">{last.type}</code>{" "}
                            <bdi>{last.summary}</bdi>
                        </span>
                    )}
                </div>
            )}
        </section>
    );
}
