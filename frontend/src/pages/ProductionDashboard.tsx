import { useCallback, useState } from "react";
import { useSearchParams } from "react-router";
import {
    type AssignmentRow,
    type AssignmentStatus,
    ASSIGNMENT_STATUSES,
    fetchAssignments,
} from "../api/production";
import { useAuth } from "../auth/auth";
import { useI18n } from "../i18n/i18n";
import type { MessageKey } from "../i18n/en";
import { useEventTick } from "../state/useEventTick";
import { EmptyState } from "../ui/primitives";
import { AssignmentDetail } from "../ui/production/AssignmentDetail";
import { fieldCls, StatusChip } from "../ui/production/shared";
import { useLoad } from "./templateStudioShared";

type Kind = "shoot" | "edit";

/** Videographer dashboard (p4.dashboards): the shoots assigned to the signed-in videographer, or all of them for staff. */
export const VideographerPage = () => <DashboardPage kind="shoot" />;
/** Editor dashboard (p4.dashboards): the edits assigned to the signed-in editor, or all of them for staff. */
export const EditorPage = () => <DashboardPage kind="edit" />;

const ATTENTION: AssignmentStatus[] = ["assigned", "date_proposed", "blocked"];

function DashboardPage({ kind }: { kind: Kind }) {
    const { t } = useI18n();
    const { can } = useAuth();
    const allowed = can("production-dashboards");
    const page = kind === "shoot" ? "videographer" : "editor";
    // Reload when the production module records a fact about an assignment (the rows come from the API, never from the event).
    const tick = useEventTick(
        (row) =>
            row.type.startsWith("production.") ||
            row.type.startsWith("assignment.") ||
            row.type === "revision.requested",
    );
    const [local, setLocal] = useState(0);
    const list = useLoad(
        allowed ? fetchAssignments : null,
        allowed ? "assignments" : "off",
        local + tick,
    );
    const changed = useCallback(() => setLocal((n) => n + 1), []);
    return (
        <main
            id="main"
            className="min-h-0 flex-1 overflow-y-auto"
            data-testid={`module-${page}`}
        >
            <div className="mx-auto flex max-w-7xl flex-col gap-6 px-8 py-10">
                <header>
                    <h1 className="text-32 font-semibold text-ink-1">
                        {t(`page.${page}` as MessageKey)}
                    </h1>
                    <p className="mt-2 text-13 text-ink-2">
                        {t(`page.${page}.about` as MessageKey)}
                    </p>
                </header>
                {!allowed ? (
                    <EmptyState icon="lock" title={t("prod.noAccess")} />
                ) : list.error ? (
                    <EmptyState
                        icon="system"
                        title={t("prod.loadFailed")}
                        tone="danger"
                    >
                        <p className="bidi-plain">{list.error}</p>
                    </EmptyState>
                ) : !list.data ? (
                    <p className="text-13 text-ink-3" role="status">
                        {t("common.loading")}
                    </p>
                ) : (
                    <Body
                        rows={list.data.filter((r) => r.kind === kind)}
                        kind={kind}
                        tick={tick + local}
                        onChanged={changed}
                    />
                )}
            </div>
        </main>
    );
}

function Body({
    rows,
    kind,
    tick,
    onChanged,
}: {
    rows: AssignmentRow[];
    kind: Kind;
    tick: number;
    onChanged: () => void;
}) {
    const { t } = useI18n();
    const [params, setParams] = useSearchParams();
    const [status, setStatus] = useState<AssignmentStatus | "">("");
    const shown = rows.filter((r) => status === "" || r.status === status);
    const selected = params.get("a");
    const current = rows.find((r) => r.id === selected) ?? null;
    if (rows.length === 0) {
        return (
            <EmptyState
                icon="dot"
                title={t(
                    kind === "shoot" ? "prod.empty.shoot" : "prod.empty.edit",
                )}
            >
                {t("prod.empty.why")}
            </EmptyState>
        );
    }
    return (
        <div className="grid gap-6 lg:grid-cols-[minmax(16rem,22rem)_1fr]">
            <nav
                aria-label={t("prod.list")}
                className="flex flex-col gap-3"
                data-testid="assignment-list"
            >
                <label className="flex flex-col gap-1 text-13 text-ink-2">
                    {t("prod.filter")}
                    <select
                        className={fieldCls}
                        value={status}
                        onChange={(e) =>
                            setStatus(e.target.value as AssignmentStatus | "")
                        }
                        data-testid="status-filter"
                    >
                        <option value="">{t("prod.filter.all")}</option>
                        {ASSIGNMENT_STATUSES.map((s) => (
                            <option key={s} value={s}>
                                {t(`prod.status.${s}` as MessageKey)}
                            </option>
                        ))}
                    </select>
                </label>
                {shown.length === 0 ? (
                    <p
                        className="text-13 text-ink-2"
                        data-testid="filter-empty"
                    >
                        {t("prod.filter.empty")}
                    </p>
                ) : (
                    <ul className="flex flex-col gap-2">
                        {[...shown]
                            .sort(
                                (x, y) =>
                                    Number(ATTENTION.includes(y.status)) -
                                    Number(ATTENTION.includes(x.status)),
                            )
                            .map((r) => (
                                <li key={r.id}>
                                    <button
                                        type="button"
                                        aria-current={
                                            r.id === selected
                                                ? "true"
                                                : undefined
                                        }
                                        onClick={() => setParams({ a: r.id })}
                                        className={`flex w-full flex-col gap-1.5 rounded-card border bg-surface p-3 text-start hover:bg-raised focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent ${r.id === selected ? "border-accent" : "border-line"}`}
                                        data-testid="assignment-row"
                                    >
                                        <span
                                            className="bidi-plain text-14 font-medium text-ink-1"
                                            dir="auto"
                                        >
                                            {r.title}
                                        </span>
                                        <span
                                            className="bidi-plain text-12 text-ink-3"
                                            dir="auto"
                                        >
                                            {r.client_name ??
                                                t(
                                                    "strategy.unnamedClient",
                                                )}{" "}
                                            ·{" "}
                                            {r.scheduled_on ??
                                                t("prod.fact.noDate")}
                                        </span>
                                        <StatusChip status={r.status} testId="row-status" />
                                    </button>
                                </li>
                            ))}
                    </ul>
                )}
            </nav>
            <section aria-live="polite" className="min-w-0">
                {current ? (
                    <AssignmentDetail
                        id={current.id}
                        onChanged={onChanged}
                        reload={tick}
                    />
                ) : (
                    <EmptyState icon="dot" title={t("prod.pick")}>
                        {t("prod.pick.why")}
                    </EmptyState>
                )}
            </section>
        </div>
    );
}
