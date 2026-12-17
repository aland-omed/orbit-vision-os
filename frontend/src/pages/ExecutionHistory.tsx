import { useCallback, useEffect, useState } from "react";
import { useSearchParams } from "react-router";
import { fetchRun, fetchRuns } from "../api/endpoints";
import { ApiError } from "../api/http";
import type { RunDetail, RunRow } from "../api/schemas";
import { useAuth } from "../auth/auth";
import { useI18n } from "../i18n/i18n";
import { useClients } from "../state/clients";
import { EmptyState } from "../ui/primitives";

const RUN_STATUSES = ["queued", "running", "blocked", "awaiting_approval", "completed", "cancelled"];
const field = "rounded-chip border border-line-strong bg-canvas px-2 py-1.5 text-13 text-ink-1";

/**
 * Execution History (p2.history): `GET /api/v1/runs` with filters and a cursor, and the run
 * inspector from `GET /api/v1/runs/{id}`. Every section is a persisted row set; an empty section
 * says so. Nothing here is generated on the client.
 */
export function ExecutionHistory() {
    const { t, tMaybe, formatDateTime, formatUsd, formatNumber } = useI18n();
    const { can } = useAuth();
    const { clients, nameOf } = useClients();
    const allowed = can("view-office");
    const [params, setParams] = useSearchParams();
    const selected = params.get("run");
    const filters = { client: params.get("client") ?? "", definition: params.get("definition") ?? "", status: params.get("status") ?? "", from: params.get("from") ?? "", to: params.get("to") ?? "" };
    const filterKey = JSON.stringify(filters);

    type Result = { key: string; rows: RunRow[]; next: string | null; error: string | null };
    const [result, setResult] = useState<Result | null>(null);
    const [known, setKnown] = useState<string[]>([]);
    // A result belongs to the filters that produced it; other filters mean it is loading again.
    const current = result?.key === filterKey ? result : null;
    const rows = current?.rows ?? null;
    const next = current?.next ?? null;
    const error = current?.error ?? null;

    const query = useCallback((before?: string) => {
        const q: Record<string, string> = {};
        for (const [k, v] of Object.entries(filters)) if (v) q[k] = k === "from" || k === "to" ? new Date(`${v}T00:00:00`).toISOString() : v;
        if (before) q.before = before;
        return q;
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [filterKey]);

    useEffect(() => {
        if (!allowed) return;
        const ctl = new AbortController();
        fetchRuns(query(), ctl.signal)
            .then((page) => {
                setResult({ key: filterKey, rows: page.runs, next: page.next_before, error: null });
                setKnown((prev) => [...new Set([...prev, ...page.runs.map((r) => r.definition_key)])].sort());
            })
            .catch((err: unknown) => {
                if (!ctl.signal.aborted) setResult({ key: filterKey, rows: [], next: null, error: err instanceof ApiError ? err.message : String(err) });
            });
        return () => ctl.abort();
    }, [allowed, query, filterKey]);

    const loadMore = () => {
        if (!next) return;
        fetchRuns(query(next))
            .then((page) => {
                setResult((prev) => (prev?.key === filterKey ? { ...prev, rows: [...prev.rows, ...page.runs], next: page.next_before } : prev));
            })
            .catch((err: unknown) => setResult((prev) => (prev?.key === filterKey ? { ...prev, error: err instanceof ApiError ? err.message : String(err) } : prev)));
    };

    const setParam = (key: string, value: string) =>
        setParams((p) => {
            const n = new URLSearchParams(p);
            if (value) n.set(key, value);
            else n.delete(key);
            return n;
        }, { replace: key !== "run" });
    const filtered = Object.values(filters).some(Boolean);
    const runStatus = (s: string) => tMaybe(`status.run.${s}`, s);

    return (
        <main id="main" className="min-h-0 flex-1 overflow-y-auto" data-testid="module-history">
            <div className="mx-auto flex max-w-7xl flex-col gap-6 px-8 py-10">
                <header className="flex flex-col gap-2">
                    <p className="text-12 font-medium text-ink-3">{t("nav.group.work")}</p>
                    <h1 className="text-32 font-semibold tracking-[-0.015em] text-ink-1">{t("hist.title")}</h1>
                    <p className="text-13 text-ink-2">{t("page.history.about")}</p>
                </header>

                {!allowed ? (
                    <EmptyState icon="lock" title={t("hist.noAccess")} />
                ) : (
                    <div className="grid gap-6 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                        <section aria-labelledby="runs-h" className="flex min-w-0 flex-col gap-4">
                            <h2 id="runs-h" className="sr-only">{t("hist.runsTitle")}</h2>
                            <form className="flex flex-wrap items-end gap-3" aria-label={t("hist.runsTitle")} onSubmit={(e) => e.preventDefault()} data-testid="run-filters">
                                <label className="flex flex-col gap-1 text-12 text-ink-3">
                                    {t("hist.filter.client")}
                                    <select className={field} value={filters.client} onChange={(e) => setParam("client", e.target.value)}>
                                        <option value="">{t("hist.filter.any")}</option>
                                        {(clients ?? []).map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                                    </select>
                                </label>
                                <label className="flex flex-col gap-1 text-12 text-ink-3">
                                    {t("hist.filter.workflow")}
                                    <select className={field} value={filters.definition} onChange={(e) => setParam("definition", e.target.value)}>
                                        <option value="">{t("hist.filter.any")}</option>
                                        {[...new Set([...known, ...(filters.definition ? [filters.definition] : [])])].map((k) => <option key={k} value={k}>{k}</option>)}
                                    </select>
                                </label>
                                <label className="flex flex-col gap-1 text-12 text-ink-3">
                                    {t("hist.filter.status")}
                                    <select className={field} value={filters.status} onChange={(e) => setParam("status", e.target.value)}>
                                        <option value="">{t("hist.filter.any")}</option>
                                        {RUN_STATUSES.map((s) => <option key={s} value={s}>{runStatus(s)}</option>)}
                                    </select>
                                </label>
                                <label className="flex flex-col gap-1 text-12 text-ink-3">
                                    {t("hist.filter.from")}
                                    <input type="date" className={field} value={filters.from} onChange={(e) => setParam("from", e.target.value)} />
                                </label>
                                <label className="flex flex-col gap-1 text-12 text-ink-3">
                                    {t("hist.filter.to")}
                                    <input type="date" className={field} value={filters.to} onChange={(e) => setParam("to", e.target.value)} />
                                </label>
                                {filtered && (
                                    <button type="button" className="rounded-chip border border-line-strong px-3 py-1.5 text-13 text-ink-1 hover:bg-raised" onClick={() => setParams({}, { replace: true })}>
                                        {t("hist.filter.reset")}
                                    </button>
                                )}
                            </form>

                            {error ? (
                                <EmptyState icon="system" title={t("hist.loadFailed")} tone="danger"><p className="bidi-plain">{error}</p></EmptyState>
                            ) : rows === null ? (
                                <p className="text-13 text-ink-3" role="status">{t("common.loading")}</p>
                            ) : rows.length === 0 ? (
                                <EmptyState icon="dot" title={filtered ? t("hist.emptyFiltered") : t("hist.empty")} />
                            ) : (
                                <div className="overflow-x-auto rounded-card border border-line bg-surface">
                                    <table className="w-full text-start text-13">
                                        <thead>
                                            <tr className="border-b border-line text-12 text-ink-3">
                                                {(["run", "client", "status", "created", "steps", "cost"] as const).map((c) => (
                                                    <th key={c} scope="col" className="px-3 py-2 text-start font-medium">{t(`hist.col.${c}`)}</th>
                                                ))}
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {rows.map((r) => (
                                                <tr key={r.id} data-testid="run-row" aria-selected={selected === r.id} className={`border-b border-line last:border-0 ${selected === r.id ? "bg-raised" : ""}`}>
                                                    <td className="px-3 py-2">
                                                        <button type="button" className="text-start font-medium text-ink-1 underline-offset-2 hover:underline" aria-label={`${t("hist.open")}: ${r.definition_key}`} onClick={() => setParam("run", r.id)}>
                                                            <span dir="ltr">{r.definition_key}</span>
                                                        </button>
                                                    </td>
                                                    <td className="bidi-plain px-3 py-2 text-ink-2">{r.client_name ?? (r.client_id ? nameOf(r.client_id) : null) ?? t("hist.agency")}</td>
                                                    <td className="px-3 py-2 text-ink-1">{runStatus(r.status)}</td>
                                                    <td className="px-3 py-2 text-ink-2">{formatDateTime(r.created_at)}</td>
                                                    <td className="px-3 py-2 tabular-nums text-ink-2">{formatNumber(r.step_count)}</td>
                                                    <td className="px-3 py-2 tabular-nums text-ink-2">{r.cost_usd === null ? "–" : <><span aria-hidden="true">≈ </span>{formatUsd(r.cost_usd)}</>}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                            {next && (
                                <button type="button" onClick={loadMore} className="w-fit rounded-chip border border-line-strong px-3 py-1.5 text-13 text-ink-1 hover:bg-raised">
                                    {t("hist.loadMore")}
                                </button>
                            )}
                        </section>

                        <RunInspector key={selected ?? "none"} runId={selected} />
                    </div>
                )}
            </div>
        </main>
    );
}

function RunInspector({ runId }: { runId: string | null }) {
    const { t, tMaybe, formatDateTime, formatUsd, formatNumber } = useI18n();
    const [detail, setDetail] = useState<RunDetail | null>(null);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        if (!runId) return;
        const ctl = new AbortController();
        fetchRun(runId, ctl.signal)
            .then(setDetail)
            .catch((err: unknown) => {
                if (!ctl.signal.aborted) setError(err instanceof ApiError ? err.message : String(err));
            });
        return () => ctl.abort();
    }, [runId]);

    const role = (k: string) => tMaybe(`role.${k}`, k);
    const stepLabel = (id: string | null) => {
        const s = detail?.steps.find((x) => x.id === id);
        return s ? `${s.key} · ${t("hist.attempt", { n: s.attempt })}` : null;
    };
    const h3 = "text-14 font-medium text-ink-1";
    const list = "flex flex-col divide-y divide-line rounded-card border border-line bg-surface";

    return (
        <aside aria-labelledby="inspector-h" className="flex min-w-0 flex-col gap-5" data-testid="run-inspector">
            <h2 id="inspector-h" className="text-16 font-semibold text-ink-1">{t("hist.inspector")}</h2>
            {!runId ? (
                <EmptyState icon="dot" title={t("hist.inspectorEmpty")} compact />
            ) : error ? (
                <EmptyState icon="system" title={t("hist.inspectorFailed")} tone="danger" compact><p className="bidi-plain">{error}</p></EmptyState>
            ) : !detail ? (
                <p className="text-13 text-ink-3" role="status">{t("common.loading")}</p>
            ) : (
                <>
                    <p className="text-13 text-ink-2">
                        <span dir="ltr" className="font-medium text-ink-1">{detail.run.definition_key}</span>{" · "}
                        {tMaybe(`status.run.${detail.run.status}`, detail.run.status)}
                        {detail.run.outcome && <> · {t("hist.outcome", { outcome: detail.run.outcome })}</>}
                    </p>
                    <p className="text-12 text-ink-3">
                        {t("hist.trigger")}: <code dir="ltr" className="bg-canvas px-1">{typeof detail.run.trigger.kind === "string" ? detail.run.trigger.kind : "–"}</code>
                    </p>

                    <section aria-labelledby="in-steps" className="flex flex-col gap-2">
                        <h3 id="in-steps" className={h3}>{t("hist.section.steps")}</h3>
                        <ol className={list}>
                            {detail.steps.map((s) => (
                                <li key={s.id} className="flex flex-col gap-1 px-3 py-2 text-13" data-testid="inspector-step">
                                    <span className="flex flex-wrap items-center gap-2">
                                        <span dir="ltr" className="font-medium text-ink-1">{s.key}</span>
                                        <span className="text-ink-2">{role(s.role_key)}</span>
                                        <span className="text-ink-3">{t("hist.attempt", { n: s.attempt })}</span>
                                        <span className="text-ink-1">{tMaybe(`status.step.${s.status}`, s.status)}</span>
                                    </span>
                                    <span className="text-12 text-ink-3">
                                        {s.started_at ? formatDateTime(s.started_at) : "–"} · {t("hist.step.turns", { n: formatNumber(s.turns) })}
                                        {s.prompt_version && <> · <bdi dir="ltr">{t("hist.step.prompt", { version: s.prompt_version })}</bdi></>}
                                        {s.cost_usd !== null && <> · <span aria-hidden="true">≈ </span>{formatUsd(s.cost_usd)}</>}
                                    </span>
                                    {s.awaiting_approval_kind && <span className="text-12 text-ink-2">{t("hist.step.awaiting", { kind: s.awaiting_approval_kind })}</span>}
                                </li>
                            ))}
                        </ol>
                    </section>

                    <section aria-labelledby="in-ctx" className="flex flex-col gap-2">
                        <h3 id="in-ctx" className={h3}>{t("hist.section.context")}</h3>
                        <ul className={list}>
                            {detail.steps.map((s) => (
                                <li key={s.id} className="px-3 py-2 text-13" data-testid="inspector-pack">
                                    <span dir="ltr" className="font-medium text-ink-1">{s.key}</span>{" "}
                                    <span className="text-ink-3">{t("hist.attempt", { n: s.attempt })}</span>
                                    {s.context_pack === null ? (
                                        <p className="text-12 text-ink-3">{t("hist.step.noPack")}</p>
                                    ) : s.context_pack.included_refs.length === 0 ? (
                                        <p className="text-12 text-ink-3">{t("hist.pack.none")}</p>
                                    ) : (
                                        <>
                                            <p className="text-12 text-ink-3">{t("hist.pack.refs", { n: formatNumber(s.context_pack.included_refs.length), tokens: formatNumber(s.context_pack.token_estimate) })}</p>
                                            <ul className="mt-1 flex flex-wrap gap-1.5">
                                                {s.context_pack.included_refs.map((r) => (
                                                    <li key={`${r.kind}:${r.id}`}><code dir="ltr" className="rounded-chip border border-line bg-canvas px-1.5 py-0.5 text-12 text-ink-2">{r.kind}:{r.id.slice(0, 8)}</code></li>
                                                ))}
                                            </ul>
                                        </>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </section>

                    <section aria-labelledby="in-tools" className="flex flex-col gap-2">
                        <h3 id="in-tools" className={h3}>{t("hist.section.tools")}</h3>
                        {detail.tool_executions.length === 0 ? (
                            <p className="text-13 text-ink-3">{t("hist.tools.empty")}</p>
                        ) : (
                            <ul className={list}>
                                {detail.tool_executions.map((x) => (
                                    <li key={x.seq} className="flex flex-wrap items-baseline gap-2 px-3 py-2 text-13" data-testid="inspector-tool">
                                        <code dir="ltr" className="text-ink-1">{x.tool ?? "?"}</code>
                                        <span className={x.denied || x.ok === false ? "text-danger" : "text-ink-2"}>
                                            {x.denied ? t("hist.tools.denied") : x.ok === null ? t("hist.tools.unknown") : x.ok ? t("hist.tools.ok") : t("hist.tools.failed")}
                                        </span>
                                        {x.reason && <code dir="ltr" className="text-12 text-ink-3">{x.reason}</code>}
                                        {x.duration_ms !== null && <span className="text-12 text-ink-3" dir="ltr">{x.duration_ms} ms</span>}
                                        {stepLabel(x.step_id) && <span className="text-12 text-ink-3" dir="ltr">{stepLabel(x.step_id)}</span>}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>

                    <section aria-labelledby="in-events" className="flex flex-col gap-2">
                        <h3 id="in-events" className={h3}>{t("hist.section.events")}</h3>
                        {detail.events.length === 0 ? (
                            <p className="text-13 text-ink-3">{t("hist.events.empty")}</p>
                        ) : (
                            <ol className={list}>
                                {detail.events.map((e) => (
                                    <li key={e.seq} className="flex flex-col gap-0.5 px-3 py-2 text-13" data-testid="inspector-event">
                                        <span className="flex flex-wrap items-baseline gap-2">
                                            <code dir="ltr" className="text-ink-1">{e.type}</code>
                                            <span className="text-12 text-ink-3">{e.occurred_at ? formatDateTime(e.occurred_at) : ""}</span>
                                        </span>
                                        <span className="bidi-plain text-12 text-ink-2">{e.summary}</span>
                                    </li>
                                ))}
                            </ol>
                        )}
                        {detail.events_truncated && <p className="text-12 text-ink-3">{t("hist.events.truncated")}</p>}
                    </section>

                    <section aria-labelledby="in-costs" className="flex flex-col gap-2">
                        <h3 id="in-costs" className={h3}>{t("hist.section.costs")}</h3>
                        {detail.costs === null ? (
                            <p className="text-13 text-ink-3">{t("hist.costs.noAccess")}</p>
                        ) : detail.costs.entries.length === 0 ? (
                            <p className="text-13 text-ink-3">{t("hist.costs.empty")}</p>
                        ) : (
                            <>
                                <p className="text-13 text-ink-1" data-testid="inspector-cost-total">{t("hist.costs.total")}: <span aria-hidden="true">≈ </span>{formatUsd(detail.costs.total_usd)}</p>
                                <ul className={list}>
                                    {detail.costs.entries.map((c, i) => (
                                        <li key={i} className="flex flex-wrap justify-between gap-2 px-3 py-2 text-13">
                                            <span dir="ltr" className="text-ink-2">{c.model ?? "–"} · {c.operation ?? "–"}</span>
                                            <span className="tabular-nums text-ink-1">{formatUsd(c.usd_estimate)}</span>
                                        </li>
                                    ))}
                                </ul>
                                <p className="text-12 text-ink-3">{t("hist.costs.estimate")}</p>
                            </>
                        )}
                    </section>

                    <section aria-labelledby="in-consult" className="flex flex-col gap-2">
                        <h3 id="in-consult" className={h3}>{t("hist.section.consultations")}</h3>
                        {detail.consultations.length === 0 ? (
                            <p className="text-13 text-ink-3">{t("hist.consult.empty")}</p>
                        ) : (
                            <ul className={list}>
                                {detail.consultations.map((c) => (
                                    <li key={c.id} className="flex flex-col gap-1 px-3 py-2 text-13" data-testid="inspector-consultation">
                                        <span className="text-12 text-ink-3">{t("hist.consult.arrow", { from: role(c.from_role), to: role(c.to_role) })} · {c.status}</span>
                                        <span className="bidi-plain text-ink-1">{c.question}</span>
                                        <span className="bidi-plain text-ink-2">{c.answer ?? t("hist.consult.noAnswer")}</span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                </>
            )}
        </aside>
    );
}
