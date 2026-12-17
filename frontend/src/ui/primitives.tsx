import type { ReactNode } from "react";
import type { RoleState } from "../api/schemas";
import { useI18n } from "../i18n/i18n";
import { departmentHue } from "./departments";
import { Icon, type IconName } from "./Icon";

/** The Orbit mark: a planet on an inclined orbit, with the live-activity cyan as the satellite. */
export function Logo({
    withName = true,
    compact = false,
}: {
    withName?: boolean;
    /** Below 640 px only the mark shows (the top bar's narrow layout). */
    compact?: boolean;
}) {
    const { t } = useI18n();
    return (
        <span className="flex items-center gap-2.5">
            <svg
                width="24"
                height="24"
                viewBox="0 0 24 24"
                aria-hidden="true"
                focusable="false"
            >
                <circle cx="12" cy="12" r="4.5" fill="var(--text-1)" />
                <ellipse
                    cx="12"
                    cy="12"
                    rx="10.5"
                    ry="4.75"
                    fill="none"
                    stroke="var(--text-3)"
                    strokeWidth="1"
                    transform="rotate(-24 12 12)"
                />
                <circle cx="20.4" cy="7.6" r="1.9" fill="var(--accent)" />
            </svg>
            {withName && (
                <span
                    className={`text-14 font-semibold tracking-[-0.01em] text-ink-1 ${compact ? "max-sm:hidden" : ""}`}
                    dir="ltr"
                >
                    Orbit{" "}
                    <span className="font-normal text-ink-3 max-[1279px]:hidden">Vision OS</span>
                </span>
            )}
            <span className="sr-only">{t("app.name")}</span>
        </span>
    );
}

/** A designed empty state: what will appear, why it is empty, and what delivers it. */
export function EmptyState({
    icon,
    title,
    children,
    tone = "neutral",
    compact = false,
}: {
    icon: IconName;
    title: string;
    children?: ReactNode;
    tone?: "neutral" | "signal" | "danger";
    compact?: boolean;
}) {
    const ring =
        tone === "signal"
            ? "text-signal"
            : tone === "danger"
              ? "text-danger"
              : "text-ink-3";
    return (
        <div
            className={`flex flex-col items-start ${compact ? "gap-2" : "gap-3"}`}
        >
            <span
                className={`grid size-9 place-items-center rounded-card border border-line bg-raised ${ring}`}
            >
                <Icon name={icon} size={18} />
            </span>
            <div className="flex flex-col gap-1">
                <p
                    className={`${compact ? "text-14" : "text-16"} font-medium text-ink-1`}
                >
                    {title}
                </p>
                {children && (
                    <div className="max-w-[60ch] text-13 text-ink-2">
                        {children}
                    </div>
                )}
            </div>
        </div>
    );
}

/** Role chip: department hue dot and the role's localized name. */
export function RoleChip({
    roleKey,
    name,
    department,
}: {
    roleKey: string;
    name: string;
    department: string | null;
}) {
    const { tMaybe } = useI18n();
    return (
        <span
            className="inline-flex max-w-full items-center gap-1.5 rounded-chip border border-line bg-raised px-1.5 py-px text-12 text-ink-1"
            style={{
                borderColor: `color-mix(in srgb, ${departmentHue(department)} 28%, transparent)`,
            }}
        >
            <span
                className="size-1.5 shrink-0 rounded-full"
                style={{ background: departmentHue(department) }}
                aria-hidden="true"
            />
            <span className="truncate">{tMaybe(`role.${roleKey}`, name)}</span>
        </span>
    );
}

const STATE_STYLE: Record<RoleState, { text: string; dot: string }> = {
    idle: { text: "text-ink-3", dot: "bg-ink-3/60" },
    // Half filled: waiting, distinct from both idle (faint) and working (solid cyan).
    queued: {
        text: "text-ink-2",
        dot: "border border-ink-2 bg-[linear-gradient(90deg,var(--text-2)_50%,transparent_50%)]",
    },
    working: { text: "text-accent", dot: "bg-accent" },
    blocked: { text: "text-danger", dot: "bg-danger" },
    failed: { text: "text-danger", dot: "bg-danger" },
};

/** A role's persisted state. Only `working` uses the live cyan; blocked and failed are red. */
export function StateBadge({ state }: { state: RoleState }) {
    const { t } = useI18n();
    const s = STATE_STYLE[state];
    return (
        <span
            className={`inline-flex items-center gap-1.5 text-12 font-medium ${s.text}`}
        >
            <span
                className={`size-1.5 rounded-full ${s.dot}`}
                aria-hidden="true"
            />
            {t(`state.${state}`)}
        </span>
    );
}

/** The thin header used by every pane: title on the start side, actions on the end side. */
export function PaneHeader({
    title,
    children,
    id,
}: {
    title: string;
    children?: ReactNode;
    id?: string;
}) {
    return (
        <div className="flex h-11 shrink-0 items-center justify-between gap-3 border-b border-line px-4">
            <h2 id={id} className="text-13 font-semibold text-ink-1">
                {title}
            </h2>
            <div className="flex items-center gap-2">{children}</div>
        </div>
    );
}
