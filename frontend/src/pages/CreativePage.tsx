import { useEffect, useRef, useState, type FormEvent } from "react";
import { creativeUrl, importCreative, listCreative, prepareCreative, type CreativeHandoff } from "../api/creative";
import { useAuth } from "../auth/auth";
import { useI18n } from "../i18n/i18n";
import { useClients } from "../state/clients";
import { EmptyState } from "../ui/primitives";
import { GraphicsStudio } from "./GraphicsStudio";
import { QaStudio } from "./QaStudio";
import { Tabs } from "./templateStudioShared";

const field = "w-full rounded-control border border-line-strong bg-raised px-3 py-2 text-13 text-ink-1 focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent";
const button = "w-fit rounded-control border border-line-strong bg-raised px-4 py-2 text-13 text-ink-1 hover:bg-surface disabled:opacity-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent";

export function CreativePage() {
    const { can } = useAuth();
    const { t } = useI18n();
    const { clients, focusId, setFocusId } = useClients();
    const [view, setView] = useState<"graphics" | "qa" | "handoffs">("graphics");
    return <main id="main" className="min-h-0 flex-1 overflow-y-auto" data-testid="module-creative"><div className="mx-auto flex max-w-6xl flex-col gap-6 px-8 py-10">
        <header><h1 className="text-32 font-semibold text-ink-1">{t("page.creative")}</h1><p className="mt-2 text-13 text-ink-2">{t("page.creative.about")}</p></header>
        <Tabs label={t("studio.tabs")} ids={["graphics", "qa", "handoffs"] as const} selected={view} onSelect={setView} name={(id) => t(id === "graphics" ? "studio.tab.graphics" : id === "qa" ? "studio.tab.qa" : "studio.tab.handoffs")} />
        {view === "graphics" ? <GraphicsStudio /> : view === "qa" ? <QaStudio /> : <>
            <p className="text-13 text-ink-2">{t("creative.mode")}</p>
            {!can("control-ai") ? <EmptyState icon="lock" title={t("creative.ownerOnly")} /> : <>
                <p className="rounded-card border border-line bg-surface p-4 text-13 text-ink-2">{t("creative.explanation")}</p>
                <label className="flex flex-col gap-2 text-13 text-ink-2">{t("creative.client")}<select className={field} value={focusId ?? ""} onChange={e => setFocusId(e.target.value || null)}><option value="">{t("creative.chooseClient")}</option>{clients?.map(c => <option key={c.id} value={c.id}>{c.name}</option>)}</select></label>
                {focusId && <CreativeClient key={focusId} client={focusId} />}
            </>}
        </>}
    </div></main>;
}

function CreativeClient({ client }: { client: string }) {
    const { t } = useI18n();
    const [rows, setRows] = useState<CreativeHandoff[]>([]);
    const [error, setError] = useState<string | null>(null);
    const [pending, setPending] = useState(false);
    const [loading, setLoading] = useState(true);
    const key = useRef(crypto.randomUUID());
    const refreshKey = () => { key.current = crypto.randomUUID(); };
    useEffect(() => { let active = true; listCreative(client).then(data => { if (active) setRows(data.handoffs); }).catch((e: unknown) => { if (active) setError(e instanceof Error ? e.message : String(e)); }).finally(() => { if (active) setLoading(false); }); return () => { active = false; }; }, [client]);
    const update = (handoff: CreativeHandoff) => setRows(old => [handoff, ...old.filter(row => row.id !== handoff.id)]);
    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const form = event.currentTarget;
        const data = new FormData(form);
        for (const [name, value] of [...data.entries()]) if (value instanceof File && value.size === 0) data.delete(name);
        if (data.get("run_id") === "") data.delete("run_id");
        if (data.get("step_id") === "") data.delete("step_id");
        setPending(true); setError(null);
        try { const result = await prepareCreative(client, data, key.current); update(result.handoff); form.reset(); refreshKey(); } catch (e) { setError(e instanceof Error ? e.message : String(e)); } finally { setPending(false); }
    }
    return <>
        {error && <p role="alert" className="text-13 text-danger">{error}</p>}
        <section className="rounded-card border border-line bg-surface p-5"><h2 className="mb-4 text-18 text-ink-1">{t("creative.prepare")}</h2><form onSubmit={e => { void submit(e); }} onChange={refreshKey} className="flex flex-col gap-4">
            <label className="text-13 text-ink-2">{t("creative.title")}<input data-testid="creative-title" name="title" required maxLength={160} className={field} /></label>
            <label className="text-13 text-ink-2">{t("creative.brief")}<textarea data-testid="creative-brief" name="brief" required maxLength={12000} rows={5} className={field} /></label>
            <label className="text-13 text-ink-2">{t("creative.brand")}<textarea name="brand_kit" maxLength={8000} rows={3} className={field} /></label>
            <div className="grid gap-4 sm:grid-cols-2"><label className="text-13 text-ink-2">{t("creative.run")}<input name="run_id" className={field} /></label><label className="text-13 text-ink-2">{t("creative.step")}<input name="step_id" className={field} /></label></div>
            <label className="text-13 text-ink-2">{t("creative.references")}<input name="references[]" type="file" multiple accept="image/png,image/jpeg,image/webp" className={field} /></label>
            <label className="flex gap-2 text-13 text-ink-2"><input name="references_approved" value="1" type="checkbox" />{t("creative.referenceApproval")}</label>
            <p className="text-12 text-ink-3">{t("creative.limits")}</p>
            <button data-testid="creative-prepare" type="submit" disabled={pending} className={button}>{pending ? t("common.loading") : t("creative.prepare")}</button>
        </form></section>
        {loading && <p role="status" className="text-13 text-ink-3">{t("common.loading")}</p>}
        {!loading && rows.length === 0 && <p className="text-13 text-ink-3">{t("creative.empty")}</p>}
        {rows.map(row => <HandoffCard key={row.id} client={client} row={row} update={update} />)}
    </>;
}

function HandoffCard({ client, row, update }: { client: string; row: CreativeHandoff; update: (row: CreativeHandoff) => void }) {
    const { t } = useI18n();
    const [pending, setPending] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const key = useRef(crypto.randomUUID());
    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault(); const form = event.currentTarget; setPending(true); setError(null);
        try { const result = await importCreative(client, row.id, new FormData(form), key.current); update(result.handoff); form.reset(); key.current = crypto.randomUUID(); } catch (e) { setError(e instanceof Error ? e.message : String(e)); } finally { setPending(false); }
    }
    return <section className="flex flex-col gap-4 rounded-card border border-line bg-surface p-5" aria-label={row.title}>
        <div><h2 className="text-18 text-ink-1">{row.title}</h2><p className="text-12 text-ink-3">{row.status === "review_pending" ? t("creative.reviewPending") : t("creative.awaitingOwner")}</p></div>
        <a href={creativeUrl(client, row.id, "brief")} className={`${button} underline`}>{t("creative.downloadBrief")}</a>
        {row.references.map(ref => <a className="text-13 text-ink-2 underline" key={ref.index} href={creativeUrl(client, row.id, `references/${ref.index}`)}>{t("creative.reference")} {ref.index + 1} · {ref.width} × {ref.height}</a>)}
        {row.outputs.map(output => <div className="border-s-2 border-line-strong ps-3 text-13 text-ink-2" key={output.version}><a className="underline" href={creativeUrl(client, row.id, `outputs/${output.version}`)}>{t("creative.version")} {output.version} · {output.width} × {output.height}</a><p>{output.provenance_note}</p><p className="text-12 text-ink-3">{t("creative.attribution")}</p></div>)}
        {error && <p role="alert" className="text-13 text-danger">{error}</p>}
        <form onSubmit={e => { void submit(e); }} onChange={() => { key.current = crypto.randomUUID(); }} className="flex flex-col gap-3 border-t border-line pt-4">
            <label className="text-13 text-ink-2">{t("creative.output")}<input required name="image" type="file" accept="image/png,image/jpeg,image/webp" className={field} /></label>
            <label className="text-13 text-ink-2">{t("creative.provenance")}<textarea required name="provenance_note" rows={2} maxLength={2000} className={field} /></label>
            <label className="flex gap-2 text-13 text-ink-2"><input required name="owner_confirms_codex" value="1" type="checkbox" />{t("creative.codexConfirmation")}</label>
            <button data-testid="creative-import" disabled={pending} type="submit" className={button}>{pending ? t("common.loading") : t("creative.import")}</button>
        </form>
    </section>;
}
