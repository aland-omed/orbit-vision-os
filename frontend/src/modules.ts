import type { MessageKey } from "./i18n/en";

/**
 * Every module page from docs/UI-UX.md, grouped as the navigation groups them. `delivery` names
 * the roadmap step that builds the page; `built` pages render real data now; `null` means
 * no step in the plan delivers the page yet, and the page says exactly that.
 */
export type GroupId =
    "work" | "clients" | "studio" | "production" | "growth" | "system";

export interface ModulePage {
    id: string;
    path: string;
    label: MessageKey;
    about: MessageKey;
    group: GroupId;
    delivery: { phase: number; steps: string[] } | "built" | null;
    /** Permission the API requires for the page's data. */
    permission?: string;
}

export const GROUPS: { id: GroupId; label: MessageKey }[] = [
    { id: "work", label: "nav.group.work" },
    { id: "clients", label: "nav.group.clients" },
    { id: "studio", label: "nav.group.studio" },
    { id: "production", label: "nav.group.production" },
    { id: "growth", label: "nav.group.growth" },
    { id: "system", label: "nav.group.system" },
];

const page = (
    id: string,
    group: GroupId,
    delivery: ModulePage["delivery"],
    permission?: string,
): ModulePage => ({
    id,
    path: `/${id}`,
    label: `page.${id}` as MessageKey,
    about: `page.${id}.about` as MessageKey,
    group,
    delivery,
    ...(permission ? { permission } : {}),
});

export const PAGES: ModulePage[] = [
    page("approvals", "work", "built", "view-office"),
    page("review", "work", "built", "approve-creative"),
    page("runs", "work", "built", "view-office"),
    page("calendar", "work", "built", "control-ai"),
    page("agents", "work", "built", "view-office"),
    page("history", "work", "built", "view-office"),

    page("clients", "clients", "built"),
    page("knowledge", "clients", "built"),
    page("research", "clients", "built", "control-ai"),
    page("opportunities", "clients", "built", "control-ai"),
    page("occasions", "clients", "built", "control-ai"),
    page("strategy", "clients", "built", "view-office"),

    page("creative", "studio", "built", "control-ai"),
    page("templates", "studio", "built", "view-office"),
    page("qa", "studio", "built", "view-office"),
    page("archive", "studio", "built", "view-office"),

    page("production", "production", "built", "view-office"),
    page("videographer", "production", "built", "production-dashboards"),
    page("editor", "production", "built", "production-dashboards"),

    page("publishing", "growth", "built", "control-ai"),
    page("advertising", "growth", "built", "control-ai"),
    page("analytics", "growth", "built", "control-ai"),
    page("reports", "growth", "built", "control-ai"),
    page("lessons", "growth", "built", "control-ai"),

    page("integrations", "system", "built"),
    page("costs", "system", "built", "view-costs"),
    page("evals", "system", "built", "control-ai"),
    page("security", "system", "built", "view-office"),
    page("settings", "system", null),
];

export const pagesIn = (group: GroupId) =>
    PAGES.filter((p) => p.group === group);
