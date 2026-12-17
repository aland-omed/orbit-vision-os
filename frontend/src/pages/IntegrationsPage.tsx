import type { MessageKey } from "../i18n/en";
import { useI18n } from "../i18n/i18n";
import { Icon } from "../ui/Icon";

/**
 * The platforms named in docs/PROTOCOLS.md, docs/LIMITATIONS.md and the phase 6 plan. Each is in
 * test mode with its documented reason. There is no `GET /integrations` yet (p6.integrations), so
 * this page states what the repository documents and never a connection state it did not read.
 * `appCreation: "owner"` marks platforms whose developer app a person must create (LIMITATIONS.md).
 */
const PLATFORMS = [
    { id: "meta", appCreation: "owner" },
    { id: "tiktok", appCreation: "owner" },
    { id: "youtube", appCreation: "later" },
    { id: "google_ads", appCreation: "later" },
    { id: "meta_ad_library", appCreation: "none" },
    { id: "google_trends", appCreation: "none" },
    { id: "brave_search", appCreation: "none" },
] as const;

export function IntegrationsPage() {
    const { t } = useI18n();
    const m = (id: string, part: string) => `int.${id}.${part}` as MessageKey;

    return (
        <main id="main" className="min-h-0 flex-1 overflow-y-auto" data-testid="module-integrations">
            <div className="mx-auto flex max-w-6xl flex-col gap-6 px-8 py-10">
                <header className="flex flex-col gap-2">
                    <p className="text-12 font-medium text-ink-3">{t("nav.group.system")}</p>
                    <h1 className="text-32 font-semibold tracking-[-0.015em] text-ink-1">{t("int.title")}</h1>
                    <p className="max-w-[70ch] text-13 text-ink-2">{t("int.intro")}</p>
                    <p className="max-w-[70ch] text-12 text-ink-3">{t("int.source")}</p>
                </header>

                <ul className="grid gap-4 md:grid-cols-2" aria-label={t("int.title")}>
                    {PLATFORMS.map((p) => (
                        <li key={p.id} className="flex flex-col gap-3 rounded-card border border-line bg-surface p-5" data-testid="integration-card" data-platform={p.id}>
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <h2 className="text-16 font-semibold text-ink-1">{t(m(p.id, "name"))}</h2>
                                <span className="inline-flex items-center gap-1.5 rounded-chip border border-signal/50 bg-signal/10 px-2 py-0.5 text-12 font-medium text-signal" data-testid="test-mode-label">
                                    <Icon name="dot" size={10} />
                                    {t("int.testMode")}
                                </span>
                            </div>
                            <p className="text-12 text-ink-3">{t("int.notConnected")}</p>
                            <dl className="flex flex-col gap-2 text-13">
                                <div>
                                    <dt className="text-12 text-ink-3">{t("int.reason")}</dt>
                                    <dd className="text-ink-1">{t(m(p.id, "reason"))}</dd>
                                </div>
                                <div>
                                    <dt className="text-12 text-ink-3">{t("int.review")}</dt>
                                    <dd className="text-ink-2">{t(m(p.id, "review"))}</dd>
                                </div>
                                <div>
                                    <dt className="text-12 text-ink-3">{t("int.appId")}</dt>
                                    <dd className="text-ink-2">{p.appCreation === "owner" ? t("int.appIdNone") : t("int.appIdNA")}</dd>
                                </div>
                                <div>
                                    <dt className="text-12 text-ink-3">{t("int.unlocks")}</dt>
                                    <dd className="text-ink-2">{t(m(p.id, "unlocks"))}</dd>
                                </div>
                            </dl>
                            <div className="flex flex-col gap-1.5">
                                <button type="button" disabled aria-describedby={`int-why-${p.id}`} className="w-fit cursor-not-allowed rounded-chip border border-line px-3 py-1.5 text-13 text-ink-3">
                                    {t("int.connect")}
                                </button>
                                <p id={`int-why-${p.id}`} className="text-12 text-ink-3">{p.appCreation === "owner" ? t("int.connectHumanFirst") : t("int.connectUnavailable")}</p>
                            </div>
                        </li>
                    ))}
                </ul>
            </div>
        </main>
    );
}
