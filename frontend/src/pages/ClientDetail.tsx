import { useEffect, useRef, useState, type FormEvent, type ReactNode } from "react";
import { addDeliverable, createContract, getArchive, getClientCosts, getContacts, getContracts, getLedger, getRollup, getWork, patchContract, recordEntry, saveContact, type Contract } from "../api/clientDetail";
import { listCreative } from "../api/creative";
import type { Client } from "../api/schemas";
import { useAuth } from "../auth/auth";
import { useI18n } from "../i18n/i18n";
import { EmptyState } from "../ui/primitives";
import { ClientForm, memoryButton as button, memoryField as field } from "./ClientsPage";
import { MemoryClient } from "./KnowledgePage";

export const TABS = ["overview", "knowledge", "contract", "work", "archive", "costs"] as const;
export type Tab = (typeof TABS)[number];

/** Loads a resource for a client tab; every tab reads the API and shows loading, error or its honest empty state. */
function useResource<T>(load: () => Promise<T>, deps: readonly unknown[]) {
    const [state, setState] = useState<{ data: T | null; error: string | null }>({ data: null, error: null });
    const [version, setVersion] = useState(0);
    const latest = useRef(load);
    useEffect(() => { latest.current = load; });
    const depKey = JSON.stringify(deps);
    useEffect(() => {
        let active = true;
        latest.current().then(data => { if (active) setState({ data, error: null }); }).catch((e: unknown) => { if (active) setState({ data: null, error: e instanceof Error ? e.message : String(e) }); });
        return () => { active = false; };
    }, [depKey, version]);
    return { ...state, reload: () => setVersion(v => v + 1) };
}

function Status({ error, loading }: { error: string | null; loading: boolean }) {
    const { t } = useI18n();
    if (error) return <p role="alert" className="text-danger">{error}</p>;
    return loading ? <p role="status" className="text-13 text-ink-3">{t("common.loading")}</p> : null;
}

/** A write form with a stable idempotency key per attempt: a retry repeats the key, an edit makes a new one. */
function useWrite(after: () => void) {
    const key = useRef(crypto.randomUUID());
    const [error, setError] = useState<string | null>(null);
    const [pending, setPending] = useState(false);
    async function run(work: (key: string) => Promise<unknown>) {
        setPending(true); setError(null);
        try { await work(key.current); key.current = crypto.randomUUID(); after(); } catch (e) { setError(e instanceof Error ? e.message : String(e)); } finally { setPending(false); }
    }
    return { run, error, pending, fresh: () => { key.current = crypto.randomUUID(); } };
}

const str = (form: FormData, name: string): string => { const v = form.get(name); return typeof v === "string" ? v.trim() : ""; };
const blank = (v: string): string | null => (v === "" ? null : v);
const Section = ({ title, children }: { title: string; children: ReactNode }) => <section className="rounded-card border border-line bg-surface p-5"><h3 className="mb-3 text-16 text-ink-1">{title}</h3>{children}</section>;
const Field = ({ label, children }: { label: string; children: ReactNode }) => <label className="text-13 text-ink-2">{label}{children}</label>;
const th = "px-2 py-1 text-start text-12 font-medium text-ink-3";
const td = "px-2 py-1 text-13 text-ink-1";

export function ClientDetail({ client, saved }: { client: Client; saved: (id: string) => void }) {
    const { t } = useI18n();
    const [tab, setTab] = useState<Tab>("overview");
    const refs = useRef<Record<string, HTMLButtonElement | null>>({});
    function onKey(e: React.KeyboardEvent, index: number) {
        const step = e.key === "ArrowRight" ? 1 : e.key === "ArrowLeft" ? -1 : 0;
        if (step === 0) return;
        e.preventDefault();
        const next = TABS[(index + step + TABS.length) % TABS.length] ?? "overview";
        setTab(next); refs.current[next]?.focus();
    }
    return <div data-testid="client-detail" className="flex flex-col gap-4">
        <header><h2 className="text-20 text-ink-1">{client.name}</h2><p className="text-13 text-ink-3">{[client.sector, client.city].filter(Boolean).join(" · ")}</p></header>
        <div role="tablist" aria-label={t("client.tabs")} className="flex flex-wrap gap-2 border-b border-line pb-2">
            {TABS.map((id, i) => <button key={id} ref={el => { refs.current[id] = el; }} role="tab" id={`client-tab-${id}`} aria-selected={tab === id} aria-controls="client-tabpanel" tabIndex={tab === id ? 0 : -1} onClick={() => setTab(id)} onKeyDown={e => onKey(e, i)}
                className={`${button} ${tab === id ? "border-accent" : ""}`}>{t(`client.tab.${id}`)}</button>)}
        </div>
        <div role="tabpanel" id="client-tabpanel" aria-labelledby={`client-tab-${tab}`} className="flex flex-col gap-4">
            {tab === "overview" && <Overview client={client} saved={saved} />}
            {tab === "knowledge" && <MemoryClient key={client.id} client={client.id} />}
            {tab === "contract" && <ContractTab clientId={client.id} timezone={client.timezone} />}
            {tab === "work" && <WorkTab clientId={client.id} />}
            {tab === "archive" && <ArchiveTab clientId={client.id} />}
            {tab === "costs" && <CostsTab clientId={client.id} />}
        </div>
    </div>;
}

function Overview({ client, saved }: { client: Client; saved: (id: string) => void }) {
    const { t } = useI18n(); const { can } = useAuth();
    const contacts = useResource(() => getContacts(client.id), [client.id]);
    const write = useWrite(() => { contacts.reload(); });
    const owner = can("control-ai");
    async function add(event: FormEvent<HTMLFormElement>) {
        event.preventDefault(); const form = event.currentTarget; const data = new FormData(form);
        await write.run(async key => { await saveContact(client.id, { name: str(data, "name"), role: blank(str(data, "role")), email: blank(str(data, "email")), phone: blank(str(data, "phone")), preferred_language: blank(str(data, "preferred_language")), is_primary: data.get("is_primary") === "on" }, key); form.reset(); });
    }
    return <>
        {can("manage-clients") ? <Section title={t("memory.editClient")}><ClientForm key={`${client.id}:${client.updated_at ?? ""}`} client={client} saved={saved} bare /></Section>
            : <Section title={t("client.profile")}><p className="text-13 text-ink-2">{[client.sector, client.city, client.timezone].filter(Boolean).join(" · ")}</p></Section>}
        <Section title={t("client.contacts")}>
            {!owner ? <p className="text-13 text-ink-3">{t("client.ownerOnly")}</p> : <>
                <Status error={contacts.error} loading={contacts.data === null} />
                {contacts.data?.contacts.length === 0 && <EmptyState compact icon="clients" title={t("client.contactsEmpty")}>{t("client.contactsEmptyHint")}</EmptyState>}
                <ul className="flex flex-col gap-2">{contacts.data?.contacts.map(c => <li key={c.id} className="text-13 text-ink-2"><span className="text-ink-1">{c.name}</span>{c.is_primary && <span className="ms-2 text-12 text-signal">{t("client.primary")}</span>}<span className="block text-12 text-ink-3">{[c.role, c.email, c.phone, c.preferred_language].filter(Boolean).join(" · ")}</span></li>)}</ul>
                <form onSubmit={e => { void add(e); }} onChange={write.fresh} className="mt-4 grid gap-3 sm:grid-cols-2">
                    {write.error && <p role="alert" className="text-danger sm:col-span-2">{write.error}</p>}
                    <Field label={t("client.contactName")}><input name="name" required maxLength={200} className={field} /></Field>
                    <Field label={t("client.contactRole")}><input name="role" maxLength={120} className={field} /></Field>
                    <Field label={t("client.contactEmail")}><input name="email" type="email" maxLength={254} className={field} /></Field>
                    <Field label={t("client.contactPhone")}><input name="phone" maxLength={40} className={field} /></Field>
                    <Field label={t("client.contactLanguage")}><select name="preferred_language" defaultValue="" className={field}><option value="">—</option><option value="en">English</option><option value="ckb">کوردی</option><option value="ar">العربية</option></select></Field>
                    <label className="flex items-center gap-2 text-13 text-ink-2"><input type="checkbox" name="is_primary" />{t("client.primary")}</label>
                    <button className={button} disabled={write.pending}>{t("client.addContact")}</button>
                </form></>}
        </Section>
    </>;
}

const money = (m: { amount: string; currency: string }) => `⁦${m.amount} ${m.currency}⁩`;
const ENTRY_TYPES = ["planned", "delivered", "approved", "carried_over", "adjusted"] as const;

function ContractTab({ clientId, timezone }: { clientId: string; timezone: string | null }) {
    const { t } = useI18n(); const { can } = useAuth();
    const owner = can("control-ai");
    const contracts = useResource(() => owner ? getContracts(clientId) : Promise.resolve(null), [clientId, owner]);
    const [selected, setSelected] = useState<string | null>(null);
    const create = useWrite(() => { contracts.reload(); });
    if (!owner) return <p className="text-13 text-ink-3">{t("client.ownerOnly")}</p>;
    const list = contracts.data?.contracts ?? [];
    const current = list.find(c => c.id === selected) ?? list[0];
    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault(); const form = event.currentTarget; const data = new FormData(form);
        await create.run(async key => { const made = await createContract(clientId, { title: str(data, "title"), starts_on: str(data, "starts_on"), ends_on: blank(str(data, "ends_on")), period_unit: "month", status: str(data, "status"), value: { amount: str(data, "amount"), currency: str(data, "currency") } }, key); setSelected(made.contract.id); form.reset(); });
    }
    return <>
        <Status error={contracts.error} loading={contracts.data === null && contracts.error === null} />
        {contracts.data && list.length === 0 && <EmptyState icon="clients" title={t("client.contractsEmpty")}>{t("client.contractsEmptyHint")}</EmptyState>}
        {list.length > 0 && <div className="flex flex-wrap gap-2" role="group" aria-label={t("client.contracts")}>{list.map(c => <button key={c.id} className={`${button} ${c.id === current?.id ? "border-accent" : ""}`} aria-pressed={c.id === current?.id} onClick={() => setSelected(c.id)}>{c.title}<span className="ms-2 text-12 text-ink-3">{t(`client.status.${c.status}`)}</span></button>)}</div>}
        {current && <ContractView key={current.id} clientId={clientId} contract={current} timezone={timezone} changed={contracts.reload} />}
        <Section title={t("client.newContract")}>
            <form onSubmit={e => { void submit(e); }} onChange={create.fresh} className="grid gap-3 sm:grid-cols-2">
                {create.error && <p role="alert" className="text-danger sm:col-span-2">{create.error}</p>}
                <Field label={t("client.contractTitle")}><input name="title" required maxLength={200} className={field} /></Field>
                <Field label={t("client.status")}><select name="status" defaultValue="draft" className={field}><option value="draft">{t("client.status.draft")}</option><option value="active">{t("client.status.active")}</option></select></Field>
                <Field label={t("client.startsOn")}><input name="starts_on" type="date" required className={field} /></Field>
                <Field label={t("client.endsOn")}><input name="ends_on" type="date" className={field} /></Field>
                <Field label={t("client.feePerMonth")}><input name="amount" required inputMode="decimal" pattern="\d+(\.\d{1,3})?" className={field} /></Field>
                <Field label={t("client.currency")}><select name="currency" defaultValue="USD" className={field}><option>USD</option><option>EUR</option><option>IQD</option></select></Field>
                <button className={button} disabled={create.pending} data-testid="contract-save">{t("client.saveContract")}</button>
            </form>
        </Section>
    </>;
}

function ContractView({ clientId, contract, timezone, changed }: { clientId: string; contract: Contract; timezone: string | null; changed: () => void }) {
    const { t } = useI18n();
    const rollup = useResource(() => getRollup(clientId, contract.id), [clientId, contract.id, contract.deliverables.length]);
    const ledger = useResource(() => getLedger(clientId, contract.id), [clientId, contract.id, contract.deliverables.length]);
    const reloadAll = () => { rollup.reload(); ledger.reload(); };
    const statusWrite = useWrite(changed);
    const deliverable = useWrite(changed);
    const entry = useWrite(reloadAll);
    const today = new Intl.DateTimeFormat("en-CA", { timeZone: timezone ?? "UTC" }).format(new Date());
    const kinds = new Map(contract.deliverables.map(d => [d.id, d.kind]));
    const editable = contract.status === "active" || contract.status === "ended";
    return <div className="flex flex-col gap-4" data-testid="contract-view">
        <Section title={contract.title}>
            <p className="text-13 text-ink-2">{contract.starts_on} → {contract.ends_on ?? t("client.openEnded")} · {money(contract.value)} / {t("client.month")}</p>
            {statusWrite.error && <p role="alert" className="text-danger">{statusWrite.error}</p>}
            <label className="mt-3 block text-13 text-ink-2">{t("client.status")}<select value={contract.status} disabled={statusWrite.pending} className={field} onChange={e => { void statusWrite.run(key => patchContract(clientId, contract.id, { status: e.target.value }, key)); }}>{(["draft", "active", "ended", "cancelled"] as const).map(s => <option key={s} value={s}>{t(`client.status.${s}`)}</option>)}</select></label>
        </Section>
        <Section title={t("client.deliverables")}>
            {contract.deliverables.length === 0 && <EmptyState compact icon="clients" title={t("client.deliverablesEmpty")}>{t("client.deliverablesEmptyHint")}</EmptyState>}
            <ul className="text-13 text-ink-2">{contract.deliverables.map(d => <li key={d.id}>{d.kind} × {d.quantity_per_period} / {t("client.month")}</li>)}</ul>
            {deliverable.error && <p role="alert" className="text-danger">{deliverable.error}</p>}
            <form className="mt-3 flex flex-wrap items-end gap-3" onChange={deliverable.fresh} onSubmit={e => { e.preventDefault(); const form = e.currentTarget; const data = new FormData(form); void deliverable.run(async key => { await addDeliverable(clientId, contract.id, { kind: str(data, "kind"), quantity_per_period: Number(str(data, "quantity")) }, key); form.reset(); }); }}>
                <Field label={t("client.kind")}><input name="kind" required pattern="[a-z][a-z0-9_]{0,39}" placeholder="reel" className={field} /></Field>
                <Field label={t("client.quantityPerMonth")}><input name="quantity" type="number" min={1} max={10000} required className={field} /></Field>
                <button className={button} disabled={deliverable.pending}>{t("client.addDeliverable")}</button>
            </form>
        </Section>
        <Section title={t("client.rollup")}>
            <Status error={rollup.error} loading={rollup.data === null && rollup.error === null} />
            {rollup.data && (rollup.data.periods.length === 0 || contract.deliverables.length === 0) && <EmptyState compact icon="clients" title={t("client.rollupEmpty")}>{t("client.rollupEmptyHint")}</EmptyState>}
            {rollup.data && contract.deliverables.length > 0 && rollup.data.periods.length > 0 && <div className="overflow-x-auto"><table className="w-full" data-testid="rollup-table"><caption className="sr-only">{t("client.rollup")}</caption>
                <thead><tr>{(["period", "kind", "owed", "planned", "delivered", "approved", "carriedIn", "carriedOut", "adjusted", "remaining", "overdelivered"] as const).map(h => <th key={h} scope="col" className={th}>{t(`client.col.${h}`)}</th>)}</tr></thead>
                <tbody>{[...rollup.data.periods].reverse().flatMap(p => p.deliverables.map(r => <tr key={p.period_start + r.deliverable_id} className="border-t border-line">
                    <td className={td}>{p.period_start}</td><td className={td}>{r.kind}</td><td className={td}>{r.owed}</td><td className={td}>{r.planned}</td><td className={td}>{r.delivered}</td><td className={td}>{r.approved}</td><td className={td}>{r.carried_in}</td><td className={td}>{r.carried_out}</td><td className={td}>{r.adjusted}</td><td className={td}>{r.remaining}</td><td className={td}>{r.overdelivered}</td></tr>))}</tbody></table></div>}
        </Section>
        <Section title={t("client.ledger")}>
            {!editable && <p className="text-13 text-ink-3">{t("client.ledgerInactive")}</p>}
            {editable && contract.deliverables.length > 0 && <form className="mb-4 grid gap-3 sm:grid-cols-2" onChange={entry.fresh} onSubmit={e => { e.preventDefault(); const form = e.currentTarget; const data = new FormData(form); void entry.run(async key => { await recordEntry(clientId, contract.id, { deliverable_id: str(data, "deliverable_id"), on: str(data, "on"), entry_type: str(data, "entry_type"), quantity: Number(str(data, "quantity")), reason: str(data, "reason") }, key); form.reset(); }); }}>
                {entry.error && <p role="alert" className="text-danger sm:col-span-2">{entry.error}</p>}
                <Field label={t("client.kind")}><select name="deliverable_id" className={field}>{contract.deliverables.map(d => <option key={d.id} value={d.id}>{d.kind}</option>)}</select></Field>
                <Field label={t("client.entryType")}><select name="entry_type" defaultValue="delivered" className={field}>{ENTRY_TYPES.map(x => <option key={x} value={x}>{t(`client.entry.${x}`)}</option>)}</select></Field>
                <Field label={t("client.quantity")}><input name="quantity" type="number" required step={1} className={field} /></Field>
                <Field label={t("client.date")}><input name="on" type="date" required defaultValue={today} className={field} /></Field>
                <div className="sm:col-span-2"><Field label={t("client.reason")}><input name="reason" required maxLength={500} className={field} /></Field></div>
                <button className={button} disabled={entry.pending} data-testid="entry-save">{t("client.recordEntry")}</button>
            </form>}
            <Status error={ledger.error} loading={ledger.data === null && ledger.error === null} />
            {ledger.data?.entries.length === 0 && <p className="text-13 text-ink-3">{t("client.ledgerEmpty")}</p>}
            <ul className="flex flex-col gap-1">{ledger.data?.entries.map(e => <li key={e.id} className="text-13 text-ink-2">{e.occurred_on} · {kinds.get(e.deliverable_id) ?? "?"} · {t(`client.entry.${e.entry_type}`)} {e.quantity > 0 && e.entry_type === "adjusted" ? `+${e.quantity}` : e.quantity} · {e.reason}</li>)}</ul>
        </Section>
    </div>;
}

function WorkTab({ clientId }: { clientId: string }) {
    const { t, formatDateTime, formatUsd } = useI18n();
    const work = useResource(() => getWork(clientId), [clientId]);
    return <>
        <Status error={work.error} loading={work.data === null && work.error === null} />
        {work.data?.runs.length === 0 && <EmptyState icon="work" title={t("client.workEmpty")}>{t("client.workEmptyHint")}</EmptyState>}
        {work.data && work.data.runs.length > 0 && <div className="overflow-x-auto"><table className="w-full"><caption className="sr-only">{t("client.tab.work")}</caption><thead><tr>{(["workflow", "status", "outcome", "cost", "created"] as const).map(h => <th key={h} scope="col" className={th}>{t(`client.col.${h}`)}</th>)}</tr></thead>
            <tbody>{work.data.runs.map(r => <tr key={r.id} className="border-t border-line"><td className={td}>{r.definition_key}</td><td className={td}>{r.status}</td><td className={td}>{r.outcome ?? "–"}</td><td className={td}>{formatUsd(r.cost_usd)}</td><td className={td}>{r.created_at ? formatDateTime(r.created_at) : "–"}</td></tr>)}</tbody></table></div>}
    </>;
}

function ArchiveTab({ clientId }: { clientId: string }) {
    const { t, formatDateTime } = useI18n();
    const artifacts = useResource(() => getArchive(clientId), [clientId]);
    const creative = useResource(() => listCreative(clientId), [clientId]);
    return <>
        <Section title={t("client.approvedArtifacts")}>
            <Status error={artifacts.error} loading={artifacts.data === null && artifacts.error === null} />
            {artifacts.data?.artifacts.length === 0 && <EmptyState compact icon="outputs" title={t("client.archiveEmpty")}>{t("client.archiveEmptyHint")}</EmptyState>}
            <ul className="flex flex-col gap-1">{artifacts.data?.artifacts.map(a => <li key={a.id} className="text-13 text-ink-2"><span className="text-ink-1">{a.title}</span> · {a.kind} · v{a.version}{a.decided_at ? ` · ${formatDateTime(a.decided_at)}` : ""}</li>)}</ul>
        </Section>
        <Section title={t("client.creativeArchive")}>
            <Status error={creative.error} loading={creative.data === null && creative.error === null} />
            {creative.data?.handoffs.length === 0 && <EmptyState compact icon="outputs" title={t("client.creativeEmpty")}>{t("client.creativeEmptyHint")}</EmptyState>}
            <ul className="flex flex-col gap-1">{creative.data?.handoffs.map(h => <li key={h.id} className="text-13 text-ink-2"><span className="text-ink-1">{h.title}</span> · {h.status} · {h.outputs.length}</li>)}</ul>
        </Section>
    </>;
}

function CostsTab({ clientId }: { clientId: string }) {
    const { t, formatDateTime, formatUsd } = useI18n(); const { can } = useAuth();
    const allowed = can("view-costs");
    const costs = useResource(() => allowed ? getClientCosts(clientId) : Promise.resolve(null), [clientId, allowed]);
    if (!allowed) return <p className="text-13 text-ink-3">{t("client.costsDenied")}</p>;
    return <>
        <Status error={costs.error} loading={costs.data === null && costs.error === null} />
        {costs.data && <p className="text-13 text-ink-2">{t("client.costsEstimate")} <strong className="text-ink-1" data-testid="client-cost-total">{formatUsd(costs.data.totals.usd_estimate)}</strong></p>}
        {costs.data?.entries.length === 0 && <EmptyState icon="gauge" title={t("client.costsEmpty")}>{t("client.costsEmptyHint")}</EmptyState>}
        {costs.data && costs.data.entries.length > 0 && <div className="overflow-x-auto"><table className="w-full"><caption className="sr-only">{t("client.tab.costs")}</caption><thead><tr>{(["time", "provider", "model", "operation", "estimate"] as const).map(h => <th key={h} scope="col" className={th}>{t(`client.col.${h}`)}</th>)}</tr></thead>
            <tbody>{costs.data.entries.map(e => <tr key={e.id} className="border-t border-line"><td className={td}>{formatDateTime(e.occurred_at)}</td><td className={td}>{e.provider}</td><td className={td}>{e.model ?? "–"}</td><td className={td}>{e.operation ?? "–"}</td><td className={td}>{formatUsd(e.usd_estimate)}</td></tr>)}</tbody></table></div>}
        {costs.data?.has_more && <p className="text-12 text-ink-3">{t("client.costsMore")}</p>}
    </>;
}
