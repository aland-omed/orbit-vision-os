import { useState } from "react";
import { ApiError } from "../api/http";
import {
    type Candidate,
    type ExportSet,
    type Graphic,
    type GraphicsList,
    type Render,
    type Spec,
    createExportSet,
    exportItemUrl,
    exportZipUrl,
    fetchGraphics,
    studioImageUrl,
} from "../api/graphics";
import { useAuth } from "../auth/auth";
import { useI18n } from "../i18n/i18n";
import type { MessageKey } from "../i18n/en";
import { EmptyState } from "../ui/primitives";
import { Tabs, useLoad } from "./templateStudioShared";

const RTL = new Set(["ckb", "ar"]);
const sizeLabel = (s: { w: number; h: number }) => `${s.w}x${s.h}`;
const button = "w-fit rounded-control border border-line-strong bg-raised px-4 py-2 text-13 text-ink-1 hover:bg-surface disabled:opacity-60 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent";
const link = "text-13 text-accent underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent";

/** Creative Studio, Graphics tab (p3.designer): brief, imagery candidates, composition per size, revision rounds and exports. */
export function GraphicsStudio() {
    const { t } = useI18n();
    const { can } = useAuth();
    const allowed = can("view-office");
    const [reload, setReload] = useState(0);
    const list = useLoad<GraphicsList>(allowed ? fetchGraphics : null, allowed ? "graphics" : "off", reload);
    const [picked, setPicked] = useState<string | null>(null);

    if (!allowed) return <EmptyState icon="lock" title={t("studio.noAccess")} />;
    if (list.error)
        return (
            <EmptyState icon="system" title={t("studio.loadFailed")} tone="danger">
                <p className="bidi-plain">{list.error}</p>
            </EmptyState>
        );
    if (!list.data) return <p className="text-13 text-ink-3" role="status">{t("common.loading")}</p>;
    if (list.data.graphics.length === 0) return <EmptyState icon="dot" title={t("studio.empty")}>{t("studio.empty.why")}</EmptyState>;

    const graphics = list.data.graphics;
    const current = graphics.find((g) => g.run_id === picked) ?? graphics[0]!;
    return (
        <div className="flex flex-col gap-6" data-testid="graphics-studio">
            <label className="flex max-w-xl flex-col gap-1 text-13 text-ink-2">
                {t("studio.pick")}
                <select
                    value={current.run_id}
                    onChange={(e) => setPicked(e.target.value)}
                    className="rounded-control border border-line-strong bg-raised px-3 py-2 text-13 text-ink-1 focus-visible:outline-2 focus-visible:outline-accent"
                >
                    {graphics.map((g) => (
                        <option key={g.run_id} value={g.run_id}>
                            {t("studio.pickOption", { client: g.client_name ?? t("strategy.unnamedClient"), kind: g.definition_key, brief: (g.brief ?? "").slice(0, 60) })}
                        </option>
                    ))}
                </select>
            </label>
            <GraphicView key={current.run_id} graphic={current} platformSpecs={list.data.platform_specs} onChanged={() => setReload((n) => n + 1)} />
        </div>
    );
}

function Section({ id, title, children }: { id: string; title: string; children: React.ReactNode }) {
    return (
        <section aria-labelledby={id} className="flex flex-col gap-3 rounded-card border border-line bg-surface p-5">
            <h2 id={id} className="text-18 font-semibold text-ink-1">{title}</h2>
            {children}
        </section>
    );
}

function GraphicView({ graphic, platformSpecs, onChanged }: { graphic: Graphic; platformSpecs: GraphicsList["platform_specs"]; onChanged: () => void }) {
    const { t } = useI18n();
    const first = graphic.specs[0];
    return (
        <div className="flex flex-col gap-6" data-testid="graphic">
            <Section id="studio-brief" title={t("studio.brief")}>
                <p className="max-w-[80ch] text-14 text-ink-1" dir="auto" data-testid="graphic-brief">{graphic.brief}</p>
                <p className="text-13 text-ink-2">
                    {graphic.client_name ?? t("strategy.unnamedClient")} · {graphic.definition_key} · {t("studio.runStatus", { status: graphic.run_status })}
                    {first ? ` · ${t("studio.template", { key: first.template_key, commit: first.template_commit.slice(0, 8) })}` : ""}
                </p>
            </Section>
            {graphic.specs.map((spec, i) => (
                <SpecView key={spec.artifact_id} spec={spec} index={i} many={graphic.specs.length > 1} />
            ))}
            <Revisions graphic={graphic} />
            <Exports graphic={graphic} platformSpecs={platformSpecs} onChanged={onChanged} />
        </div>
    );
}

function Imagery({ spec }: { spec: Spec }) {
    const { t } = useI18n();
    const c = spec.imagery;
    if (c.candidates.length === 0) return <p className="max-w-[80ch] text-13 text-ink-2" data-testid="imagery-empty">{t("studio.imagery.empty")}</p>;
    return (
        <div className="flex flex-col gap-2">
            <ul className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4" data-testid="imagery-candidates">
                {c.candidates.map((cand, n) => (
                    <CandidateCard key={cand.asset_id} cand={cand} n={n + 1} chosen={cand.asset_id === c.chosen_asset_id} />
                ))}
            </ul>
            {c.notes && <p className="text-13 text-ink-2" dir="auto">{t("studio.imagery.notes", { notes: c.notes })}</p>}
        </div>
    );
}

function CandidateCard({ cand, n, chosen }: { cand: Candidate; n: number; chosen: boolean }) {
    const { t } = useI18n();
    const generated = cand.kind === "generated_image";
    return (
        <li className={`flex flex-col gap-2 rounded-card border p-2 ${chosen ? "border-accent" : "border-line"}`} data-testid="imagery-candidate" data-chosen={chosen}>
            {cand.status === "missing" ? (
                <p className="text-13 text-danger">{t("studio.imagery.missing")}</p>
            ) : (
                <img src={studioImageUrl(cand.asset_id)} alt={t("studio.imagery.alt", { n, width: cand.width, height: cand.height })} loading="lazy" className="w-full rounded-control object-cover" />
            )}
            <p className="text-12 text-ink-2">
                {generated && cand.status !== "approved" ? t("studio.imagery.unreviewed") : t("studio.imagery.approved")}
                {chosen ? ` · ${t("studio.imagery.chosen")}` : ""}
            </p>
        </li>
    );
}

function latestByLocale(renders: Render[], mode: Render["mode"]): Map<string, Render> {
    const out = new Map<string, Render>();
    for (const r of renders) if (r.mode === mode && r.status === "succeeded") out.set(r.locale, r);
    return out;
}

function SpecView({ spec, index, many }: { spec: Spec; index: number; many: boolean }) {
    const { t } = useI18n();
    const composed = latestByLocale(spec.renders, "compose");
    const drafts = latestByLocale(spec.renders, "preview");
    const failures = spec.renders.filter((r) => r.status === "failed");
    const [locale, setLocale] = useState<string>(spec.locales[0]!);
    const [size, setSize] = useState<string>(sizeLabel(spec.sizes[0]!));
    const job = composed.get(locale);
    const output = job?.outputs.find((o) => o.size.startsWith(`${size}@`));
    const slots = spec.slots[locale] ?? {};
    const prefix = `spec-${index}`;
    return (
        <>
            {index === 0 && (
                <Section id="studio-imagery" title={t("studio.imagery")}>
                    <Imagery spec={spec} />
                </Section>
            )}
            <Section id={`${prefix}-compose`} title={many ? t("studio.composeSlide", { n: index + 1 }) : t("studio.compose")}>
                <p className="text-13 text-ink-2">{t("studio.version", { version: spec.version, versions: spec.versions })} · {spec.template_key}</p>
                <Tabs label={t("studio.localeTabs")} ids={spec.locales} selected={locale as (typeof spec.locales)[number]} onSelect={setLocale} name={(id) => t(`studio.locale.${id}` as MessageKey)} />
                <Tabs label={t("studio.sizeTabs")} ids={spec.sizes.map(sizeLabel)} selected={size} onSelect={setSize} name={(id) => id} />
                {output ? (
                    <figure className="flex flex-col gap-2" data-testid="composition" data-locale={locale} data-size={size}>
                        <img
                            src={studioImageUrl(output.asset_id)}
                            alt={t("studio.compose.alt", { locale: t(`studio.locale.${locale}` as MessageKey), size })}
                            className="max-h-[70vh] w-auto max-w-full rounded-control border border-line"
                        />
                        <figcaption className="text-12 text-ink-3">{t("studio.compose.meta", { width: output.width_px, height: output.height_px })}</figcaption>
                    </figure>
                ) : (
                    <p className="text-13 text-ink-2" data-testid="composition-none">{composed.size === 0 ? t("studio.compose.none") : t("studio.compose.noSize")}</p>
                )}
                {job && (
                    <>
                        <div data-testid="render-warnings">
                            <h3 className="text-14 font-medium text-ink-1">{t("studio.compose.warnings")}</h3>
                            {job.warnings.length === 0 ? (
                                <p className="text-13 text-ink-2">{t("studio.compose.noWarnings")}</p>
                            ) : (
                                <ul className="list-disc ps-5 text-13 text-danger">{job.warnings.map((w, i) => <li key={i}>{w}</li>)}</ul>
                            )}
                        </div>
                        {job.assets_bound.length > 0 && <p className="text-12 text-ink-3">{t("studio.compose.bound", { assets: job.assets_bound.map((a) => a.key).join(", ") })}</p>}
                    </>
                )}
                <div data-testid="slot-text">
                    <h3 className="text-14 font-medium text-ink-1">{t("studio.compose.a11y")}</h3>
                    <dl className="grid gap-x-4 gap-y-1 text-13 sm:grid-cols-[max-content_1fr]">
                        {Object.entries(slots).map(([name, text]) => (
                            <div key={name} className="contents">
                                <dt className="text-ink-3">{name}</dt>
                                <dd className="text-ink-1" lang={locale} dir={RTL.has(locale) ? "rtl" : "ltr"}>{text}</dd>
                            </div>
                        ))}
                    </dl>
                </div>
                {failures.length > 0 && (
                    <ul className="flex flex-col gap-1" data-testid="render-failures">
                        {failures.map((f) => (
                            <li key={f.job_id} role="alert" className="text-13 text-danger">
                                {t("studio.compose.failed", { locale: t(`studio.locale.${f.locale}` as MessageKey), code: f.error_code ?? "failed", message: f.error ?? "" })}
                            </li>
                        ))}
                    </ul>
                )}
                {drafts.size > 0 && (
                    <div data-testid="draft-previews" className="flex flex-col gap-2">
                        <h3 className="text-14 font-medium text-ink-1">{t("studio.compose.draft")}</h3>
                        <ul className="flex flex-wrap gap-3">
                            {[...drafts.values()].map((d) => (
                                <li key={d.job_id}>
                                    <img src={studioImageUrl(d.outputs[0]!.asset_id)} alt={t("studio.compose.draftAlt", { locale: t(`studio.locale.${d.locale}` as MessageKey) })} className="h-32 w-auto rounded-control border border-line" />
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            </Section>
        </>
    );
}

function Revisions({ graphic }: { graphic: Graphic }) {
    const { t } = useI18n();
    const used = graphic.revisions.length;
    const last = graphic.revisions[used - 1];
    const humanNext = last?.status === "revise_requested" && used >= graphic.revision_rounds_limit;
    return (
        <Section id="studio-rounds" title={t("studio.rounds")}>
            <p className="text-13 text-ink-2" data-testid="rounds-used">{t("studio.rounds.used", { used, limit: graphic.revision_rounds_limit })}</p>
            {used === 0 ? (
                <p className="text-13 text-ink-2">{t("studio.rounds.none")}</p>
            ) : (
                <ol className="flex flex-col gap-2" data-testid="rounds">
                    {graphic.revisions.map((r) => (
                        <li key={r.approval_id} className="text-13 text-ink-1" data-status={r.status}>
                            <span className="font-medium">{t("studio.rounds.row", { round: r.round + 1, status: t(`studio.status.${r.status}` as MessageKey) })}</span>
                            {r.reason_code ? <span className="text-ink-2"> · {t("studio.rounds.reason", { code: r.reason_code })}</span> : null}
                            {r.decision_note ? <p className="text-ink-2" dir="auto">{r.decision_note}</p> : null}
                        </li>
                    ))}
                </ol>
            )}
            {humanNext && <p role="status" className="text-13 font-medium text-danger">{t("studio.rounds.human")}</p>}
        </Section>
    );
}

function Exports({ graphic, platformSpecs, onChanged }: { graphic: Graphic; platformSpecs: GraphicsList["platform_specs"]; onChanged: () => void }) {
    const { t } = useI18n();
    const { can } = useAuth();
    const [spec, setSpec] = useState(platformSpecs[0]?.key ?? "");
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const g = graphic.graphic;
    const approved = g?.status === "approved";
    const allowed = can("approve-creative");
    const why = !g ? t("studio.exports.noGraphic") : !approved ? t("studio.exports.notApproved", { status: t(`studio.artifact.${g.status}` as MessageKey) }) : !allowed ? t("studio.exports.noPermission") : null;

    async function create() {
        if (!g) return;
        setBusy(true);
        setError(null);
        try {
            await createExportSet(g.artifact_id, spec, crypto.randomUUID());
            onChanged();
        } catch (e) {
            setError(e instanceof ApiError ? e.message : String(e));
        } finally {
            setBusy(false);
        }
    }

    return (
        <Section id="studio-exports" title={t("studio.exports")}>
            <div className="flex flex-wrap items-end gap-3">
                <label className="flex flex-col gap-1 text-13 text-ink-2">
                    {t("studio.exports.platform")}
                    <select value={spec} onChange={(e) => setSpec(e.target.value)} className="rounded-control border border-line-strong bg-raised px-3 py-2 text-13 text-ink-1 focus-visible:outline-2 focus-visible:outline-accent">
                        {platformSpecs.map((p) => (
                            <option key={p.key} value={p.key}>{`${p.label} (${p.sizes.join(", ")}, ${p.format})`}</option>
                        ))}
                    </select>
                </label>
                <button type="button" className={button} disabled={why !== null || busy} aria-describedby={why ? "export-why" : undefined} onClick={() => void create()} data-testid="export-create">
                    {busy ? t("studio.exports.creating") : t("studio.exports.create")}
                </button>
            </div>
            {why ? <p id="export-why" className="text-13 text-ink-2" data-testid="export-why">{why}</p> : <p className="text-12 text-ink-3">{t("studio.exports.note")}</p>}
            {error && <p role="alert" className="text-13 text-danger">{error}</p>}
            {graphic.exports.length === 0 ? (
                <p className="text-13 text-ink-2" data-testid="exports-none">{t("studio.exports.none")}</p>
            ) : (
                graphic.exports.map((e) => <ExportView key={e.id} set={e} />)
            )}
        </Section>
    );
}

function ExportView({ set }: { set: ExportSet }) {
    const { t } = useI18n();
    return (
        <div className="flex flex-col gap-2 rounded-card border border-line p-3" data-testid="export-set">
            <div className="flex flex-wrap items-center gap-3">
                <h3 className="text-14 font-medium text-ink-1">{set.label}</h3>
                <a className={link} href={exportZipUrl(set.id)} download>{t("studio.exports.zip")}</a>
            </div>
            <ul className="flex flex-col gap-1">
                {set.items.map((it, i) => (
                    <li key={`${it.asset_id}-${i}`} className="flex flex-wrap items-center gap-2 text-13 text-ink-2" data-testid="export-file">
                        <a className={link} href={exportItemUrl(set.id, i)} download={it.filename}>{t("studio.exports.file", { name: it.filename })}</a>
                        <span>{t("studio.exports.format", { format: it.format.toUpperCase(), width: it.width_px, height: it.height_px })}</span>
                    </li>
                ))}
            </ul>
            {set.missing.length > 0 && (
                <ul className="list-disc ps-5 text-13 text-danger" data-testid="export-missing">
                    {set.missing.map((m, i) => (
                        <li key={i}>{t("studio.exports.missing", { locale: m.locale, size: m.size })}</li>
                    ))}
                </ul>
            )}
        </div>
    );
}
