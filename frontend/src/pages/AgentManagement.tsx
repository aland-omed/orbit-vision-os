import { useEffect, useMemo, useState } from "react";
import { fetchRoleList } from "../api/endpoints";
import { ApiError } from "../api/http";
import type { RolesList } from "../api/schemas";
import { useAuth } from "../auth/auth";
import { useI18n } from "../i18n/i18n";
import { lineDiff } from "../state/lineDiff";
import { EmptyState } from "../ui/primitives";

type RoleEntry = RolesList["roles"][number];
const field = "rounded-chip border border-line-strong bg-canvas px-2 py-1.5 text-13 text-ink-1";

/** Agent Management (p2.history): roles, prompt versions, step budgets and a prompt version diff. */
export function AgentManagement() {
    const { t, tMaybe } = useI18n();
    const { can } = useAuth();
    const allowed = can("view-office");
    const [data, setData] = useState<RolesList | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [key, setKey] = useState<string | null>(null);

    useEffect(() => {
        if (!allowed) return;
        let cancelled = false;
        fetchRoleList()
            .then((d) => {
                if (cancelled) return;
                setData(d);
                setKey((k) => k ?? d.roles[0]?.key ?? null);
            })
            .catch((err: unknown) => {
                if (!cancelled) setError(err instanceof ApiError ? err.message : String(err));
            });
        return () => {
            cancelled = true;
        };
    }, [allowed]);

    const role = data?.roles.find((r) => r.key === key) ?? null;

    return (
        <main id="main" className="min-h-0 flex-1 overflow-y-auto" data-testid="module-agents">
            <div className="mx-auto flex max-w-7xl flex-col gap-6 px-8 py-10">
                <header className="flex flex-col gap-2">
                    <p className="text-12 font-medium text-ink-3">{t("nav.group.work")}</p>
                    <h1 className="text-32 font-semibold tracking-[-0.015em] text-ink-1">{t("agt.title")}</h1>
                    <p className="text-13 text-ink-2">{t("page.agents.about")}</p>
                </header>
                {!allowed ? (
                    <EmptyState icon="lock" title={t("agt.noAccess")} />
                ) : error ? (
                    <EmptyState icon="system" title={t("agt.loadFailed")} tone="danger"><p className="bidi-plain">{error}</p></EmptyState>
                ) : !data ? (
                    <p className="text-13 text-ink-3" role="status">{t("common.loading")}</p>
                ) : data.roles.length === 0 ? (
                    <EmptyState icon="dot" title={t("agt.empty")} />
                ) : (
                    <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,3fr)]">
                        <nav aria-label={t("agt.roles")}>
                            <ul className="flex flex-col gap-1">
                                {data.roles.map((r) => (
                                    <li key={r.key}>
                                        <button type="button" data-testid="role-item" aria-current={r.key === key ? "true" : undefined} onClick={() => setKey(r.key)}
                                            className={`w-full rounded-chip border px-3 py-2 text-start text-13 ${r.key === key ? "border-line-strong bg-raised text-ink-1" : "border-transparent text-ink-2 hover:bg-raised"}`}>
                                            {tMaybe(`role.${r.key}`, r.name)}
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        </nav>
                        {role && <RoleDetail key={role.key} role={role} />}
                    </div>
                )}
            </div>
        </main>
    );
}

function RoleDetail({ role }: { role: RoleEntry }) {
    const { t, tMaybe, formatDateTime, formatUsd } = useI18n();
    const versions = role.versions;
    // Default: the previous version against the newest. The parent keys this component by role.
    const [pickedFrom, setFromV] = useState<number | null>(null);
    const [pickedTo, setToV] = useState<number | null>(null);
    const fromV = pickedFrom ?? versions[1]?.version ?? null;
    const toV = pickedTo ?? versions[0]?.version ?? null;
    const older = versions.find((v) => v.version === fromV);
    const newer = versions.find((v) => v.version === toV);
    const diff = useMemo(() => (older && newer && older.version !== newer.version ? lineDiff(older.system_prompt, newer.system_prompt) : null), [older, newer]);
    const added = diff?.filter((l) => l.kind === "added").length ?? 0;
    const removed = diff?.filter((l) => l.kind === "removed").length ?? 0;
    const active = versions.find((v) => v.status === "active");
    const h2 = "text-16 font-semibold text-ink-1";

    return (
        <article className="flex min-w-0 flex-col gap-6" aria-label={tMaybe(`role.${role.key}`, role.name)} data-testid="role-detail">
            <header className="flex flex-col gap-1">
                <h2 className="text-24 font-semibold text-ink-1">{tMaybe(`role.${role.key}`, role.name)}</h2>
                <p className="text-13 text-ink-2">{role.department} · {t("agt.kind")}: <span dir="ltr">{role.kind}</span> · {t("agt.model")}: <span dir="ltr">{role.default_model ?? "–"}</span> · {t("agt.effort")}: <span dir="ltr">{role.default_effort ?? "–"}</span></p>
                <p className="text-13 text-ink-1" data-testid="active-prompt">{active ? t("agt.activeVersion", { label: active.label }) : t("agt.noActive")}</p>
            </header>

            <section aria-labelledby="ag-versions" className="flex flex-col gap-2">
                <h3 id="ag-versions" className={h2}>{t("agt.versions")}</h3>
                {versions.length === 0 ? (
                    <p className="text-13 text-ink-3">{t("agt.versionsNone")}</p>
                ) : (
                    <ul className="flex flex-col divide-y divide-line rounded-card border border-line bg-surface">
                        {versions.map((v) => (
                            <li key={v.version} className="flex flex-col gap-1 px-4 py-3 text-13" data-testid="prompt-version">
                                <span className="flex flex-wrap items-baseline gap-2">
                                    <code dir="ltr" className="font-medium text-ink-1">{v.label}</code>
                                    <span className={v.status === "active" ? "text-accent" : "text-ink-3"}>{t(v.status === "active" ? "agt.status.active" : "agt.status.retired")}</span>
                                    <span className="text-12 text-ink-3">{t("agt.activated", { time: formatDateTime(v.activated_at) })}{v.retired_at && ` · ${t("agt.retired", { time: formatDateTime(v.retired_at) })}`}</span>
                                </span>
                                <span className="text-12 text-ink-3">
                                    {t("agt.tools", { n: v.tools.length })} · {v.subagents.length === 0 ? t("agt.subagentsNone") : t("agt.subagents", { list: v.subagents.map((s) => s.key).join(", ") })}
                                </span>
                                <details>
                                    <summary className="w-fit cursor-pointer text-12 text-ink-2 hover:text-ink-1">{t("agt.prompt")}</summary>
                                    <pre dir="auto" className="mt-2 max-h-80 overflow-auto whitespace-pre-wrap rounded-chip bg-canvas p-3 text-12 text-ink-2">{v.system_prompt}</pre>
                                </details>
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            <section aria-labelledby="ag-diff" className="flex flex-col gap-2" data-testid="prompt-diff">
                <h3 id="ag-diff" className={h2}>{t("agt.diff.title")}</h3>
                {versions.length < 2 ? (
                    <p className="text-13 text-ink-3">{t("agt.diff.needTwo")}</p>
                ) : (
                    <>
                        <div className="flex flex-wrap gap-3">
                            <label className="flex flex-col gap-1 text-12 text-ink-3">{t("agt.diff.from")}
                                <select className={field} value={fromV ?? ""} onChange={(e) => setFromV(Number(e.target.value))}>
                                    {versions.map((v) => <option key={v.version} value={v.version}>{v.label}</option>)}
                                </select>
                            </label>
                            <label className="flex flex-col gap-1 text-12 text-ink-3">{t("agt.diff.to")}
                                <select className={field} value={toV ?? ""} onChange={(e) => setToV(Number(e.target.value))}>
                                    {versions.map((v) => <option key={v.version} value={v.version}>{v.label}</option>)}
                                </select>
                            </label>
                        </div>
                        {diff === null ? (
                            <p className="text-13 text-ink-3">{t("agt.diff.same")}</p>
                        ) : added + removed === 0 ? (
                            <p className="text-13 text-ink-2">{t("agt.diff.identical")}</p>
                        ) : (
                            <>
                                <p className="text-13 text-ink-2" data-testid="diff-summary">{t("agt.diff.summary", { added, removed })}</p>
                                <pre dir="auto" className="max-h-96 overflow-auto rounded-card border border-line bg-canvas p-0 text-12" aria-label={t("agt.diff.title")}>
                                    {diff.map((l, i) => (
                                        <span key={i} data-diff={l.kind} className={`block whitespace-pre-wrap px-3 py-px ${l.kind === "added" ? "bg-accent/10 text-ink-1" : l.kind === "removed" ? "bg-danger/10 text-ink-1" : "text-ink-3"}`}>
                                            <span aria-hidden="true">{l.kind === "added" ? "+ " : l.kind === "removed" ? "− " : "  "}</span>
                                            <span className="sr-only">{l.kind === "added" ? t("agt.diff.added") : l.kind === "removed" ? t("agt.diff.removed") : t("agt.diff.same.line")}: </span>
                                            {l.text}
                                        </span>
                                    ))}
                                </pre>
                            </>
                        )}
                    </>
                )}
            </section>

            <section aria-labelledby="ag-budgets" className="flex flex-col gap-2">
                <h3 id="ag-budgets" className={h2}>{t("agt.budgets")}</h3>
                <p className="text-12 text-ink-3">{t("agt.budgetsNote")}</p>
                {role.budgets.length === 0 ? (
                    <p className="text-13 text-ink-3">{t("agt.budgetsNone")}</p>
                ) : (
                    <div className="overflow-x-auto rounded-card border border-line bg-surface">
                        <table className="w-full text-13">
                            <thead>
                                <tr className="border-b border-line text-12 text-ink-3">
                                    {(["step", "turns", "budget", "images"] as const).map((c) => <th key={c} scope="col" className="px-3 py-2 text-start font-medium">{t(`agt.col.${c}`)}</th>)}
                                </tr>
                            </thead>
                            <tbody>
                                {role.budgets.map((b) => (
                                    <tr key={`${b.definition_key}:${b.step_key}`} className="border-b border-line last:border-0" data-testid="budget-row">
                                        <td className="px-3 py-2" dir="ltr">{b.definition_key} / {b.step_key}</td>
                                        <td className="px-3 py-2 tabular-nums">{b.max_turns ?? "–"}</td>
                                        <td className="px-3 py-2 tabular-nums">{b.max_budget_usd === null ? "–" : formatUsd(b.max_budget_usd)}</td>
                                        <td className="px-3 py-2 tabular-nums">{b.image_budget_usd === null ? "–" : formatUsd(b.image_budget_usd)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </section>
        </article>
    );
}
