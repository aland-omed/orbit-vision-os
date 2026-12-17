import { useState } from "react";
import {
    type TemplateDetail,
    type TemplateList,
    type TemplateRow,
    type TemplateVersionDetail,
    fetchTemplate,
    fetchTemplates,
    fixtureImageUrl,
} from "../api/templates";
import { useAuth } from "../auth/auth";
import { useI18n } from "../i18n/i18n";
import type { MessageKey } from "../i18n/en";
import { EmptyState } from "../ui/primitives";
import { TemplateTasks } from "./TemplateTasks";
import { Tabs, tabButton, useLoad } from "./templateStudioShared";

const LOCALES = ["ckb", "ar", "en"] as const;
const STATUS_TONE: Record<string, string> = { pass: "text-signal", fail: "text-danger", error: "text-danger", pending: "text-ink-3" };

function StatusBadge({ status }: { status: string }) {
    const { t } = useI18n();
    return (
        <span data-testid="status-badge" data-status={status} className={`text-12 font-medium ${STATUS_TONE[status] ?? "text-ink-3"}`}>
            {t(`templates.status.${status}` as MessageKey)}
        </span>
    );
}

/** Template registry (p3.templates): templates, tested versions and the fixture render gallery, from persisted rows only. */
export function TemplateRegistry() {
    const { t } = useI18n();
    const { can } = useAuth();
    const allowed = can("view-office");
    const list = useLoad<TemplateList>(allowed ? fetchTemplates : null, allowed ? "list" : "off");
    const [selectedId, setSelectedId] = useState<string | null>(null);
    const [view, setView] = useState<"registry" | "tasks">("registry");
    const templates = list.data?.templates ?? [];
    const activeId = selectedId ?? templates[0]?.id ?? null;

    return (
        <main id="main" className="min-h-0 flex-1 overflow-y-auto" data-testid="module-templates">
            <div className="mx-auto flex max-w-7xl flex-col gap-6 px-8 py-10">
                <header className="flex flex-col gap-2">
                    <p className="text-12 font-medium text-ink-3">{t("nav.group.studio")}</p>
                    <h1 className="text-32 font-semibold tracking-[-0.015em] text-ink-1">{t("page.templates")}</h1>
                    <p className="text-13 text-ink-2">{t("page.templates.about")}</p>
                </header>
                {allowed && <Tabs label={t("tasks.views")} ids={["registry", "tasks"] as const} selected={view} onSelect={setView} name={(id) => t(id === "tasks" ? "tasks.tab" : "tasks.tab.registry")} />}
                {!allowed ? (
                    <EmptyState icon="lock" title={t("templates.noAccess")} />
                ) : view === "tasks" ? (
                    <TemplateTasks />
                ) : (
                    <section aria-labelledby="registry-title" className="flex flex-col gap-4">
                        <div className="flex flex-col gap-1">
                            <h2 id="registry-title" className="text-20 font-semibold text-ink-1">{t("templates.registry")}</h2>
                            <p className="max-w-[80ch] text-13 text-ink-2">{t("templates.registryAbout")}</p>
                        </div>
                        {list.error ? (
                            <p role="alert" className="text-danger">{t("templates.loadFailed")}: {list.error}</p>
                        ) : list.data === null ? (
                            <p role="status" className="text-13 text-ink-3">…</p>
                        ) : templates.length === 0 ? (
                            <EmptyState icon="studio" title={t("templates.empty")}>{t("templates.emptyHelp")}</EmptyState>
                        ) : (
                            <div className="grid gap-6 lg:grid-cols-[18rem_1fr]">
                                <nav aria-label={t("templates.list")}>
                                    <ul className="flex flex-col gap-2" data-testid="template-list">
                                        {templates.map((row) => (
                                            <TemplateItem key={row.id} row={row} active={row.id === activeId} onSelect={() => setSelectedId(row.id)} />
                                        ))}
                                    </ul>
                                </nav>
                                {activeId && <TemplateDetailView key={activeId} id={activeId} />}
                            </div>
                        )}
                    </section>
                )}
            </div>
        </main>
    );
}

function TemplateItem({ row, active, onSelect }: { row: TemplateRow; active: boolean; onSelect: () => void }) {
    const { t } = useI18n();
    const v = row.latest_version;
    return (
        <li>
            <button
                onClick={onSelect}
                aria-current={active ? "true" : undefined}
                data-testid="template-item"
                className={`flex w-full flex-col items-start gap-1 rounded-card border bg-raised p-3 text-start hover:bg-surface focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent ${active ? "border-accent" : "border-line"}`}
            >
                <span className="text-14 font-medium text-ink-1">{row.name}</span>
                <code dir="ltr" className="text-12 text-ink-3">{row.key}</code>
                <span className="text-12 text-ink-2">{t(`templates.kind.${row.kind}` as MessageKey)}, {row.client_id === null ? t("templates.agency") : t("templates.client")}</span>
                {v ? (
                    <span className="flex items-center gap-2 text-12">
                        <StatusBadge status={v.fixture_status} />
                        <span className="text-ink-2">{t("templates.fixtureCount", { passed: v.fixtures_passed, total: v.fixtures_total })}</span>
                    </span>
                ) : (
                    <span className="text-12 text-ink-3">{t("templates.noVersion")}</span>
                )}
            </button>
        </li>
    );
}

function TemplateDetailView({ id }: { id: string }) {
    const { t, formatDateTime } = useI18n();
    const { data, error } = useLoad<TemplateDetail>(() => fetchTemplate(id), id);
    const [versionId, setVersionId] = useState<string | null>(null);

    if (error) return <p role="alert" className="text-danger">{t("templates.loadFailed")}: {error}</p>;
    if (!data) return <p role="status" className="text-13 text-ink-3">…</p>;
    const version = data.versions.find((v) => v.id === versionId) ?? data.versions[0] ?? null;

    return (
        <div className="flex min-w-0 flex-col gap-5" data-testid="template-detail">
            <div className="flex flex-col gap-1">
                <h3 className="text-20 font-semibold text-ink-1">{data.template.name}</h3>
                <code dir="ltr" className="text-12 text-ink-3">{data.template.key}</code>
            </div>
            {!version ? (
                <EmptyState icon="studio" title={t("templates.noVersion")} compact />
            ) : (
                <>
                    <div className="flex flex-col gap-2">
                        <h4 className="text-14 font-medium text-ink-1">{t("templates.versions")}</h4>
                        <ul className="flex flex-wrap gap-2" data-testid="version-list">
                            {data.versions.map((v) => (
                                <li key={v.id}>
                                    <button
                                        onClick={() => setVersionId(v.id)}
                                        aria-current={v.id === version.id ? "true" : undefined}
                                        className={`${tabButton} flex items-center gap-2 ${v.id === version.id ? "border-accent" : ""}`}
                                    >
                                        {t("templates.version", { version: v.version })}
                                        <StatusBadge status={v.fixture_status} />
                                    </button>
                                </li>
                            ))}
                        </ul>
                        <p className="text-12 text-ink-2" data-testid="version-meta">
                            {t("templates.versionMeta", {
                                commit: version.commit_sha.slice(0, 12),
                                source: t(`templates.source.${version.source}` as MessageKey),
                                when: version.fixture_ran_at ? formatDateTime(version.fixture_ran_at) : "-",
                            })}
                            {" · "}
                            {t("templates.fixtureCount", { passed: version.fixtures_passed, total: version.fixtures_total })}
                        </p>
                    </div>
                    <Gallery key={version.id} template={data.template} version={version} />
                </>
            )}
        </div>
    );
}

function Gallery({ template, version }: { template: TemplateDetail["template"]; version: TemplateVersionDetail }) {
    const { t, formatNumber } = useI18n();
    const sizes = Array.from(new Set(version.results.map((r) => r.size)));
    const firstSize = sizes[0] ?? `${template.sizes[0]?.w ?? 1080}x${template.sizes[0]?.h ?? 1080}`;
    const [locale, setLocale] = useState<(typeof LOCALES)[number]>("ckb");
    const [size, setSize] = useState<string>(firstSize);

    if (version.fixture_status === "error") {
        return (
            <div role="alert" className="rounded-card border border-danger p-4" data-testid="version-error">
                <p className="text-14 font-medium text-danger">{t("templates.errorTitle")}</p>
                {version.error && <p className="mt-1 text-13 text-ink-2" dir="ltr">{version.error}</p>}
            </div>
        );
    }
    if (version.results.length === 0) return <EmptyState icon="studio" title={t("templates.noRuns")} compact />;

    const result = version.results.find((r) => r.locale === locale && r.size === size) ?? null;
    return (
        <section aria-label={t("templates.gallery")} className="flex flex-col gap-3" data-testid="gallery">
            <h4 className="text-14 font-medium text-ink-1">{t("templates.gallery")}</h4>
            <div className="flex flex-wrap gap-4">
                <Tabs label={t("templates.locales")} ids={LOCALES} selected={locale} onSelect={setLocale} name={(id) => t(`templates.locale.${id}` as MessageKey)} />
                <Tabs label={t("templates.sizes")} ids={sizes} selected={size} onSelect={setSize} name={(id) => id.replace("x", " × ")} />
            </div>
            {!result ? (
                <p className="text-13 text-ink-3">{t("templates.noResult")}</p>
            ) : (
                <div className="grid gap-4 md:grid-cols-[minmax(0,22rem)_1fr]" role="tabpanel">
                    <div className="rounded-card border border-line bg-raised p-2">
                        {result.image ? (
                            <img
                                src={fixtureImageUrl(version.id, result.locale, result.size)}
                                alt={t("templates.imageAlt", { template: template.name, locale: t(`templates.locale.${locale}` as MessageKey), size: result.size })}
                                className="h-auto w-full rounded-chip"
                                data-testid="fixture-image"
                            />
                        ) : (
                            <p className="p-4 text-13 text-ink-3" data-testid="no-image">{t("templates.noImage")}</p>
                        )}
                    </div>
                    <div className="flex flex-col gap-3 text-13" data-testid="fixture-result">
                        <p className="flex items-center gap-2">
                            <StatusBadge status={result.status} />
                        </p>
                        <p className="text-ink-2" data-testid="golden-status" data-status={result.golden_status}>
                            {t(`templates.golden.${result.golden_status}` as MessageKey)}
                            {result.golden_ratio !== null && result.golden_status !== "missing" && (
                                <span className="block text-12 text-ink-3">{t("templates.goldenRatio", { percent: `${formatNumber(result.golden_ratio * 100, 4)}%` })}</span>
                            )}
                        </p>
                        <List title={t("templates.failures")} items={result.failures} none={t("templates.none")} testId="fixture-failures" />
                        <List title={t("templates.warnings")} items={result.warnings} none={t("templates.none")} testId="fixture-warnings" />
                    </div>
                </div>
            )}
        </section>
    );
}

function List({ title, items, none, testId }: { title: string; items: string[]; none: string; testId: string }) {
    return (
        <div data-testid={testId}>
            <p className="text-12 font-medium text-ink-3">{title}</p>
            {items.length === 0 ? (
                <p className="text-ink-2">{none}</p>
            ) : (
                <ul className="list-disc ps-5 text-ink-2" dir="ltr">
                    {items.map((x, i) => (
                        <li key={i}>{x}</li>
                    ))}
                </ul>
            )}
        </div>
    );
}
