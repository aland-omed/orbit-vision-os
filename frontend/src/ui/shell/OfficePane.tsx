import { type KeyboardEvent, useCallback, useMemo, useRef, useState } from "react";
import type { ActiveRun, SnapshotRole } from "../../api/schemas";
import { useI18n } from "../../i18n/i18n";
import { FlowView } from "../../office/FlowView";
import { HUMAN_KEYS, SEAT_ORDER } from "../../office/layout";
import { ReplayBar, useReplay } from "../../office/ReplayBar";
import { idleSnapshot } from "../../office/replay";
import { type CanvasStatus, OfficeStage } from "../../office/OfficeStage";
import {
    initialOfficeState,
    type OfficeRole,
    type OfficeState,
    officeReducer,
    pendingApprovalCount,
    runWorkingSteps,
    shortToolName,
} from "../../office/officeReducer";
import { useOfficeFromEvents } from "../../office/useOffice";
import { useClients } from "../../state/clients";
import { useEvents } from "../../state/EventsProvider";
import { DEPARTMENT_ORDER, departmentHue } from "../departments";
import { EmptyState, PaneHeader, StateBadge } from "../primitives";
import { RoleGlyph } from "../RoleGlyph";

/** A role as the list shows it: the office reducer's role, or a snapshot role before the first baseline. */
type ListedRole = Pick<
    SnapshotRole,
    "key" | "name" | "department" | "state" | "active_steps" | "since_seq"
> &
    Partial<
        Pick<OfficeRole, "tool" | "blockedReason" | "paused" | "approvalOwed">
    >;

interface RovingProps {
    tabIndex: number;
    onKeyDown: (e: KeyboardEvent<HTMLLIElement>) => void;
    onFocus: () => void;
    onBlur: () => void;
    onClick: () => void;
}

/** What the office adds to a role's list entry: where it stands, its subagents, an open consultation. */
interface TileExtras {
    location: "seat" | "review" | "director";
    subagents: number;
    consulting: string | null;
}

function RoleTile({
    role,
    roving,
    extras,
}: {
    role: ListedRole;
    roving: RovingProps;
    extras?: TileExtras;
}) {
    const { t, tMaybe, tCount } = useI18n();
    const hue = departmentHue(role.department);
    const name = tMaybe(`role.${role.key}`, role.name);
    const working = role.state === "working";
    const paused = role.state === "blocked" && role.paused === true;
    return (
        <li
            className="flex min-w-0 cursor-pointer items-center gap-3 rounded-card border border-line bg-surface px-3 py-2.5 transition-colors hover:bg-raised duration-(--dur-standard) ease-orbit data-[state=blocked]:border-danger/40 data-[state=failed]:border-danger/40 data-[state=working]:border-accent/30"
            data-state={paused ? "paused" : role.state}
            data-role={role.key}
            data-testid={`role-${role.key}`}
            {...roving}
        >
            <span
                // Remounts when the state changes, so the ring pulses once for that change and then holds.
                key={`${role.state}-${role.since_seq ?? 0}`}
                className={`grid size-8 shrink-0 place-items-center rounded-full ${working ? "status-working" : ""}`}
                style={{
                    background: `color-mix(in srgb, ${hue} 14%, var(--bg-2))`,
                    color: hue,
                    boxShadow: working
                        ? undefined
                        : `inset 0 0 0 1px color-mix(in srgb, ${hue} 35%, transparent)`,
                    outline: working ? "1.5px solid var(--accent)" : undefined,
                    outlineOffset: working ? "2px" : undefined,
                }}
                aria-hidden="true"
            >
                <RoleGlyph roleKey={role.key} />
            </span>
            <span className="flex min-w-0 flex-col gap-0.5">
                <span className="truncate text-13 font-medium text-ink-1">
                    {name}
                </span>
                <span className="flex min-w-0 flex-wrap items-center gap-x-2">
                    {paused ? (
                        <span className="inline-flex items-center gap-1.5 text-12 font-medium text-ink-2">
                            <span
                                className="size-1.5 rounded-full border border-ink-2"
                                aria-hidden="true"
                            />
                            {t("state.paused")}
                        </span>
                    ) : (
                        <StateBadge state={role.state} />
                    )}
                    {role.active_steps > 0 && (
                        <span className="text-12 text-ink-3 tabular-nums">
                            {tCount(
                                role.state === "queued"
                                    ? "office.stepsWaiting"
                                    : "office.stepsOpen",
                                role.active_steps,
                            )}
                        </span>
                    )}
                    {role.state === "blocked" &&
                        !paused &&
                        role.blockedReason && (
                            <span className="text-12 text-danger">
                                {t("office.blockedReason", {
                                    reason: role.blockedReason,
                                })}
                            </span>
                        )}
                    {role.approvalOwed != null && (
                        <span
                            className="text-12 text-signal"
                            data-testid={`role-owed-${role.key}`}
                        >
                            {t("office.approvalOwed")}
                        </span>
                    )}
                    {role.tool && (
                        <span className="text-12 text-ink-3" dir="ltr">
                            <code>{shortToolName(role.tool.name)}</code>
                        </span>
                    )}
                    {extras && extras.location !== "seat" && (
                        <span
                            className="text-12 text-ink-2"
                            data-testid={`role-location-${role.key}`}
                            data-location={extras.location}
                        >
                            {t(`office.location.${extras.location}`)}
                        </span>
                    )}
                    {extras && extras.subagents > 0 && (
                        <span
                            className="text-12 text-ink-3"
                            data-testid={`role-subagents-${role.key}`}
                        >
                            {tCount("office.subagents", extras.subagents)}
                        </span>
                    )}
                    {extras?.consulting && (
                        <span
                            className="text-12 text-ink-3"
                            data-testid={`role-consulting-${role.key}`}
                        >
                            {t("office.consulting", {
                                role: tMaybe(
                                    `role.${extras.consulting}`,
                                    extras.consulting,
                                ),
                            })}
                        </span>
                    )}
                </span>
            </span>
        </li>
    );
}

/** Roles in seat order (the office's keyboard order), then any role without a seat. */
function keyboardOrder(roles: ListedRole[]): string[] {
    const keys = roles.map((r) => r.key);
    return [
        ...SEAT_ORDER.filter((k) => keys.includes(k)),
        ...keys.filter((k) => !SEAT_ORDER.includes(k)),
    ];
}

function Roster({
    roles,
    office,
    approvals,
    onFocusRole,
    onOpenRole,
    onOpenApprovals,
}: {
    roles: ListedRole[];
    /** The office state the list mirrors (positions, subagents, consultations, humans). */
    office: OfficeState;
    approvals: number;
    /** Shows the approvals waiting in the Director pane. */
    onOpenApprovals: () => void;
    /** The role with keyboard focus, or null when focus leaves the list. */
    onFocusRole: (key: string | null) => void;
    /** Enter on a role. */
    onOpenRole: (key: string) => void;
}) {
    const { t, tMaybe, tCount, dir } = useI18n();
    const list = useRef<HTMLDivElement>(null);
    const order = keyboardOrder(roles);
    // Roving tabindex: one tile is in the tab order; arrow keys move between roles in seat order.
    const [active, setActive] = useState<string | null>(null);
    const current =
        active !== null && order.includes(active) ? active : (order[0] ?? null);
    const move = (from: string, step: number | "first" | "last") => {
        const i = order.indexOf(from);
        const n = order.length;
        const next =
            step === "first"
                ? order[0]
                : step === "last"
                  ? order[n - 1]
                  : order[(i + step + n) % n];
        if (!next) return;
        setActive(next);
        list.current
            ?.querySelector<HTMLElement>(`[data-testid="role-${next}"]`)
            ?.focus();
    };
    const roving = (key: string): RovingProps => ({
        tabIndex: key === current ? 0 : -1,
        onFocus: () => {
            setActive(key);
            onFocusRole(key);
        },
        onBlur: () => onFocusRole(null),
        onClick: () => onOpenRole(key),
        onKeyDown: (e) => {
            const forward = dir === "rtl" ? "ArrowLeft" : "ArrowRight";
            const back = dir === "rtl" ? "ArrowRight" : "ArrowLeft";
            const step =
                e.key === "ArrowDown" || e.key === forward
                    ? 1
                    : e.key === "ArrowUp" || e.key === back
                      ? -1
                      : e.key === "Home"
                        ? "first"
                        : e.key === "End"
                          ? "last"
                          : null;
            if (step !== null) {
                e.preventDefault();
                move(key, step);
            } else if (e.key === "Enter") {
                e.preventDefault();
                onOpenRole(key);
            }
        },
    });
    const departments = [
        ...new Set([
            ...DEPARTMENT_ORDER.filter((d) =>
                roles.some((r) => r.department === d),
            ),
            ...roles.map((r) => r.department),
        ]),
    ];
    return (
        <div
            ref={list}
            className="flex flex-col gap-4"
            aria-label={t("office.roster")}
            aria-describedby="office-roster-hint"
            role="group"
        >
            <p id="office-roster-hint" className="sr-only">
                {t("office.rosterHint")}
            </p>
            {approvals > 0 && (
                <button
                    type="button"
                    onClick={onOpenApprovals}
                    className="flex items-center gap-2 self-start rounded-chip text-13 text-signal hover:underline"
                    data-testid="roster-approvals"
                    data-count={approvals}
                    title={t("office.approvalsReview")}
                >
                    <span
                        className="size-1.5 rounded-full bg-signal"
                        aria-hidden="true"
                    />
                    {tCount("office.approvalsWaiting", approvals)}
                    <span className="text-ink-3">
                        {t("office.station.owner_desk")}
                    </span>
                    <span className="sr-only">{t("office.approvalsReview")}</span>
                </button>
            )}
            {departments.map((dept) => {
                const members = roles.filter((r) => r.department === dept);
                const busy = members.filter((r) => r.state !== "idle").length;
                const headingId = `dept-${dept.replace(/\W+/g, "-")}`;
                return (
                    <section
                        key={dept}
                        aria-labelledby={headingId}
                        className="grid grid-cols-[168px_1fr] items-start gap-4 max-[1280px]:grid-cols-1 max-[1280px]:gap-2"
                    >
                        <header className="flex items-center gap-2 pt-2.5 max-[1280px]:pt-0">
                            <span
                                className="h-3.5 w-0.5 rounded-full"
                                style={{ background: departmentHue(dept) }}
                                aria-hidden="true"
                            />
                            <h3
                                id={headingId}
                                className="text-12 font-medium text-ink-2"
                            >
                                {tMaybe(`dept.${dept}`, dept)}
                            </h3>
                            {busy > 0 && (
                                <bdi
                                    className="text-12 text-ink-3 tabular-nums"
                                    aria-hidden="true"
                                >
                                    {busy}/{members.length}
                                </bdi>
                            )}
                        </header>
                        <ul className="grid grid-cols-[repeat(auto-fill,minmax(184px,1fr))] gap-2">
                            {members.map((r) => (
                                <RoleTile
                                    key={r.key}
                                    role={r}
                                    roving={roving(r.key)}
                                    extras={extrasOf(office, r.key)}
                                />
                            ))}
                        </ul>
                    </section>
                );
            })}
            <section
                aria-labelledby="office-humans"
                className="grid grid-cols-[168px_1fr] items-start gap-4 max-[1280px]:grid-cols-1 max-[1280px]:gap-2"
            >
                <header className="flex items-center gap-2 pt-2.5 max-[1280px]:pt-0">
                    <span
                        className="h-3.5 w-0.5 rounded-full"
                        style={{ background: departmentHue("Production") }}
                        aria-hidden="true"
                    />
                    <h3 id="office-humans" className="text-12 font-medium text-ink-2">
                        {t("office.humans")}
                    </h3>
                </header>
                <ul className="grid grid-cols-[repeat(auto-fill,minmax(184px,1fr))] gap-2">
                    {HUMAN_KEYS.map((k) => {
                        const h = office.humans[k];
                        return (
                            <li
                                key={k}
                                className="flex min-w-0 items-center gap-3 rounded-card border border-line bg-surface px-3 py-2.5 data-[state=working]:border-ink-2/50"
                                data-testid={`human-${k}`}
                                data-state={h.state}
                            >
                                <span className="flex min-w-0 flex-col gap-0.5">
                                    <span className="truncate text-13 font-medium text-ink-1">
                                        {t(`human.${k}`)}{" "}
                                        <span className="text-12 font-normal text-ink-3">
                                            {t("human.badge")}
                                        </span>
                                    </span>
                                    <span className="text-12 text-ink-2">
                                        {t(
                                            h.state === "working"
                                                ? "human.hint.working"
                                                : "human.hint.idle",
                                        )}
                                    </span>
                                </span>
                            </li>
                        );
                    })}
                </ul>
            </section>
        </div>
    );
}

function extrasOf(office: OfficeState, key: string): TileExtras {
    const fig = office.figures[key];
    const location = fig?.reviewing
        ? "review"
        : fig && fig.anchor.startsWith("director:")
          ? "director"
          : "seat";
    const consult = Object.values(office.consultations).find(
        (c) => c.fromRole === key,
    );
    return {
        location,
        subagents: office.subagents[key]?.count ?? 0,
        consulting: consult?.toRole ?? null,
    };
}

function RunChip({
    run,
    working_steps,
}: {
    run: ActiveRun;
    working_steps: number;
}) {
    const { tRich, tMaybe, tCount, formatTime } = useI18n();
    const { nameOf } = useClients();
    const working = working_steps > 0;
    // The run's own status, always. Cyan only when a step is actually running, red when blocked.
    const dot = working
        ? "bg-accent"
        : run.status === "blocked"
          ? "bg-danger"
          : "border border-ink-3";
    return (
        <li
            className="flex items-center gap-2 rounded-chip border border-line bg-surface px-2 py-1 text-12"
            data-testid="active-run"
            data-run-id={run.id}
            data-status={run.status}
            data-working={working || undefined}
        >
            <span
                className={`size-1.5 shrink-0 rounded-full ${dot}`}
                aria-hidden="true"
            />
            <span className="text-ink-1">
                {tMaybe(`workflow.${run.definition_key}`, run.definition_key)}
            </span>
            {run.client_id && (
                <bdi className="text-ink-2">
                    {nameOf(run.client_id) ?? run.client_id.slice(0, 8)}
                </bdi>
            )}
            <span
                className={
                    run.status === "blocked" ? "text-danger" : "text-ink-3"
                }
            >
                {tMaybe(`run.${run.status}`, run.status)}
            </span>
            {working && (
                <span className="text-accent">
                    {tCount("office.stepsWorking", working_steps)}
                </span>
            )}
            {run.current_step && (
                <span className="text-ink-3">
                    {tRich("office.currentStep", {
                        step: (
                            <bdi>
                                <code dir="ltr">{run.current_step.key}</code>
                            </bdi>
                        ),
                    })}
                </span>
            )}
            {run.created_at && (
                <time
                    dateTime={run.created_at}
                    className="text-ink-3 tabular-nums"
                >
                    <bdi>{formatTime(run.created_at)}</bdi>
                </time>
            )}
        </li>
    );
}

/** Run chips shown before the rest collapse into one "+N more" chip (no clipped row). */
const RUN_CHIPS = 3;

/** Runs in progress: from the office reducer once it has a baseline, so ended runs leave at once. */
function ActiveRuns({ office }: { office: OfficeState }) {
    const { t, tMaybe } = useI18n();
    const { state } = useEvents();
    const { focusId } = useClients();
    const baselined = office.baseSeq >= 0;
    const runs = (baselined ? office.activeRuns : state.activeRuns).filter(
        (r) => focusId === null || r.client_id === focusId,
    );
    return (
        <section
            aria-labelledby="active-runs"
            className="shrink-0 border-t border-line px-4 py-3"
        >
            <h3
                id="active-runs"
                className="mb-2 text-12 font-medium text-ink-3"
            >
                {t("office.activeRuns")}
            </h3>
            {runs.length === 0 ? (
                <p className="text-13 text-ink-3">{t("office.noRuns")}</p>
            ) : (
                <ul className="flex flex-wrap gap-2">
                    {runs.slice(0, RUN_CHIPS).map((r) => (
                        <RunChip
                            key={r.id}
                            run={r}
                            working_steps={
                                baselined
                                    ? runWorkingSteps(office, r)
                                    : r.working_steps
                            }
                        />
                    ))}
                    {runs.length > RUN_CHIPS && (
                        <li
                            className="flex items-center rounded-chip border border-line px-2 py-1 text-12 text-ink-2"
                            title={runs
                                .slice(RUN_CHIPS)
                                .map((r) =>
                                    tMaybe(
                                        `workflow.${r.definition_key}`,
                                        r.definition_key,
                                    ),
                                )
                                .join(", ")}
                            data-testid="active-runs-more"
                            data-count={runs.length - RUN_CHIPS}
                        >
                            {t("office.moreRuns", {
                                count: String(runs.length - RUN_CHIPS),
                            })}
                        </li>
                    )}
                </ul>
            )}
        </section>
    );
}

/** Office, Flow and Replay: three views of the same reducer state. */
function ModeSwitch({
    mode,
    onMode,
}: {
    mode: "office" | "flow" | "replay";
    onMode: (m: "office" | "flow" | "replay") => void;
}) {
    const { t } = useI18n();
    return (
        <div
            role="group"
            aria-label={t("office.mode.label")}
            className="mb-3 inline-flex rounded-card border border-line bg-surface p-0.5"
            data-testid="office-mode"
        >
            {(["office", "flow", "replay"] as const).map((m) => (
                <button
                    key={m}
                    type="button"
                    aria-pressed={mode === m}
                    onClick={() => onMode(m)}
                    className="rounded-chip px-3 py-1 text-13 text-ink-2 transition-colors duration-(--dur-standard) ease-orbit hover:bg-raised hover:text-ink-1 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-accent aria-pressed:bg-raised aria-pressed:text-ink-1"
                    data-testid={`office-mode-${m}`}
                >
                    {t(`office.mode.${m}`)}
                </button>
            ))}
        </div>
    );
}

/**
 * Left pane. The PixiJS office (p1.office_v0) mounts into `[data-office-mount]` with its DOM
 * overlays; the role list mirrors it for screen readers and is the office below 1100 px. Both are
 * drawn from the office reducer, fed only by the snapshot and persisted events.
 */
export function OfficePane({
    onOpenRole,
    onOpenApprovals,
    onOpenRun,
}: {
    /** Opens the run inspector for a run (a click on a node of the Flow view). */
    onOpenRun?: (runId: string) => void;
    /** Opens the agent panel for a role (a click on its canvas tag, or Enter in the list). */
    onOpenRole: (key: string) => void;
    /** Shows the approvals waiting (a click on the owner-desk badge, or its entry in the list). */
    onOpenApprovals: () => void;
}) {
    const { t } = useI18n();
    const { state, snapshotError, retrySnapshot } = useEvents();
    const [liveOffice, dispatchOffice] = useOfficeFromEvents(state);
    const [mode, setMode] = useState<"office" | "flow" | "replay">("office");
    const replay = useReplay(liveOffice.roles);
    const replayDone = replay.transitionDone;
    // In replay the stage and the list show the replayed state (same reducer, recorded events,
    // no network); the live state keeps receiving events underneath.
    const idleOffice = useMemo(
        () =>
            officeReducer(initialOfficeState, {
                type: "snapshot",
                snapshot: idleSnapshot(liveOffice.roles, 0),
            }),
        [liveOffice.roles],
    );
    const office =
        mode === "replay" ? (replay.office ?? idleOffice) : liveOffice;
    const baselined = office.baseSeq >= 0;
    const onTransitionDone = useCallback(
        (id: string) => {
            if (mode === "replay") replayDone(id);
            else dispatchOffice({ type: "transitionDone", id });
        },
        [dispatchOffice, mode, replayDone],
    );
    const [canvas, setCanvas] = useState<CanvasStatus>("loading");
    const [focusedRole, setFocusedRole] = useState<string | null>(null);
    const noCanvas = canvas === "unavailable";
    const roles = baselined ? office.roles : state.roles;
    const showFlow = mode === "flow";
    const quiet = roles.length > 0 && roles.every((r) => r.state === "idle");

    return (
        <section
            aria-labelledby="office-title"
            className="flex min-h-0 min-w-0 flex-1 flex-col bg-canvas"
            data-testid="office-pane"
        >
            <PaneHeader title={t("office.title")} id="office-title" />
            {/* A size container: the canvas needs about 860 px of pane width, below that the list is the office. */}
            <div
                id="office-stage"
                data-office-mount
                className="@container/office relative min-h-0 flex-1 overflow-y-auto"
            >
                {/* Floor grid: a decorative layer behind the list; the fade applies to it alone. */}
                <div
                    aria-hidden="true"
                    className={`pointer-events-none absolute inset-0 ${noCanvas ? "" : "@min-[860px]/office:hidden"}`}
                    style={{
                        backgroundImage:
                            "linear-gradient(var(--line) 1px, transparent 1px), linear-gradient(90deg, var(--line) 1px, transparent 1px)",
                        backgroundSize: "48px 48px",
                        backgroundPosition: "-1px -1px",
                        maskImage:
                            "linear-gradient(to bottom, rgba(0,0,0,0.9), rgba(0,0,0,0.35))",
                    }}
                />
                <div className="relative px-4 py-4">
                    {snapshotError ? (
                        <div className="rounded-card border border-line bg-surface p-4">
                            <EmptyState
                                icon="home"
                                title={t("office.snapshotFailed")}
                                tone="danger"
                                compact
                            >
                                <bdi className="block">{snapshotError}</bdi>
                                <button
                                    type="button"
                                    onClick={retrySnapshot}
                                    className="mt-3 rounded-chip border border-line-strong px-3 py-1.5 text-13 text-ink-1 hover:bg-raised"
                                >
                                    {t("common.retry")}
                                </button>
                            </EmptyState>
                        </div>
                    ) : !state.initialized ? (
                        <p className="text-13 text-ink-3" role="status">
                            {t("common.loading")}
                        </p>
                    ) : (
                        <>
                            {quiet && (
                                <p
                                    className="mb-3 text-13 text-ink-3"
                                    data-testid="office-quiet"
                                >
                                    {t("office.quiet")}
                                </p>
                            )}
                            {noCanvas && (
                                <p
                                    className="mb-3 text-13 text-ink-2"
                                    role="status"
                                    data-testid="office-canvas-unavailable"
                                >
                                    {t("office.canvasUnavailable")}
                                </p>
                            )}
                            <ModeSwitch mode={mode} onMode={setMode} />
                            {mode === "replay" && (
                                <div className="mb-3">
                                    <ReplayBar
                                        replay={replay}
                                        onExit={() => {
                                            replay.setPlaying(false);
                                            setMode("office");
                                        }}
                                    />
                                </div>
                            )}
                            {showFlow && (
                                <div className="mb-4">
                                    <FlowView
                                        office={office}
                                        onOpenRun={(id) => onOpenRun?.(id)}
                                    />
                                </div>
                            )}
                            {/* Wide enough: the canvas, with the list below as its screen-reader mirror. */}
                            <div
                                className={
                                    noCanvas || showFlow
                                        ? "hidden"
                                        : "mb-4 @max-[859px]/office:hidden"
                                }
                                data-testid="office-stage-wrap"
                                // The canvas is hidden from assistive tech; its tags open the panel on click
                                // (the list below is the keyboard path). Delegated here so the office
                                // drawing stays unaware of the panel.
                                onClick={(e) => {
                                    const target = e.target;
                                    if (!(target instanceof Element)) return;
                                    if (target.closest("[data-testid=office-approval-badge]")) {
                                        onOpenApprovals();
                                        return;
                                    }
                                    const key = target
                                        .closest<HTMLElement>("[data-stack]")
                                        ?.dataset.stack;
                                    if (key) onOpenRole(key);
                                }}
                            >
                                <OfficeStage
                                    office={office}
                                    onTransitionDone={onTransitionDone}
                                    focusedRole={focusedRole}
                                    onStatus={setCanvas}
                                />
                            </div>
                            {/* Narrow, or no canvas: the list is the office (docs/UI-UX.md, Responsive). */}
                            <div
                                className={
                                    noCanvas || showFlow
                                        ? ""
                                        : "@min-[860px]/office:sr-only"
                                }
                                data-testid="office-mirror"
                            >
                                <Roster
                                    roles={roles}
                                    office={office}
                                    approvals={pendingApprovalCount(office)}
                                    onFocusRole={setFocusedRole}
                                    onOpenRole={onOpenRole}
                                    onOpenApprovals={onOpenApprovals}
                                />
                            </div>
                        </>
                    )}
                </div>
            </div>
            <ActiveRuns office={office} />
        </section>
    );
}
