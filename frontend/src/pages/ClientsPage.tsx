import { useRef, useState, type FormEvent } from "react";
import { createClient, updateClient } from "../api/memory";
import { useAuth } from "../auth/auth";
import { useI18n } from "../i18n/i18n";
import { useClients } from "../state/clients";
import type { Client } from "../api/schemas";
import { ClientDetail } from "./ClientDetail";
export const memoryField = "mt-1 w-full rounded-control border border-line-strong bg-raised px-3 py-2 text-13 text-ink-1 focus-visible:outline-2 focus-visible:outline-accent";
export const memoryButton = "rounded-control border border-line-strong bg-raised px-3 py-2 text-13 text-ink-1 hover:bg-surface disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-accent";
export function ClientsPage() {
    const { clients, error, retry, focusId, setFocusId } = useClients();
    const { can } = useAuth(); const { t } = useI18n();
    const selected = clients?.find(c => c.id === focusId);
    return <main id="main" data-testid="clients-page" className="flex-1 overflow-y-auto p-6"><div className="mx-auto grid max-w-6xl gap-6 lg:grid-cols-[280px_1fr]">
        <aside><h1 className="mb-4 text-24 text-ink-1">{t("page.clients")}</h1>{error && <p role="alert">{error}</p>}{clients?.map(c => <button key={c.id} onClick={() => setFocusId(c.id)} className={`${memoryButton} mb-2 w-full text-start`} aria-pressed={c.id === focusId}>{c.name}<span className="block text-12 text-ink-3">{c.sector} · {c.city}</span></button>)}<button className={memoryButton} onClick={() => setFocusId(null)}>{t("memory.newClient")}</button></aside>
        <section className="rounded-card border border-line bg-surface p-5">{selected ? <ClientDetail key={selected.id} client={selected} saved={id => { retry(); setFocusId(id); }} />
            : can("manage-clients") ? <ClientForm key="new" saved={id => { retry(); setFocusId(id); }} /> : <p>{t("memory.chooseClient")}</p>}
        </section>
    </div></main>;
}
export function ClientForm({ client, saved, bare = false }: { client?: Client; saved: (id: string) => void; bare?: boolean }) {
    const { t } = useI18n(); const key = useRef(crypto.randomUUID()); const [pending, setPending] = useState(false); const [error, setError] = useState<string | null>(null);
    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault(); const form = new FormData(event.currentTarget); setPending(true); setError(null);
        const body = { name: form.get("name"), sector: form.get("sector") || null, city: form.get("city") || null, languages: form.getAll("languages"), timezone: form.get("timezone"), ...(client ? { expected_updated_at: client.updated_at, status: form.get("status") } : {}) };
        try { const result = client ? await updateClient(client.id, body, key.current) : await createClient(body, key.current); saved(result.id); key.current = crypto.randomUUID(); } catch (e) { setError(e instanceof Error ? e.message : String(e)); } finally { setPending(false); }
    }
    return <form onSubmit={e => { void submit(e); }} onChange={() => { key.current = crypto.randomUUID(); }} className="flex flex-col gap-4">{!bare && <h2 className="text-18 text-ink-1">{t(client ? "memory.editClient" : "memory.newClient")}</h2>}{error && <p role="alert" className="text-danger">{error}</p>}
        {(["name", "sector", "city", "timezone"] as const).map(name => <label key={name} className="text-13 text-ink-2">{t(`memory.${name}`)}<input data-testid={`client-${name}`} className={memoryField} name={name} required={name === "name" || name === "timezone"} defaultValue={client?.[name] ?? (name === "timezone" ? "Asia/Baghdad" : "")} maxLength={name === "name" ? 200 : 120} /></label>)}
        <fieldset className="flex gap-4 text-13 text-ink-2"><legend>{t("memory.languages")}</legend>{["en", "ckb", "ar"].map(lang => <label key={lang}><input type="checkbox" name="languages" value={lang} defaultChecked={(client?.languages ?? ["ckb"]).includes(lang)} /> {lang === "en" ? "English" : lang === "ckb" ? "کوردی" : "العربية"}</label>)}</fieldset>
        {client && <label className="text-13 text-ink-2">{t("memory.status")}<select name="status" defaultValue={client.status} className={memoryField}><option value="active">{t("memory.active")}</option><option value="archived">{t("memory.archived")}</option></select></label>}
        <button className={memoryButton} disabled={pending} data-testid="client-save">{t(pending ? "common.loading" : "memory.save")}</button>
    </form>;
}
