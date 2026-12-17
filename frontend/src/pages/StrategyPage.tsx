import { useEffect, useRef, useState, type KeyboardEvent } from "react";
import { useSearchParams } from "react-router";
import { ApiError } from "../api/http";
import {
    type ConceptReviews,
    type ScriptPackages,
    type StrategyList,
    type StudioApproval,
    fetchConceptReviews,
    fetchScriptPackages,
    fetchStrategies,
} from "../api/studio";
import { useAuth } from "../auth/auth";
import { useI18n } from "../i18n/i18n";
import { ApprovalCardView, OriginalityLine, type ApprovalSubject } from "../ui/director/ApprovalCard";
import { EmptyState } from "../ui/primitives";

const TABS = ["strategy", "concepts", "scripts"] as const;
type Tab = (typeof TABS)[number];
const button = "rounded-chip border border-line-strong bg-raised px-3 py-1.5 text-13 text-ink-1 hover:bg-surface focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent";
const RTL = new Set(["ckb", "ar"]);
const LANG: Record<string, string> = { en: "en", ckb: "ckb", ar: "ar" };

const isRecord = (v: unknown): v is Record<string, unknown> => typeof v === "object" && v !== null && !Array.isArray(v);
const str = (v: unknown): string | null => (typeof v === "string" && v.trim() !== "" ? v : typeof v === "number" ? String(v) : null);
/** A string or list of strings as lines, anything else as none. */
const lines = (v: unknown): string[] => (Array.isArray(v) ? v.map(str).filter((s): s is string => s !== null) : str(v) ? [str(v) as string] : []);

function useLoad<T>(load: (() => Promise<T>) | null, key: string) {
    const [state, setState] = useState<{ data: T | null; error: string | null }>({ data: null, error: null });
    useEffect(() => {
        if (!load) return;
        let cancelled = false;
        load()
            .then((data) => !cancelled && setState({ data, error: null }))
            .catch((err: unknown) => !cancelled && setState({ data: null, error: err instanceof ApiError ? err.message : String(err) }));
        return () => {
            cancelled = true;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [key]);
    return state;
}

function subjectOf(a: StudioApproval): ApprovalSubject {
    return {
        id: a.id,
        kind: a.kind,
        status: a.status,
        runId: a.run_id,
        stepId: a.step_id,
        stepKey: a.step_key,
        definitionKey: a.definition_key,
        roleKey: a.role_key,
        clientName: a.client_name,
        round: a.round,
        summary: a.summary,
        createdAt: a.created_at,
        actions: null,
        reasonCodes: null,
    };
}

/** Strategy page (p2.creative_roles): approved strategies, concepts review and script packages, from persisted rows only. */
export function StrategyPage() {
    const { t } = useI18n();
    const { can } = useAuth();
    const allowed = can("view-office");
    const [params, setParams] = useSearchParams();
    const requested = params.get("tab");
    const tab: Tab = (TABS as readonly string[]).includes(requested ?? "") ? (requested as Tab) : "strategy";
    const refs = useRef<Partial<Record<Tab, HTMLButtonElement | null>>>({});

    const select = (next: Tab) => setParams(next === "strategy" ? {} : { tab: next }, { replace: true });
    const onKey = (e: KeyboardEvent, index: number) => {
        const step = e.key === "ArrowRight" ? 1 : e.key === "ArrowLeft" ? -1 : 0;
        if (step === 0) return;
        e.preventDefault();
        // Arrow keys follow the visual order, which the document direction mirrors in RTL.
        const rtl = document.documentElement.dir === "rtl";
        const next = TABS[(index + (rtl ? -step : step) + TABS.length) % TABS.length] ?? "strategy";
        select(next);
        refs.current[next]?.focus();
    };

    return (
        <main id="main" className="min-h-0 flex-1 overflow-y-auto" data-testid="module-strategy">
            <div className="mx-auto flex max-w-7xl flex-col gap-6 px-8 py-10">
                <header className="flex flex-col gap-2">
                    <p className="text-12 font-medium text-ink-3">{t("nav.group.clients")}</p>
                    <h1 className="text-32 font-semibold tracking-[-0.015em] text-ink-1">{t("page.strategy")}</h1>
                    <p className="text-13 text-ink-2">{t("page.strategy.about")}</p>
                </header>
                {!allowed ? (
                    <EmptyState icon="lock" title={t("strategy.noAccess")} />
                ) : (
                    <>
                        <div role="tablist" aria-label={t("strategy.tabs")} className="flex flex-wrap gap-2 border-b border-line pb-2">
                            {TABS.map((id, i) => (
                                <button
                                    key={id}
                                    ref={(el) => {
                                        refs.current[id] = el;
                                    }}
                                    role="tab"
                                    id={`strategy-tab-${id}`}
                                    aria-selected={tab === id}
                                    aria-controls="strategy-tabpanel"
                                    tabIndex={tab === id ? 0 : -1}
                                    onClick={() => select(id)}
                                    onKeyDown={(e) => onKey(e, i)}
                                    className={`${button} ${tab === id ? "border-accent" : ""}`}
                                >
                                    {t(`strategy.tab.${id}`)}
                                </button>
                            ))}
                        </div>
                        <div role="tabpanel" id="strategy-tabpanel" aria-labelledby={`strategy-tab-${tab}`} className="flex flex-col gap-6">
                            {tab === "strategy" && <StrategyTab />}
                            {tab === "concepts" && <ConceptsTab />}
                            {tab === "scripts" && <ScriptsTab />}
                        </div>
                    </>
                )}
            </div>
        </main>
    );
}

function Loading({ error, empty, emptyKey }: { error: string | null; empty: boolean; emptyKey: "strategy.empty" | "concepts.empty" | "scripts.empty" }) {
    const { t } = useI18n();
    if (error)
        return (
            <EmptyState icon="system" title={t("strategy.loadFailed")} tone="danger">
                <p className="bidi-plain">{error}</p>
            </EmptyState>
        );
    if (empty) return <EmptyState icon="dot" title={t(emptyKey)}>{t(`${emptyKey}.why`)}</EmptyState>;
    return <p className="text-13 text-ink-3" role="status">{t("common.loading")}</p>;
}

// ---- Strategy

function StrategyTab() {
    const { t } = useI18n();
    const { data, error } = useLoad<StrategyList>(fetchStrategies, "strategies");
    if (!data || data.strategies.length === 0) return <Loading error={error} empty={data !== null} emptyKey="strategy.empty" />;
    const byClient = new Map<string, { name: string | null; items: StrategyList["strategies"] }>();
    for (const s of data.strategies) {
        const group = byClient.get(s.client_id) ?? { name: s.client_name, items: [] };
        group.items.push(s);
        byClient.set(s.client_id, group);
    }
    return (
        <>
            {[...byClient.entries()].map(([clientId, group]) => (
                <section key={clientId} aria-label={group.name ?? clientId} data-testid="strategy-client" className="flex flex-col gap-3">
                    <h2 className="text-20 text-ink-1"><bdi className="bidi-plain">{group.name ?? t("strategy.unnamedClient")}</bdi></h2>
                    {group.items.map((s) => (
                        <StrategyCard key={s.artifact_id} item={s} />
                    ))}
                </section>
            ))}
        </>
    );
}

function StrategyCard({ item }: { item: StrategyList["strategies"][number] }) {
    const { t, formatDateTime } = useI18n();
    const c = item.content;
    const recs = Array.isArray(c["recommendations"]) ? c["recommendations"].filter(isRecord) : [];
    const plan = Array.isArray(c["items"]) ? c["items"].filter(isRecord) : [];
    const skipped = Array.isArray(c["not_recommended"]) ? c["not_recommended"].filter(isRecord) : [];
    return (
        <article className="rounded-card border border-line bg-surface p-4" data-testid="strategy-card">
            <header className="mb-2 flex flex-wrap items-baseline justify-between gap-2">
                <h3 className="bidi-plain text-16 font-medium text-ink-1"><bdi>{item.title}</bdi></h3>
                <p className="text-12 text-ink-3">
                    {t("strategy.version", { version: item.version })}
                    {item.decided_at && <> · {t("strategy.approvedAt", { when: formatDateTime(item.decided_at) })}</>}
                </p>
            </header>
            {recs.length === 0 && plan.length === 0 && <p className="text-13 text-ink-2">{t("strategy.noItems")}</p>}
            {recs.length > 0 && (
                <ul className="m-0 flex list-none flex-col gap-2 p-0">
                    {recs.map((r, i) => (
                        <li key={i} className="rounded-chip border border-line px-3 py-2" data-testid="strategy-recommendation">
                            <p className="bidi-plain text-14 text-ink-1"><bdi>{str(r["occasion"]) ?? str(r["angle"]) ?? ""}</bdi>{str(r["date"]) && <span className="text-ink-3"> · <bdi>{str(r["date"])}</bdi></span>}</p>
                            {str(r["angle"]) && <p className="bidi-plain text-13 text-ink-2"><bdi>{str(r["angle"])}</bdi></p>}
                            {str(r["rationale"]) && <p className="bidi-plain text-12 text-ink-3"><bdi>{str(r["rationale"])}</bdi></p>}
                        </li>
                    ))}
                </ul>
            )}
            {plan.length > 0 && (
                <ul className="m-0 flex list-none flex-col gap-2 p-0">
                    {plan.map((r, i) => (
                        <li key={i} className="rounded-chip border border-line px-3 py-2" data-testid="strategy-plan-item">
                            <p className="bidi-plain text-14 text-ink-1"><bdi>{str(r["date"]) ?? ""}</bdi> · <bdi>{str(r["format"]) ?? ""}</bdi> · <bdi>{str(r["channel"]) ?? ""}</bdi></p>
                            {str(r["direction"]) && <p className="bidi-plain text-13 text-ink-2"><bdi>{str(r["direction"])}</bdi></p>}
                        </li>
                    ))}
                </ul>
            )}
            {skipped.length > 0 && (
                <p className="mt-2 text-12 text-ink-3">{t("strategy.notRecommended", { count: skipped.length })}</p>
            )}
            <p className="mt-2 text-12 text-ink-3"><code dir="ltr">{item.artifact_id}</code></p>
        </article>
    );
}

// ---- Concepts review

function ConceptsTab() {
    const { data, error } = useLoad<ConceptReviews>(fetchConceptReviews, "concepts");
    if (!data || data.reviews.length === 0) return <Loading error={error} empty={data !== null} emptyKey="concepts.empty" />;
    return (
        <>
            {data.reviews.map((r) => (
                <ConceptReview key={r.artifact_id} review={r} />
            ))}
        </>
    );
}

function ConceptReview({ review }: { review: ConceptReviews["reviews"][number] }) {
    const { t, tMaybe, formatDateTime } = useI18n();
    const o = review.originality;
    return (
        <section className="flex flex-col gap-3" aria-label={review.title} data-testid="concept-review" data-status={review.status}>
            <header className="flex flex-wrap items-baseline justify-between gap-2">
                <h2 className="text-20 text-ink-1">
                    <bdi className="bidi-plain">{review.client_name ?? t("strategy.unnamedClient")}</bdi>
                    <span className="text-ink-3"> · {t("strategy.version", { version: review.version })}</span>
                </h2>
                <p className="text-12 text-ink-2">{tMaybe(`artifact.status.${review.status}`, review.status)}</p>
            </header>
            {review.items.length === 0 ? (
                <p className="text-13 text-ink-2">{t("concepts.noItems")}</p>
            ) : (
                <ol className="m-0 grid list-none gap-3 p-0 md:grid-cols-3" data-testid="concept-cards">
                    {review.items.map((c) => (
                        <li key={c.id} className="flex flex-col gap-2 rounded-card border border-line bg-surface p-4" data-testid="concept-card">
                            <h3 className="bidi-plain text-16 font-medium text-ink-1"><bdi>{c.title}</bdi></h3>
                            {c.hook && <p className="bidi-plain text-14 text-ink-1"><bdi>{c.hook}</bdi></p>}
                            {c.big_idea && <p className="bidi-plain text-13 text-ink-2"><bdi>{c.big_idea}</bdi></p>}
                            {c.rationale && <p className="bidi-plain text-12 text-ink-3"><bdi>{c.rationale}</bdi></p>}
                            {c.formats.length > 0 && <p className="text-12 text-ink-3">{t("concepts.formats")}: <bdi>{c.formats.join(", ")}</bdi></p>}
                            {c.risks.length > 0 && <p className="bidi-plain text-12 text-ink-2">{t("concepts.risks")}: <bdi>{c.risks.join("; ")}</bdi></p>}
                            <OriginalityLine status={o.status} similarity={c.similarity} flagged={c.flagged} reason={null} windowDays={o.window_days} compared={o.compared_against} />
                            {c.nearest && (
                                <p className="bidi-plain text-12 text-ink-3">{t("concepts.nearest")}: <bdi>{c.nearest.title}</bdi></p>
                            )}
                        </li>
                    ))}
                </ol>
            )}
            <p className="text-12 text-ink-2" data-testid="originality-summary">
                {o.status === "scored"
                    ? t("originality.summary", { count: o.compared_against, days: o.window_days, when: o.checked_at ? formatDateTime(o.checked_at) : "" })
                    : `${t("originality.notAvailable")} ${o.reason ?? ""}`}
            </p>
            <ApprovalBlock approval={review.approval} />
        </section>
    );
}

function ApprovalBlock({ approval }: { approval: StudioApproval | null }) {
    const { t, tMaybe } = useI18n();
    if (!approval) return <p className="text-12 text-ink-3">{t("strategy.noApproval")}</p>;
    return (
        <div className="flex flex-col gap-1">
            <ApprovalCardView subject={subjectOf(approval)} testId="studio-approval" />
            {approval.decision_note && (
                <p className="bidi-plain text-12 text-ink-2">
                    {approval.reason_code ? `${tMaybe(`approval.reasonCode.${approval.reason_code}`, approval.reason_code)}: ` : ""}
                    <bdi>{approval.decision_note}</bdi>
                </p>
            )}
        </div>
    );
}

// ---- Script packages

function ScriptsTab() {
    const { data, error } = useLoad<ScriptPackages>(fetchScriptPackages, "scripts");
    if (!data || data.packages.length === 0) return <Loading error={error} empty={data !== null} emptyKey="scripts.empty" />;
    return (
        <>
            {data.packages.map((p) => (
                <ScriptPackage key={p.artifact_id} pkg={p} />
            ))}
        </>
    );
}

function ScriptPackage({ pkg }: { pkg: ScriptPackages["packages"][number] }) {
    const { t, tMaybe } = useI18n();
    const c = pkg.content;
    const frames = Array.isArray(c["storyboard"]) ? c["storyboard"].filter(isRecord) : [];
    const variants = Array.isArray(c["variants"]) ? c["variants"].filter(isRecord).filter((v) => typeof v["locale"] === "string") : [];
    const locales = variants.map((v) => String(v["locale"]));
    const [locale, setLocale] = useState<string | null>(null);
    const active = locale !== null && locales.includes(locale) ? locale : (locales[0] ?? null);
    const variant = variants.find((v) => v["locale"] === active) ?? null;
    const tabs = useRef<Record<string, HTMLButtonElement | null>>({});
    const onKey = (e: KeyboardEvent, index: number) => {
        const step = e.key === "ArrowRight" ? 1 : e.key === "ArrowLeft" ? -1 : 0;
        if (step === 0) return;
        e.preventDefault();
        const rtl = document.documentElement.dir === "rtl";
        const next = locales[(index + (rtl ? -step : step) + locales.length) % locales.length];
        if (next) {
            setLocale(next);
            tabs.current[next]?.focus();
        }
    };
    const id = pkg.artifact_id;

    return (
        <section className="flex flex-col gap-3" aria-label={pkg.title} data-testid="script-package" data-status={pkg.status}>
            <header className="flex flex-wrap items-baseline justify-between gap-2">
                <h2 className="text-20 text-ink-1">
                    <bdi className="bidi-plain">{pkg.client_name ?? t("strategy.unnamedClient")}</bdi>
                    <span className="text-ink-3"> · {t("strategy.version", { version: pkg.version })}</span>
                </h2>
                <p className="text-12 text-ink-2">{tMaybe(`artifact.status.${pkg.status}`, pkg.status)}</p>
            </header>

            <div>
                <h3 className="mb-1.5 text-12 font-medium text-ink-3">{t("scripts.storyboard")}</h3>
                {frames.length === 0 ? (
                    <p className="text-13 text-ink-2" data-testid="storyboard-empty">{t("scripts.noStoryboard")}</p>
                ) : (
                    <ol className="m-0 flex list-none gap-3 overflow-x-auto p-0 pb-2" data-testid="storyboard-strip" aria-label={t("scripts.storyboard")}>
                        {frames.map((f, i) => (
                            <li key={i} className="flex w-48 shrink-0 flex-col gap-1 rounded-card border border-line bg-surface p-3" data-testid="storyboard-frame">
                                <p className="text-12 font-medium text-ink-3">{t("scripts.frame", { n: str(f["frame"]) ?? String(i + 1) })}{str(f["duration_s"]) && <> · {t("scripts.seconds", { n: str(f["duration_s"]) as string })}</>}</p>
                                {str(f["shot"]) && <p className="bidi-plain text-13 font-medium text-ink-1"><bdi>{str(f["shot"])}</bdi></p>}
                                {str(f["visual"]) && <p className="bidi-plain text-13 text-ink-2"><bdi>{str(f["visual"])}</bdi></p>}
                                {lines(f["on_screen_text"]).length > 0 && <p className="bidi-plain text-12 text-ink-3"><bdi>{lines(f["on_screen_text"]).join(" / ")}</bdi></p>}
                            </li>
                        ))}
                    </ol>
                )}
            </div>

            {variants.length === 0 || active === null ? (
                <p className="text-13 text-ink-2" data-testid="variants-empty">{t("scripts.noVariants")}</p>
            ) : (
                <div className="flex flex-col gap-2">
                    <div role="tablist" aria-label={t("scripts.languages")} className="flex gap-2 border-b border-line pb-2">
                        {locales.map((l, i) => (
                            <button
                                key={l}
                                ref={(el) => {
                                    tabs.current[l] = el;
                                }}
                                role="tab"
                                id={`${id}-tab-${l}`}
                                aria-selected={active === l}
                                aria-controls={`${id}-panel`}
                                tabIndex={active === l ? 0 : -1}
                                onClick={() => setLocale(l)}
                                onKeyDown={(e) => onKey(e, i)}
                                className={`${button} ${active === l ? "border-accent" : ""}`}
                                data-testid={`locale-tab-${l}`}
                            >
                                {tMaybe(`scripts.locale.${l}`, l)}
                            </button>
                        ))}
                    </div>
                    {variant && (
                        <div
                            role="tabpanel"
                            id={`${id}-panel`}
                            aria-labelledby={`${id}-tab-${active}`}
                            lang={LANG[active] ?? active}
                            dir={RTL.has(active) ? "rtl" : "ltr"}
                            className="flex flex-col gap-2 rounded-card border border-line bg-surface p-4"
                            data-testid="variant-panel"
                            data-locale={active}
                        >
                            <VariantLines label={t("scripts.voiceover")} value={variant["voiceover"]} />
                            <VariantLines label={t("scripts.onScreen")} value={variant["on_screen_text"]} />
                            <VariantLines label={t("scripts.caption")} value={variant["caption"]} />
                            <VariantLines label={t("scripts.cta")} value={variant["call_to_action"]} />
                            {lines(variant["notes"]).length > 0 && (
                                <div data-testid="variant-notes">
                                    <p className="text-12 font-medium text-ink-3">{t("scripts.notes")}</p>
                                    {lines(variant["notes"]).map((n, i) => (
                                        <p key={i} className="text-12 text-ink-2">{n}</p>
                                    ))}
                                </div>
                            )}
                        </div>
                    )}
                    {active !== "en" && <p className="text-12 text-ink-3">{t("scripts.nativeReview")}</p>}
                </div>
            )}
            <ApprovalBlock approval={pkg.approval} />
        </section>
    );
}

function VariantLines({ label, value }: { label: string; value: unknown }) {
    const items = lines(value);
    if (items.length === 0) return null;
    return (
        <div>
            <p className="text-12 font-medium text-ink-3">{label}</p>
            {items.map((l, i) => (
                <p key={i} className="text-14 text-ink-1">{l}</p>
            ))}
        </div>
    );
}
