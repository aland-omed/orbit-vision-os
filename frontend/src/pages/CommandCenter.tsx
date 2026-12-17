import { useCallback, useEffect, useRef, useState, useSyncExternalStore } from "react";
import { useNavigate, useSearchParams } from "react-router";
import type { PanelTab } from "../api/roles";
import { useAuth } from "../auth/auth";
import { useI18n } from "../i18n/i18n";
import { EmptyState } from "../ui/primitives";
import { DirectorPane } from "../ui/shell/DirectorPane";
import { Ledger } from "../ui/shell/Ledger";
import { OfficePane } from "../ui/shell/OfficePane";
import { readPanel, writePanel } from "../state/agentPanelUrl";
import { AgentPanel } from "../ui/panel/AgentPanel";
import { DirectorProvider, useDirector } from "../state/DirectorProvider";
import { useCountersContext } from "../state/counters";
import { PauseControl } from "../ui/shell/TopBar";

/** Below 1100 px the office becomes the card list and the Director a full-pane tab (docs/UI-UX.md). */
const NARROW = "(max-width: 1099px)";

function useMediaQuery(query: string): boolean {
    return useSyncExternalStore(
        (notify) => {
            const mq = window.matchMedia(query);
            mq.addEventListener("change", notify);
            return () => mq.removeEventListener("change", notify);
        },
        () => window.matchMedia(query).matches,
    );
}

export function CommandCenter() {
    const { t } = useI18n();
    const { can } = useAuth();
    if (!can("view-office")) {
        return (
            <main id="main" className="flex-1 px-8 py-10">
                <EmptyState icon="lock" title={t("office.noAccess")} />
            </main>
        );
    }
    // Above both panes, so a narrow layout's tab switch keeps the conversation and its stream.
    return (
        <DirectorProvider>
            <CommandCenterPanes />
        </DirectorProvider>
    );
}

function CommandCenterPanes() {
    const { t } = useI18n();
    const director = useDirector();
    const counters = useCountersContext();
    const narrow = useMediaQuery(NARROW);
    const [tab, setTab] = useState<"office" | "director">("office");
    const [params, setParams] = useSearchParams();
    const fullPage = params.get("office") === "full";
    const [showDirector, setShowDirector] = useState(false);
    const [fullscreen, setFullscreen] = useState(false);
    const [fullscreenError, setFullscreenError] = useState(false);
    useEffect(() => {
        const update = () => setFullscreen(Boolean(document.fullscreenElement));
        document.addEventListener("fullscreenchange", update);
        return () => document.removeEventListener("fullscreenchange", update);
    }, []);
    const toggleFullscreen = async () => {
        setFullscreenError(false);
        try {
            if (document.fullscreenElement) await document.exitFullscreen();
            else await document.documentElement.requestFullscreen();
        } catch { setFullscreenError(true); }
    };
    const panel = readPanel(params);
    // The element that had focus when the panel opened; focus returns there (or to the role's
    // list entry when it was opened from the canvas or restored from the URL).
    const opener = useRef<HTMLElement | null>(null);

    // Motion and focus answer a user's action only: a reload that restores the panel from the URL
    // neither slides it in nor moves focus.
    const [animateOpen, setAnimateOpen] = useState(false);
    const [focusRequest, setFocusRequest] = useState(0);

    const openRole = useCallback(
        (key: string) => {
            setAnimateOpen(readPanel(params) === null);
            setFocusRequest((n) => n + 1);
            const active = document.activeElement;
            opener.current =
                active instanceof HTMLElement &&
                active !== document.body &&
                !active.closest("[data-testid=agent-panel]")
                    ? active
                    : null;
            setParams(
                (prev) => {
                    const current = readPanel(prev);
                    return writePanel(prev, {
                        role: key,
                        tab: current?.role === key ? current.tab : "now",
                    });
                },
                { replace: true },
            );
        },
        [params, setParams],
    );
    const setPanelTab = useCallback(
        (next: PanelTab) =>
            setParams(
                (prev) => {
                    const current = readPanel(prev);
                    return current
                        ? writePanel(prev, { role: current.role, tab: next })
                        : prev;
                },
                { replace: true },
            ),
        [setParams],
    );
    const closePanel = useCallback(() => {
        const role = readPanel(params)?.role;
        setParams((prev) => writePanel(prev, null), { replace: true });
        const back =
            opener.current?.isConnected === true
                ? opener.current
                : role
                  ? document.querySelector<HTMLElement>(
                        `[data-testid="role-${role}"]`,
                    )
                  : null;
        opener.current = null;
        back?.focus();
    }, [params, setParams]);
    /** F6 from the panel: back to the role's entry in the office list (or whatever opened it). */
    const leavePanel = useCallback(() => {
        const role = readPanel(params)?.role;
        const target =
            opener.current?.isConnected === true
                ? opener.current
                : role
                  ? document.querySelector<HTMLElement>(
                        `[data-testid="role-${role}"]`,
                    )
                  : null;
        target?.focus();
    }, [params]);

    /** Below 1100 px the panes are tabs, unless the agent panel covers them. */
    const tabbed = !fullPage && narrow && !panel;

    /** The owner-desk badge: show the approvals waiting in the Director pane (its tab when narrow). */
    const navigate = useNavigate();
    // The Flow view opens a run in the run inspector of Execution History.
    const openRun = useCallback(
        (runId: string) => {
            void navigate(`/history?run=${encodeURIComponent(runId)}`);
        },
        [navigate],
    );
    const openApprovals = useCallback(
        (approvalId: string | null = null) => {
            if (fullPage) setShowDirector(true);
            if (narrow) {
                if (readPanel(params))
                    setParams((prev) => writePanel(prev, null), {
                        replace: true,
                    });
                setTab("director");
            }
            director.focusApprovals(approvalId);
        },
        [fullPage, narrow, params, setParams, director],
    );

    return (
        <main
            id="main"
            className="flex min-h-0 min-w-0 flex-1 flex-col"
            data-testid="command-center"
            data-full-office={fullPage || undefined}
        >
            <h1 className="sr-only">{t("command.title")}</h1>
            <div className="flex shrink-0 flex-wrap items-center justify-end gap-2 border-b border-line px-3 py-2" data-testid="office-view-controls">
                {fullPage && counters && <div className="me-auto"><PauseControl paused={counters.counters?.aiPaused ?? null} stale={counters.stale} setAiPaused={counters.setAiPaused} /></div>}
                <button type="button" className="rounded-chip border border-line px-3 py-1 text-13 hover:bg-raised" onClick={() => {
                    setParams((prev) => { const next = new URLSearchParams(prev); if (fullPage) next.delete("office"); else next.set("office", "full"); return next; });
                    if (document.fullscreenElement) void document.exitFullscreen().catch(() => setFullscreenError(true));
                }}>{t(fullPage ? "office.exitFullPage" : "office.fullPage")}</button>
                {fullPage && <>
                    <button type="button" className="rounded-chip border border-line px-3 py-1 text-13 hover:bg-raised" aria-pressed={showDirector} onClick={() => setShowDirector((value) => !value)}>{t("office.tab.director")}</button>
                    {document.fullscreenEnabled && <button type="button" className="rounded-chip border border-line px-3 py-1 text-13 hover:bg-raised" aria-pressed={fullscreen} onClick={() => void toggleFullscreen()}>{t("office.enterFullscreen")}</button>}
                </>}
                {fullscreenError && <p role="status" className="text-12 text-ink-2">{t("office.fullscreenUnavailable")}</p>}
            </div>
            {/* While the panel covers the work area, the Office/Director switch is hidden: it would
                switch panes nobody can see. Closing the panel brings it back. */}
            {tabbed && (
                <div
                    className="flex shrink-0 gap-1 border-b border-line px-3 py-2"
                    role="tablist"
                    aria-label={t("nav.home")}
                >
                    {(["office", "director"] as const).map((id) => (
                        <button
                            key={id}
                            type="button"
                            role="tab"
                            id={`tab-${id}`}
                            aria-selected={tab === id}
                            aria-controls={`panel-${id}`}
                            onClick={() => setTab(id)}
                            onKeyDown={(e) => {
                                if (
                                    e.key === "ArrowLeft" ||
                                    e.key === "ArrowRight"
                                ) {
                                    e.preventDefault();
                                    const next =
                                        id === "office" ? "director" : "office";
                                    setTab(next);
                                    document
                                        .getElementById(`tab-${next}`)
                                        ?.focus();
                                }
                            }}
                            tabIndex={tab === id ? 0 : -1}
                            className="relative rounded-chip px-3 py-1.5 text-13 text-ink-2 transition-colors duration-(--dur-micro) ease-orbit after:absolute after:inset-x-3 after:-bottom-2 after:h-0.5 after:rounded-full after:bg-transparent after:transition-colors after:duration-(--dur-micro) hover:text-ink-1 aria-selected:bg-surface aria-selected:text-ink-1 aria-selected:after:bg-accent"
                        >
                            {t(
                                id === "office"
                                    ? "office.tab.office"
                                    : "office.tab.director",
                            )}
                        </button>
                    ))}
                </div>
            )}
            <div
                className={`relative grid min-h-0 flex-1 grid-rows-[minmax(0,1fr)] ${narrow || (fullPage && !showDirector && !panel) ? "grid-cols-1" : "grid-cols-[64fr_36fr]"}`}
            >
                {/* Narrow with the panel open: the office stays mounted under it, so focus can
                    return to the role's list entry when the panel closes. */}
                {((fullPage ? !narrow || !showDirector : !narrow || tab === "office") || panel) && (
                    <div
                        id="panel-office"
                        role={tabbed ? "tabpanel" : undefined}
                        aria-labelledby={tabbed ? "tab-office" : undefined}
                        className="flex min-h-0 min-w-0"
                    >
                        <div className="flex min-h-0 min-w-0 flex-1 flex-col">
                            <OfficePane
                                onOpenRole={openRole}
                                onOpenApprovals={openApprovals}
                                onOpenRun={openRun}
                            />
                        </div>
                    </div>
                )}
                {(fullPage ? showDirector && !panel : !narrow || (tab === "director" && !panel)) && (
                    <div
                        id="panel-director"
                        role={tabbed ? "tabpanel" : undefined}
                        aria-labelledby={tabbed ? "tab-director" : undefined}
                        className="flex min-h-0 min-w-0"
                    >
                        <div className="flex min-h-0 min-w-0 flex-1 flex-col">
                            <DirectorPane />
                        </div>
                    </div>
                )}
                {panel && (
                    <AgentPanel
                        roleKey={panel.role}
                        tab={panel.tab}
                        onTab={setPanelTab}
                        onClose={closePanel}
                        onLeave={leavePanel}
                        fullWidth={narrow}
                        docked={fullPage && !narrow}
                        animate={animateOpen}
                        focusRequest={focusRequest}
                    />
                )}
            </div>
            {!fullPage && <Ledger />}
        </main>
    );
}
