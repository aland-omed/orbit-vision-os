import { useState } from "react";
import {
    buildReport,
    exportReportPack,
    fetchReport,
    fetchReports,
    type ReportRow,
    submitReport,
} from "../api/phase6";
import { useI18n } from "../i18n/i18n";
import { EmptyState } from "../ui/primitives";
import {
    ApprovalButtons,
    buttonClass,
    ConfirmAction,
    controlClass,
    errorText,
    Notice,
    Phase6Page,
} from "./phase6Shared";
import { useLoad } from "./templateStudioShared";

const thisMonth = () => {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}`;
};

const pretty = (key: string) =>
    key.replace(/_/g, " ").replace(/^./, (c) => c.toUpperCase());

/**
 * Reports (p6.reports). Monthly reports built by code from stored data. A report is a draft until the owner submits it,
 * then waits for an approval; only an approved report can be exported as a client pack, and nothing is sent to the
 * client. The narrative is labelled as written by code; sample data and test-mode posts are called out in the notes.
 */
export function ReportsPage() {
    return (
        <Phase6Page pageId="reports">
            {(clientId, canDecide) => (
                <ReportsBody clientId={clientId} canDecide={canDecide} />
            )}
        </Phase6Page>
    );
}

function ReportsBody({
    clientId,
    canDecide,
}: {
    clientId: string;
    canDecide: boolean;
}) {
    const { t } = useI18n();
    const [reload, setReload] = useState(0);
    const [month, setMonth] = useState(thisMonth());
    const [selected, setSelected] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);
    const [buildError, setBuildError] = useState<string | null>(null);
    const [building, setBuilding] = useState(false);
    const list = useLoad(() => fetchReports(clientId), clientId, reload);
    const detail = useLoad<ReportRow>(
        selected ? () => fetchReport(clientId, selected) : null,
        `${selected}`,
        reload,
    );

    const done = (message: string | undefined) => {
        setNotice(message ?? null);
        setReload((n) => n + 1);
    };
    const build = async () => {
        if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(month))
            return setBuildError(t("p6.rep.invalidMonth"));
        setBuilding(true);
        setBuildError(null);
        try {
            const report = await buildReport(clientId, month);
            setSelected(report.id);
            done(t("p6.rep.built", { month: report.month }));
        } catch (err) {
            setBuildError(errorText(err));
        } finally {
            setBuilding(false);
        }
    };

    return (
        <div className="flex flex-col gap-6">
            <div className="flex flex-wrap items-end gap-3">
                <label className="flex flex-col gap-1 text-12 text-ink-3">
                    {t("p6.rep.month")}
                    <input
                        type="month"
                        className={controlClass}
                        value={month}
                        onChange={(e) => setMonth(e.target.value)}
                        data-testid="rep-month"
                    />
                </label>
                <button
                    type="button"
                    className={buttonClass}
                    disabled={building}
                    onClick={() => void build()}
                    data-testid="rep-build"
                >
                    {building ? t("p6.working") : t("p6.rep.build")}
                </button>
            </div>
            {buildError && (
                <p className="bidi-plain text-13 text-danger" role="alert">
                    {buildError}
                </p>
            )}
            {notice && (
                <p
                    className="text-13 text-ink-1"
                    role="status"
                    data-testid="rep-notice"
                >
                    {notice}
                </p>
            )}
            <section
                aria-labelledby="rep-list-h"
                className="flex flex-col gap-3"
                data-testid="rep-list"
            >
                <h2
                    id="rep-list-h"
                    className="text-16 font-semibold text-ink-1"
                >
                    {t("p6.rep.list")}
                </h2>
                {list.error ? (
                    <EmptyState
                        icon="system"
                        title={t("p6.loadFailed")}
                        tone="danger"
                    >
                        <p className="bidi-plain">{list.error}</p>
                    </EmptyState>
                ) : !list.data ? (
                    <p className="text-13 text-ink-3" role="status">
                        {t("common.loading")}
                    </p>
                ) : list.data.length === 0 ? (
                    <p className="text-13 text-ink-3">{t("p6.rep.empty")}</p>
                ) : (
                    <ul className="flex flex-col gap-2">
                        {list.data.map((r) => (
                            <li
                                key={r.id}
                                className="flex flex-wrap items-center justify-between gap-2 rounded-card border border-line bg-surface px-4 py-3"
                                data-testid="rep-item"
                                data-status={r.status}
                            >
                                <span className="text-14 font-medium text-ink-1">
                                    <bdi>{r.month}</bdi> ·{" "}
                                    <StatusText status={r.status} />
                                </span>
                                <button
                                    type="button"
                                    className={buttonClass}
                                    onClick={() => setSelected(r.id)}
                                    aria-pressed={selected === r.id}
                                >
                                    {t("p6.rep.select")}
                                </button>
                            </li>
                        ))}
                    </ul>
                )}
            </section>
            {selected && detail.data && (
                <ReportDetail
                    clientId={clientId}
                    report={detail.data}
                    canDecide={canDecide}
                    onDone={done}
                />
            )}
            {selected && detail.error && (
                <p className="bidi-plain text-13 text-danger" role="alert">
                    {detail.error}
                </p>
            )}
        </div>
    );
}

function StatusText({ status }: { status: string }) {
    const { tMaybe } = useI18n();
    return <>{tMaybe(`p6.rep.status.${status}`, status)}</>;
}

function ReportDetail({
    clientId,
    report,
    canDecide,
    onDone,
}: {
    clientId: string;
    report: ReportRow;
    canDecide: boolean;
    onDone: (message: string | undefined) => void;
}) {
    const { t, tMaybe, formatNumber } = useI18n();
    const vars = { month: report.month };
    const sources = Object.entries(report.data_sources ?? {});
    const fixtureRows =
        (report.data_sources?.["metric_rows_fixture"] ?? 0) +
        (report.data_sources?.["ad_campaigns_fixture"] ?? 0);
    const testPosts = report.data_sources?.["test_mode_publications"] ?? 0;

    return (
        <section
            aria-labelledby="rep-detail-h"
            className="flex flex-col gap-4 rounded-card border border-line bg-surface p-5"
            data-testid="rep-detail"
            data-status={report.status}
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2
                    id="rep-detail-h"
                    className="text-16 font-semibold text-ink-1"
                >
                    <bdi>{report.month}</bdi> ·{" "}
                    <StatusText status={report.status} />
                </h2>
            </div>
            {(fixtureRows > 0 || testPosts > 0) && (
                <Notice testId="rep-data-banner">
                    {[
                        fixtureRows > 0
                            ? t("p6.source.recorded_fixture")
                            : null,
                        testPosts > 0 ? t("p6.status.test_recorded") : null,
                    ]
                        .filter(Boolean)
                        .join(" · ")}
                </Notice>
            )}
            <div className="flex flex-col gap-3">
                <h3 className="text-14 font-semibold text-ink-1">
                    {t("p6.rep.narrative")}
                </h3>
                {report.narrative?.source === "deterministic" && (
                    <p className="text-12 text-ink-3">
                        {t("p6.rep.deterministic")}
                    </p>
                )}
                {(report.narrative?.sections ?? []).map((s) => (
                    <div key={s.key} data-testid="rep-section">
                        <h4 className="text-13 font-medium text-ink-1">
                            {pretty(s.key)}
                        </h4>
                        <p className="bidi-plain text-13 text-ink-2">
                            {s.text}
                        </p>
                        <p className="text-12 text-ink-3">
                            {t("p6.rep.confidence", {
                                level: tMaybe(
                                    `p6.conf.${s.confidence}`,
                                    s.confidence,
                                ),
                            })}
                        </p>
                    </div>
                ))}
            </div>
            {(report.confidence_notes ?? []).length > 0 && (
                <div>
                    <h3 className="text-14 font-semibold text-ink-1">
                        {t("p6.rep.notes")}
                    </h3>
                    <ul
                        className="list-disc ps-5 text-13 text-ink-2"
                        data-testid="rep-notes"
                    >
                        {(report.confidence_notes ?? []).map((n) => (
                            <li key={n} className="bidi-plain">
                                {n}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            {sources.length > 0 && (
                <div>
                    <h3 className="text-14 font-semibold text-ink-1">
                        {t("p6.rep.sources")}
                    </h3>
                    <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-13">
                        {sources.map(([key, value]) => (
                            <div key={key} className="contents">
                                <dt className="text-ink-3">
                                    {tMaybe(`p6.rep.src.${key}`, key)}
                                </dt>
                                <dd className="tabular-nums text-ink-1">
                                    {formatNumber(value)}
                                </dd>
                            </div>
                        ))}
                    </dl>
                </div>
            )}
            <div className="flex flex-col gap-3" data-testid="rep-actions">
                {report.status === "draft" && (
                    <ConfirmAction
                        label={t("p6.rep.submit")}
                        title={t("p6.rep.submit.title")}
                        body={t("p6.rep.submit.body", vars)}
                        testId="rep-submit"
                        run={async (key) => {
                            await submitReport(clientId, report.id, key);
                            return t("p6.rep.submitted");
                        }}
                        onDone={onDone}
                    />
                )}
                {report.status === "pending_approval" && report.approval_id && (
                    <ApprovalButtons
                        approvalId={report.approval_id}
                        canDecide={canDecide}
                        approve={{
                            title: t("p6.rep.approve.title"),
                            body: t("p6.rep.approve.body", vars),
                        }}
                        reject={{
                            title: t("p6.rep.reject.title"),
                            body: t("p6.rep.reject.body", vars),
                        }}
                        onDone={onDone}
                        testId="rep-decide"
                    />
                )}
                {report.status === "approved" && canDecide && (
                    <ConfirmAction
                        label={t("p6.rep.pack")}
                        title={t("p6.rep.pack.title")}
                        body={t("p6.rep.pack.body", vars)}
                        testId="rep-pack"
                        run={async (key) => {
                            const r = await exportReportPack(
                                clientId,
                                report.id,
                                key,
                            );
                            return t("p6.rep.packDone", {
                                path: r.pack_path ?? "",
                            });
                        }}
                        onDone={onDone}
                    />
                )}
                {report.pack_path && (
                    <p
                        className="text-12 text-ink-3"
                        dir="ltr"
                        data-testid="rep-pack-path"
                    >
                        {report.pack_path}
                    </p>
                )}
            </div>
        </section>
    );
}
