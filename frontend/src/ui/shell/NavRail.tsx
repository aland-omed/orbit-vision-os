import { type KeyboardEvent, useEffect, useRef, useState } from "react";
import { NavLink, useLocation } from "react-router";
import { useI18n } from "../../i18n/i18n";
import { GROUPS, type GroupId, PAGES, pagesIn } from "../../modules";
import { Icon, type IconName } from "../Icon";

const GROUP_ICON: Record<GroupId, IconName> = {
    work: "work",
    clients: "clients",
    studio: "studio",
    production: "production",
    growth: "growth",
    system: "system",
};

const railButton =
    "relative flex w-full flex-col items-center gap-1 rounded-card px-1 py-2 text-12 leading-none text-ink-3 transition-colors duration-(--dur-micro) ease-orbit hover:bg-surface hover:text-ink-1";

/**
 * Navigation rail on the start edge: the Command Center and the six module groups. A group opens
 * a panel listing its pages. Arrow keys move along the rail, Escape closes the panel.
 */
export function NavRail() {
    const { t } = useI18n();
    const location = useLocation();
    // The panel belongs to the page it was opened on: navigating closes it without an effect.
    const [openState, setOpenState] = useState<{ group: GroupId; path: string } | null>(null);
    const openGroup = openState !== null && openState.path === location.pathname ? openState.group : null;
    const setOpenGroup = (group: GroupId | null) => setOpenState(group === null ? null : { group, path: location.pathname });
    const railRef = useRef<HTMLElement>(null);
    const panelRef = useRef<HTMLDivElement>(null);
    const currentGroup =
        PAGES.find((p) => location.pathname.startsWith(p.path))?.group ?? null;

    const focusPanel = useRef(false);
    useEffect(() => {
        if (openGroup === null || !focusPanel.current) return;
        focusPanel.current = false;
        panelRef.current?.querySelector<HTMLElement>("a")?.focus();
    }, [openGroup]);

    useEffect(() => {
        if (openGroup === null) return;
        const onPointer = (e: PointerEvent) => {
            const target = e.target as Node;
            if (
                !railRef.current?.contains(target) &&
                !panelRef.current?.contains(target)
            )
                setOpenState(null);
        };
        document.addEventListener("pointerdown", onPointer);
        return () => document.removeEventListener("pointerdown", onPointer);
    }, [openGroup]);

    const onRailKey = (e: KeyboardEvent<HTMLElement>) => {
        const items = Array.from(
            railRef.current?.querySelectorAll<HTMLElement>(
                "[data-rail-item]",
            ) ?? [],
        );
        const at = items.indexOf(document.activeElement as HTMLElement);
        if (e.key === "Escape" && openGroup) {
            e.preventDefault();
            const group = openGroup;
            setOpenGroup(null);
            railRef.current
                ?.querySelector<HTMLElement>(`[data-group="${group}"]`)
                ?.focus();
            return;
        }
        const links = Array.from(panelRef.current?.querySelectorAll<HTMLElement>("a") ?? []);
        const inPanel = links.indexOf(document.activeElement as HTMLElement);
        if (inPanel !== -1 && (e.key === "ArrowDown" || e.key === "ArrowUp")) {
            e.preventDefault();
            links[(inPanel + (e.key === "ArrowDown" ? 1 : -1) + links.length) % links.length]?.focus();
            return;
        }
        if (at === -1) return;
        if (e.key === "ArrowDown" || e.key === "ArrowUp") {
            e.preventDefault();
            const next =
                items[
                    (at + (e.key === "ArrowDown" ? 1 : -1) + items.length) %
                        items.length
                ];
            next?.focus();
        }
    };

    const groupLabel = (id: GroupId) =>
        t(GROUPS.find((g) => g.id === id)?.label ?? "nav.label");

    return (
        <nav
            ref={railRef}
            aria-label={t("nav.label")}
            onKeyDown={onRailKey}
            onBlur={(e) => {
                // Focus left the rail and its panel (Tab past the last link): close the panel.
                if (openGroup !== null && !e.currentTarget.contains(e.relatedTarget)) setOpenGroup(null);
            }}
            className="relative z-20 flex w-[88px] shrink-0 flex-col gap-1 border-e border-line bg-canvas px-2 py-3"
        >
            <NavLink
                to="/"
                end
                data-rail-item
                className={({ isActive }) =>
                    `${railButton} ${isActive ? "bg-surface text-ink-1" : ""}`
                }
                aria-label={t("nav.home")}
            >
                {({ isActive }) => (
                    <>
                        {isActive && (
                            <span
                                className="absolute inset-y-2 start-0 w-0.5 rounded-full bg-accent"
                                aria-hidden="true"
                            />
                        )}
                        <Icon name="home" />
                        <span className="max-w-full text-center break-words">
                            {t("nav.homeShort")}
                        </span>
                    </>
                )}
            </NavLink>
            <span className="mx-2 my-1 h-px bg-line" aria-hidden="true" />
            {GROUPS.map((g) => {
                const open = openGroup === g.id;
                const active = currentGroup === g.id;
                return (
                    <button
                        key={g.id}
                        type="button"
                        data-rail-item
                        data-group={g.id}
                        aria-expanded={open}
                        aria-controls="nav-group-panel"
                        aria-label={t("nav.openGroup", { group: t(g.label) })}
                        onClick={(e) => {
                            // Opened from the keyboard (Enter or Space): move focus into the panel.
                            focusPanel.current = !open && e.detail === 0;
                            setOpenGroup(open ? null : g.id);
                        }}
                        className={`${railButton} ${open || active ? "bg-surface text-ink-1" : ""}`}
                        data-testid={`nav-group-${g.id}`}
                    >
                        {active && (
                            <span
                                className="absolute inset-y-2 start-0 w-0.5 rounded-full bg-accent"
                                aria-hidden="true"
                            />
                        )}
                        <Icon name={GROUP_ICON[g.id]} />
                        <span className="max-w-full text-center break-words">
                            {t(g.label)}
                        </span>
                    </button>
                );
            })}

            <div
                ref={panelRef}
                id="nav-group-panel"
                hidden={openGroup === null}
                className="absolute start-full top-2 z-40 ms-2 w-64 rounded-card border border-line-strong bg-raised p-1.5 shadow-low"
            >
                {openGroup && (
                    <>
                        <p className="px-2.5 pt-1.5 pb-2 text-12 font-medium text-ink-3">
                            {groupLabel(openGroup)}
                        </p>
                        <ul className="flex flex-col">
                            {pagesIn(openGroup).map((p) => (
                                <li key={p.id}>
                                    <NavLink
                                        to={p.path}
                                        data-testid={`nav-page-${p.id}`}
                                        className={({ isActive }) =>
                                            `flex items-center justify-between gap-2 rounded-chip px-2.5 py-2 text-13 transition-colors duration-(--dur-micro) ease-orbit hover:bg-surface ${isActive ? "bg-surface text-ink-1" : "text-ink-2"}`
                                        }
                                    >
                                        <span>{t(p.label)}</span>
                                        {p.delivery === "built" ? (
                                            <span
                                                className="size-1.5 rounded-full bg-ok"
                                                aria-hidden="true"
                                            />
                                        ) : (
                                            <>
                                                <span
                                                    className="text-12 text-ink-3 tabular-nums"
                                                    dir="ltr"
                                                    aria-hidden="true"
                                                >
                                                    {p.delivery
                                                        ? `P${p.delivery.phase}`
                                                        : "–"}
                                                </span>
                                                <span className="sr-only">
                                                    {t("module.notBuilt")}
                                                </span>
                                            </>
                                        )}
                                    </NavLink>
                                </li>
                            ))}
                        </ul>
                    </>
                )}
            </div>
        </nav>
    );
}
