import { useState, type FormEvent } from "react";
import { approveGate, approveMemory, decideFacts, rejectKit, startOnboarding, type Memory } from "../api/memory";
import { useAuth } from "../auth/auth";
import { useI18n } from "../i18n/i18n";
import { memoryButton as button, memoryField as field } from "./ClientsPage";

const OPEN_RUN = ["queued", "running", "blocked", "awaiting_approval"];
const GATES = ["facts", "brand_kit"] as const;
const valueText = (v: unknown): string => (typeof v === "string" ? v : JSON.stringify(v));
const named = (o: Record<string, unknown>): string => Object.entries(o).map(([k, v]) => `${k}: ${String(v)}`).join(", ");

/**
 * Client onboarding (p2.onboarding): start W1, decide the proposed facts in bulk (approve, or reject
 * with a reason), approve or reject the proposed brand kit, and pass the run's gates. Everything shown
 * comes from the API; the server refuses what the buttons do not (owner only, exact versions, gates
 * that need every proposal decided).
 */
export function OnboardingPanel({ client, memory, onChanged }: { client: string; memory: Memory; onChanged: () => Promise<void> }) {
    const { t } = useI18n();
    const { can } = useAuth();
    const owner = can("control-ai") && can("manage-clients");
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);
    const [key, setKey] = useState(() => crypto.randomUUID());
    const [selected, setSelected] = useState<ReadonlySet<string>>(new Set());
    const [reason, setReason] = useState("");
    const [kitReason, setKitReason] = useState("");

    const fresh = () => setKey(crypto.randomUUID());
    async function act(work: (k: string) => Promise<string | null>) {
        setBusy(true);
        setError(null);
        setNotice(null);
        try {
            const done = await work(key);
            setNotice(done);
            setKey(crypto.randomUUID());
            setSelected(new Set());
            setReason("");
            setKitReason("");
            await onChanged();
        } catch (e) {
            setError(e instanceof Error ? e.message : String(e));
        } finally {
            setBusy(false);
        }
    }

    const run = memory.onboarding?.run ?? null;
    const runOpen = run !== null && OPEN_RUN.includes(run.status);
    // Proposals: facts a run proposed or extraction took from a document. Facts the owner typed are decided in the facts list.
    const pending = memory.facts.filter((f) => f.status === "suspected" && (f.proposed_run_id != null || f.source_ref.startsWith("document:")));
    const runPending = run === null ? 0 : pending.filter((f) => f.proposed_run_id === run.id).length;
    const kits = memory.brand_kits.filter((k) => k.status === "draft" && !memory.brand_kits.some((o) => o.lineage_id === k.lineage_id && o.version > k.version));
    const runKit = run === null ? null : (memory.brand_kits.filter((k) => k.proposed_run_id === run.id).sort((a, b) => b.version - a.version)[0] ?? null);
    const gates = memory.onboarding?.pending_approvals.filter((a) => (GATES as readonly string[]).includes(a.kind)) ?? [];
    const toggle = (id: string) => { setSelected((cur) => { const next = new Set(cur); if (next.has(id)) next.delete(id); else next.add(id); return next; }); fresh(); };
    const allSelected = pending.length > 0 && pending.every((f) => selected.has(f.id));
    const items = pending.filter((f) => selected.has(f.id)).map((f) => ({ id: f.id, expected_version: f.version }));

    function start(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const data = new FormData(event.currentTarget);
        const text = (name: string): string => { const v = data.get(name); return typeof v === "string" ? v : ""; };
        const urls = text("urls").split("\n").map((u) => u.trim()).filter(Boolean);
        const note = text("note").trim();
        void act(async (k) => { await startOnboarding(client, { urls, ...(note ? { note } : {}) }, k); return t("onb.started"); });
    }
    const decide = (decision: "approve" | "reject") => act(async (k) => {
        await decideFacts(client, { decision, ...(decision === "reject" ? { reason: reason.trim() } : {}), items }, k);
        return t("onb.decided", { count: String(items.length) });
    });

    return (
        <section className="rounded-card border border-line bg-surface p-5" aria-labelledby="onb-title" data-testid="onboarding-panel">
            <h2 id="onb-title" className="mb-2 text-18 text-ink-1">{t("onb.title")}</h2>
            <p className="mb-3 text-13 text-ink-3">{t("onb.intro")}</p>
            {error && <p role="alert" className="mb-2 text-danger">{error}</p>}
            {notice && <p role="status" className="mb-2 text-13 text-ink-2">{notice}</p>}
            <p className="mb-3 text-13 text-ink-2" data-testid="onboarding-run">{run ? t("onb.run", { status: run.outcome ? `${run.status} (${run.outcome})` : run.status }) : t("onb.runNone")}</p>

            {owner ? (
                <form onSubmit={start} onChange={fresh} className="mb-5 grid gap-3 sm:grid-cols-2" data-testid="onboarding-form">
                    <label className="text-13 text-ink-2">{t("onb.urls")}<textarea name="urls" rows={3} maxLength={10240} className={field} disabled={runOpen} /></label>
                    <label className="text-13 text-ink-2">{t("onb.note")}<textarea name="note" rows={3} maxLength={1000} className={field} disabled={runOpen} /></label>
                    <p className="text-12 text-ink-3 sm:col-span-2" id="onb-start-hint">{runOpen ? t("onb.openRun") : t("onb.startHint")}</p>
                    <button disabled={busy || runOpen} aria-describedby="onb-start-hint" className={`${button} self-start`} data-testid="onboarding-start">{t("onb.start")}</button>
                </form>
            ) : <p className="mb-5 text-13 text-ink-3">{t("onb.ownerOnly")}</p>}

            <h3 className="mb-2 text-14 text-ink-1">{t("onb.proposedTitle")}</h3>
            {pending.length === 0 && <p className="text-13 text-ink-3">{t("know.noProposed")}</p>}
            {pending.length > 0 && owner && (
                <div className="mb-3 flex flex-wrap items-center gap-3">
                    <label className="flex items-center gap-2 text-13 text-ink-2"><input type="checkbox" checked={allSelected} onChange={() => { setSelected(allSelected ? new Set() : new Set(pending.map((f) => f.id))); fresh(); }} data-testid="select-all-facts" />{t("onb.selectAll")}</label>
                    <span className="text-13 text-ink-3" data-testid="selected-count">{t("onb.selected", { count: String(items.length) })}</span>
                </div>
            )}
            <div className="flex flex-col gap-2">
                {pending.map((f) => (
                    <article key={f.id} data-testid="proposed-fact" className="rounded-control border border-line p-3 text-13 text-ink-2">
                        <div className="flex items-start gap-2">
                            {owner && <input type="checkbox" className="mt-1" checked={selected.has(f.id)} onChange={() => toggle(f.id)} aria-label={t("onb.selectFact", { subject: f.subject, attribute: f.attribute })} />}
                            <div className="min-w-0 flex-1">
                                <strong>{f.subject} · {f.attribute}</strong>
                                <p className="my-1 whitespace-pre-wrap break-words text-ink-1">{valueText(f.value)}</p>
                                <p className="break-words text-12 text-ink-3">{f.source_ref}</p>
                            </div>
                        </div>
                        {owner && <button disabled={busy} className={`${button} mt-2`} onClick={() => { void act(async (k) => { void k; await approveMemory(client, "facts", f.id, f.version); return null; }); }}>{t("memory.approve")}</button>}
                    </article>
                ))}
            </div>
            {pending.length > 0 && owner && (
                <div className="mt-3 flex flex-col gap-2">
                    <label className="text-13 text-ink-2">{t("onb.reason")}<textarea value={reason} onChange={(e) => { setReason(e.target.value); fresh(); }} rows={2} maxLength={500} className={field} data-testid="bulk-reason" /></label>
                    <div className="flex flex-wrap gap-2">
                        <button disabled={busy || items.length === 0} className={button} onClick={() => { void decide("approve"); }} data-testid="bulk-approve">{t("onb.approveSelected")}</button>
                        <button disabled={busy || items.length === 0 || reason.trim() === ""} className={button} onClick={() => { void decide("reject"); }} data-testid="bulk-reject">{t("onb.rejectSelected")}</button>
                    </div>
                    {items.length === 0 ? <p className="text-12 text-ink-3">{t("onb.needSelection")}</p> : reason.trim() === "" && <p className="text-12 text-ink-3">{t("onb.needReason")}</p>}
                </div>
            )}

            <h3 className="mb-2 mt-5 text-14 text-ink-1">{t("onb.kitTitle")}</h3>
            {kits.length === 0 && <p className="text-13 text-ink-3">{t("onb.noKit")}</p>}
            {kits.map((k) => (
                <article key={k.id} data-testid="proposed-kit" className="mb-2 rounded-control border border-line p-3 text-13 text-ink-2">
                    <p><strong>{t("onb.kit.colors")}:</strong> {named(k.colors)}</p>
                    <p><strong>{t("onb.kit.typography")}:</strong> {named(k.typography)}</p>
                    <p className="whitespace-pre-wrap break-words"><strong>{t("onb.kit.tone")}:</strong> {k.tone}</p>
                    <p><strong>{t("onb.kit.languages")}:</strong> {k.languages.join(", ")}</p>
                    {owner && (
                        <div className="mt-2 flex flex-col gap-2">
                            <label className="text-13 text-ink-2">{t("onb.kitReason")}<input value={kitReason} onChange={(e) => { setKitReason(e.target.value); fresh(); }} maxLength={500} className={field} /></label>
                            <div className="flex flex-wrap gap-2">
                                <button disabled={busy} className={button} onClick={() => { void act(async () => { await approveMemory(client, "brand-kits", k.id, k.version); return null; }); }} data-testid="kit-approve">{t("onb.kitApprove")}</button>
                                <button disabled={busy || kitReason.trim() === ""} className={button} onClick={() => { void act(async (key2) => { await rejectKit(client, k.id, { reason: kitReason.trim(), expected_version: k.version }, key2); return null; }); }} data-testid="kit-reject">{t("onb.kitReject")}</button>
                            </div>
                            {kitReason.trim() === "" && <p className="text-12 text-ink-3">{t("onb.needReason")}</p>}
                        </div>
                    )}
                </article>
            ))}

            <h3 className="mb-2 mt-5 text-14 text-ink-1">{t("onb.gates")}</h3>
            {gates.length === 0 && <p className="text-13 text-ink-3">{t("onb.noGates")}</p>}
            {gates.map((g) => {
                const kind = g.kind as (typeof GATES)[number];
                const waiting = kind === "facts" ? runPending > 0 : runKit?.status !== "approved";
                return (
                    <div key={g.id} data-testid="onboarding-gate" className="mb-2 flex flex-wrap items-center gap-3 text-13 text-ink-2">
                        <strong>{t(`onb.gate.${kind}`)}</strong>
                        {owner && <button disabled={busy || waiting} aria-describedby={`gate-hint-${g.id}`} className={button} onClick={() => { void act(async (k) => { await approveGate(g.id, k); return null; }); }}>{t("onb.gateApprove")}</button>}
                        {waiting && <span id={`gate-hint-${g.id}`} className="text-12 text-ink-3">{t(`onb.gateWait.${kind}`)}</span>}
                    </div>
                );
            })}
        </section>
    );
}
