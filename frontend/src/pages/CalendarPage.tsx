import { type DragEvent, type KeyboardEvent, useMemo, useState } from "react";
import { type CalendarData, fetchCalendar, rescheduleItem, type WorkItem } from "../api/calendar";
import { fetchClients } from "../api/endpoints";
import { ApiError } from "../api/http";
import { useAuth } from "../auth/auth";
import { intlLocale, useI18n } from "../i18n/i18n";
import type { MessageKey } from "../i18n/en";
import { EmptyState } from "../ui/primitives";
import { addDays, addMonths, monthGrid, parseIso, sameMonth, toIso, weekDays, weekStartFor } from "./calendarDates";
import { Tabs, useLoad } from "./templateStudioShared";

const select = "rounded-control border border-line-strong bg-raised px-3 py-2 text-13 text-ink-1 focus-visible:outline-2 focus-visible:outline-accent";
const button = "w-fit rounded-chip border border-line-strong bg-raised px-3 py-1.5 text-12 text-ink-1 hover:bg-surface focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent";

type View = "month" | "week";
type Notice = { tone: "error" | "ok"; text: string } | null;

const today = () => {
    const d = new Date();
    return toIso(new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate())));
};

/**
 * Calendar (p4.calendar): month and week views of one client's work items. Moving an item (drag, or keyboard pick-up
 * and drop, or the date field) always calls the reschedule action; Laravel validates dependencies and contract limits
 * and a refusal is shown as the server wrote it. The grid never moves an item that the server did not accept.
 */
export function CalendarPage() {
    const { t } = useI18n();
    const { can } = useAuth();
    const allowed = can("control-ai");
    const clients = useLoad(allowed ? fetchClients : null, allowed ? "clients" : "off");
    return (
        <main id="main" className="min-h-0 flex-1 overflow-y-auto" data-testid="module-calendar">
            <div className="mx-auto flex max-w-7xl flex-col gap-6 px-8 py-10">
                <header>
                    <h1 className="text-32 font-semibold text-ink-1">{t("page.calendar")}</h1>
                    <p className="mt-2 text-13 text-ink-2">{t("page.calendar.about")}</p>
                </header>
                {!allowed ? (
                    <EmptyState icon="lock" title={t("calendar.noAccess")} />
                ) : clients.error ? (
                    <EmptyState icon="system" title={t("calendar.loadFailed")} tone="danger"><p className="bidi-plain">{clients.error}</p></EmptyState>
                ) : !clients.data ? (
                    <p className="text-13 text-ink-3" role="status">{t("common.loading")}</p>
                ) : clients.data.length === 0 ? (
                    <EmptyState icon="dot" title={t("calendar.noClients")}>{t("calendar.noClients.why")}</EmptyState>
                ) : (
                    <CalendarBody clients={clients.data.map((c) => ({ id: c.id, name: c.name }))} canMove={can("manage-clients")} />
                )}
            </div>
        </main>
    );
}

function CalendarBody({ clients, canMove }: { clients: { id: string; name: string }[]; canMove: boolean }) {
    const { t, locale, dir } = useI18n();
    const [clientId, setClientId] = useState(clients[0]!.id);
    const [view, setView] = useState<View>("month");
    const [anchor, setAnchor] = useState(today());
    const [reload, setReload] = useState(0);
    const [notice, setNotice] = useState<Notice>(null);
    const [selectedId, setSelectedId] = useState<string | null>(null);
    const [picked, setPicked] = useState<{ id: string; target: string } | null>(null);
    const [dragging, setDragging] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const weekStart = weekStartFor(dir);

    const days = useMemo(() => (view === "month" ? monthGrid(anchor, weekStart).flat() : weekDays(anchor, weekStart)), [view, anchor, weekStart]);
    const from = days[0]!;
    const to = days[days.length - 1]!;
    const load = useLoad<CalendarData>(() => fetchCalendar(clientId, from, to), `${clientId}|${from}|${to}`, reload);
    const data = load.data;

    const fmt = useMemo(() => new Intl.DateTimeFormat(intlLocale(locale), { timeZone: "UTC", day: "numeric", month: "long", year: "numeric" }), [locale]);
    const weekday = useMemo(() => new Intl.DateTimeFormat(intlLocale(locale), { timeZone: "UTC", weekday: "short" }), [locale]);
    const heading = useMemo(() => new Intl.DateTimeFormat(intlLocale(locale), { timeZone: "UTC", ...(view === "month" ? { month: "long", year: "numeric" } : { day: "numeric", month: "long", year: "numeric" }) }), [locale, view]);
    const dayLabel = (iso: string) => fmt.format(parseIso(iso));

    const byDay = useMemo(() => {
        const map = new Map<string, WorkItem[]>();
        for (const item of data?.items ?? []) if (item.scheduled_on) map.set(item.scheduled_on, [...(map.get(item.scheduled_on) ?? []), item]);
        return map;
    }, [data]);
    const occasionsByDay = useMemo(() => {
        const map = new Map<string, string[]>();
        for (const o of data?.occasions ?? []) if (o.date) map.set(o.date, [...(map.get(o.date) ?? []), o.name]);
        return map;
    }, [data]);
    const titleOf = (id: string) => data?.items.find((i) => i.id === id)?.title ?? "";
    const tray = (data?.items ?? []).filter((i) => i.status === "unscheduled");
    const selected = data?.items.find((i) => i.id === selectedId) ?? null;

    const move = async (item: WorkItem, target: string | null) => {
        if (!canMove) return setNotice({ tone: "error", text: t("calendar.ownerOnly") });
        if (item.scheduled_on === target) return setNotice(null);
        setBusy(true);
        try {
            await rescheduleItem(clientId, item.id, target, locale);
            setNotice({ tone: "ok", text: target ? t("calendar.moved", { title: item.title, date: dayLabel(target) }) : t("calendar.unscheduled", { title: item.title }) });
            setReload((n) => n + 1);
        } catch (err) {
            setNotice({ tone: "error", text: err instanceof ApiError ? err.message : String(err) });
        } finally {
            setBusy(false);
        }
    };

    const step = (by: number) => setAnchor(view === "month" ? addMonths(anchor, by) : addDays(anchor, 7 * by));
    const drop = (e: DragEvent, day: string) => {
        e.preventDefault();
        const id = e.dataTransfer.getData("text/plain") || dragging;
        setDragging(null);
        const item = data?.items.find((i) => i.id === id);
        if (item) void move(item, day);
    };

    // Keyboard pick-up: Space or Enter lifts the focused item, arrows choose a day, Enter or Space drops it, Escape cancels.
    const onItemKey = (e: KeyboardEvent, item: WorkItem) => {
        if (!canMove) return;
        const flip = dir === "rtl" ? -1 : 1;
        if (picked?.id === item.id) {
            const deltas: Record<string, number> = { ArrowRight: flip, ArrowLeft: -flip, ArrowDown: 7, ArrowUp: -7 };
            const delta = deltas[e.key];
            if (delta !== undefined) {
                e.preventDefault();
                setPicked({ id: item.id, target: addDays(picked.target, delta) });
            } else if (e.key === "Enter" || e.key === " ") {
                e.preventDefault();
                setPicked(null);
                void move(item, picked.target);
            } else if (e.key === "Escape") {
                e.preventDefault();
                setPicked(null);
                setNotice({ tone: "ok", text: t("calendar.pickCancelled", { title: item.title }) });
            }
        } else if (e.key === "Enter" || e.key === " ") {
            e.preventDefault();
            setPicked({ id: item.id, target: item.scheduled_on ?? (sameMonth(anchor, today()) ? today() : from) });
        }
    };

    const itemButton = (item: WorkItem) => {
        const lifted = picked?.id === item.id;
        return (
            <button
                key={item.id}
                type="button"
                draggable={canMove && !busy}
                data-testid="cal-item"
                data-item-id={item.id}
                aria-pressed={lifted}
                aria-describedby="cal-help"
                onClick={() => setSelectedId(item.id)}
                onKeyDown={(e) => onItemKey(e, item)}
                onBlur={() => lifted && setPicked(null)}
                onDragStart={(e) => {
                    e.dataTransfer.setData("text/plain", item.id);
                    e.dataTransfer.effectAllowed = "move";
                    setDragging(item.id);
                }}
                onDragEnd={() => setDragging(null)}
                className={`flex w-full flex-col items-start gap-0.5 rounded-control border px-2 py-1 text-start text-12 text-ink-1 focus-visible:outline-2 focus-visible:outline-accent ${lifted ? "border-accent bg-surface" : "border-line bg-raised"} ${selectedId === item.id ? "ring-1 ring-accent" : ""}`}
            >
                <span className="bidi-plain line-clamp-2">{item.title}</span>
                <span className="text-11 text-ink-3">{t(`calendar.stage.${item.stage}` as MessageKey)} · {item.kind} · {t(`calendar.status.${item.status}` as MessageKey)}</span>
            </button>
        );
    };

    const announce = picked ? t("calendar.pickTarget", { title: titleOf(picked.id), date: dayLabel(picked.target) }) : (notice?.text ?? "");
    return (
        <div className="flex flex-col gap-5" data-testid="calendar">
            <div className="flex flex-wrap items-end gap-4">
                <label className="flex flex-col gap-1 text-13 text-ink-2">
                    {t("calendar.client")}
                    <select className={select} value={clientId} onChange={(e) => { setClientId(e.target.value); setSelectedId(null); setNotice(null); }} data-testid="calendar-client">
                        {clients.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                    </select>
                </label>
                <Tabs label={t("calendar.view")} ids={["month", "week"] as const} selected={view} onSelect={setView} name={(id) => t(`calendar.view.${id}` as MessageKey)} />
                <div className="flex items-center gap-2">
                    <button type="button" className={button} onClick={() => step(-1)} data-testid="cal-prev">{t("calendar.previous")}</button>
                    <button type="button" className={button} onClick={() => setAnchor(today())} data-testid="cal-today">{t("calendar.today")}</button>
                    <button type="button" className={button} onClick={() => step(1)} data-testid="cal-next">{t("calendar.next")}</button>
                </div>
                <h2 className="text-20 font-semibold text-ink-1" data-testid="cal-heading" aria-live="polite">{heading.format(parseIso(anchor))}</h2>
            </div>

            <p id="cal-help" className="text-12 text-ink-3">{canMove ? t("calendar.help") : t("calendar.ownerOnly")}</p>
            <div className="sr-only" role="status" aria-live="assertive" data-testid="cal-announce">{announce}</div>
            {notice && (
                <p role={notice.tone === "error" ? "alert" : "status"} data-testid="cal-notice" data-tone={notice.tone} className={`rounded-control border px-3 py-2 text-13 ${notice.tone === "error" ? "border-danger text-ink-1" : "border-line text-ink-2"}`}>
                    <span className="bidi-plain">{notice.text}</span>
                </p>
            )}

            {load.error ? (
                <EmptyState icon="system" title={t("calendar.loadFailed")} tone="danger"><p className="bidi-plain">{load.error}</p></EmptyState>
            ) : !data ? (
                <p className="text-13 text-ink-3" role="status">{t("common.loading")}</p>
            ) : (
                <>
                    <section aria-label={t("calendar.remaining")} data-testid="cal-remaining" className="rounded-card border border-line bg-surface p-4">
                        <h3 className="text-14 font-medium text-ink-1">{t("calendar.remaining")}</h3>
                        {data.remaining.length === 0 ? (
                            <p className="mt-2 text-13 text-ink-3" data-testid="cal-remaining-empty">{t("calendar.remaining.none")}</p>
                        ) : (
                            <ul className="mt-2 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                                {data.remaining.map((r) => (
                                    <li key={`${r.deliverable_id}|${r.period_start}`} data-testid="cal-remaining-row" className="rounded-control border border-line bg-raised px-3 py-2 text-13 text-ink-1">
                                        <span className="font-medium">{r.kind}</span> · {dayLabel(r.period_start)}
                                        <br />
                                        <span className={r.left_to_schedule === 0 ? "text-ink-3" : "text-ink-1"}>{t("calendar.remaining.row", { left: r.left_to_schedule, scheduled: r.scheduled, owed: r.owed - r.carried_out })}</span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>

                    <div role="grid" aria-label={heading.format(parseIso(anchor))} data-testid="cal-grid" className="overflow-x-auto">
                        <div role="row" className="grid grid-cols-7 gap-1 pb-1">
                            {days.slice(0, 7).map((d) => <div key={d} role="columnheader" className="px-2 text-12 font-medium text-ink-3">{weekday.format(parseIso(d))}</div>)}
                        </div>
                        <div className="grid grid-cols-7 gap-1">
                            {days.map((d) => {
                                const items = byDay.get(d) ?? [];
                                const names = occasionsByDay.get(d) ?? [];
                                const target = picked?.target === d;
                                return (
                                    <div
                                        key={d}
                                        role="gridcell"
                                        data-testid={`cal-day-${d}`}
                                        data-target={target ? "true" : undefined}
                                        aria-label={dayLabel(d)}
                                        onDragOver={(e) => canMove && e.preventDefault()}
                                        onDrop={(e) => drop(e, d)}
                                        className={`flex min-h-24 flex-col gap-1 rounded-control border p-1.5 ${target ? "border-accent bg-surface" : "border-line"} ${view === "month" && !sameMonth(d, anchor) ? "opacity-50" : ""} ${d === today() ? "ring-1 ring-line-strong" : ""}`}
                                    >
                                        <span className="text-11 text-ink-3">{parseIso(d).getUTCDate()}</span>
                                        {names.map((n) => <span key={n} data-testid="cal-occasion" className="bidi-plain rounded-chip border border-line px-1.5 text-11 text-ink-2">{n}</span>)}
                                        {items.map(itemButton)}
                                    </div>
                                );
                            })}
                        </div>
                    </div>

                    <section aria-label={t("calendar.occasions")} data-testid="cal-occasions" className="rounded-card border border-line bg-surface p-4">
                        <h3 className="text-14 font-medium text-ink-1">{t("calendar.occasions")}</h3>
                        {data.occasions.length === 0 && data.occasions_undated.length === 0 ? (
                            <p className="mt-2 text-13 text-ink-3" data-testid="cal-occasions-empty">{t("calendar.occasions.empty")}</p>
                        ) : (
                            <ul className="mt-2 flex flex-col gap-1 text-13 text-ink-1">
                                {data.occasions.map((o) => <li key={`${o.name}|${o.date}`}><span className="bidi-plain">{o.name}</span> · {o.date ? dayLabel(o.date) : ""}{o.requires_announcement ? ` · ${t("calendar.occasions.announce")}` : ""}</li>)}
                                {data.occasions_undated.map((o) => <li key={o.name} data-testid="cal-occasion-undated"><span className="bidi-plain">{o.name}</span> · {t("calendar.occasions.undated")}</li>)}
                            </ul>
                        )}
                    </section>

                    <section aria-label={t("calendar.unscheduled.title")} data-testid="cal-tray" className="rounded-card border border-line bg-surface p-4">
                        <h3 className="text-14 font-medium text-ink-1">{t("calendar.unscheduled.title")}</h3>
                        {tray.length === 0 ? (
                            <p className="mt-2 text-13 text-ink-3">{t("calendar.unscheduled.none")}</p>
                        ) : (
                            <div className="mt-2 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">{tray.map(itemButton)}</div>
                        )}
                    </section>

                    {selected && <ItemPanel key={`${selected.id}|${selected.scheduled_on ?? ""}`} item={selected} items={data.items} canMove={canMove} busy={busy} dayLabel={dayLabel} onMove={(date) => void move(selected, date)} onClose={() => setSelectedId(null)} />}
                </>
            )}
        </div>
    );
}

function ItemPanel({ item, items, canMove, busy, dayLabel, onMove, onClose }: { item: WorkItem; items: WorkItem[]; canMove: boolean; busy: boolean; dayLabel: (iso: string) => string; onMove: (date: string | null) => void; onClose: () => void }) {
    const { t } = useI18n();
    const [date, setDate] = useState(item.scheduled_on ?? "");
    const needs = item.depends_on.map((id) => items.find((i) => i.id === id)).filter((i): i is WorkItem => i !== undefined);
    const after = items.filter((i) => i.depends_on.includes(item.id));
    const movable = canMove && (item.status === "scheduled" || item.status === "unscheduled");
    const line = (i: WorkItem) => `${i.title} (${t(`calendar.stage.${i.stage}` as MessageKey)}, ${i.scheduled_on ? dayLabel(i.scheduled_on) : t("calendar.status.unscheduled")})`;
    return (
        <section aria-label={t("calendar.item.title")} data-testid="cal-panel" className="rounded-card border border-line bg-surface p-4">
            <div className="flex items-start justify-between gap-4">
                <h3 className="bidi-plain text-14 font-medium text-ink-1">{item.title}</h3>
                <button type="button" className={button} onClick={onClose}>{t("common.close")}</button>
            </div>
            <p className="mt-1 text-12 text-ink-3">{t(`calendar.stage.${item.stage}` as MessageKey)} · {item.kind} · {t(`calendar.status.${item.status}` as MessageKey)}</p>
            {needs.length > 0 && <p className="mt-2 text-13 text-ink-2" data-testid="cal-needs">{t("calendar.item.needs")}: <span className="bidi-plain">{needs.map(line).join("; ")}</span></p>}
            {after.length > 0 && <p className="mt-1 text-13 text-ink-2" data-testid="cal-blocks">{t("calendar.item.blocks")}: <span className="bidi-plain">{after.map(line).join("; ")}</span></p>}
            {item.notes && <p className="bidi-plain mt-2 text-13 text-ink-2" data-testid="cal-item-notes">{item.notes}</p>}
            {movable ? (
                <form className="mt-3 flex flex-wrap items-end gap-3" onSubmit={(e) => { e.preventDefault(); if (date) onMove(date); }}>
                    <label className="flex flex-col gap-1 text-13 text-ink-2">
                        {t("calendar.item.date")}
                        <input type="date" value={date} onChange={(e) => setDate(e.target.value)} className={select} data-testid="cal-date" />
                    </label>
                    <button type="submit" className={button} disabled={busy || !date} data-testid="cal-save">{t("calendar.item.schedule")}</button>
                    {item.status === "scheduled" && <button type="button" className={button} disabled={busy} onClick={() => onMove(null)} data-testid="cal-unschedule">{t("calendar.item.unschedule")}</button>}
                </form>
            ) : (
                <p className="mt-3 text-13 text-ink-3">{canMove ? t("calendar.item.fixed") : t("calendar.ownerOnly")}</p>
            )}
        </section>
    );
}
