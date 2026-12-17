import { useEffect, useMemo, useState } from "react";
import { type ArchiveGraphic, type ArchiveSlide, type ArchiveVersion, type AssetHistory, fetchArchive, fetchAssetHistory, type Archive } from "../api/archive";
import { ApiError } from "../api/http";
import { studioImageUrl } from "../api/graphics";
import { useAuth } from "../auth/auth";
import { useI18n } from "../i18n/i18n";
import type { MessageKey } from "../i18n/en";
import { QaBadge } from "../ui/director/DesignPreview";
import { EmptyState } from "../ui/primitives";
import { useLoad } from "./templateStudioShared";

const select = "rounded-control border border-line-strong bg-raised px-3 py-2 text-13 text-ink-1 focus-visible:outline-2 focus-visible:outline-accent";
const button = "w-fit rounded-chip border border-line-strong bg-raised px-3 py-1.5 text-12 text-ink-1 hover:bg-surface focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent";

/** Archive (p3.studio_ui): decided graphics per client with every version, side-by-side comparison and asset history. */
export function ArchivePage() {
    const { t } = useI18n();
    const { can } = useAuth();
    const allowed = can("view-office");
    const list = useLoad<Archive>(allowed ? fetchArchive : null, allowed ? "archive" : "off");
    return (
        <main id="main" className="min-h-0 flex-1 overflow-y-auto" data-testid="module-archive">
            <div className="mx-auto flex max-w-6xl flex-col gap-6 px-8 py-10">
                <header>
                    <h1 className="text-32 font-semibold text-ink-1">{t("page.archive")}</h1>
                    <p className="mt-2 text-13 text-ink-2">{t("page.archive.about")}</p>
                </header>
                {!allowed ? (
                    <EmptyState icon="lock" title={t("archive.noAccess")} />
                ) : list.error ? (
                    <EmptyState icon="system" title={t("archive.loadFailed")} tone="danger">
                        <p className="bidi-plain">{list.error}</p>
                    </EmptyState>
                ) : !list.data ? (
                    <p className="text-13 text-ink-3" role="status">{t("common.loading")}</p>
                ) : list.data.clients.length === 0 ? (
                    <EmptyState icon="dot" title={t("archive.empty")}>{t("archive.empty.why")}</EmptyState>
                ) : (
                    <ArchiveBody archive={list.data} />
                )}
            </div>
        </main>
    );
}

function ArchiveBody({ archive }: { archive: Archive }) {
    const { t } = useI18n();
    const [clientId, setClientId] = useState(archive.clients[0]!.client_id);
    const client = archive.clients.find((c) => c.client_id === clientId) ?? archive.clients[0]!;
    const [lineage, setLineage] = useState<string | null>(null);
    const graphic = client.graphics.find((g) => g.lineage_id === lineage) ?? client.graphics[0];
    return (
        <div className="flex flex-col gap-6" data-testid="archive">
            <div className="flex flex-wrap gap-4">
                <label className="flex flex-col gap-1 text-13 text-ink-2">
                    {t("archive.client")}
                    <select className={select} value={client.client_id} onChange={(e) => { setClientId(e.target.value); setLineage(null); }} data-testid="archive-client">
                        {archive.clients.map((c) => <option key={c.client_id} value={c.client_id}>{c.client_name || t("strategy.unnamedClient")}</option>)}
                    </select>
                </label>
                {client.graphics.length > 0 && (
                    <label className="flex min-w-60 flex-col gap-1 text-13 text-ink-2">
                        {t("archive.graphic")}
                        <select className={select} value={graphic?.lineage_id ?? ""} onChange={(e) => setLineage(e.target.value)} data-testid="archive-graphic">
                            {client.graphics.map((g) => <option key={g.lineage_id} value={g.lineage_id}>{t("archive.graphicOption", { title: g.title, kind: t(`archive.kind.${g.kind}` as MessageKey), count: g.versions.length })}</option>)}
                        </select>
                    </label>
                )}
            </div>
            {graphic ? <GraphicView key={graphic.lineage_id} graphic={graphic} /> : <EmptyState icon="dot" title={t("archive.client.empty")} />}
        </div>
    );
}

const statusKey = (v: ArchiveVersion, newest: number): MessageKey => (v.version < newest && v.status === "approved" ? "archive.status.superseded" : (`archive.status.${v.status}` as MessageKey));

function GraphicView({ graphic }: { graphic: ArchiveGraphic }) {
    const { t, formatDateTime, formatNumber } = useI18n();
    const versions = graphic.versions;
    const newest = Math.max(...versions.map((v) => v.version));
    const [a, setA] = useState(versions[1]?.artifact_id ?? versions[0]!.artifact_id);
    const [b, setB] = useState(versions[0]!.artifact_id);
    const [history, setHistory] = useState<string | null>(null);
    const va = versions.find((v) => v.artifact_id === a)!;
    const vb = versions.find((v) => v.artifact_id === b)!;
    return (
        <section className="flex flex-col gap-6" aria-label={graphic.title} data-testid="archive-graphic-view">
            <h2 className="text-18 text-ink-1"><bdi className="bidi-plain">{graphic.title}</bdi></h2>
            <div>
                <h3 className="mb-2 text-14 font-semibold text-ink-1">{t("archive.versions")}</h3>
                <ol className="m-0 flex list-none flex-col gap-2 p-0">
                    {versions.map((v) => (
                        <li key={v.artifact_id} className="rounded-control border border-line p-3 text-13" data-testid="archive-version" data-version={v.version} data-status={v.status}>
                            <p className="flex flex-wrap items-baseline gap-x-3 text-ink-1">
                                <strong>{t("design.version", { version: formatNumber(v.version) })}</strong>
                                <span data-testid="archive-version-status">{t(statusKey(v, newest))}</span>
                                {v.decided_at && <span className="text-12 text-ink-3">{formatDateTime(v.decided_at)}</span>}
                            </p>
                            {v.caption && <p className="bidi-plain text-ink-2" dir="auto"><bdi>{v.caption}</bdi></p>}
                            {v.slides.length === 0 && <p className="text-12 text-ink-3">{t("archive.noSlides")}</p>}
                            <ul className="m-0 mt-1 flex list-none flex-col gap-1 p-0">
                                {v.slides.map((s) => <li key={s.artifact_id}><span className="text-12 text-ink-2"><bdi className="bidi-plain">{s.title}</bdi> · {s.template_key} · <bdi className="tabular-nums">{s.template_commit.slice(0, 8)}</bdi></span><QaBadge qa={s.qa} /></li>)}
                            </ul>
                        </li>
                    ))}
                </ol>
            </div>
            {versions.length < 2 ? (
                <p className="text-13 text-ink-2" data-testid="archive-compare-none">{t("archive.compare.none")}</p>
            ) : (
                <div className="flex flex-col gap-4" data-testid="archive-compare">
                    <h3 className="text-14 font-semibold text-ink-1">{t("archive.compare")}</h3>
                    <div className="flex flex-wrap gap-4">
                        <VersionPicker label={t("archive.compare.left")} value={a} versions={versions} onChange={setA} testId="archive-compare-left" />
                        <VersionPicker label={t("archive.compare.right")} value={b} versions={versions} onChange={setB} testId="archive-compare-right" />
                    </div>
                    <Compare left={va} right={vb} onHistory={setHistory} />
                </div>
            )}
            {history && <AssetHistoryPanel key={history} assetId={history} onClose={() => setHistory(null)} />}
        </section>
    );
}

function VersionPicker({ label, value, versions, onChange, testId }: { label: string; value: string; versions: ArchiveVersion[]; onChange: (id: string) => void; testId: string }) {
    const { t, formatNumber } = useI18n();
    return (
        <label className="flex flex-col gap-1 text-13 text-ink-2">
            {label}
            <select className={select} value={value} onChange={(e) => onChange(e.target.value)} data-testid={testId}>
                {versions.map((v) => <option key={v.artifact_id} value={v.artifact_id}>{t("design.version", { version: formatNumber(v.version) })} · {t(`archive.status.${v.status}` as MessageKey)}</option>)}
            </select>
        </label>
    );
}

function Compare({ left, right, onHistory }: { left: ArchiveVersion; right: ArchiveVersion; onHistory: (assetId: string) => void }) {
    const { t, formatNumber } = useI18n();
    const all = [...left.slides, ...right.slides];
    const sizes = [...new Set(all.flatMap((s) => s.sizes.map((z) => z.size)))];
    const locales = [...new Set(all.flatMap((s) => s.sizes.map((z) => z.locale)))];
    const [size, setSize] = useState(sizes[0] ?? "");
    const [loc, setLoc] = useState(locales[0] ?? "");
    const useSize = sizes.includes(size) ? size : (sizes[0] ?? "");
    const useLoc = locales.includes(loc as never) ? loc : (locales[0] ?? "");
    const rows = Math.max(left.slides.length, right.slides.length);
    const same = left.artifact_id === right.artifact_id;
    return (
        <div className="flex flex-col gap-4">
            {same && <p className="text-13 text-ink-2" data-testid="archive-compare-same">{t("archive.compare.same")}</p>}
            <div className="flex flex-wrap gap-4">
                <label className="flex flex-col gap-1 text-13 text-ink-2">{t("archive.compare.size")}
                    <select className={select} value={useSize} onChange={(e) => setSize(e.target.value)} disabled={sizes.length === 0} data-testid="archive-compare-size">{sizes.map((z) => <option key={z}>{z}</option>)}</select></label>
                <label className="flex flex-col gap-1 text-13 text-ink-2">{t("archive.compare.locale")}
                    <select className={select} value={useLoc} onChange={(e) => setLoc(e.target.value)} disabled={locales.length === 0} data-testid="archive-compare-locale">{locales.map((l) => <option key={l} value={l}>{t(`design.locale.${l}` as MessageKey)}</option>)}</select></label>
            </div>
            {sizes.length === 0 && <p className="text-13 text-ink-2">{t("archive.compare.noImages")}</p>}
            <dl className="m-0 grid grid-cols-[auto_1fr_1fr] gap-x-6 gap-y-1 text-13" data-testid="archive-compare-facts">
                <dt className="text-12 text-ink-3" />
                <dd className="m-0 font-semibold text-ink-1">{t("design.version", { version: formatNumber(left.version) })}</dd>
                <dd className="m-0 font-semibold text-ink-1">{t("design.version", { version: formatNumber(right.version) })}</dd>
                {fact(t("archive.compare.status"), t(`archive.status.${left.status}` as MessageKey), t(`archive.status.${right.status}` as MessageKey))}
                {fact(t("archive.compare.commit"), commits(left), commits(right))}
                {fact(t("archive.compare.caption"), left.caption ?? t("archive.compare.none.value"), right.caption ?? t("archive.compare.none.value"))}
                {fact(t("archive.compare.qa"), qaText(left, t), qaText(right, t))}
            </dl>
            {Array.from({ length: rows }, (_, i) => (
                <div key={i} className="grid grid-cols-2 gap-4" data-testid="archive-compare-row">
                    <Pane slide={left.slides[i]} size={useSize} locale={useLoc} onHistory={onHistory} side="left" />
                    <Pane slide={right.slides[i]} size={useSize} locale={useLoc} onHistory={onHistory} side="right" />
                </div>
            ))}
        </div>
    );
}

const commits = (v: ArchiveVersion) => [...new Set(v.slides.map((s) => s.template_commit.slice(0, 8)))].join(", ") || "-";
const qaText = (v: ArchiveVersion, t: (k: MessageKey) => string) => v.slides.length === 0 ? "-" : v.slides.map((s) => t(`design.qa.${s.qa.status}` as MessageKey)).join(" / ");
function fact(label: string, l: string, r: string) {
    const differs = l !== r;
    return (
        <>
            <dt className="text-12 text-ink-3">{label}</dt>
            <dd className={`m-0 ${differs ? "text-signal" : "text-ink-1"}`} data-differs={differs || undefined}><bdi className="bidi-plain">{l}</bdi></dd>
            <dd className={`m-0 ${differs ? "text-signal" : "text-ink-1"}`}><bdi className="bidi-plain">{r}</bdi></dd>
        </>
    );
}

function Pane({ slide, size, locale, onHistory, side }: { slide: ArchiveSlide | undefined; size: string; locale: string; onHistory: (id: string) => void; side: string }) {
    const { t } = useI18n();
    if (!slide) return <p className="rounded-control border border-dashed border-line-strong p-3 text-13 text-ink-3" data-testid="archive-pane-missing">{t("archive.compare.noSlide")}</p>;
    const z = slide.sizes.find((x) => x.size === size && x.locale === locale);
    return (
        <figure className="m-0 flex flex-col gap-2" data-testid={`archive-pane-${side}`}>
            {z ? (
                <>
                    <img src={studioImageUrl(z.asset_id)} alt={t("design.alt", { title: slide.title, locale: t(`design.locale.${z.locale}` as MessageKey), size: z.size })} width={z.width_px} height={z.height_px} loading="lazy" className="max-h-96 w-auto max-w-full rounded-chip border border-line bg-raised object-contain" style={{ aspectRatio: `${z.width_px} / ${z.height_px}` }} data-testid="archive-thumb" />
                    <button type="button" className={button} onClick={() => onHistory(z.asset_id)} data-testid="archive-history-open">{t("archive.history.open")}</button>
                </>
            ) : (
                <p className="rounded-control border border-dashed border-line-strong p-3 text-13 text-ink-3" data-testid="archive-pane-nosize">{t("archive.compare.noRender", { size, locale: t(`design.locale.${locale}` as MessageKey) })}</p>
            )}
            <figcaption className="text-12 text-ink-3"><bdi className="bidi-plain">{slide.title}</bdi></figcaption>
        </figure>
    );
}

function AssetHistoryPanel({ assetId, onClose }: { assetId: string; onClose: () => void }) {
    const { t, formatDateTime } = useI18n();
    const [state, setState] = useState<{ data: AssetHistory | null; error: string | null }>({ data: null, error: null });
    useEffect(() => {
        let active = true;
        fetchAssetHistory(assetId).then((data) => active && setState({ data, error: null })).catch((e: unknown) => active && setState({ data: null, error: e instanceof ApiError ? e.message : String(e) }));
        return () => { active = false; };
    }, [assetId]);
    const h = state.data;
    const origin = useMemo(() => (h ? t(`archive.history.origin.${h.origin.type}` as MessageKey) : ""), [h, t]);
    return (
        <aside className="rounded-card border border-line bg-surface p-4" aria-label={t("archive.history.title")} data-testid="archive-history">
            <div className="mb-3 flex items-center justify-between gap-2">
                <h3 className="text-14 font-semibold text-ink-1">{t("archive.history.title")}</h3>
                <button type="button" className={button} onClick={onClose} data-testid="archive-history-close">{t("common.close")}</button>
            </div>
            {state.error && <p role="alert" className="text-13 text-danger">{state.error}</p>}
            {!h && !state.error && <p role="status" className="text-13 text-ink-3">{t("common.loading")}</p>}
            {h && (
                <div className="flex flex-col gap-3 text-13 text-ink-2">
                    <p><span className="text-ink-1">{origin}</span> · {h.asset.kind} · <bdi className="tabular-nums">{h.asset.width} x {h.asset.height}</bdi> · {h.asset.status}{h.asset.created_at && <> · {formatDateTime(h.asset.created_at)}</>}</p>
                    <p className="bidi-plain" dir="auto">{h.asset.provenance}</p>
                    {h.origin.render_job && <p data-testid="archive-history-render">{t("archive.history.render", { mode: h.origin.render_job.mode, locale: h.origin.render_job.locale, commit: h.origin.render_job.template_commit.slice(0, 8) })}</p>}
                    {h.origin.generation && <p data-testid="archive-history-generation">{t("archive.history.generation", { operation: h.origin.generation.operation, model: h.origin.generation.model })}</p>}
                    <div><h4 className="text-12 text-ink-3">{t("archive.history.usedIn")}</h4>
                        {h.used_in.length === 0 ? <p data-testid="archive-history-nouse">{t("archive.history.usedIn.none")}</p> : <ul className="m-0 list-none p-0">{h.used_in.map((u) => <li key={u.artifact_id}>{u.kind} {t("design.version", { version: String(u.version) })} · {u.status}</li>)}</ul>}</div>
                    <div><h4 className="text-12 text-ink-3">{t("archive.history.exports")}</h4>
                        {h.exports.length === 0 ? <p data-testid="archive-history-noexports">{t("archive.history.exports.none")}</p> : <ul className="m-0 list-none p-0">{h.exports.map((x) => <li key={x.id}>{x.platform_spec}{x.created_at && <> · {formatDateTime(x.created_at)}</>}</li>)}</ul>}</div>
                    <div><h4 className="text-12 text-ink-3">{t("archive.history.ancestors")}</h4>
                        {h.ancestors.length === 0 ? <p data-testid="archive-history-noancestors">{t("archive.history.ancestors.none")}</p> : <ul className="m-0 flex list-none flex-wrap gap-3 p-0">{h.ancestors.map((x) => <li key={x.asset_id} className="flex flex-col gap-1"><img src={studioImageUrl(x.asset_id)} alt={t("archive.history.ancestorAlt", { kind: x.kind })} loading="lazy" className="max-h-24 w-auto rounded-chip border border-line" /><span className="text-12 text-ink-3">{x.kind} · {x.status}</span></li>)}</ul>}</div>
                </div>
            )}
        </aside>
    );
}
