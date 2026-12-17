import { useState, type FormEvent } from "react";
import { approveLesson, archiveGlossary, archiveLesson, documentText, retryDocument, uploadDocument, writeGlossary, writeLesson, type Memory } from "../api/memory";
import { useAuth } from "../auth/auth";
import { useI18n } from "../i18n/i18n";
import { memoryButton as button, memoryField as field } from "./ClientsPage";
import { OnboardingPanel } from "./Onboarding";

const textOf = (data: FormData, name: string): string => { const value = data.get(name); return typeof value === "string" ? value : ""; };
const optional = (data: FormData, name: string): string | null => textOf(data, name).trim() || null;
const RETRYABLE = ["extractor_unavailable", "needs_manual_text", "failed"];
const STATUSES = ["uploaded", "extracting", "extracted", "extractor_unavailable", "needs_manual_text", "failed"] as const;
const RULES = ["use", "avoid", "translate"] as const;
const KINDS = ["do", "avoid", "observation"] as const;

/** Documents, proposed facts, glossary and lessons of the Knowledge tab (p2.knowledge). Every state shown comes from the API. */
export function KnowledgeEngine({ client, memory, onChanged }: { client: string; memory: Memory; onChanged: () => Promise<void> }) {
    const { t } = useI18n(); const { can } = useAuth(); const [busy, setBusy] = useState(false); const [error, setError] = useState<string | null>(null);
    const [key, setKey] = useState(() => crypto.randomUUID());
    async function action(work: (key: string) => Promise<unknown>) { setBusy(true); setError(null); try { await work(key); setKey(crypto.randomUUID()); await onChanged(); } catch (e) { setError(e instanceof Error ? e.message : String(e)); } finally { setBusy(false); } }
    const resetKey = () => { setKey(crypto.randomUUID()); };
    const submit = (work: (data: FormData, k: string) => Promise<unknown>) => (event: FormEvent<HTMLFormElement>) => { event.preventDefault(); const form = event.currentTarget; const data = new FormData(form); void action(async k => { await work(data, k); form.reset(); }); };
    const provider = memory.engine?.embedding_provider;
    const manage = can("manage-clients");
    return <>{error && <p role="alert" className="text-danger">{error}</p>}
        {provider && <p data-testid="embedding-status" className="text-13 text-ink-2">{provider.status === "ready" ? t("know.provider.ready", { indexed: String(memory.engine?.indexed_facts ?? 0), eligible: String(memory.engine?.eligible_facts ?? 0), model: provider.model }) : t("know.provider.off", { reason: provider.reason ?? "" })}</p>}
        <section className="rounded-card border border-line bg-surface p-5" aria-labelledby="know-documents"><h2 id="know-documents" className="mb-4 text-18 text-ink-1">{t("know.documents")}</h2>
            {memory.documents.length === 0 && <p className="text-13 text-ink-3">{t("know.noDocuments")}</p>}
            <div className="flex flex-col gap-3">{memory.documents.map(doc => <article key={doc.id} data-testid="document-row" className="rounded-control border border-line p-3 text-13 text-ink-2"><div className="flex flex-wrap justify-between gap-2"><strong>{doc.title} · {doc.kind}</strong><span data-testid="document-status">{(STATUSES as readonly string[]).includes(doc.status) ? t(`know.status.${doc.status as (typeof STATUSES)[number]}`) : doc.status}</span></div>
                {doc.status_note && <p className="my-1 break-words">{doc.status_note}</p>}{doc.extractor && <p className="text-12 text-ink-3">{doc.extractor}</p>}
                {manage && RETRYABLE.includes(doc.status) && <div className="mt-2 flex flex-col gap-2"><button disabled={busy} className={`${button} self-start`} onClick={() => { void action(k => retryDocument(client, doc.id, k)); }}>{t("know.retry")}</button>
                    <form onSubmit={submit((data, k) => documentText(client, doc.id, textOf(data, "text"), k))} onChange={resetKey} className="flex flex-col gap-2"><label className="text-13 text-ink-2">{t("know.manualText")}<textarea required name="text" rows={4} maxLength={200000} className={field} /></label><button disabled={busy} className={`${button} self-start`}>{t("know.saveText")}</button></form></div>}
            </article>)}</div>
            {manage && <form onSubmit={submit((data, k) => uploadDocument(client, data, k))} onChange={resetKey} className="mt-5 grid gap-3 sm:grid-cols-2" data-testid="document-form">
                <label className="text-13 text-ink-2">{t("know.docFile")}<input required type="file" name="file" accept="application/pdf,image/png,image/jpeg,image/webp" className={field} /></label>
                <label className="text-13 text-ink-2">{t("know.docTitle")}<input required name="title" maxLength={200} className={field} /></label>
                <label className="text-13 text-ink-2">{t("know.docLanguage")}<select name="locale" defaultValue="ckb" className={field}>{["en", "ckb", "ar"].map(v => <option key={v}>{v}</option>)}</select></label>
                <button disabled={busy} className={`${button} self-end`} data-testid="document-upload">{t("know.docUpload")}</button></form>}
        </section>
        <OnboardingPanel client={client} memory={memory} onChanged={onChanged} />
        <section className="rounded-card border border-line bg-surface p-5" aria-labelledby="know-glossary"><h2 id="know-glossary" className="mb-4 text-18 text-ink-1">{t("know.glossary")}</h2>
            {memory.glossary.length === 0 && <p className="text-13 text-ink-3">{t("know.noGlossary")}</p>}
            <div className="flex flex-col gap-2">{memory.glossary.map(g => <article key={g.id} data-testid="glossary-row" className="flex flex-wrap items-center justify-between gap-2 rounded-control border border-line p-3 text-13 text-ink-2"><span><strong>{g.term}</strong> · {g.locale} · {t(`know.rule.${g.rule as (typeof RULES)[number]}`)}{g.preferred && ` → ${g.preferred}`}{g.note && ` (${g.note})`}</span>
                {manage && <button disabled={busy} className={button} onClick={() => { void action(k => archiveGlossary(client, g.id, k)); }}>{t("know.archive")}</button>}</article>)}</div>
            {manage && <form onSubmit={submit((data, k) => writeGlossary(client, { term: textOf(data, "term").trim(), locale: data.get("locale"), rule: data.get("rule"), preferred: optional(data, "preferred"), note: optional(data, "note") }, k))} onChange={resetKey} className="mt-5 grid gap-3 sm:grid-cols-2" data-testid="glossary-form">
                <label className="text-13 text-ink-2">{t("know.term")}<input required name="term" maxLength={160} className={field} /></label>
                <label className="text-13 text-ink-2">{t("memory.language")}<select name="locale" defaultValue="ckb" className={field}>{["en", "ckb", "ar"].map(v => <option key={v}>{v}</option>)}</select></label>
                <label className="text-13 text-ink-2">{t("know.rule")}<select name="rule" className={field}>{RULES.map(v => <option key={v} value={v}>{t(`know.rule.${v}`)}</option>)}</select></label>
                <label className="text-13 text-ink-2">{t("know.preferred")}<input name="preferred" maxLength={300} className={field} /></label>
                <label className="text-13 text-ink-2 sm:col-span-2">{t("know.note")}<input name="note" maxLength={1000} className={field} /></label>
                <button disabled={busy} className={button} data-testid="glossary-save">{t("know.addTerm")}</button></form>}
        </section>
        <section className="rounded-card border border-line bg-surface p-5" aria-labelledby="know-lessons"><h2 id="know-lessons" className="mb-4 text-18 text-ink-1">{t("know.lessons")}</h2>
            {memory.lessons.length === 0 && <p className="text-13 text-ink-3">{t("know.noLessons")}</p>}
            <div className="flex flex-col gap-2">{memory.lessons.map(l => <article key={l.id} data-testid="lesson-row" className="rounded-control border border-line p-3 text-13 text-ink-2"><div className="flex flex-wrap justify-between gap-2"><strong>{l.title} · {t(`know.kind.${l.kind as (typeof KINDS)[number]}`)}</strong><span>{t(l.status === "approved" ? "memory.approved" : "know.notApproved")}</span></div><p className="my-1 whitespace-pre-wrap break-words text-ink-1">{l.body}</p>
                <div className="flex gap-2">{can("control-ai") && l.status !== "approved" && <button disabled={busy} className={button} onClick={() => { void action(k => approveLesson(client, l.id, k)); }}>{t("memory.approve")}</button>}{manage && <button disabled={busy} className={button} onClick={() => { void action(k => archiveLesson(client, l.id, k)); }}>{t("know.archive")}</button>}</div></article>)}</div>
            {manage && <form onSubmit={submit((data, k) => writeLesson(client, { title: textOf(data, "title").trim(), body: textOf(data, "body").trim(), kind: data.get("kind") }, k))} onChange={resetKey} className="mt-5 grid gap-3 sm:grid-cols-2" data-testid="lesson-form">
                <label className="text-13 text-ink-2">{t("know.lessonTitle")}<input required name="title" maxLength={200} className={field} /></label>
                <label className="text-13 text-ink-2">{t("know.lessonKind")}<select name="kind" className={field}>{KINDS.map(v => <option key={v} value={v}>{t(`know.kind.${v}`)}</option>)}</select></label>
                <label className="text-13 text-ink-2 sm:col-span-2">{t("know.lessonBody")}<textarea required name="body" rows={3} maxLength={8000} className={field} /></label>
                <button disabled={busy} className={button} data-testid="lesson-save">{t("know.addLesson")}</button></form>}
        </section>
    </>;
}
