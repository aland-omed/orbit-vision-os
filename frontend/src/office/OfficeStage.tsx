import "./atmosphere.css";
import {
    type CSSProperties,
    type KeyboardEvent as ReactKeyboardEvent,
    type PointerEvent as ReactPointerEvent,
    useMemo,
    type RefObject,
    useEffect,
    useLayoutEffect,
    useRef,
    useState,
    useSyncExternalStore,
} from "react";
import { useI18n } from "../i18n/i18n";
import { departmentHue } from "../ui/departments";
import { thumbOf } from "./art";
import {
    HUMAN_KEYS,
    ownerBadgePoint,
    pct,
    type Point,
    seatPoint,
    STAGE_H,
    STAGE_W,
    STATION_ORDER,
    stationLabelPoint,
} from "./layout";
import { anchorPoint, humanAnchor, seatAnchor } from "./paths";
import {
    type Announcement,
    type HumanFigure,
    type OfficeRole,
    type OfficeState,
    pendingApprovalCount,
    shortToolName,
    type SubagentMarker,
} from "./officeReducer";
import type { OfficeRenderer, StageScene } from "./stage/OfficeRenderer";
import {
    clampView,
    HOME,
    MAX_ZOOM,
    MIN_ZOOM,
    panView,
    transformOf,
    type View,
    ZOOM_STEP,
    zoomView,
} from "./viewport";

const REDUCED = "(prefers-reduced-motion: reduce)";

export function useReducedMotion(): boolean {
    return useSyncExternalStore(
        (notify) => {
            if (typeof window.matchMedia !== "function") return () => undefined;
            const mq = window.matchMedia(REDUCED);
            mq.addEventListener("change", notify);
            return () => mq.removeEventListener("change", notify);
        },
        () =>
            typeof window.matchMedia === "function" &&
            window.matchMedia(REDUCED).matches,
    );
}

function webglAvailable(): boolean {
    if (
        typeof window === "undefined" ||
        typeof WebGLRenderingContext === "undefined"
    )
        return false;
    try {
        const c = document.createElement("canvas");
        return Boolean(c.getContext("webgl2") ?? c.getContext("webgl"));
    } catch {
        return false;
    }
}

export type CanvasStatus = "loading" | "ready" | "unavailable";

const at = (p: Point, dy = 0): CSSProperties => pct({ x: p.x, y: p.y + dy });

/** Stage px → percent of the stage, so overlays scale with the canvas. */
const size = (w: number, h: number): CSSProperties => ({
    width: `${(w / STAGE_W) * 100}%`,
    height: `${(h / STAGE_H) * 100}%`,
});

/** Head center above the feet anchor (characters are 48 px tall, head at −41). */
const HEAD_DY = -44;
/** The tag stack's bottom edge, above the halo. */
const STACK_DY = -62;

/** What the overlays show: `paused` is a blocked state drawn without the error colors. */
type Shown = OfficeRole["state"] | "paused";

const shownOf = (role: OfficeRole): Shown =>
    role.state === "blocked" && role.paused ? "paused" : role.state;

/** Status halo around the head: never drawn on furniture. */
const HALO_CLASS: Record<Shown, string> = {
    idle: "",
    queued: "border border-dashed border-ink-2/70",
    working: "border-2 border-accent status-working",
    blocked: "border-2 border-danger",
    failed: "border border-dashed border-danger",
    paused: "border border-dashed border-ink-2/70",
};

/** Tag dot: queued is half filled, so it never reads as idle or working. */
const DOT_CLASS: Record<Shown, string> = {
    idle: "border border-ink-3",
    queued: "border border-ink-2 bg-[linear-gradient(90deg,var(--text-2)_50%,transparent_50%)]",
    working: "bg-accent",
    blocked: "bg-danger",
    failed: "border border-danger",
    paused: "border border-ink-2",
};

function PauseIcon() {
    return (
        <svg viewBox="0 0 16 16" className="size-4" aria-hidden="true">
            <circle
                cx="8"
                cy="8"
                r="7.5"
                fill="var(--bg-1)"
                stroke="var(--text-2)"
            />
            <rect
                x="5.25"
                y="4.5"
                width="2"
                height="7"
                rx="0.75"
                fill="var(--text-2)"
            />
            <rect
                x="8.75"
                y="4.5"
                width="2"
                height="7"
                rx="0.75"
                fill="var(--text-2)"
            />
        </svg>
    );
}

function RoleOverlay({
    role,
    expanded,
    focused,
    onHover,
    anchor,
    walking,
    reviewing,
    subagents,
}: {
    role: OfficeRole;
    expanded: boolean;
    focused: boolean;
    onHover: (key: string | null) => void;
    /** Path-graph anchor the figure stands at (its seat unless a review or a block moved it). */
    anchor: string;
    /** A walk transition is queued or playing for this role: the tags wait for the figure to arrive. */
    walking: boolean;
    reviewing: boolean;
    subagents: SubagentMarker | undefined;
}) {
    const { t, tMaybe, tCount, dir } = useI18n();
    const feet = anchorPoint(anchor) ?? seatPoint(role.key);
    if (!feet) return null;
    const name = tMaybe(`role.${role.key}`, role.name);
    const short = tMaybe(`role.${role.key}.short`, name);
    const shown = shownOf(role);
    const hint =
        shown === "paused"
            ? t("office.hint.paused")
            : t(`office.hint.${role.state}`);
    const hue = departmentHue(role.department);
    const bar = `color-mix(in srgb, ${hue} 70%, var(--bg-2))`;
    const hover = {
        onMouseEnter: () => onHover(role.key),
        onMouseLeave: () => onHover(null),
    };
    return (
        <>
            {shown !== "idle" && (
                <span
                    // Remounts on each state change, so the working halo pulses once for that change and then holds.
                    key={`${shown}-${role.since_seq ?? 0}`}
                    className={`absolute -translate-x-1/2 -translate-y-1/2 rounded-full ${HALO_CLASS[shown]}`}
                    style={{
                        ...at(feet, HEAD_DY),
                        ...size(28, 28),
                        opacity: walking ? 0 : undefined,
                        ["--ring-color" as string]:
                            shown === "working"
                                ? "var(--accent)"
                                : "var(--danger)",
                    }}
                    data-testid={`office-ring-${role.key}`}
                    data-state={shown}
                    data-anchor={anchor}
                    data-walking={walking || undefined}
                />
            )}
            {/* One vertical stack per role: name tag (with its marker), then tool and owed chips. */}
            <div
                className="absolute flex -translate-x-1/2 -translate-y-full flex-col items-center gap-0.5 transition-opacity duration-(--dur-standard) motion-reduce:transition-none"
                style={{
                    ...at(feet, STACK_DY),
                    opacity: walking ? 0 : undefined,
                }}
                data-stack={role.key}
                data-testid={`office-stack-${role.key}`}
                data-anchor={anchor}
                data-walking={walking || undefined}
                data-reviewing={reviewing || undefined}
            >
                <div className="flex items-center gap-1" dir={dir}>
                    {expanded ? (
                        <span
                            className={`pointer-events-auto flex items-center gap-1 rounded-chip border px-1.5 py-0.5 text-12 leading-none whitespace-nowrap ${
                                shown === "idle"
                                    ? "border-line bg-canvas/85 text-ink-2"
                                    : "border-line-strong bg-surface/95 text-ink-1"
                            } ${focused ? "outline-2 outline-offset-1 outline-accent outline-solid" : ""}`}
                            title={`${name}. ${hint}`}
                            data-testid={`office-tag-${role.key}`}
                            data-state={shown}
                            data-focused={focused || undefined}
                            dir={dir}
                            {...hover}
                        >
                            <span
                                className="h-2.5 w-0.5 shrink-0 rounded-full"
                                style={{ background: bar }}
                                aria-hidden="true"
                            />
                            <span
                                className={`size-1.5 shrink-0 rounded-full ${DOT_CLASS[shown]}`}
                                data-testid={`office-dot-${role.key}`}
                            />
                            <bdi>{short}</bdi>
                        </span>
                    ) : (
                        // Idle and not hovered or focused: a 6 px department tick; the list and focus carry the name.
                        <span
                            className="pointer-events-auto block size-1.5 rounded-[2px]"
                            style={{ background: bar }}
                            title={`${name}. ${hint}`}
                            data-testid={`office-tag-${role.key}`}
                            data-state={shown}
                            {...hover}
                        />
                    )}
                    {shown === "paused" && (
                        <span
                            className="pointer-events-auto"
                            title={hint}
                            data-testid={`office-paused-${role.key}`}
                            data-reason="paused"
                        >
                            <PauseIcon />
                        </span>
                    )}
                    {shown === "blocked" && (
                        <span
                            className="pointer-events-auto grid size-4 place-items-center rounded-full bg-danger text-12 leading-none font-semibold text-canvas"
                            title={
                                role.blockedReason
                                    ? `${hint} ${t("office.blockedReason", { reason: role.blockedReason })}`
                                    : hint
                            }
                            data-testid={`office-blocked-${role.key}`}
                            data-reason={role.blockedReason ?? undefined}
                        >
                            !
                        </span>
                    )}
                </div>
                {role.tool && (
                    <span
                        key={role.tool.seq}
                        className={`chip-arrive rounded-chip border px-1 py-px text-12 leading-none whitespace-nowrap ${
                            role.tool.ok
                                ? "border-accent/40 bg-surface text-accent"
                                : "border-danger/50 bg-surface text-danger"
                        }`}
                        title={t("office.tool", { tool: role.tool.name })}
                        data-testid={`office-tool-${role.key}`}
                        data-tool={role.tool.name}
                        dir={dir}
                    >
                        <code dir="ltr">{shortToolName(role.tool.name)}</code>
                    </span>
                )}
                {role.approvalOwed !== null && (
                    <span
                        className="chip-arrive pointer-events-auto rounded-chip border border-signal/60 bg-surface px-1 py-px text-12 leading-none whitespace-nowrap text-signal"
                        title={t("office.approvalOwed")}
                        data-testid={`office-owed-${role.key}`}
                        data-kind={role.approvalOwed || undefined}
                        dir={dir}
                    >
                        {t("office.approvalOwedShort")}
                    </span>
                )}
                {reviewing && (
                    <span
                        className="chip-arrive rounded-chip border border-line-strong bg-surface px-1 py-px text-12 leading-none whitespace-nowrap text-ink-1"
                        title={t("office.reviewingHint")}
                        data-testid={`office-reviewing-${role.key}`}
                        dir={dir}
                    >
                        {t("office.reviewing")}
                    </span>
                )}
                {subagents && subagents.count > 0 && (
                    <span
                        className="chip-arrive pointer-events-auto rounded-chip border border-line-strong bg-surface px-1 py-px text-12 leading-none whitespace-nowrap text-ink-2"
                        title={t("office.subagentsTitle", {
                            list: subagents.names
                                .map((n) => `${n.name} x${n.count}`)
                                .join(", "),
                        })}
                        data-testid={`office-subagents-${role.key}`}
                        data-count={subagents.count}
                        dir={dir}
                    >
                        {tCount("office.subagents", subagents.count)}
                        <span className="text-ink-3">
                            {" "}
                            <bdi>
                                {subagents.names
                                    .slice(0, 2)
                                    .map((n) => n.name)
                                    .join(", ")}
                            </bdi>
                        </span>
                    </span>
                )}
            </div>
        </>
    );
}

/** A human avatar (videographer or editor): marked as a person, working only while an assignment is open. */
function HumanOverlay({
    human,
    expanded,
    onHover,
}: {
    human: HumanFigure;
    expanded: boolean;
    onHover: (key: string | null) => void;
}) {
    const { t, dir } = useI18n();
    const feet = anchorPoint(humanAnchor(human.key));
    if (!feet) return null;
    const name = t(`human.${human.key}`);
    const state = human.state;
    const hint = t(
        state === "working" ? "human.hint.working" : "human.hint.idle",
    );
    return (
        <>
            {state === "working" && (
                <span
                    key={`working-${human.open}`}
                    className="status-working absolute -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-ink-1"
                    style={{
                        ...at(feet, HEAD_DY),
                        ...size(28, 28),
                        ["--ring-color" as string]: "var(--text-1)",
                    }}
                    data-testid={`office-ring-${human.key}`}
                    data-state="working"
                />
            )}
            <div
                className="absolute flex -translate-x-1/2 -translate-y-full flex-col items-center gap-0.5"
                style={at(feet, STACK_DY)}
                data-stack={human.key}
                data-human
                data-testid={`office-stack-${human.key}`}
                data-anchor={humanAnchor(human.key)}
            >
                {expanded || state === "working" ? (
                    <span
                        className="pointer-events-auto flex items-center gap-1 rounded-chip border border-line-strong bg-surface/95 px-1.5 py-0.5 text-12 leading-none whitespace-nowrap text-ink-1"
                        title={`${name}. ${hint}`}
                        data-testid={`office-tag-${human.key}`}
                        data-state={state}
                        dir={dir}
                        onMouseEnter={() => onHover(human.key)}
                        onMouseLeave={() => onHover(null)}
                    >
                        <span
                            className="h-2.5 w-0.5 shrink-0 rounded-full bg-dept-production/70"
                            aria-hidden="true"
                        />
                        <span
                            className={`size-1.5 shrink-0 rounded-full ${state === "working" ? "bg-ink-1" : "border border-ink-3"}`}
                        />
                        <bdi>{name}</bdi>
                        <span className="text-ink-3">{t("human.badge")}</span>
                    </span>
                ) : (
                    // Idle and not hovered: a 6 px tick, like an idle role; the ground ring marks a person.
                    <span
                        className="pointer-events-auto block size-1.5 rounded-[2px] bg-dept-production/70"
                        title={`${name}. ${hint}`}
                        data-testid={`office-tag-${human.key}`}
                        data-state={state}
                        onMouseEnter={() => onHover(human.key)}
                        onMouseLeave={() => onHover(null)}
                    />
                )}
            </div>
        </>
    );
}

function ZoomButton({
    label,
    glyph,
    disabled,
    onClick,
    testId,
}: {
    label: string;
    glyph: string;
    disabled: boolean;
    onClick: () => void;
    testId: string;
}) {
    return (
        <button
            type="button"
            onClick={onClick}
            disabled={disabled}
            aria-label={label}
            title={label}
            data-testid={testId}
            className="grid size-7 place-items-center rounded-chip text-13 text-ink-1 transition-colors duration-(--dur-standard) ease-orbit hover:bg-raised focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-accent disabled:cursor-not-allowed disabled:text-ink-3 disabled:hover:bg-transparent"
        >
            <span aria-hidden="true">{glyph}</span>
        </button>
    );
}

function useAnnouncement(
    announcement: Announcement | null,
    roles: OfficeRole[],
): string {
    const { t, tMaybe } = useI18n();
    if (!announcement) return "";
    const nameOf = (key: string | null) =>
        key
            ? tMaybe(
                  `role.${key}`,
                  roles.find((r) => r.key === key)?.name ?? key,
              )
            : "";
    switch (announcement.kind) {
        case "handoff":
            return t("office.announce.handoff", {
                from: nameOf(announcement.fromRole),
                to: nameOf(announcement.toRole),
            });
        case "approval_requested":
            return t("office.announce.approvalRequested");
        case "approval_recorded":
            return t("office.announce.approvalRecorded");
        case "blocked":
            return announcement.reason === "paused"
                ? t("office.announce.paused", {
                      role: nameOf(announcement.roleKey),
                  })
                : t("office.announce.blocked", {
                      role: nameOf(announcement.roleKey),
                  });
        case "approval_owed":
            return t("office.announce.approvalOwed", {
                role: nameOf(announcement.roleKey),
            });
        case "review_requested":
            return t("office.announce.reviewRequested", {
                maker: nameOf(announcement.maker),
                reviewer: nameOf(announcement.reviewer),
            });
        case "review_completed":
            return t("office.announce.reviewCompleted");
        case "consultation":
            return t(
                announcement.answered
                    ? "office.announce.consultationAnswered"
                    : "office.announce.consultationAsked",
                {
                    from: nameOf(announcement.fromRole),
                    to: nameOf(announcement.toRole),
                },
            );
        case "assignment":
            return t(
                announcement.done
                    ? "office.announce.assignmentDone"
                    : "office.announce.assignmentCreated",
                { human: t(`human.${announcement.human}`) },
            );
        case "subagent":
            return t(
                announcement.started
                    ? "office.announce.subagentStarted"
                    : "office.announce.subagentDone",
                {
                    role: nameOf(announcement.roleKey),
                    name: announcement.name ?? "",
                },
            );
        case "run_completed":
            return t("office.announce.runCompleted");
    }
}

/**
 * Collision pass over the tag stacks: station labels and front stacks (lower on screen) keep their
 * place, and a stack that overlaps one of them is nudged up until it clears. Runs after every render and on resize;
 * it only writes `margin-top`, so it never feeds back into React state.
 */
function useTagCollisions(root: RefObject<HTMLDivElement | null>) {
    const [, setResized] = useState(0);
    useEffect(() => {
        const el = root.current;
        if (!el || typeof ResizeObserver === "undefined") return;
        const ro = new ResizeObserver(() => setResized((n) => n + 1));
        ro.observe(el);
        return () => ro.disconnect();
    }, [root]);
    useLayoutEffect(() => {
        const el = root.current;
        if (!el) return;
        const stacks = [...el.querySelectorAll<HTMLElement>("[data-stack]")];
        // Under a zoom transform, screen pixels are k times the layout pixels the margin is written in.
        const k = el.getBoundingClientRect().width / (el.offsetWidth || 1) || 1;
        for (const s of stacks) s.style.marginTop = "";
        const boxes = stacks
            .map((s) => ({ s, r: s.getBoundingClientRect() }))
            .filter((b) => b.r.width > 0)
            .sort((a, b) => b.r.bottom - a.r.bottom);
        const GAP = 2;
        // Station labels are fixed: stacks move away from them, never the other way round.
        const placed: {
            left: number;
            right: number;
            top: number;
            bottom: number;
        }[] = [...el.querySelectorAll<HTMLElement>("[data-station-label]")].map(
            (l) => {
                const r = l.getBoundingClientRect();
                return {
                    left: r.left,
                    right: r.right,
                    top: r.top,
                    bottom: r.bottom,
                };
            },
        );
        for (const { s, r } of boxes) {
            let dy = 0;
            for (let i = 0; i < 24; i++) {
                const hit = placed.find(
                    (p) =>
                        r.left < p.right + GAP &&
                        r.right > p.left - GAP &&
                        r.top - dy < p.bottom + GAP &&
                        r.bottom - dy > p.top - GAP,
                );
                if (!hit) break;
                dy = r.bottom - hit.top + GAP;
            }
            if (dy > 0) s.style.marginTop = `${-dy / k}px`;
            placed.push({
                left: r.left,
                right: r.right,
                top: r.top - dy,
                bottom: r.bottom - dy,
            });
        }
    });
}

/**
 * The Living Office canvas (PixiJS) with its DOM overlays: station labels, name tags, status halos,
 * tool chips, blocked and paused markers, "approval owed" chips and the approval badge. Text is
 * never drawn in the canvas. The canvas and the overlays are hidden from screen readers; the role
 * list beside it mirrors them. Overlays appear only once the canvas is ready.
 */
export function OfficeStage({
    office,
    onTransitionDone,
    focusedRole = null,
    onStatus,
}: {
    office: OfficeState;
    onTransitionDone: (id: string) => void;
    /** The role focused in the roster: its tag shows the full label with an accent outline. */
    focusedRole?: string | null;
    onStatus?: (status: CanvasStatus) => void;
}) {
    const { t, tCount, dir } = useI18n();
    const reduced = useReducedMotion();
    const [atmosphere, setAtmosphere] = useState(() => {
        try {
            return localStorage.getItem("orbit.office.atmosphere") !== "off";
        } catch {
            return true;
        }
    });
    const [lighting, setLighting] = useState<"dusk" | "night">(() => {
        try {
            return localStorage.getItem("orbit.office.lighting") === "night"
                ? "night"
                : "dusk";
        } catch {
            return "dusk";
        }
    });
    const toggleAtmosphere = () =>
        setAtmosphere((value) => {
            try {
                localStorage.setItem(
                    "orbit.office.atmosphere",
                    value ? "off" : "on",
                );
            } catch {
                /* Optional local preference. */
            }
            return !value;
        });
    const toggleLighting = () =>
        setLighting((value) => {
            const next = value === "dusk" ? "night" : "dusk";
            try {
                localStorage.setItem("orbit.office.lighting", next);
            } catch {
                /* Optional local preference. */
            }
            return next;
        });
    const host = useRef<HTMLDivElement>(null);
    const overlays = useRef<HTMLDivElement>(null);
    const renderer = useRef<OfficeRenderer | null>(null);
    const [status, setStatus] = useState<CanvasStatus>(() =>
        webglAvailable() ? "loading" : "unavailable",
    );
    const [playing, setPlaying] = useState<string | null>(null);
    const [hovered, setHovered] = useState<string | null>(null);
    const doneRef = useRef(onTransitionDone);
    useEffect(() => {
        doneRef.current = onTransitionDone;
    }, [onTransitionDone]);
    useEffect(() => {
        onStatus?.(status);
    }, [status, onStatus]);

    const canTry = status !== "unavailable";
    useEffect(() => {
        const el = host.current;
        if (!el || !canTry) return;
        let disposed = false;
        let observer: ResizeObserver | null = null;
        import("./stage/OfficeRenderer")
            .then(({ OfficeRenderer }) =>
                OfficeRenderer.create(el, el.clientWidth, el.clientHeight),
            )
            .then((r) => {
                if (disposed) {
                    r.destroy();
                    return;
                }
                renderer.current = r;
                observer = new ResizeObserver(() =>
                    r.resize(el.clientWidth, el.clientHeight),
                );
                observer.observe(el);
                setStatus("ready");
            })
            .catch(() => {
                if (!disposed) setStatus("unavailable");
            });
        return () => {
            disposed = true;
            observer?.disconnect();
            renderer.current?.destroy();
            renderer.current = null;
        };
    }, [canTry]);

    useEffect(() => {
        renderer.current?.setReducedMotion(reduced);
    }, [status, reduced]);

    useEffect(() => {
        if (status === "loading") return;
        const r = renderer.current;
        if (status === "unavailable" || !r) {
            // No canvas: nothing to play. The state is already final, so acknowledge at once.
            for (const tr of office.transitions) doneRef.current(tr.id);
            return;
        }
        r.setTransitions(office.transitions, {
            started: (id) => setPlaying(id),
            done: (id) => {
                setPlaying((p) => (p === id ? null : p));
                doneRef.current(id);
            },
        });
    }, [status, office.transitions]);

    // Applied after the transitions effect: a walk queued by this very change holds its figure at the start.
    const scene = useMemo<StageScene>(
        () => ({
            roles: office.roles.map((r) => ({
                key: r.key,
                department: r.department,
                state: r.state,
                sinceSeq: r.since_seq,
                paused: r.paused,
                anchor: office.figures[r.key]?.anchor,
                reviewing: office.figures[r.key]?.reviewing,
            })),
            humans: HUMAN_KEYS.map((k) => ({
                key: k,
                state: office.humans[k].state,
            })),
            thumbs: Object.fromEntries(
                Object.entries(office.thumbs).map(([k, v]) => [
                    k,
                    thumbOf(v.kind),
                ]),
            ),
            consultations: Object.values(office.consultations).map((c) => ({
                id: c.id,
                from: c.fromRole,
                to: c.toRole,
            })),
            ownerLit: pendingApprovalCount(office) > 0,
        }),
        [office],
    );
    useEffect(() => {
        if (status === "ready") renderer.current?.setScene(scene);
    }, [status, scene, office.transitions]);

    const walking = useMemo(() => {
        const set = new Set<string>();
        for (const t of office.transitions)
            if (t.kind === "walk") for (const m of t.moves) set.add(m.role);
        return set;
    }, [office.transitions]);

    useEffect(() => {
        if (status === "ready")
            renderer.current?.setAtmosphere?.(atmosphere && !reduced);
    }, [status, atmosphere, reduced]);

    // Zoom and pan: the owner's own input, applied at once (nothing animates, so reduced motion needs no branch).
    const viewport = useRef<HTMLDivElement>(null);
    const [view, setView] = useState<View>(HOME);
    const drag = useRef<{ x: number; y: number } | null>(null);
    const viewSize = () => {
        const r = viewport.current?.getBoundingClientRect();
        return { w: r?.width ?? 1, h: r?.height ?? 1 };
    };
    const zoomTo = (zoom: number, cx?: number, cy?: number) => {
        const { w, h } = viewSize();
        setView((v) => zoomView(v, zoom, w, h, cx, cy));
    };
    useEffect(() => {
        const timer = window.setTimeout(
            () => renderer.current?.setZoom(view.zoom),
            150,
        );
        return () => window.clearTimeout(timer);
    }, [view.zoom]);
    useEffect(() => {
        const el = viewport.current;
        if (!el || typeof ResizeObserver === "undefined") return;
        const ro = new ResizeObserver(() => {
            const r = el.getBoundingClientRect();
            setView((v) => clampView(v, r.width, r.height));
        });
        ro.observe(el);
        return () => ro.disconnect();
    }, []);
    const onViewKey = (e: ReactKeyboardEvent<HTMLDivElement>) => {
        if (e.target !== e.currentTarget) return;
        const { w, h } = viewSize();
        const pan = 48;
        if (e.key === "+" || e.key === "=") zoomTo(view.zoom + ZOOM_STEP);
        else if (e.key === "-" || e.key === "_") zoomTo(view.zoom - ZOOM_STEP);
        else if (e.key === "0") setView(HOME);
        else if (e.key === "ArrowLeft")
            setView((v) => panView(v, pan, 0, w, h));
        else if (e.key === "ArrowRight")
            setView((v) => panView(v, -pan, 0, w, h));
        else if (e.key === "ArrowUp") setView((v) => panView(v, 0, pan, w, h));
        else if (e.key === "ArrowDown")
            setView((v) => panView(v, 0, -pan, w, h));
        else return;
        e.preventDefault();
    };
    const onPointerDown = (e: ReactPointerEvent<HTMLDivElement>) => {
        if (view.zoom <= 1 || e.button !== 0) return;
        if ((e.target as Element).closest("[data-stack],button")) return;
        drag.current = { x: e.clientX, y: e.clientY };
        e.currentTarget.setPointerCapture(e.pointerId);
    };
    const onPointerMove = (e: ReactPointerEvent<HTMLDivElement>) => {
        const d = drag.current;
        if (!d) return;
        const { w, h } = viewSize();
        const dx = e.clientX - d.x;
        const dy = e.clientY - d.y;
        setView((v) => panView(v, dx, dy, w, h));
        drag.current = { x: e.clientX, y: e.clientY };
    };
    const onPointerUp = () => {
        drag.current = null;
    };

    useTagCollisions(overlays);

    const approvals = pendingApprovalCount(office);
    const announcement = useAnnouncement(office.announcement, office.roles);
    const showOverlays = status !== "loading";

    return (
        <div
            className="office-atmosphere relative mx-auto w-full max-w-[1440px]"
            data-light={lighting}
            data-ambient={atmosphere && !reduced ? "on" : "off"}
        >
            <div
                className="office-atmosphere-bar"
                data-testid="office-atmosphere-controls"
            >
                <div className="office-campus-title">
                    <span aria-hidden="true">◌</span>
                    <div>
                        <strong>{t("office.atmosphere.title")}</strong>
                        <span>{t("office.atmosphere.subtitle")}</span>
                    </div>
                </div>
                <div className="office-atmosphere-actions">
                    <button
                        type="button"
                        onClick={() => renderer.current?.petCat?.()}
                        disabled={!atmosphere || reduced}
                        aria-label={t("office.atmosphere.pet")}
                        title={t("office.atmosphere.pet")}
                        data-testid="office-cat-pet"
                    >
                        <span aria-hidden="true">♡</span>
                    </button>
                    <button
                        type="button"
                        onClick={toggleLighting}
                        aria-label={t("office.atmosphere.lighting")}
                        title={t("office.atmosphere.lighting")}
                        data-testid="office-lighting-toggle"
                    >
                        <span aria-hidden="true">
                            {lighting === "dusk" ? "◒" : "☾"}
                        </span>{" "}
                        {t(`office.atmosphere.${lighting}`)}
                    </button>
                    <button
                        type="button"
                        onClick={toggleAtmosphere}
                        aria-pressed={atmosphere && !reduced}
                        disabled={reduced}
                        title={t(
                            reduced
                                ? "office.atmosphere.reduced"
                                : "office.atmosphere.description",
                        )}
                        data-testid="office-atmosphere-toggle"
                    >
                        <span
                            className="office-ambient-dot"
                            aria-hidden="true"
                        />{" "}
                        {t(
                            atmosphere && !reduced
                                ? "office.atmosphere.on"
                                : "office.atmosphere.off",
                        )}
                    </button>
                </div>
            </div>
            <div
                ref={viewport}
                className="relative w-full overflow-hidden rounded-card focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent"
                style={{
                    aspectRatio: `${STAGE_W} / ${STAGE_H}`,
                    cursor: view.zoom > 1 ? "grab" : undefined,
                    touchAction: view.zoom > 1 ? "none" : undefined,
                }}
                role="group"
                tabIndex={0}
                aria-label={t("office.view.label")}
                aria-describedby="office-view-hint"
                onKeyDown={onViewKey}
                onPointerDown={onPointerDown}
                onPointerMove={onPointerMove}
                onPointerUp={onPointerUp}
                onPointerCancel={onPointerUp}
                onWheel={(e) => {
                    if (!e.ctrlKey) return;
                    const r = e.currentTarget.getBoundingClientRect();
                    zoomTo(
                        view.zoom + (e.deltaY < 0 ? ZOOM_STEP : -ZOOM_STEP),
                        e.clientX - r.left,
                        e.clientY - r.top,
                    );
                }}
                data-testid="office-viewport"
                data-zoom={view.zoom}
                data-pan={`${Math.round(view.x)},${Math.round(view.y)}`}
            >
                <p id="office-view-hint" className="sr-only">
                    {t("office.view.hint")}
                </p>
                <div
                    className="absolute inset-0 origin-top-left"
                    style={{ transform: transformOf(view) }}
                >
                    <div
                        className="relative h-full w-full"
                        // The canvas never mirrors (docs/UI-UX.md); overlay text inside follows the page direction.
                        dir="ltr"
                        data-testid="office-canvas"
                        data-canvas={status}
                        data-transition={playing ?? undefined}
                        data-reduced-motion={reduced || undefined}
                        aria-hidden="true"
                    >
                        <div
                            ref={host}
                            className="absolute inset-0 office-art-surface"
                            data-office-art="true"
                        />
                        {status === "loading" && (
                            <p className="absolute inset-x-0 top-2 text-center text-12 text-ink-3">
                                {t("office.canvasLoading")}
                            </p>
                        )}
                        {showOverlays && (
                            <div
                                ref={overlays}
                                className="pointer-events-none absolute inset-0 select-none"
                                data-testid="office-overlays"
                            >
                                {STATION_ORDER.map((id) => (
                                    <span
                                        key={id}
                                        className="absolute -translate-x-1/2 rounded-chip bg-canvas/70 px-1.5 py-0.5 text-12 font-medium whitespace-nowrap text-ink-2"
                                        style={at(stationLabelPoint(id))}
                                        data-testid={`office-station-${id}`}
                                        data-station-label
                                        dir={dir}
                                    >
                                        {t(`office.station.${id}`)}
                                    </span>
                                ))}
                                {office.roles.map((role) => (
                                    <RoleOverlay
                                        key={role.key}
                                        role={role}
                                        expanded={
                                            role.state !== "idle" ||
                                            role.key === hovered ||
                                            role.key === focusedRole
                                        }
                                        focused={role.key === focusedRole}
                                        onHover={setHovered}
                                        anchor={
                                            office.figures[role.key]?.anchor ??
                                            seatAnchor(role.key)
                                        }
                                        walking={walking.has(role.key)}
                                        reviewing={
                                            office.figures[role.key]
                                                ?.reviewing ?? false
                                        }
                                        subagents={office.subagents[role.key]}
                                    />
                                ))}
                                {HUMAN_KEYS.map((k) => (
                                    <HumanOverlay
                                        key={k}
                                        human={office.humans[k]}
                                        expanded={k === hovered}
                                        onHover={setHovered}
                                    />
                                ))}
                                {approvals > 0 && (
                                    <span
                                        className="pointer-events-auto absolute flex -translate-x-1/2 -translate-y-full items-center gap-1.5 rounded-chip border border-signal/60 bg-surface px-2 py-1 text-12 leading-none font-medium whitespace-nowrap text-signal"
                                        style={at(ownerBadgePoint())}
                                        title={t("office.approvalsBadge")}
                                        data-testid="office-approval-badge"
                                        data-count={approvals}
                                        dir={dir}
                                    >
                                        <span className="size-1.5 rounded-full bg-signal" />
                                        <bdi>
                                            {tCount(
                                                "office.approvalsWaiting",
                                                approvals,
                                            )}
                                        </bdi>
                                    </span>
                                )}
                            </div>
                        )}
                    </div>
                </div>
            </div>
            <div className="office-atmosphere-footer">
                <p className="office-atmosphere-note">
                    {t("office.atmosphere.description")}
                </p>
                <div
                    className="flex shrink-0 items-center gap-1 rounded-card border border-line bg-surface/90 p-1"
                    role="toolbar"
                    aria-label={t("office.view.label")}
                    data-testid="office-zoom-controls"
                >
                    <ZoomButton
                        label={t("office.zoom.out")}
                        glyph="-"
                        disabled={view.zoom <= MIN_ZOOM}
                        onClick={() => zoomTo(view.zoom - ZOOM_STEP)}
                        testId="office-zoom-out"
                    />
                    <output
                        className="min-w-10 text-center text-12 text-ink-2 tabular-nums"
                        data-testid="office-zoom-level"
                    >
                        {Math.round(view.zoom * 100)}%
                    </output>
                    <ZoomButton
                        label={t("office.zoom.in")}
                        glyph="+"
                        disabled={view.zoom >= MAX_ZOOM}
                        onClick={() => zoomTo(view.zoom + ZOOM_STEP)}
                        testId="office-zoom-in"
                    />
                    <ZoomButton
                        label={t("office.zoom.reset")}
                        glyph="1:1"
                        disabled={
                            view.zoom === 1 && view.x === 0 && view.y === 0
                        }
                        onClick={() => setView(HOME)}
                        testId="office-zoom-reset"
                    />
                </div>
            </div>
            <p
                className="sr-only"
                role="status"
                aria-live="polite"
                data-testid="office-announcement"
            >
                {announcement}
            </p>
        </div>
    );
}
