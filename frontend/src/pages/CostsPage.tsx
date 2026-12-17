import { useEffect, useState } from "react";
import { fetchCosts } from "../api/endpoints";
import { ApiError } from "../api/http";
import type { Costs } from "../api/schemas";
import { fetchReconciliations } from "../api/intelligence";
import { useAuth } from "../auth/auth";
import { useI18n } from "../i18n/i18n";
import { useClients } from "../state/clients";
import { useLoad } from "../ui/intel";
import { EmptyState } from "../ui/primitives";

/** The cost ledger (`GET /api/v1/costs`, p0.cost_ledger). Every amount is labeled an estimate. */
export function CostsPage() {
    const { t, formatUsd, formatNumber, formatDateTime } = useI18n();
    const { can } = useAuth();
    const { nameOf } = useClients();
    const [data, setData] = useState<Costs | null>(null);
    const [error, setError] = useState<string | null>(null);
    const allowed = can("view-costs");

    useEffect(() => {
        if (!allowed) return;
        let cancelled = false;
        fetchCosts(200)
            .then((d) => {
                if (!cancelled) setData(d);
            })
            .catch((err: unknown) => {
                if (!cancelled)
                    setError(
                        err instanceof ApiError ? err.message : String(err),
                    );
            });
        return () => {
            cancelled = true;
        };
    }, [allowed]);

    const tokens = (n: number | null) => (n === null ? "–" : formatNumber(n));

    return (
        <main
            id="main"
            className="min-h-0 flex-1 overflow-y-auto"
            data-testid="module-costs"
        >
            <div className="mx-auto flex max-w-6xl flex-col gap-6 px-8 py-10">
                <header className="flex flex-col gap-2">
                    <p className="text-12 font-medium text-ink-3">
                        {t("nav.group.system")}
                    </p>
                    <h1 className="text-32 font-semibold tracking-[-0.015em] text-ink-1">
                        {t("costs.title")}
                    </h1>
                    <p className="text-13 text-ink-2">
                        {t("costs.estimateNote")}
                    </p>
                </header>

                {!allowed ? (
                    <EmptyState icon="lock" title={t("costs.noAccess")} />
                ) : error ? (
                    <EmptyState
                        icon="system"
                        title={t("costs.loadFailed")}
                        tone="danger"
                    >
                        <p className="bidi-plain">{error}</p>
                    </EmptyState>
                ) : !data ? (
                    <p className="text-13 text-ink-3" role="status">
                        {t("common.loading")}
                    </p>
                ) : (
                    <>
                        <section
                            className="grid gap-px overflow-hidden rounded-card border border-line bg-line sm:grid-cols-3"
                            aria-label={t("costs.total")}
                        >
                            <div className="bg-surface p-5">
                                <p className="text-12 text-ink-3">
                                    {t("costs.total")}
                                </p>
                                <p className="mt-2 text-24 font-semibold text-ink-1 tabular-nums">
                                    <span
                                        className="text-ink-3"
                                        aria-hidden="true"
                                    >
                                        ≈{" "}
                                    </span>
                                    {formatUsd(data.totals.usd_estimate)}
                                </p>
                            </div>
                            <div className="bg-surface p-5">
                                <p className="text-12 text-ink-3">
                                    {t("costs.byProvider")}
                                </p>
                                <dl className="mt-2 flex flex-col gap-1 text-13">
                                    {Object.keys(data.totals.by_provider).length === 0 && <dd className="text-ink-3">–</dd>}
                                    {Object.entries(
                                        data.totals.by_provider,
                                    ).map(([provider, usd]) => (
                                        <div
                                            key={provider}
                                            className="flex justify-between gap-3"
                                        >
                                            <dt
                                                className="text-ink-2"
                                                dir="ltr"
                                            >
                                                {provider}
                                            </dt>
                                            <dd className="text-ink-1 tabular-nums">
                                                {formatUsd(usd)}
                                            </dd>
                                        </div>
                                    ))}
                                </dl>
                            </div>
                            <div className="bg-surface p-5">
                                <p className="text-12 text-ink-3">
                                    {t("costs.byClient")}
                                </p>
                                <dl className="mt-2 flex flex-col gap-1 text-13">
                                    {Object.keys(data.totals.by_client).length === 0 && <dd className="text-ink-3">–</dd>}
                                    {Object.entries(data.totals.by_client).map(
                                        ([client, usd]) => (
                                            <div
                                                key={client}
                                                className="flex justify-between gap-3"
                                            >
                                                <dt className="bidi-plain truncate text-ink-2">
                                                    {client === "agency"
                                                        ? t("costs.agency")
                                                        : (nameOf(client) ??
                                                          client.slice(0, 8))}
                                                </dt>
                                                <dd className="text-ink-1 tabular-nums">
                                                    {formatUsd(usd)}
                                                </dd>
                                            </div>
                                        ),
                                    )}
                                </dl>
                            </div>
                        </section>

                        <section
                            aria-labelledby="cost-entries"
                            className="overflow-hidden rounded-card border border-line bg-surface"
                        >
                            <h2
                                id="cost-entries"
                                className="border-b border-line px-5 py-3 text-13 font-semibold text-ink-1"
                            >
                                {t("costs.entries")}
                            </h2>
                            <div className="overflow-x-auto">
                                <table className="w-full text-13 tabular-nums">
                                    <thead>
                                        <tr className="border-b border-line text-12 text-ink-3">
                                            {(
                                                [
                                                    "costs.col.time",
                                                    "costs.col.provider",
                                                    "costs.col.model",
                                                    "costs.col.operation",
                                                    "costs.col.tokens",
                                                    "costs.col.images",
                                                    "costs.col.usd",
                                                ] as const
                                            ).map((k, i) => (
                                                <th
                                                    key={k}
                                                    scope="col"
                                                    className={`px-5 py-2 font-medium ${i >= 4 ? "text-end" : "text-start"}`}
                                                >
                                                    {t(k)}
                                                </th>
                                            ))}
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {data.entries.length === 0 && (
                                            // The ledger frame stays: an empty ledger is still the ledger.
                                            <tr data-testid="costs-empty">
                                                <td colSpan={7} className="px-5 py-8 text-center text-13 text-ink-3">
                                                    {t("costs.emptyRow")}
                                                </td>
                                            </tr>
                                        )}
                                        {data.entries.map((e) => (
                                            <tr
                                                key={String(e.id)}
                                                className="border-b border-line last:border-b-0 hover:bg-raised"
                                            >
                                                <td className="px-5 py-2 text-ink-2">
                                                    {formatDateTime(
                                                        e.occurred_at,
                                                    )}
                                                </td>
                                                <td
                                                    className="px-5 py-2 text-ink-1"
                                                    dir="ltr"
                                                    style={{
                                                        textAlign: "start",
                                                    }}
                                                >
                                                    {e.provider}
                                                </td>
                                                <td
                                                    className="px-5 py-2 text-ink-2"
                                                    dir="ltr"
                                                    style={{
                                                        textAlign: "start",
                                                    }}
                                                >
                                                    {e.model ?? "–"}
                                                </td>
                                                <td
                                                    className="px-5 py-2 text-ink-2"
                                                    dir="ltr"
                                                    style={{
                                                        textAlign: "start",
                                                    }}
                                                >
                                                    {e.operation ?? "–"}
                                                </td>
                                                <td className="px-5 py-2 text-end text-ink-2">
                                                    {tokens(e.input_tokens)} /{" "}
                                                    {tokens(e.output_tokens)}
                                                </td>
                                                <td className="px-5 py-2 text-end text-ink-2">
                                                    {tokens(e.images)}
                                                </td>
                                                <td className="px-5 py-2 text-end text-ink-1">
                                                    {formatUsd(e.usd_estimate)}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                            {data.has_more && (
                                <p className="border-t border-line px-5 py-2.5 text-12 text-ink-3">
                                    {t("costs.more", {
                                        count: data.entries.length,
                                    })}
                                </p>
                            )}
                        </section>
                    </>
                )}
                {allowed && <ReconciliationSection />}
            </div>
        </main>
    );
}

/** Weekly comparison with the vendors' own usage reports (p7.cost_opt): never shows a match that was not measured. */
function ReconciliationSection() {
    const { t, formatUsd, formatDateTime } = useI18n();
    const rows = useLoad(fetchReconciliations, "reconciliations");
    return (
        <section className="flex flex-col gap-3" aria-label={t("costs.recon.title")} data-testid="cost-reconciliation">
            <h2 className="text-16 font-semibold text-ink-1">{t("costs.recon.title")}</h2>
            <p className="max-w-[70ch] text-13 text-ink-2">{t("costs.recon.note")}</p>
            {rows.error ? (
                <EmptyState icon="system" title={t("costs.recon.loadFailed")} tone="danger">
                    <p className="bidi-plain">{rows.error}</p>
                </EmptyState>
            ) : !rows.data ? (
                <p className="text-13 text-ink-3" role="status">
                    {t("common.loading")}
                </p>
            ) : rows.data.reconciliations.length === 0 ? (
                <div data-testid="reconciliation-empty">
                    <EmptyState icon="gauge" title={t("costs.recon.empty.title")}>
                        {t("costs.recon.empty.body")}
                    </EmptyState>
                </div>
            ) : (
                <div className="overflow-x-auto rounded-card border border-line">
                    <table className="w-full text-start text-13">
                        <thead className="bg-surface text-12 text-ink-3">
                            <tr>
                                <th className="px-5 py-2 text-start font-medium">{t("costs.recon.provider")}</th>
                                <th className="px-5 py-2 text-start font-medium">{t("costs.recon.period")}</th>
                                <th className="px-5 py-2 text-end font-medium">{t("costs.recon.estimate")}</th>
                                <th className="px-5 py-2 text-end font-medium">{t("costs.recon.reported")}</th>
                                <th className="px-5 py-2 text-end font-medium">{t("costs.recon.drift")}</th>
                                <th className="px-5 py-2 text-start font-medium">{t("costs.recon.statusCol")}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.data.reconciliations.map((r) => (
                                <tr key={`${r.provider}:${r.period_start}`} className="border-t border-line" data-testid="reconciliation-row" data-status={r.status}>
                                    <td className="px-5 py-2 text-ink-1">{r.provider}</td>
                                    <td className="px-5 py-2 text-ink-2">
                                        {formatDateTime(r.period_start).split(",")[0]} – {formatDateTime(r.period_end).split(",")[0]}
                                    </td>
                                    <td className="px-5 py-2 text-end text-ink-1">{formatUsd(r.usd_estimate)}</td>
                                    <td className="px-5 py-2 text-end text-ink-1">{r.usd_reported === null ? "–" : formatUsd(r.usd_reported)}</td>
                                    <td className="px-5 py-2 text-end text-ink-1">{r.drift_usd === null ? "–" : formatUsd(r.drift_usd)}</td>
                                    <td className={`px-5 py-2 ${r.status === "reconciled" ? "text-ok" : r.status === "drift" || r.status === "failed" ? "text-danger" : "text-signal"}`}>
                                        {t(`costs.recon.status.${r.status}`)}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}
