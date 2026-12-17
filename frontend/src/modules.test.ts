import { describe, expect, it } from "vitest";
import { GROUPS, PAGES } from "./modules";

// docs/UI-UX.md "Module pages": every page, grouped into the six navigation groups.
const SPEC_PAGES = [
    "Clients",
    "Client Knowledge",
    "Agents",
    "Runs and Workflows",
    "Research",
    "Opportunities",
    "Strategy",
    "Calendar",
    "Creative Studio",
    "Template Studio",
    "Production",
    "Videographer",
    "Editor",
    "QA",
    "Approvals",
    "Publishing",
    "Advertising",
    "Analytics",
    "Reports",
    "Archive",
    "Execution History",
    "Feedback and Lessons",
    "Integrations",
    "Costs",
    "Security",
    "Settings",
    "Occasions",
    "Evals",
    "Client review",
];

describe("module registry", () => {
    it("covers every page listed in docs/UI-UX.md exactly once", async () => {
        const { en } = await import("./i18n/en");
        const labels = PAGES.map((p) => en[p.label]);
        expect([...labels].sort()).toEqual([...SPEC_PAGES].sort());
    });

    it("uses only the six groups, each with at least one page", () => {
        expect(GROUPS.map((g) => g.id)).toEqual([
            "work",
            "clients",
            "studio",
            "production",
            "growth",
            "system",
        ]);
        for (const g of GROUPS)
            expect(PAGES.some((p) => p.group === g.id)).toBe(true);
    });

    it("states a phase and at least one step for every page that is not built yet", () => {
        for (const p of PAGES) {
            if (p.delivery === "built" || p.delivery === null) continue;
            expect(p.delivery.steps.length, p.id).toBeGreaterThan(0);
            expect(p.delivery.phase, p.id).toBeGreaterThan(0);
        }
    });
});
