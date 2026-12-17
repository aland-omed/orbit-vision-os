import { type ReactNode, useId, useRef, useState } from "react";
import { Link } from "react-router";
import type { ApiError } from "../../api/http";
import {
    fetchRolePanel,
    type HandoffEntry,
    type HistoryStep,
    type NowStep,
    type PanelTab,
    type RolePanel,
    type TabData,
} from "../../api/roles";
import { useI18n } from "../../i18n/i18n";
import { ApprovalCardView } from "../director/ApprovalCard";
import { blockerDetailText, blockerKind } from "./blocker";
import { toolName, useStepName, useWhen, useWorkflowName } from "./format";
import { OutputView } from "./OutputView";
import { errorCode, type Remote } from "./useRemote";

export type Panel = { [T in PanelTab]: RolePanel<T> }[PanelTab];

/** Status words for step rows; unknown statuses are shown as recorded. Cyan only while running. */
export function StepStatus({ status }: { status: string }) {
    const { tMaybe } = useI18n();
    const tone =
        status === "running"
            ? "text-accent"
            : status === "blocked" || status === "failed"
              ? "text-danger"
              : status === "awaiting_approval"
                ? "text-signal"
                : status === "completed"
                  ? "text-ok"
                  : "text-ink-2";
    const dot =
        status === "running"
            ? "bg-accent"
            : status === "blocked" || status === "failed"
              ? "bg-danger"
              : status === "awaiting_approval"
                ? "bg-signal"
                : status === "completed"
                  ? "bg-ok"
                  : "border border-ink-2";
    return (
        <span
            className={`inline-flex items-center gap-1.5 text-12 font-medium ${tone}`}
            data-status={status}
        >
            <span
                className={`size-1.5 rounded-full ${dot}`}
                aria-hidden="true"
            />
            {tMaybe(`panel.status.${status}`, status)}
        </span>
    );
}

/** A point in time, as short as it reads (time alone for today). */
export function When({
    iso,
    className = "",
}: {
    iso: string;
    className?: string;
}) {
    const when = useWhen();
    const { formatDateTime } = useI18n();
    return (
        <time
            dateTime={iso}
            title={formatDateTime(iso)}
            className={`tabular-nums ${className}`}
        >
            <bdi>{when(iso)}</bdi>
        </time>
    );
}

function Field({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex min-w-0 flex-col gap-0.5">
            <dt className="text-12 text-ink-3">{label}</dt>
            <dd className="m-0 min-w-0 text-13 text-ink-1">{children}</dd>
        </div>
    );
}

function ClientName({ name }: { name: string | null }) {
    const { t } = useI18n();
    return name === null ? (
        <span className="text-ink-2">{t("panel.agencyWide")}</span>
    ) : (
        <bdi className="bidi-plain">{name}</bdi>
    );
}

/** A worded empty state: a title and one sentence, no icon (it is a list that is empty). */
function Quiet({ title, body }: { title: string; body?: string }) {
    return (
        <div className="flex flex-col gap-1" data-testid="panel-empty">
            <p className="text-13 font-medium text-ink-1">{title}</p>
            {body && <p className="max-w-[60ch] text-13 text-ink-2">{body}</p>}
        </div>
    );
}

/** A blocker in words. Test mode and the AI pause are neutral states, not errors. */
export function BlockerLine({
    blocker,
}: {
    blocker: NonNullable<NowStep["blocker"]>;
}) {
    const { t } = useI18n();
    const kind = blockerKind(blocker);
    const own = blockerDetailText(blocker);
    const text =
        kind === "other"
            ? t("panel.blocker.other", { reason: blocker.reason_code })
            : t(`panel.blocker.${kind}`);
    return (
        <span
            className="flex flex-col items-start gap-1"
            data-testid="blocker"
            data-kind={kind}
        >
            {kind === "test_mode" ? (
                <span className="rounded-chip border border-dashed border-line-strong px-2 py-0.5 text-12 text-ink-2">
                    {text}
                </span>
            ) : (
                <span
                    className={kind === "paused" ? "text-ink-2" : "text-danger"}
                >
                    {text}
                </span>
            )}
            {own && <bdi className="bidi-plain text-12 text-ink-2">{own}</bdi>}
        </span>
    );
}

/** The tool a step used last: cyan only while the step runs, red when the call failed. */
export function LastTool({
    tool,
    ok,
    running,
}: {
    tool: string;
    ok: boolean | null;
    running: boolean;
}) {
    const { t } = useI18n();
    return (
        <span className="flex flex-wrap items-center gap-1.5">
            <code
                dir="ltr"
                className={`text-12 ${ok === false ? "text-danger" : running ? "text-accent" : "text-ink-1"}`}
                data-testid="panel-last-tool"
                data-live={running || undefined}
                title={tool}
            >
                {toolName(tool)}
            </code>
            {ok === false && (
                <span className="text-12 text-danger">
                    {t("panel.toolFailed")}
                </span>
            )}
        </span>
    );
}

/** "Approval owed" on a step: a disclosure with the approval card, so it is decided from the panel. */
function OwedApproval({ step, roleKey }: { step: NowStep; roleKey: string }) {
    const { t, tMaybe } = useI18n();
    const [open, setOpen] = useState(false);
    const id = useId();
    const kind = step.awaiting_approval_kind ?? "";
    return (
        <div className="mt-2 border-t border-line pt-2">
            <p
                className="flex flex-wrap items-center justify-between gap-2 text-13 text-signal"
                data-testid="panel-approval-owed"
            >
                {t("panel.approvalOwed", {
                    kind: tMaybe(`approval.kind.${kind}`, kind),
                })}
                {step.approval_id && (
                    <button
                        type="button"
                        aria-expanded={open}
                        aria-controls={`${id}-approval`}
                        onClick={() => setOpen((o) => !o)}
                        className="rounded-chip border border-line-strong bg-raised px-2.5 py-1 text-13 text-ink-1 hover:bg-surface"
                        data-testid="panel-approval-decide"
                    >
                        {open
                            ? t("panel.approval.hide")
                            : t("panel.approval.decide")}
                    </button>
                )}
            </p>
            {step.approval_id && open && (
                <div id={`${id}-approval`} className="mt-2">
                    <ApprovalCardView
                        testId="panel-approval-card"
                        subject={{
                            id: step.approval_id,
                            kind,
                            status: "pending",
                            runId: step.run_id,
                            stepId: step.step_id,
                            stepKey: step.step_key,
                            definitionKey: step.definition_key,
                            roleKey,
                            clientName: step.client_name,
                            round: null,
                            summary: null,
                            createdAt: null,
                            actions: null,
                            reasonCodes: null,
                        }}
                    />
                </div>
            )}
        </div>
    );
}

function NowTab({ data, roleKey }: { data: TabData["now"]; roleKey: string }) {
    const { t } = useI18n();
    const workflow = useWorkflowName();
    const stepName = useStepName();
    if (data.steps.length === 0)
        return (
            <Quiet
                title={t("panel.now.empty")}
                body={t("panel.now.emptyBody")}
            />
        );
    return (
        <ul className="flex flex-col gap-2" data-testid="panel-now-steps">
            {data.steps.map((s) => (
                <li
                    key={s.step_id}
                    className="rounded-card border border-line bg-surface p-3"
                    data-step-id={s.step_id}
                    data-status={s.status}
                >
                    <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                        <StepStatus status={s.status} />
                        <span className="text-12 text-ink-3">
                            {workflow(s.definition_key)}
                        </span>
                    </div>
                    <dl className="m-0 grid grid-cols-2 gap-x-4 gap-y-2">
                        <Field label={t("panel.field.client")}>
                            <ClientName name={s.client_name} />
                        </Field>
                        <Field label={t("panel.field.step")}>
                            {stepName(s.step_key)}
                        </Field>
                        {s.started_at !== null && (
                            <Field label={t("panel.field.started")}>
                                <When iso={s.started_at} />
                            </Field>
                        )}
                        {s.attempt > 1 && (
                            <Field label={t("panel.field.attempt")}>
                                <bdi className="tabular-nums">{s.attempt}</bdi>
                            </Field>
                        )}
                        {s.heartbeat_at !== null && (
                            <Field label={t("panel.field.heartbeat")}>
                                <When iso={s.heartbeat_at} />
                            </Field>
                        )}
                        {s.last_tool && (
                            <Field label={t("panel.field.lastTool")}>
                                <LastTool
                                    tool={s.last_tool.tool}
                                    ok={s.last_tool.ok}
                                    running={s.status === "running"}
                                />
                            </Field>
                        )}
                    </dl>
                    {s.blocker && (
                        <div className="mt-2 border-t border-line pt-2 text-13">
                            <BlockerLine blocker={s.blocker} />
                            {blockerKind(s.blocker) === "workflow_unavailable" && <Link className="mt-2 inline-block text-13 text-accent underline" to={`/history?run=${encodeURIComponent(s.run_id)}`}>{t("panel.blocker.reviewRun")}</Link>}
                        </div>
                    )}
                    {s.awaiting_approval_kind !== null && (
                        <OwedApproval step={s} roleKey={roleKey} />
                    )}
                </li>
            ))}
        </ul>
    );
}

export function useDuration(): (seconds: number) => string {
    const { locale } = useI18n();
    return (seconds: number) => {
        const tag = `${locale}-u-nu-latn`;
        const [unit, value, digits] =
            seconds < 60
                ? (["second", seconds, 0] as const)
                : seconds < 3600
                  ? (["minute", seconds / 60, 1] as const)
                  : (["hour", seconds / 3600, 1] as const);
        return new Intl.NumberFormat(tag, {
            style: "unit",
            unit,
            unitDisplay: "short",
            maximumFractionDigits: digits,
        }).format(value);
    };
}

interface HistoryPage {
    steps: HistoryStep[];
    next_before: string | null;
}

/**
 * Pages of the History tab keyed by the cursor they were read with, so loading the same cursor
 * twice replaces that page instead of appending it again. The first page (cursor "") is the
 * tab's own read, refreshed by events; older pages stay as loaded.
 */
export function mergeHistory(
    first: HistoryPage,
    older: ReadonlyMap<string, HistoryPage>,
    cursors: readonly string[],
): { steps: HistoryStep[]; next: string | null } {
    const seen = new Set<string>();
    const steps: HistoryStep[] = [];
    let next = first.next_before;
    for (const page of [first, ...cursors.map((c) => older.get(c))]) {
        if (!page) continue;
        for (const s of page.steps) {
            if (seen.has(s.step_id)) continue;
            seen.add(s.step_id);
            steps.push(s);
        }
        next = page.next_before;
    }
    return { steps, next };
}

function HistoryTab({
    data,
    roleKey,
    client,
}: {
    data: TabData["history"];
    roleKey: string;
    client: string | null;
}) {
    const { t } = useI18n();
    const workflow = useWorkflowName();
    const stepName = useStepName();
    const duration = useDuration();
    const [older, setOlder] = useState<Map<string, HistoryPage>>(new Map());
    const [cursors, setCursors] = useState<string[]>([]);
    const [loadingMore, setLoadingMore] = useState(false);
    const [moreError, setMoreError] = useState<string | null>(null);
    const inFlight = useRef(false);
    const { steps, next } = mergeHistory(data, older, cursors);

    const loadMore = () => {
        // One request at a time: a double click must not read the same cursor twice.
        if (next === null || inFlight.current) return;
        const cursor = next;
        inFlight.current = true;
        setLoadingMore(true);
        setMoreError(null);
        fetchRolePanel(roleKey, "history", { client, before: cursor }).then(
            (page) => {
                inFlight.current = false;
                setOlder((prev) => new Map(prev).set(cursor, page.data));
                setCursors((prev) =>
                    prev.includes(cursor) ? prev : [...prev, cursor],
                );
                setLoadingMore(false);
            },
            (err: unknown) => {
                inFlight.current = false;
                setMoreError(err instanceof Error ? err.message : String(err));
                setLoadingMore(false);
            },
        );
    };

    if (steps.length === 0)
        return (
            <Quiet
                title={t("panel.history.empty")}
                body={t("panel.history.emptyBody")}
            />
        );
    return (
        <div className="flex flex-col gap-3">
            <ol
                className="flex flex-col divide-y divide-line rounded-card border border-line bg-surface"
                data-testid="panel-history-steps"
            >
                {steps.map((s) => (
                    <li
                        key={s.step_id}
                        className="flex flex-col gap-1 px-3 py-2.5"
                        data-step-id={s.step_id}
                        data-status={s.status}
                    >
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <span className="flex min-w-0 items-center gap-2 text-13 text-ink-1">
                                <StepStatus status={s.status} />
                                {stepName(s.step_key)}
                            </span>
                            {s.ended_at !== null && (
                                <When
                                    iso={s.ended_at}
                                    className="text-12 text-ink-3"
                                />
                            )}
                        </div>
                        <div className="flex flex-wrap gap-x-3 text-12 text-ink-3">
                            <span>{workflow(s.definition_key)}</span>
                            <ClientName name={s.client_name} />
                            {s.duration_s !== null && (
                                <span>
                                    {t("panel.field.duration")}{" "}
                                    <bdi className="tabular-nums">
                                        {duration(s.duration_s)}
                                    </bdi>
                                </span>
                            )}
                            {s.attempt > 1 && (
                                <span>
                                    {t("panel.field.attempt")}{" "}
                                    <bdi className="tabular-nums">
                                        {s.attempt}
                                    </bdi>
                                </span>
                            )}
                        </div>
                    </li>
                ))}
            </ol>
            {next !== null ? (
                <button
                    type="button"
                    onClick={loadMore}
                    aria-busy={loadingMore || undefined}
                    className="w-fit rounded-chip border border-line-strong px-3 py-1.5 text-13 text-ink-1 hover:bg-raised"
                    data-testid="panel-history-more"
                >
                    {loadingMore
                        ? t("panel.history.loadingMore")
                        : t("panel.history.more")}
                </button>
            ) : (
                cursors.length > 0 && (
                    <p className="text-12 text-ink-3">
                        {t("panel.history.end")}
                    </p>
                )
            )}
            {moreError && (
                <p className="text-13 text-danger">
                    {t("panel.history.moreFailed", { message: moreError })}
                </p>
            )}
        </div>
    );
}

function OutputsTab({ data }: { data: TabData["outputs"] }) {
    const { t } = useI18n();
    const stepName = useStepName();
    if (data.outputs.length === 0)
        return (
            <Quiet
                title={t("panel.outputs.empty")}
                body={t("panel.outputs.emptyBody")}
            />
        );
    return (
        <ul className="flex flex-col gap-3" data-testid="panel-outputs">
            {data.outputs.map((o) => (
                <li
                    key={o.step_id}
                    className="flex flex-col gap-3 rounded-card border border-line bg-surface p-3"
                    data-step-id={o.step_id}
                >
                    <div className="flex flex-wrap items-center justify-between gap-2 text-12 text-ink-3">
                        <span className="flex items-center gap-2">
                            <span className="text-ink-2">
                                {stepName(o.step_key)}
                            </span>
                            <ClientName name={o.client_name} />
                        </span>
                        {o.completed_at !== null && (
                            <When iso={o.completed_at} />
                        )}
                    </div>
                    {o.summary_for_next_role && (
                        <p
                            className="bidi-plain text-14 text-ink-1"
                            data-testid="output-summary"
                        >
                            {o.summary_for_next_role}
                        </p>
                    )}
                    <OutputView output={o.output} truncated={o.truncated} />
                </li>
            ))}
        </ul>
    );
}

/** Handoffs grouped by run, newest run first (the API lists them newest first). */
export function groupByRun(handoffs: HandoffEntry[]): HandoffEntry[][] {
    const groups = new Map<string, HandoffEntry[]>();
    for (const h of handoffs) {
        const key = h.run_id ?? `handoff:${h.id}`;
        const list = groups.get(key);
        if (list) list.push(h);
        else groups.set(key, [h]);
    }
    return [...groups.values()];
}

function InteractionsTab({ data }: { data: TabData["interactions"] }) {
    const { t, tMaybe } = useI18n();
    const stepName = useStepName();
    const handoffsId = useId();
    const consultId = useId();
    const roleName = (key: string | null) =>
        key === null ? t("event.aRole") : tMaybe(`role.${key}`, key);
    return (
        <div className="flex flex-col gap-5">
            <section aria-labelledby={handoffsId}>
                <h3
                    id={handoffsId}
                    className="mb-2 text-12 font-medium text-ink-3"
                >
                    {t("panel.interactions.handoffs")}
                </h3>
                {data.handoffs.length === 0 ? (
                    <Quiet
                        title={t("panel.interactions.empty")}
                        body={t("panel.interactions.emptyBody")}
                    />
                ) : (
                    <div
                        className="flex flex-col gap-2"
                        data-testid="panel-handoffs"
                    >
                        {groupByRun(data.handoffs).map((run) => {
                            const head = run[0];
                            return (
                                <ul
                                    key={head?.run_id ?? head?.id}
                                    className="flex flex-col divide-y divide-line rounded-card border border-line bg-surface"
                                    data-run-id={head?.run_id ?? undefined}
                                >
                                    {head && (
                                        <li
                                            className="px-3 py-1.5 text-12 text-ink-3"
                                            data-testid="handoff-run-client"
                                        >
                                            <ClientName
                                                name={head.client_name}
                                            />
                                        </li>
                                    )}
                                    {run.map((h) => (
                                        <li
                                            key={h.id}
                                            className="flex flex-col gap-1 px-3 py-2.5"
                                            data-direction={h.direction}
                                        >
                                            <div className="flex flex-wrap items-center justify-between gap-2">
                                                <span className="flex items-center gap-1.5 text-13 text-ink-1">
                                                    <span
                                                        aria-hidden="true"
                                                        className="inline-block text-ink-3 rtl:-scale-x-100"
                                                    >
                                                        {h.direction === "in"
                                                            ? "↙"
                                                            : "↗"}
                                                    </span>
                                                    {t(
                                                        h.direction === "in"
                                                            ? "panel.interactions.in"
                                                            : "panel.interactions.out",
                                                        {
                                                            role: roleName(
                                                                h.other_role,
                                                            ),
                                                        },
                                                    )}
                                                    {h.from_step_key &&
                                                        h.to_step_key && (
                                                            <span
                                                                className="text-12 text-ink-3"
                                                                data-testid="handoff-steps"
                                                            >
                                                                {t(
                                                                    "panel.interactions.steps",
                                                                    {
                                                                        from: stepName(
                                                                            h.from_step_key,
                                                                        ),
                                                                        to: stepName(
                                                                            h.to_step_key,
                                                                        ),
                                                                    },
                                                                )}
                                                            </span>
                                                        )}
                                                </span>
                                                <When
                                                    iso={h.created_at}
                                                    className="text-12 text-ink-3"
                                                />
                                            </div>
                                            {h.summary && (
                                                <p className="bidi-plain text-13 text-ink-2">
                                                    {h.summary}
                                                </p>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            );
                        })}
                    </div>
                )}
            </section>
            <section aria-labelledby={consultId}>
                <h3
                    id={consultId}
                    className="mb-2 text-12 font-medium text-ink-3"
                >
                    {t("panel.interactions.consultations")}
                </h3>
                {data.consultations.length === 0 ? (
                    <Quiet
                        title={t("panel.interactions.consultationsEmpty")}
                        body={t("panel.interactions.consultationsEmptyBody")}
                    />
                ) : (
                    <ul
                        className="flex flex-col divide-y divide-line rounded-card border border-line bg-surface"
                        data-testid="panel-consultations"
                    >
                        {data.consultations.map((c) => (
                            <li
                                key={c.id}
                                className="flex flex-col gap-1 px-3 py-2.5"
                                data-direction={c.direction}
                                data-status={c.status}
                            >
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <span className="flex items-center gap-1.5 text-13 text-ink-1">
                                        <span
                                            aria-hidden="true"
                                            className="inline-block text-ink-3 rtl:-scale-x-100"
                                        >
                                            {c.direction === "in" ? "↙" : "↗"}
                                        </span>
                                        {t(
                                            c.direction === "in"
                                                ? "panel.interactions.askedBy"
                                                : "panel.interactions.askedOf",
                                            { role: roleName(c.other_role) },
                                        )}
                                        <span
                                            className="rounded-chip border border-line-strong px-1.5 py-px text-12 text-ink-2"
                                            data-testid="consultation-status"
                                        >
                                            {t(
                                                `panel.interactions.consultation.${c.status}`,
                                            )}
                                        </span>
                                    </span>
                                    <When
                                        iso={c.created_at}
                                        className="text-12 text-ink-3"
                                    />
                                </div>
                                {c.client_name && (
                                    <span className="text-12 text-ink-3">
                                        <ClientName name={c.client_name} />
                                    </span>
                                )}
                                <p className="bidi-plain text-13 text-ink-2">
                                    {c.question}
                                </p>
                                {c.answer && (
                                    <p
                                        className="bidi-plain border-s-2 border-line-strong ps-2 text-13 text-ink-1"
                                        data-testid="consultation-answer"
                                    >
                                        {c.answer}
                                    </p>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </section>
        </div>
    );
}

function CostTab({ data }: { data: TabData["cost"] }) {
    const { t, formatUsd } = useI18n();
    const modelsId = useId();
    const recentId = useId();
    const models = Object.entries(data.by_model).sort(
        (a, b) => Number(b[1]) - Number(a[1]),
    );
    const approx = (usd: string) => `≈ ${formatUsd(usd)}`;
    const note = (
        <p className="text-12 text-ink-2">
            <span className="me-2 rounded-chip border border-line-strong px-1.5 py-px text-ink-1">
                {t("common.estimate")}
            </span>
            {t("panel.cost.note")}
        </p>
    );
    // No ledger rows at all: say so, without tiles of zeros.
    if (models.length === 0 && data.recent.length === 0)
        return (
            <div className="flex flex-col gap-3" data-testid="panel-cost">
                {note}
                <Quiet
                    title={t("panel.cost.empty")}
                    body={t("panel.cost.emptyBody")}
                />
            </div>
        );
    return (
        <div className="flex flex-col gap-4" data-testid="panel-cost">
            {note}
            <dl className="m-0 grid grid-cols-2 gap-2">
                {(
                    [
                        ["panel.cost.month", data.month_usd, "month"],
                        ["panel.cost.today", data.today_usd, "today"],
                    ] as const
                ).map(([label, amount, id]) => (
                    <div
                        key={id}
                        className="rounded-card border border-line bg-surface px-3 py-2.5"
                    >
                        <dt className="text-12 text-ink-3">{t(label)}</dt>
                        <dd
                            className="m-0 text-20 font-semibold text-ink-1 tabular-nums"
                            data-testid={`panel-cost-${id}`}
                        >
                            <bdi>{approx(amount)}</bdi>
                        </dd>
                    </div>
                ))}
            </dl>
            <section aria-labelledby={modelsId}>
                <h3
                    id={modelsId}
                    className="mb-2 text-12 font-medium text-ink-3"
                >
                    {t("panel.cost.byModel")}
                </h3>
                {models.length === 0 ? (
                    <p className="text-13 text-ink-2">
                        {t("panel.cost.noModelSpend")}
                    </p>
                ) : (
                    <table className="w-full text-13">
                        <tbody>
                            {models.map(([model, usd]) => (
                                <tr
                                    key={model}
                                    className="border-b border-line last:border-0"
                                >
                                    <th
                                        scope="row"
                                        className="py-1.5 text-start font-normal"
                                    >
                                        {model === "unknown" ? (
                                            <span className="text-ink-2">
                                                {t("panel.cost.unknownModel")}
                                            </span>
                                        ) : (
                                            <code
                                                dir="ltr"
                                                className="text-12 text-ink-1"
                                            >
                                                {model}
                                            </code>
                                        )}
                                    </th>
                                    <td className="py-1.5 text-end text-ink-1 tabular-nums">
                                        <bdi>{approx(usd)}</bdi>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </section>
            <section aria-labelledby={recentId}>
                <h3
                    id={recentId}
                    className="mb-2 text-12 font-medium text-ink-3"
                >
                    {t("panel.cost.recent")}
                </h3>
                {data.recent.length === 0 ? (
                    <p className="text-13 text-ink-2">
                        {t("panel.cost.noRecent")}
                    </p>
                ) : (
                    <table className="w-full text-13">
                        <thead>
                            <tr className="text-12 text-ink-3">
                                <th
                                    scope="col"
                                    className="pb-1 text-start font-normal"
                                >
                                    {t("costs.col.time")}
                                </th>
                                <th
                                    scope="col"
                                    className="pb-1 text-start font-normal"
                                >
                                    {t("costs.col.model")}
                                </th>
                                <th
                                    scope="col"
                                    className="pb-1 text-end font-normal"
                                >
                                    {t("costs.col.usd")}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {data.recent.map((r, i) => (
                                <tr
                                    key={`${r.occurred_at}-${r.step_id ?? ""}-${i}`}
                                    className="border-t border-line"
                                >
                                    <td className="py-1.5 text-ink-2">
                                        <When iso={r.occurred_at} />
                                    </td>
                                    <td className="py-1.5">
                                        {r.model ? (
                                            <code
                                                dir="ltr"
                                                className="text-12 text-ink-1"
                                            >
                                                {r.model}
                                            </code>
                                        ) : (
                                            <span className="text-ink-3">
                                                {t("panel.cost.unknownModel")}
                                            </span>
                                        )}
                                    </td>
                                    <td className="py-1.5 text-end text-ink-1 tabular-nums">
                                        <bdi>{approx(r.usd_estimate)}</bdi>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </section>
        </div>
    );
}

function PanelError({
    error,
    onRetry,
    focused,
    tab,
}: {
    tab: PanelTab;
    error: ApiError | Error;
    onRetry: () => void;
    /** A client focus is set: a 404 may mean that client is not visible to this user. */
    focused: boolean;
}) {
    const { t } = useI18n();
    const code = errorCode(error);
    const title =
        code === "not_found"
            ? t(
                  focused
                      ? "panel.error.not_found_focus"
                      : "panel.error.not_found",
              )
            : code === "forbidden"
              ? t(
                    tab === "cost"
                        ? "panel.cost.forbidden"
                        : "panel.error.forbidden",
                )
              : t("panel.error.generic");
    const permanent = code === "not_found" || code === "forbidden";
    return (
        <div
            className="flex flex-col items-start gap-2"
            data-testid="panel-error"
            data-code={code ?? undefined}
        >
            <p className="text-13 font-medium text-danger">{title}</p>
            {!permanent && (
                <>
                    <bdi className="bidi-plain block text-12 text-ink-2">
                        {error.message}
                    </bdi>
                    <button
                        type="button"
                        onClick={onRetry}
                        className="rounded-chip border border-line-strong px-3 py-1.5 text-13 text-ink-1 hover:bg-raised"
                    >
                        {t("common.retry")}
                    </button>
                </>
            )}
        </div>
    );
}

/**
 * One tab's body: loading, error, or the tab's rows (each tab has its own empty state). While a
 * newly selected tab loads, the previous tab's rows stay, dimmed, until the answer arrives.
 */
export function TabBody({
    remote,
    tab,
    onRetry,
    roleKey,
    client,
}: {
    remote: Remote<Panel>;
    tab: PanelTab;
    onRetry: () => void;
    roleKey: string;
    client: string | null;
}) {
    const { t } = useI18n();
    if (remote.status === "loading")
        return (
            <p className="text-13 text-ink-3" data-testid="panel-loading">
                {t("common.loading")}
            </p>
        );
    if (remote.status === "error")
        return (
            <PanelError
                error={remote.error}
                onRetry={onRetry}
                focused={client !== null}
                tab={tab}
            />
        );
    const panel = remote.data;
    const stale = panel.tab !== tab;
    return (
        <div
            data-testid={stale ? "panel-body-stale" : `panel-body-${panel.tab}`}
            aria-busy={stale || undefined}
            className={stale ? "opacity-50" : undefined}
        >
            {panel.tab === "now" ? (
                <NowTab data={panel.data} roleKey={roleKey} />
            ) : panel.tab === "history" ? (
                <HistoryTab
                    key={`${roleKey}:${client ?? "all"}`}
                    data={panel.data}
                    roleKey={roleKey}
                    client={client}
                />
            ) : panel.tab === "outputs" ? (
                <OutputsTab data={panel.data} />
            ) : panel.tab === "interactions" ? (
                <InteractionsTab data={panel.data} />
            ) : (
                <CostTab data={panel.data} />
            )}
        </div>
    );
}
