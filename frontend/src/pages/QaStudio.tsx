import { useEffect, useState } from "react";
import { fetchQa, type QaCheckRow, type QaRun } from "../api/qa";
import { useI18n } from "../i18n/i18n";
import type { MessageKey } from "../i18n/en";
import { EmptyState } from "../ui/primitives";

// p3.qa: check results, review findings and revision history, from persisted rows only.

type FailItem = { message?: string; evidence?: { crop_png_base64?: string; expected_png_base64?: string } };

export function QaStudio() {
    const { t } = useI18n();
    const [runs, setRuns] = useState<QaRun[] | null>(null);
    const [error, setError] = useState(false);
    useEffect(() => {
        let active = true;
        fetchQa().then((d) => { if (active) setRuns(d.runs); }).catch(() => { if (active) setError(true); });
        return () => { active = false; };
    }, []);
    if (error) return <p role="alert" className="text-13 text-danger">{t("qa.error")}</p>;
    if (runs === null) return <p role="status" className="text-13 text-ink-3">{t("qa.loading")}</p>;
    if (runs.length === 0) return <EmptyState icon="dot" title={t("qa.empty")} />;
    return <div className="flex flex-col gap-8" data-testid="qa-studio"><p className="text-13 text-ink-2">{t("qa.about")}</p>{runs.map((r) => <RunCard key={r.run_id} run={r} />)}</div>;
}

function RunCard({ run }: { run: QaRun }) {
    const { t } = useI18n();
    return (
        <section className="flex flex-col gap-5 rounded-card border border-line bg-surface p-5" aria-label={run.client_name ?? run.run_id} data-testid="qa-run">
            <header className="flex flex-wrap items-baseline justify-between gap-2">
                <h2 className="text-18 text-ink-1">{run.client_name ?? run.run_id}</h2>
                {run.graphic && <p className="text-12 text-ink-3">{t("qa.graphic", { status: run.graphic.status })}</p>}
            </header>
            {run.specs.map((s) => (
                <article key={s.artifact_id} className="flex flex-col gap-4" data-testid="qa-spec">
                    <h3 className="text-14 font-semibold text-ink-1">{s.title} v{s.version} <span className="text-12 font-normal text-ink-3">{s.template_key}</span></h3>
                    <p className="text-12 text-ink-3">{t("qa.runs", { count: s.check_runs.length })}</p>
                    <div><h4 className="mb-2 text-13 text-ink-2">{t("qa.checks")}</h4><ul className="flex flex-col gap-2">{s.checks.map((c) => <CheckLine key={c.check_key} check={c} />)}</ul></div>
                    <div><h4 className="mb-2 text-13 text-ink-2">{t("qa.reviews")}</h4>
                        {s.reviews.length === 0 ? <p className="text-13 text-ink-3" data-testid="qa-no-reviews">{t("qa.noReviews")}</p> : s.reviews.map((r) => (
                            <div key={r.id} className="mb-3 rounded-control border border-line p-3" data-testid="qa-review">
                                <p className="text-13 text-ink-1">{t(`qa.verdict.${r.verdict}` as MessageKey)} <span className="text-12 text-ink-3">{r.pixels_seen ? t("qa.pixelsSeen") : t("qa.pixelsNotSeen")}</span></p>
                                {r.needs_native_review && <p className="text-12 text-ink-3">{t("qa.nativeReview")}</p>}
                                <ul className="mt-2 flex flex-col gap-1">{r.findings.map((f, i) => <li key={i} className="text-13 text-ink-2" dir="auto"><strong>{f.severity} / {f.area} / {f.location}</strong>: {f.issue} {f.suggestion}</li>)}</ul>
                            </div>
                        ))}
                    </div>
                </article>
            ))}
            <div><h4 className="mb-2 text-13 text-ink-2">{t("qa.revisions")}</h4>
                {run.revisions.length === 0 ? <p className="text-13 text-ink-3" data-testid="qa-no-revisions">{t("qa.noRevisions")}</p> : <ol className="flex flex-col gap-2">{run.revisions.map((r) => (
                    <li key={r.approval_id} className="rounded-control border border-line p-3 text-13 text-ink-2" data-testid="qa-revision" data-source={r.source}>
                        <span className="text-ink-1">{t("qa.round", { round: r.round + 1 })} · {t(`qa.source.${r.source}` as MessageKey)}</span> <span className="text-12 text-ink-3">{r.status}</span>
                        {r.note && <p className="mt-1 whitespace-pre-line" dir="auto">{r.note}</p>}
                    </li>))}</ol>}
            </div>
        </section>
    );
}

function CheckLine({ check }: { check: QaCheckRow }) {
    const { t } = useI18n();
    const failing = (check.items as FailItem[]).filter((i) => (i as { passed?: boolean }).passed === false);
    return (
        <li className="rounded-control border border-line p-3" data-testid="qa-check" data-check={check.check_key} data-status={check.status}>
            <p className="flex flex-wrap items-baseline gap-2 text-13">
                <span className="text-ink-1">{t(`qa.check.${check.check_key}` as MessageKey)}</span>
                <span className={check.status === "fail" ? "font-semibold text-danger" : "text-ink-2"}>{t(`qa.status.${check.status}` as MessageKey)}</span>
            </p>
            {check.summary && <p className="text-12 text-ink-3" dir="auto">{check.summary}</p>}
            {failing.slice(0, 3).map((f, i) => f.evidence?.crop_png_base64 ? (
                <div key={i} className="mt-2 flex gap-3" data-testid="qa-evidence">
                    <figure><img alt={t("qa.evidenceFound")} src={`data:image/png;base64,${f.evidence.crop_png_base64}`} /><figcaption className="text-12 text-ink-3">{t("qa.evidenceFound")}</figcaption></figure>
                    {f.evidence.expected_png_base64 && <figure><img alt={t("qa.evidenceExpected")} src={`data:image/png;base64,${f.evidence.expected_png_base64}`} /><figcaption className="text-12 text-ink-3">{t("qa.evidenceExpected")}</figcaption></figure>}
                </div>
            ) : null)}
        </li>
    );
}
