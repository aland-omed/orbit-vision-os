import { useRef, useState } from "react";
import { ApiError } from "../api/http";
import {
    type FixtureSide,
    type TaskDetail,
    type TaskList,
    type TaskSummary,
    fetchTask,
    fetchTasks,
    mergeTask,
    rejectTask,
    taskImageUrl,
} from "../api/templateTasks";
import { useAuth } from "../auth/auth";
import { useI18n } from "../i18n/i18n";
import type { MessageKey } from "../i18n/en";
import { EmptyState } from "../ui/primitives";
import { Tabs, useLoad } from "./templateStudioShared";

const LOCALES = ["ckb", "ar", "en"] as const;
const TONE: Record<string, string> = {
    succeeded: "text-signal",
    merged: "text-signal",
    needs_review: "text-warning",
    failed: "text-danger",
    rejected: "text-ink-3",
    running: "text-accent",
    queued: "text-ink-3",
};
const action = "rounded-chip border border-line-strong bg-raised px-3 py-1.5 text-13 text-ink-1 hover:bg-surface focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent disabled:opacity-60";

function TaskStatus({ status }: { status: string }) {
    const { t } = useI18n();
    return (
        <span data-testid="task-status" data-status={status} className={`text-12 font-medium ${TONE[status] ?? "text-ink-3"}`}>
            {t(`tasks.status.${status}` as MessageKey)}
        </span>
    );
}

/** Template Studio task queue (p3.codex_studio): Codex tasks, their diffs and renders, usage, and the human merge. */
export function TemplateTasks() {
    const { t } = useI18n();
    const [reload, setReload] = useState(0);
    const list = useLoad<TaskList>(fetchTasks, "tasks", reload);
    const [selected, setSelected] = useState<string | null>(null);
    const tasks = list.data?.tasks ?? [];
    const activeId = selected ?? tasks[0]?.id ?? null;

    return (
        <section aria-labelledby="tasks-title" className="flex flex-col gap-4" data-testid="task-queue">
            <div className="flex flex-col gap-1">
                <h2 id="tasks-title" className="text-20 font-semibold text-ink-1">{t("tasks.title")}</h2>
                <p className="max-w-[80ch] text-13 text-ink-2">{t("tasks.about")}</p>
            </div>
            {list.data && <WorkerBanner worker={list.data.worker} />}
            {list.error ? (
                <p role="alert" className="text-danger">{t("templates.loadFailed")}: {list.error}</p>
            ) : list.data === null ? (
                <p role="status" className="text-13 text-ink-3">…</p>
            ) : tasks.length === 0 ? (
                <EmptyState icon="studio" title={t("tasks.empty")}>{t("tasks.emptyHelp")}</EmptyState>
            ) : (
                <div className="grid gap-6 lg:grid-cols-[18rem_1fr]">
                    <nav aria-label={t("tasks.queue")}>
                        <ul className="flex flex-col gap-2" data-testid="task-list">
                            {tasks.map((task) => (
                                <TaskItem key={task.id} task={task} active={task.id === activeId} onSelect={() => setSelected(task.id)} />
                            ))}
                        </ul>
                    </nav>
                    {activeId && <TaskView key={activeId} id={activeId} onChanged={() => setReload((n) => n + 1)} />}
                </div>
            )}
        </section>
    );
}

function WorkerBanner({ worker }: { worker: TaskList["worker"] }) {
    const { t } = useI18n();
    const reason = worker.reason ? t(`tasks.reason.${worker.reason}` as MessageKey) : null;
    return (
        <p
            role="status"
            data-testid="worker-state"
            data-state={worker.state}
            className={`rounded-card border p-3 text-13 ${worker.state === "live" ? "border-line text-ink-2" : "border-warning text-ink-1"}`}
        >
            {t(`tasks.worker.${worker.state}` as MessageKey)}
            {worker.state === "live" && worker.model ? ` ${t("tasks.worker.model", { model: worker.model })}` : ""}
            {reason ? ` ${reason}` : ""}
        </p>
    );
}

function TaskItem({ task, active, onSelect }: { task: TaskSummary; active: boolean; onSelect: () => void }) {
    const { t, formatDateTime } = useI18n();
    return (
        <li>
            <button
                onClick={onSelect}
                aria-current={active ? "true" : undefined}
                data-testid="task-item"
                className={`flex w-full flex-col items-start gap-1 rounded-card border bg-raised p-3 text-start hover:bg-surface focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent ${active ? "border-accent" : "border-line"}`}
            >
                <span className="flex items-center gap-2">
                    <span className="text-14 font-medium text-ink-1">{t(`tasks.kind.${task.kind}` as MessageKey)}</span>
                    <TaskStatus status={task.status} />
                </span>
                <code dir="ltr" className="text-12 text-ink-3">{task.template_key}</code>
                <span className="text-12 text-ink-2">{formatDateTime(task.created_at)}</span>
                {task.test_mode && <span className="text-12 font-medium text-warning">{t("tasks.testMode")}</span>}
            </button>
        </li>
    );
}

function TaskView({ id, onChanged }: { id: string; onChanged: () => void }) {
    const { t, formatNumber, formatDateTime } = useI18n();
    const [reload, setReload] = useState(0);
    const { data, error } = useLoad(() => fetchTask(id), id, reload);
    if (error) return <p role="alert" className="text-danger">{t("templates.loadFailed")}: {error}</p>;
    if (!data) return <p role="status" className="text-13 text-ink-3">…</p>;
    const task = data.task;
    const changed = () => {
        setReload((n) => n + 1);
        onChanged();
    };

    return (
        <div className="flex min-w-0 flex-col gap-5" data-testid="task-detail">
            <div className="flex flex-col gap-1">
                <h3 className="flex items-center gap-3 text-20 font-semibold text-ink-1">
                    {t(`tasks.kind.${task.kind}` as MessageKey)} <TaskStatus status={task.status} />
                </h3>
                <code dir="ltr" className="text-12 text-ink-3">{task.template_key}</code>
                <p className="text-12 text-ink-2" data-testid="task-meta">
                    {t("tasks.commits", { base: task.base_commit.slice(0, 12), head: task.head_commit ? task.head_commit.slice(0, 12) : "-" })}
                    {" · "}
                    {formatDateTime(task.created_at)}
                </p>
            </div>

            <Outcome task={task} />

            <div data-testid="task-usage" className="flex flex-col gap-1 text-13 text-ink-2">
                <h4 className="text-14 font-medium text-ink-1">{t("tasks.usage")}</h4>
                {task.usage ? (
                    <>
                        <p>
                            {t("tasks.usageTokens", {
                                input: formatNumber(task.usage.input_tokens),
                                cached: formatNumber(task.usage.cached_input_tokens),
                                output: formatNumber(task.usage.output_tokens),
                            })}
                            {task.model ? ` · ${task.model}` : ""}
                        </p>
                        <p data-testid="task-cost" data-accounting={task.accounting_status}>
                            {task.accounting_status === "estimated" && task.usd_estimate !== null
                                ? t("tasks.costEstimated", { usd: task.usd_estimate })
                                : task.accounting_status === "estimated"
                                  ? t("tasks.costHidden")
                                  : t("tasks.costUnknown")}
                        </p>
                    </>
                ) : (
                    <p>{task.status === "queued" || task.status === "running" ? t("tasks.usagePending") : t("tasks.usageNone")}</p>
                )}
            </div>

            {task.output && (
                <div className="flex flex-col gap-1 text-13" data-testid="task-notes">
                    <h4 className="text-14 font-medium text-ink-1">{t("tasks.notes")}</h4>
                    <p className="text-ink-2" dir="auto">{task.output.template_version_notes}</p>
                    {task.output.risks.length > 0 && (
                        <>
                            <p className="text-12 font-medium text-ink-3">{t("tasks.risks")}</p>
                            <ul className="list-disc ps-5 text-ink-2" dir="auto">
                                {task.output.risks.map((r, i) => (
                                    <li key={i}>{r}</li>
                                ))}
                            </ul>
                        </>
                    )}
                </div>
            )}

            <DiffView task={task} />
            <Fixtures task={task} />
            <Decision task={task} onChanged={changed} />
        </div>
    );
}

function Outcome({ task }: { task: TaskDetail }) {
    const { t } = useI18n();
    if (task.status === "failed") {
        return (
            <div role="alert" className="rounded-card border border-danger p-4" data-testid="task-failure">
                <p className="text-14 font-medium text-danger">
                    {task.test_mode ? t("tasks.failedTestMode") : t("tasks.failed")}: {t(`tasks.failure.${task.failure_code ?? "unknown"}` as MessageKey)}
                </p>
                {task.failure_detail && <p className="mt-1 text-13 text-ink-2" dir="ltr">{task.failure_detail}</p>}
                <p className="mt-1 text-13 text-ink-2">{t("tasks.noDiffExists")}</p>
            </div>
        );
    }
    if (task.status === "needs_review" && task.review_reason) {
        return (
            <p className="rounded-card border border-warning p-3 text-13 text-ink-1" data-testid="task-review-reason" data-reason={task.review_reason}>
                {t(`tasks.review.${task.review_reason}` as MessageKey)}
            </p>
        );
    }
    if (task.status === "queued" || task.status === "running") return <p role="status" className="text-13 text-ink-2">{t(`tasks.pending.${task.status}` as MessageKey)}</p>;
    return null;
}

function DiffView({ task }: { task: TaskDetail }) {
    const { t } = useI18n();
    if (task.status === "failed" || task.status === "queued" || task.status === "running") return null;
    return (
        <section aria-label={t("tasks.diff")} className="flex flex-col gap-2" data-testid="task-diff">
            <h4 className="text-14 font-medium text-ink-1">{t("tasks.diff")}</h4>
            {task.files_changed.length > 0 && (
                <ul className="flex flex-wrap gap-2" dir="ltr" data-testid="task-files">
                    {task.files_changed.map((f) => (
                        <li key={f}>
                            <code className="rounded-chip border border-line px-2 py-0.5 text-12 text-ink-2">{f}</code>
                        </li>
                    ))}
                </ul>
            )}
            {task.diff ? (
                <pre dir="ltr" tabIndex={0} aria-label={t("tasks.diff")} className="max-h-96 overflow-auto rounded-card border border-line bg-raised p-3 text-12 text-ink-2">
                    {task.diff.split("\n").map((line, i) => (
                        <span
                            key={i}
                            data-line={line.startsWith("+") && !line.startsWith("+++") ? "add" : line.startsWith("-") && !line.startsWith("---") ? "del" : "ctx"}
                            className={`block ${line.startsWith("+") && !line.startsWith("+++") ? "text-signal" : line.startsWith("-") && !line.startsWith("---") ? "text-danger" : ""}`}
                        >
                            {line === "" ? " " : line}
                        </span>
                    ))}
                </pre>
            ) : (
                <p className="text-13 text-ink-3">{t("tasks.noDiff")}</p>
            )}
            {task.diff_truncated && <p className="text-12 text-warning">{t("tasks.diffTruncated")}</p>}
        </section>
    );
}

function Fixtures({ task }: { task: TaskDetail }) {
    const { t } = useI18n();
    const sizes = Array.from(new Set([...(task.after?.results ?? []), ...(task.before?.results ?? [])].map((r) => r.size)));
    const [locale, setLocale] = useState<(typeof LOCALES)[number]>("ckb");
    const [size, setSize] = useState<string | null>(null);
    if (task.status === "failed" || task.status === "queued" || task.status === "running") return null;
    if (!task.after && !task.before) return <p className="text-13 text-ink-3" data-testid="task-no-fixtures">{t("tasks.noFixtures")}</p>;
    const activeSize = size ?? sizes[0] ?? "";
    return (
        <section aria-label={t("tasks.fixtures")} className="flex flex-col gap-3" data-testid="task-fixtures">
            <h4 className="text-14 font-medium text-ink-1">{t("tasks.fixtures")}</h4>
            <div className="flex flex-wrap gap-4">
                <Tabs label={t("templates.locales")} ids={LOCALES} selected={locale} onSelect={setLocale} name={(id) => t(`templates.locale.${id}` as MessageKey)} />
                {sizes.length > 1 && <Tabs label={t("templates.sizes")} ids={sizes} selected={activeSize} onSelect={setSize} name={(id) => id.replace("x", " × ")} />}
            </div>
            <div className="grid gap-4 md:grid-cols-2">
                <Render task={task} sideName="before" side={task.before} locale={locale} size={activeSize} />
                <Render task={task} sideName="after" side={task.after} locale={locale} size={activeSize} />
            </div>
        </section>
    );
}

function Render({ task, sideName, side, locale, size }: { task: TaskDetail; sideName: "before" | "after"; side: FixtureSide | null; locale: string; size: string }) {
    const { t } = useI18n();
    const title = t(`tasks.${sideName}` as MessageKey);
    if (!side)
        return (
            <div data-testid={`render-${sideName}`} className="rounded-card border border-line bg-raised p-3">
                <p className="text-12 font-medium text-ink-3">{title}</p>
                <p className="mt-2 text-13 text-ink-3">{t(sideName === "before" ? "tasks.noBefore" : "tasks.noAfter")}</p>
            </div>
        );
    const result = side.results.find((r) => r.locale === locale && r.size === size) ?? null;
    return (
        <div data-testid={`render-${sideName}`} className="flex flex-col gap-2 rounded-card border border-line bg-raised p-3">
            <p className="flex items-center gap-2 text-12 font-medium text-ink-3">
                {title}
                <span dir="ltr" className="font-normal">{side.commit?.slice(0, 12)}</span>
                <span className={side.status === "pass" ? "text-signal" : "text-danger"}>{t("templates.fixtureCount", { passed: side.passed, total: side.total })}</span>
            </p>
            {side.error && <p role="alert" className="text-13 text-danger" dir="ltr">{side.error}</p>}
            {result?.image ? (
                <img
                    src={taskImageUrl(task.id, sideName, result.locale, result.size)}
                    alt={t("tasks.imageAlt", { side: title, template: task.template_key, locale: t(`templates.locale.${locale as (typeof LOCALES)[number]}` as MessageKey), size: result.size })}
                    className="h-auto w-full rounded-chip"
                />
            ) : (
                <p className="text-13 text-ink-3">{t("templates.noImage")}</p>
            )}
            {result && (
                <p className="text-12 text-ink-2" data-testid={`golden-${sideName}`} data-status={result.golden_status}>
                    {t(`templates.golden.${result.golden_status}` as MessageKey)}
                    {result.failures.length > 0 && <span dir="ltr" className="block">{result.failures.join(" | ")}</span>}
                </p>
            )}
        </div>
    );
}

function Decision({ task, onChanged }: { task: TaskDetail; onChanged: () => void }) {
    const { t } = useI18n();
    const { can } = useAuth();
    const [accept, setAccept] = useState(false);
    const [reason, setReason] = useState("");
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState<{ kind: "ok" | "error"; text: string } | null>(null);
    // One key per logical decision, so a double click or a retry repeats the same write.
    const keys = useRef({ merge: crypto.randomUUID(), reject: crypto.randomUUID() });

    if (task.status === "merged")
        return <p role="status" className="text-13 text-signal" data-testid="task-merged">{t("tasks.mergedNote", { version: task.merged_version_id?.slice(0, 8) ?? "" })}</p>;
    if (task.status === "rejected") return <p role="status" className="text-13 text-ink-3" data-testid="task-rejected">{t("tasks.rejectedNote")}</p>;
    if (task.status !== "succeeded" && task.status !== "needs_review") return null;

    const goldenReview = task.review_reason === "golden_review";
    const nothing = task.files_changed.length === 0;
    const blocked: MessageKey | null = !can("approve-creative")
        ? "tasks.merge.noPermission"
        : nothing
          ? "tasks.merge.nothing"
          : task.review_reason === "fixtures_failing"
            ? "tasks.merge.fixturesFailing"
            : null;

    const run = async (fn: () => Promise<unknown>) => {
        setBusy(true);
        setMessage(null);
        try {
            await fn();
            onChanged();
        } catch (e) {
            const code = e instanceof ApiError ? e.code : "unknown";
            const key = `tasks.error.${code}` as MessageKey;
            setMessage({ kind: "error", text: e instanceof ApiError ? `${t(key) === key ? e.message : t(key)}` : String(e) });
        } finally {
            setBusy(false);
        }
    };

    return (
        <section aria-label={t("tasks.decision")} className="flex flex-col gap-3 rounded-card border border-line p-4" data-testid="task-decision">
            <h4 className="text-14 font-medium text-ink-1">{t("tasks.decision")}</h4>
            <p className="text-13 text-ink-2">{t("tasks.decisionAbout")}</p>
            {goldenReview && !blocked && (
                <label className="flex items-start gap-2 text-13 text-ink-1">
                    <input type="checkbox" checked={accept} onChange={(e) => setAccept(e.target.checked)} className="mt-1" data-testid="accept-goldens" />
                    <span>{t("tasks.acceptGoldens")}</span>
                </label>
            )}
            {blocked && <p className="text-13 text-warning" data-testid="merge-unavailable">{t(blocked)}</p>}
            {can("approve-creative") && (
                <label className="flex flex-col gap-1 text-13 text-ink-2">
                    {t("tasks.rejectReason")}
                    <input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={500} className="rounded-chip border border-line-strong bg-raised px-3 py-1.5 text-13 text-ink-1" />
                </label>
            )}
            <div className="flex flex-wrap gap-3">
                <button
                    className={action}
                    data-testid="merge-button"
                    disabled={busy || blocked !== null || (goldenReview && !accept)}
                    onClick={() => void run(() => mergeTask(task.id, goldenReview && accept, keys.current.merge))}
                >
                    {t("tasks.merge")}
                </button>
                <button className={action} data-testid="reject-button" disabled={busy || !can("approve-creative")} onClick={() => void run(() => rejectTask(task.id, reason.trim(), keys.current.reject))}>
                    {t("tasks.reject")}
                </button>
            </div>
            {message && (
                <p role="alert" className={`text-13 ${message.kind === "error" ? "text-danger" : "text-signal"}`} data-testid="decision-message">
                    {message.text}
                </p>
            )}
        </section>
    );
}

