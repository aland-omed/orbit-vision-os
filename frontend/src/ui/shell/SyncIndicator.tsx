import { useId } from "react";
import { useI18n } from "../../i18n/i18n";
import type { SyncPhase } from "../../state/events";
import { useEvents } from "../../state/EventsProvider";

const DOT: Record<SyncPhase, string> = {
    connecting: "bg-ink-3",
    backfilling: "bg-ink-2",
    live: "bg-accent",
    offline: "bg-signal",
    stalled: "bg-danger",
};

/** Where the event stream stands: live, catching up, reconnecting, or stopped (with why). */
export function SyncIndicator() {
    const { t } = useI18n();
    const { state, realtime } = useEvents();
    const hintId = useId();
    // Without Reverb settings, or when the channel is refused, the stream can never become live:
    // say that instead of "reconnecting".
    const label =
        realtime === "unconfigured"
            ? t("sync.unconfigured")
            : realtime === "auth_failed"
              ? t("sync.denied")
              : t(`sync.${state.phase}`);
    const phase: SyncPhase =
        state.phase === "stalled"
            ? "stalled"
            : realtime === "unconfigured" || realtime === "auth_failed"
              ? "offline"
              : state.phase;
    return (
        <span
            className="group relative inline-flex items-center gap-1.5 rounded-chip border border-line px-2 py-0.5 text-12 text-ink-2"
            role="status"
            aria-label={t("sync.label", { state: label })}
            aria-describedby={phase === "stalled" ? hintId : undefined}
            tabIndex={phase === "stalled" ? 0 : undefined}
            data-testid="sync-indicator"
            data-phase={phase}
        >
            <span
                className={`size-1.5 rounded-full ${DOT[phase]}`}
                aria-hidden="true"
            />
            {label}
            {phase === "stalled" && (
                <span
                    id={hintId}
                    role="tooltip"
                    className="pointer-events-none invisible absolute end-0 bottom-full z-50 mb-2 w-72 rounded-card border border-line-strong bg-raised p-3 text-12 text-ink-2 opacity-0 shadow-low group-hover:visible group-hover:opacity-100 group-focus-visible:visible group-focus-visible:opacity-100"
                >
                    {t("sync.stalledHint")}
                    {state.stalledReason && (
                        <bdi className="mt-1 block text-ink-1">
                            {state.stalledReason}
                        </bdi>
                    )}
                </span>
            )}
        </span>
    );
}
