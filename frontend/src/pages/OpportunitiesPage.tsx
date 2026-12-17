import { useState } from "react";
import {
    decideOpportunity,
    fetchDigest,
    fetchOpportunities,
    type Opportunity,
} from "../api/intelligence";
import { useAuth } from "../auth/auth";
import { useI18n } from "../i18n/i18n";
import { EmptyState } from "../ui/primitives";
import {
    LoadError,
    Loading,
    PageFrame,
    PerClient,
    ReadOnlyNote,
    Section,
    buttonClass,
    fieldClass,
    primaryClass,
    useAction,
    useLoad,
} from "../ui/intel";

/** Opportunities (p7.radar): the Monday digest, scored opportunities with their evidence, and what each source covered. */
export function OpportunitiesPage() {
    const { t } = useI18n();
    return (
        <PageFrame
            testId="module-opportunities"
            title={t("page.opportunities")}
            about={t("page.opportunities.about")}
            permission="control-ai"
        >
            <PerClient>
                {(clientId) => <RadarBody key={clientId} clientId={clientId} />}
            </PerClient>
        </PageFrame>
    );
}

function RadarBody({ clientId }: { clientId: string }) {
    const { t, formatDateTime } = useI18n();
    const { can } = useAuth();
    const writable = can("manage-clients");
    const [week, setWeek] = useState("");
    const validWeek = /^\d{4}-W\d{2}$/.test(week) ? week : undefined;
    const opps = useLoad(
        () => fetchOpportunities(clientId, validWeek),
        `${clientId}:${validWeek ?? ""}`,
    );
    const digest = useLoad(
        () => fetchDigest(clientId, validWeek),
        `d:${clientId}:${validWeek ?? ""}`,
    );
    const shownWeek = opps.data?.week ?? validWeek ?? "";

    return (
        <>
            {!writable && <ReadOnlyNote />}
            <label className="flex flex-col gap-1 text-12 text-ink-3">
                {t("intel.week")}
                <input
                    className={`${fieldClass} w-36`}
                    value={week}
                    placeholder="2026-W45"
                    onChange={(e) => setWeek(e.target.value.trim())}
                    dir="ltr"
                />
            </label>

            <Section title={t("rad.digest.title")} testId="radar-digest">
                {digest.error ? (
                    <LoadError message={digest.error} />
                ) : digest.loading && !digest.data ? (
                    <Loading />
                ) : digest.data === null ? (
                    <EmptyState
                        icon="growth"
                        title={t("rad.digest.title")}
                        compact
                    >
                        {t("rad.digest.empty", { week: shownWeek })}
                    </EmptyState>
                ) : (
                    <>
                        <p className="text-12 text-ink-3">
                            {digest.data.week} ·{" "}
                            {t("rad.digest.generated", {
                                at: formatDateTime(digest.data.generated_at),
                            })}
                        </p>
                        <ol className="flex list-decimal flex-col gap-1 ps-5 text-13 text-ink-1">
                            {digest.data.items.map((i) => (
                                <li
                                    key={i.opportunity_id}
                                    data-testid="digest-item"
                                >
                                    <span className="bidi-plain">
                                        {i.title}
                                    </span>{" "}
                                    <span className="text-ink-3">
                                        ({t(`rad.kind.${i.kind as "news"}`)},{" "}
                                        {t("rad.score", { n: i.total_score })})
                                    </span>
                                </li>
                            ))}
                        </ol>
                    </>
                )}
            </Section>

            <Section title={t("rad.opps.title")} testId="radar-opportunities">
                {opps.error ? (
                    <LoadError message={opps.error} />
                ) : !opps.data ? (
                    <Loading />
                ) : opps.data.opportunities.length === 0 ? (
                    <div data-testid="opportunities-empty">
                        <EmptyState
                            icon="growth"
                            title={t("rad.opps.empty.title")}
                        >
                            {t("rad.opps.empty.body")}
                        </EmptyState>
                    </div>
                ) : (
                    <ul className="flex flex-col gap-3">
                        {opps.data.opportunities.map((o) => (
                            <OpportunityCard
                                key={o.id}
                                clientId={clientId}
                                o={o}
                                writable={writable}
                                onDecided={opps.reload}
                            />
                        ))}
                    </ul>
                )}
            </Section>

            {opps.data && (
                <Section
                    title={t("rad.coverage.title")}
                    testId="radar-coverage"
                >
                    <ul className="flex flex-col gap-1 text-13">
                        {Object.entries(opps.data.coverage).map(
                            ([source, c]) => (
                                <li
                                    key={source}
                                    data-testid="coverage-row"
                                    data-state={c.state}
                                >
                                    <span className="font-medium text-ink-1">
                                        {t(
                                            `rad.source.${source as "web_search"}`,
                                        )}
                                    </span>{" "}
                                    <span
                                        className={
                                            c.state === "ok"
                                                ? "text-ok"
                                                : "text-signal"
                                        }
                                    >
                                        {c.state === "ok"
                                            ? t("rad.coverage.ok")
                                            : t("rad.coverage.notAvailable")}
                                    </span>
                                    {c.reason && (
                                        <span className="bidi-plain text-ink-3">
                                            {" "}
                                            · {c.reason}
                                        </span>
                                    )}
                                </li>
                            ),
                        )}
                    </ul>
                </Section>
            )}
        </>
    );
}

function OpportunityCard({
    clientId,
    o,
    writable,
    onDecided,
}: {
    clientId: string;
    o: Opportunity;
    writable: boolean;
    onDecided: () => void;
}) {
    const { t, formatDateTime } = useI18n();
    const [note, setNote] = useState("");
    const act = useAction();
    const decide = async (decision: "accept" | "dismiss") => {
        const r = await act.run((key) =>
            decideOpportunity(
                clientId,
                o.id,
                { decision, ...(note.trim() ? { note: note.trim() } : {}) },
                key,
            ),
        );
        if (r) onDecided();
    };
    return (
        <li
            className="flex flex-col gap-2 rounded-card border border-line bg-surface p-4"
            data-testid="opportunity-card"
            data-status={o.status}
        >
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <p className="bidi-plain text-14 font-medium text-ink-1">
                    {o.title}
                </p>
                <span className="text-12 text-ink-3">
                    {t(`rad.kind.${o.kind}`)} · {t(`rad.status.${o.status}`)} ·{" "}
                    {t("rad.score", { n: Math.round(o.total_score) })}
                </span>
            </div>
            {o.summary && (
                <p className="bidi-plain text-13 text-ink-2">{o.summary}</p>
            )}
            <p className="text-12 text-ink-3">
                {t("rad.score.relevance")} {Math.round(o.scores.relevance)} ·{" "}
                {t("rad.score.evidence")} {Math.round(o.scores.evidence)} ·{" "}
                {t("rad.score.timing")} {Math.round(o.scores.timing)} ·{" "}
                {t("rad.score.certainty")} {Math.round(o.scores.certainty)}
                {o.lead_time_days !== null &&
                    ` · ${t("rad.lead", { n: o.lead_time_days })}`}
            </p>
            <div>
                <p className="text-12 font-medium text-ink-2">
                    {t("rad.evidence")}
                </p>
                <ul className="text-12 text-ink-2">
                    {o.evidence.map((e, i) => (
                        <li key={i} data-testid="opportunity-evidence">
                            {e.url ? (
                                <a
                                    className="bidi-plain text-accent underline"
                                    href={e.url}
                                    target="_blank"
                                    rel="noreferrer noopener"
                                >
                                    {e.title || e.url}
                                </a>
                            ) : (
                                <span className="bidi-plain">
                                    {e.title ?? e.kind}
                                </span>
                            )}
                            {e.trust_tier && <span> · {e.trust_tier}</span>}
                            {e.fetched_at && (
                                <span>
                                    {" "}
                                    ·{" "}
                                    {t("rad.evidence.fetched", {
                                        at: formatDateTime(e.fetched_at),
                                    })}
                                </span>
                            )}
                        </li>
                    ))}
                </ul>
            </div>
            {writable && o.status === "new" && (
                <div className="flex flex-wrap items-end gap-2">
                    <label className="flex flex-col gap-1 text-12 text-ink-3">
                        {t("rad.note")}
                        <input
                            className={`${fieldClass} w-64`}
                            value={note}
                            onChange={(e) => setNote(e.target.value)}
                        />
                    </label>
                    <button
                        type="button"
                        className={primaryClass}
                        disabled={act.busy}
                        onClick={() => void decide("accept")}
                    >
                        {t("rad.accept")}
                    </button>
                    <button
                        type="button"
                        className={buttonClass}
                        disabled={act.busy}
                        onClick={() => void decide("dismiss")}
                    >
                        {t("rad.dismiss")}
                    </button>
                </div>
            )}
            {act.error && (
                <p role="alert" className="bidi-plain text-12 text-danger">
                    {t("intel.failed", { message: act.error })}
                </p>
            )}
        </li>
    );
}
