import {
    type KeyboardEvent,
    useCallback,
    useId,
    useRef,
    useState,
} from "react";
import { ApiError } from "../../api/http";
import {
    fetchRolePanel,
    PANEL_TABS,
    type PanelRole,
    type PanelTab,
} from "../../api/roles";
import type { RoleState } from "../../api/schemas";
import { useAuth } from "../../auth/auth";
import { useI18n } from "../../i18n/i18n";
import { useClients } from "../../state/clients";
import { useEventsOptional } from "../../state/EventsProvider";
import { touchesRole, useEventTick } from "../../state/useEventTick";
import { departmentHue } from "../departments";
import { Icon } from "../Icon";
import { StateBadge } from "../primitives";
import { RoleGlyph } from "../RoleGlyph";
import { AskRole, readFollowed } from "./AskRole";
import { type Panel, TabBody } from "./PanelTabs";
import { usePanelKeys } from "./usePanelKeys";
import { useRemote } from "./useRemote";

const TAB_LABEL = {
    now: "panel.tab.now",
    history: "panel.tab.history",
    outputs: "panel.tab.outputs",
    interactions: "panel.tab.interactions",
    cost: "panel.tab.cost",
} as const satisfies Record<PanelTab, string>;

/** What the header shows: the panel's own role row, or the office snapshot's before it arrives. */
interface HeaderRole {
    name: string;
    department: string;
    state: RoleState;
    model: string | null;
}

/**
 * The agent panel (docs/UI-UX.md): a right-side drawer over the Director with the tabs Now,
 * History, Outputs, Interactions and Cost. Every tab is read from `GET /roles/{key}`; persisted
 * events for the role only trigger a debounced refetch. A non-modal dialog: Escape inside closes
 * it, F6 moves between the panel and the work area, and the caller returns focus to the role.
 */
export function AgentPanel({
    roleKey,
    tab,
    onTab,
    onClose,
    onLeave,
    fullWidth = false,
    docked = false,
    animate = false,
    focusRequest = 0,
}: {
    roleKey: string;
    tab: PanelTab;
    onTab: (tab: PanelTab) => void;
    onClose: () => void;
    /** F6 from inside: focus the work area (the role's entry in the office list). */
    onLeave: () => void;
    /** Below 1100 px the Director is a tab, so the panel covers the whole work area. */
    fullWidth?: boolean;
    /** Full-page office: share the grid so the panel never covers the floor. */
    docked?: boolean;
    /** Slide in: only when the user opened the panel from closed (not a role switch or a reload). */
    animate?: boolean;
    /** Bumped by the caller when the user opens a role: focus moves into the panel. */
    focusRequest?: number;
}) {
    const { t, tMaybe, tRich, dir } = useI18n();
    const { focusId, focus } = useClients();
    const events = useEventsOptional();
    const { user, can } = useAuth();
    const canCosts = can("view-costs");
    const titleId = useId();
    const askId = useId();
    const dialog = useRef<HTMLDivElement>(null);
    const activeTab = useRef<HTMLButtonElement>(null);
    usePanelKeys(dialog, {
        onEscape: onClose,
        onLeave,
        initial: activeTab,
        focusRequest,
    });
    // Played once, for the open that mounted the panel.
    const [entering] = useState(animate);

    const match = useCallback(
        (row: Parameters<typeof touchesRole>[0]) => touchesRole(row, roleKey),
        [roleKey],
    );
    const tick = useEventTick(match);
    const load = useCallback(
        (signal: AbortSignal) =>
            // Costs need view-costs: without it the server answers 403, so do not ask.
            tab === "cost" && !canCosts
                ? Promise.reject(
                      new ApiError(403, "forbidden", "Needs view-costs."),
                  )
                : (fetchRolePanel(roleKey, tab, {
                      client: focusId,
                      signal,
                  }) as Promise<Panel>),
        [roleKey, tab, focusId, canCosts],
    );
    const group = `${roleKey}:${focusId ?? "all"}`;
    const [remote, retry] = useRemote<Panel>(
        `${group}:${tab}`,
        tick,
        load,
        group,
    );

    // The header keeps the last role row it read for this role, so switching tabs does not blank
    // it; before the first read it is seeded from the office snapshot (same role states).
    const [read, setRead] = useState<PanelRole | null>(null);
    const readRole = remote.status === "ready" ? remote.data.role : null;
    // Adjusting state while rendering (React's documented pattern for derived state).
    if (readRole && readRole.key === roleKey && readRole !== read)
        setRead(readRole);
    const panelRole = read?.key === roleKey ? read : null;
    const seed = events?.state.roles.find((r) => r.key === roleKey);
    const header: HeaderRole | null = panelRole
        ? panelRole
        : seed
          ? { ...seed, model: null }
          : null;
    const name = tMaybe(`role.${roleKey}`, header?.name ?? roleKey);
    const hue = departmentHue(header?.department ?? null);

    // Open when a question for this role is still being followed (kept across reloads).
    const following = () => readFollowed(user?.id ?? "anonymous", roleKey) !== null;
    const [askOpen, setAskOpen] = useState(following);
    const [askRole, setAskRoleKey] = useState(roleKey);
    if (askRole !== roleKey) {
        // Another role: its own disclosure state (open while its question is followed).
        setAskRoleKey(roleKey);
        setAskOpen(following());
    }

    const onTabKey = (e: KeyboardEvent<HTMLButtonElement>) => {
        const i = PANEL_TABS.indexOf(tab);
        const forward = dir === "rtl" ? "ArrowLeft" : "ArrowRight";
        const back = dir === "rtl" ? "ArrowRight" : "ArrowLeft";
        const n = PANEL_TABS.length;
        const next =
            e.key === forward
                ? PANEL_TABS[(i + 1) % n]
                : e.key === back
                  ? PANEL_TABS[(i - 1 + n) % n]
                  : e.key === "Home"
                    ? PANEL_TABS[0]
                    : e.key === "End"
                      ? PANEL_TABS[n - 1]
                      : undefined;
        if (!next) return;
        e.preventDefault();
        onTab(next);
        dialog.current
            ?.querySelector<HTMLElement>(`[data-tab="${next}"]`)
            ?.focus();
    };

    const status =
        remote.status === "ready" && remote.refreshError
            ? t("panel.refreshFailed", { message: remote.refreshError })
            : remote.status === "ready" && remote.refreshing
              ? t("panel.refreshing")
              : "";

    return (
        <div
            ref={dialog}
            role="dialog"
            aria-labelledby={titleId}
            tabIndex={-1}
            className={`${entering ? "drawer-enter " : ""}z-20 flex min-h-0 flex-col border-s border-line-strong bg-surface shadow-low outline-none ${
                docked ? "relative col-start-2 row-start-1 w-full min-w-0" : `absolute inset-y-0 end-0 ${fullWidth ? "w-full" : "w-[36%] min-w-[360px]"}`
            }`}
            data-testid="agent-panel"
            data-docked={docked || undefined}
            data-role={roleKey}
            data-tab={tab}
            data-animated={entering || undefined}
        >
            <div className="mx-auto flex min-h-0 w-full max-w-[720px] flex-1 flex-col overflow-hidden">
                <header className="flex shrink-0 items-start gap-3 border-b border-line px-4 py-3">
                    <span
                        className="grid size-9 shrink-0 place-items-center rounded-full"
                        style={{
                            background: `color-mix(in srgb, ${hue} 14%, var(--bg-2))`,
                            color: hue,
                            boxShadow: `inset 0 0 0 1px color-mix(in srgb, ${hue} 35%, transparent)`,
                        }}
                        aria-hidden="true"
                    >
                        <RoleGlyph roleKey={roleKey} />
                    </span>
                    <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                        <h2
                            id={titleId}
                            className="truncate text-16 font-semibold text-ink-1"
                            data-testid="agent-panel-title"
                        >
                            {name}
                        </h2>
                        {header && (
                            <div className="flex flex-wrap items-center gap-x-3 gap-y-0.5 text-12 text-ink-3">
                                <StateBadge state={header.state} />
                                <span>
                                    {tMaybe(
                                        `dept.${header.department}`,
                                        header.department,
                                    )}
                                </span>
                                {panelRole && (
                                    <span>
                                        {panelRole.model
                                            ? tRich("panel.model", {
                                                  model: (
                                                      <bdi>
                                                          <code
                                                              dir="ltr"
                                                              className="text-ink-2 [overflow-wrap:anywhere]"
                                                          >
                                                              {panelRole.model}
                                                          </code>
                                                      </bdi>
                                                  ),
                                              })
                                            : t("panel.noModel")}
                                    </span>
                                )}
                            </div>
                        )}
                        <p
                            className="text-12 text-ink-3"
                            data-testid="agent-panel-scope"
                        >
                            {focus
                                ? tRich("panel.scope.client", {
                                      client: (
                                          <bdi className="text-ink-2">
                                              {focus.name}
                                          </bdi>
                                      ),
                                  })
                                : t("panel.scope.all")}
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        className="grid size-8 shrink-0 place-items-center rounded-chip text-ink-2 hover:bg-raised hover:text-ink-1"
                        aria-label={t("panel.close")}
                        data-testid="agent-panel-close"
                    >
                        <Icon name="close" size={16} />
                    </button>
                </header>
                <div className="flex shrink-0 items-center gap-2 border-b border-line px-3">
                    <div
                        role="tablist"
                        aria-label={t("panel.tabs")}
                        className="flex min-w-0 gap-1 overflow-x-auto"
                    >
                        {PANEL_TABS.map((id) => (
                            <button
                                key={id}
                                ref={id === tab ? activeTab : undefined}
                                type="button"
                                role="tab"
                                id={`${titleId}-tab-${id}`}
                                aria-selected={id === tab}
                                aria-controls={`${titleId}-panel`}
                                tabIndex={id === tab ? 0 : -1}
                                onClick={() => onTab(id)}
                                onKeyDown={onTabKey}
                                data-tab={id}
                                data-testid={`agent-panel-tab-${id}`}
                                className="relative shrink-0 px-2.5 py-2.5 text-13 whitespace-nowrap focus-visible:outline-offset-[-2px] text-ink-2 transition-colors duration-(--dur-micro) ease-orbit after:absolute after:inset-x-2 after:bottom-0 after:h-0.5 after:rounded-full after:bg-transparent hover:text-ink-1 aria-selected:text-ink-1 aria-selected:after:bg-ink-1"
                            >
                                {t(TAB_LABEL[id])}
                            </button>
                        ))}
                    </div>
                    {/* The panel's one live region: updating and refresh failures. */}
                    <span
                        className={`ms-auto shrink-0 text-12 ${remote.status === "ready" && remote.refreshError ? "text-danger" : "text-ink-3"}`}
                        role="status"
                        aria-live="polite"
                        data-testid="agent-panel-status"
                    >
                        {status}
                    </span>
                </div>
                <div
                    id={`${titleId}-panel`}
                    role="tabpanel"
                    aria-labelledby={`${titleId}-tab-${tab}`}
                    className="min-h-[180px] flex-1 overflow-y-auto px-4 py-4"
                    data-testid="agent-panel-body"
                >
                    <TabBody
                        remote={remote}
                        tab={tab}
                        onRetry={retry}
                        roleKey={roleKey}
                        client={focusId}
                    />
                </div>
                <section
                    aria-labelledby={askId}
                    className="flex max-h-[55%] min-h-0 flex-col border-t border-line bg-raised/40"
                    data-testid="agent-panel-ask"
                >
                    <h3 id={askId} className="m-0 shrink-0">
                        <button
                            type="button"
                            aria-expanded={askOpen}
                            aria-controls={`${askId}-body`}
                            onClick={() => setAskOpen((o) => !o)}
                            className="flex w-full items-center justify-between gap-2 px-4 py-2.5 text-13 font-medium text-ink-1 hover:bg-raised"
                            data-testid="ask-toggle"
                        >
                            {t("panel.ask.title")}
                            <Icon
                                name={askOpen ? "chevronDown" : "chevronUp"}
                                size={16}
                                className="shrink-0 text-ink-3"
                            />
                        </button>
                    </h3>
                    {/* Stays mounted while collapsed, so a draft or a followed question survives. */}
                    <div
                        id={`${askId}-body`}
                        hidden={!askOpen}
                        className="min-h-0 overflow-y-auto px-4 pb-4"
                    >
                        <AskRole
                            key={roleKey}
                            roleKey={roleKey}
                            availability={panelRole?.ask ?? null}
                        />
                    </div>
                </section>
            </div>
        </div>
    );
}
