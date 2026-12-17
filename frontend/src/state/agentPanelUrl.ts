import { isPanelTab, type PanelTab } from "../api/roles";

/** The agent panel lives in the URL (`?role=<key>&tab=<tab>`), so a reload restores it. */
export interface PanelLocation {
    role: string;
    tab: PanelTab;
}

/** Role keys are snake_case identifiers; anything else in the URL is ignored. */
const ROLE_KEY = /^[a-z][a-z0-9_]{0,63}$/;

export function readPanel(params: URLSearchParams): PanelLocation | null {
    const role = params.get("role");
    if (role === null || !ROLE_KEY.test(role)) return null;
    const tab = params.get("tab");
    return { role, tab: isPanelTab(tab) ? tab : "now" };
}

/** A copy of `params` with the panel set (or removed when `panel` is null); other params are kept. */
export function writePanel(
    params: URLSearchParams,
    panel: PanelLocation | null,
): URLSearchParams {
    const next = new URLSearchParams(params);
    if (panel === null) {
        next.delete("role");
        next.delete("tab");
    } else {
        next.set("role", panel.role);
        next.set("tab", panel.tab);
    }
    return next;
}
