import { useState } from "react";
import { type AnalyticsData, fetchAnalytics } from "../api/phase6";
import { useI18n } from "../i18n/i18n";
import { EmptyState } from "../ui/primitives";
import { controlClass, Notice, Phase6Page, SourceBadge } from "./phase6Shared";
import { useLoad } from "./templateStudioShared";

/**
 * Analytics (p6.metrics). Stored insight rows, client baselines and anomalies flagged by code, each row labelled with
 * its source. Rows that are recorded sample responses are marked and announced in a banner: they are not performance.
 */
export function AnalyticsPage() {
    return (
        <Phase6Page pageId="analytics">
            {(clientId) => <AnalyticsBody clientId={clientId} />}
        </Phase6Page>
    );
}

const PLATFORMS = ["instagram", "facebook_page"] as const;

function AnalyticsBody({ clientId }: { clientId: string }) {
    const { t, tMaybe, formatNumber } = useI18n();
    const [platform, setPlatform] = useState("");
    const [format, setFormat] = useState("");
    const [metric, setMetric] = useState("");
    const load = useLoad<AnalyticsData>(
        () =>
            fetchAnalytics(clientId, {
                ...(platform ? { platform } : {}),
                ...(format ? { format } : {}),
                ...(metric ? { metric } : {}),
            }),
        `${clientId}|${platform}|${format}|${metric}`,
    );

    const data = load.data;
    const formats = [
        ...new Set(
            (data?.series ?? [])
                .map((s) => s.format)
                .concat((data?.baselines ?? []).map((b) => b.format)),
        ),
    ].sort();
    const metrics = [
        ...new Set(
            (data?.series ?? [])
                .map((s) => s.metric)
                .concat((data?.baselines ?? []).map((b) => b.metric)),
        ),
    ].sort();

    return (
        <div className="flex flex-col gap-6">
            <div className="flex flex-wrap gap-4">
                <Filter
                    label={t("p6.an.platform")}
                    value={platform}
                    onChange={setPlatform}
                    options={[...PLATFORMS]}
                    testId="an-platform"
                />
                <Filter
                    label={t("p6.an.format")}
                    value={format}
                    onChange={setFormat}
                    options={formats}
                    testId="an-format"
                />
                <Filter
                    label={t("p6.an.metric")}
                    value={metric}
                    onChange={setMetric}
                    options={metrics}
                    testId="an-metric"
                />
            </div>
            {load.error ? (
                <EmptyState
                    icon="system"
                    title={t("p6.loadFailed")}
                    tone="danger"
                >
                    <p className="bidi-plain">{load.error}</p>
                </EmptyState>
            ) : !data ? (
                <p className="text-13 text-ink-3" role="status">
                    {t("common.loading")}
                </p>
            ) : (
                <>
                    {(data.sources["recorded_fixture"] ?? 0) > 0 && (
                        <Notice testId="an-fixture-banner">
                            {t("p6.an.fixtureBanner")}
                        </Notice>
                    )}
                    <p className="text-12 text-ink-3" data-testid="an-sources">
                        {t("p6.an.sources", {
                            live: formatNumber(data.sources["live"] ?? 0),
                            fixture: formatNumber(
                                data.sources["recorded_fixture"] ?? 0,
                            ),
                        })}
                    </p>
                    <section
                        aria-labelledby="an-series-h"
                        className="flex flex-col gap-3"
                        data-testid="an-series"
                    >
                        <h2
                            id="an-series-h"
                            className="text-16 font-semibold text-ink-1"
                        >
                            {t("p6.an.series")}
                        </h2>
                        {data.series.length === 0 ? (
                            <p
                                className="text-13 text-ink-3"
                                data-testid="an-empty"
                            >
                                {t("p6.an.empty")}
                            </p>
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="w-full text-start text-13">
                                    <thead>
                                        <tr className="text-12 text-ink-3">
                                            <th className="py-1 pe-3 text-start font-medium">
                                                {t("p6.an.platform")}
                                            </th>
                                            <th className="py-1 pe-3 text-start font-medium">
                                                {t("p6.an.format")}
                                            </th>
                                            <th className="py-1 pe-3 text-start font-medium">
                                                {t("p6.an.metric")}
                                            </th>
                                            <th className="py-1 pe-3 text-start font-medium">
                                                {t("p6.an.window")}
                                            </th>
                                            <th className="py-1 pe-3 text-start font-medium">
                                                {t("p6.an.value")}
                                            </th>
                                            <th className="py-1 text-start font-medium">
                                                {t("p6.an.source")}
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {data.series.map((s, i) => (
                                            <tr
                                                key={`${s.publication_id}|${s.window}|${s.metric}|${i}`}
                                                className="border-t border-line"
                                                data-testid="an-row"
                                                data-source={s.source}
                                            >
                                                <td className="py-1.5 pe-3">
                                                    <bdi>{s.platform}</bdi>
                                                </td>
                                                <td className="py-1.5 pe-3">
                                                    <bdi>{s.format}</bdi>
                                                </td>
                                                <td className="py-1.5 pe-3">
                                                    <bdi>{s.metric}</bdi>
                                                </td>
                                                <td className="py-1.5 pe-3">
                                                    <bdi>{s.window}</bdi>
                                                </td>
                                                <td className="py-1.5 pe-3 tabular-nums">
                                                    {formatNumber(s.value)}
                                                </td>
                                                <td className="py-1.5">
                                                    <SourceBadge
                                                        source={s.source}
                                                    />
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </section>
                    <section
                        aria-labelledby="an-baselines-h"
                        className="flex flex-col gap-2"
                        data-testid="an-baselines"
                    >
                        <h2
                            id="an-baselines-h"
                            className="text-16 font-semibold text-ink-1"
                        >
                            {t("p6.an.baselines")}
                        </h2>
                        <ul className="flex flex-col gap-1.5">
                            {data.baselines.map((b) => (
                                <li
                                    key={`${b.platform}|${b.format}|${b.metric}|${b.window}|${b.source}`}
                                    className="flex flex-wrap items-center gap-2 text-13 text-ink-2"
                                    data-testid="an-baseline"
                                >
                                    <span>
                                        {t("p6.an.baseline", {
                                            metric: b.metric,
                                            platform: b.platform,
                                            format: b.format,
                                            mean: formatNumber(
                                                Math.round(b.mean * 100) / 100,
                                            ),
                                            n: formatNumber(b.sample_size),
                                        })}
                                    </span>
                                    <span className="text-12 text-ink-3">
                                        {b.reliable
                                            ? t("p6.an.reliable")
                                            : t("p6.an.notReliable")}
                                    </span>
                                    <SourceBadge source={b.source} />
                                </li>
                            ))}
                        </ul>
                    </section>
                    <section
                        aria-labelledby="an-anomalies-h"
                        className="flex flex-col gap-2"
                        data-testid="an-anomalies"
                    >
                        <h2
                            id="an-anomalies-h"
                            className="text-16 font-semibold text-ink-1"
                        >
                            {t("p6.an.anomalies")}
                        </h2>
                        {data.anomalies.length === 0 ? (
                            <p className="text-13 text-ink-3">
                                {t("p6.an.noAnomalies")}
                            </p>
                        ) : (
                            <ul className="flex flex-col gap-1.5">
                                {data.anomalies.map((a, i) => (
                                    <li
                                        key={`${a.publication_id}|${a.metric}|${a.window}|${i}`}
                                        className="flex flex-wrap items-center gap-2 text-13 text-ink-2"
                                    >
                                        <span>
                                            {t("p6.an.anomaly", {
                                                metric: a.metric,
                                                window: a.window,
                                                direction: tMaybe(
                                                    `p6.an.dir.${a.direction}`,
                                                    a.direction,
                                                ),
                                                value: formatNumber(a.value),
                                                z: formatNumber(
                                                    Math.round(
                                                        a.z_score * 100,
                                                    ) / 100,
                                                ),
                                                n: formatNumber(a.sample_size),
                                            })}
                                        </span>
                                        <SourceBadge source={a.source} />
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                </>
            )}
        </div>
    );
}

function Filter({
    label,
    value,
    onChange,
    options,
    testId,
}: {
    label: string;
    value: string;
    onChange: (v: string) => void;
    options: string[];
    testId: string;
}) {
    const { t } = useI18n();
    return (
        <label className="flex flex-col gap-1 text-12 text-ink-3">
            {label}
            <select
                className={controlClass}
                value={value}
                onChange={(e) => onChange(e.target.value)}
                data-testid={testId}
            >
                <option value="">{t("p6.an.all")}</option>
                {options.map((o) => (
                    <option key={o} value={o}>
                        {o}
                    </option>
                ))}
            </select>
        </label>
    );
}
