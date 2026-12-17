import { test, expect } from "@playwright/test";
import { mkdirSync } from "node:fs";
import { resolve } from "node:path";

// UI FIXTURES ONLY. No real login, client records, model execution or provider proof.
// Backend integration tests separately exercise persistence, isolation and import validation.
const client = "c0000000-0000-4000-8000-000000000001";
const evidence = resolve(import.meta.dirname, "../../docs/evidence/execution-modes");
test("labelled fixture: subscription blocked and human-assisted creative entry", async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.route("**/api/v1/**", async route => {
        const path = new URL(route.request().url()).pathname.replace("/api/v1", "");
        let data: unknown;
        if (path === "/auth/me") data = { id: "00000000-0000-4000-8000-000000000001", name: "Fixture owner", email: "fixture@example.test", locale: "en", role: "owner", permissions: ["view-office", "view-costs", "control-ai"] };
        else if (path === "/clients") data = [{ id: client, name: "UI fixture client", slug: "fixture", sector: null, city: null, languages: ["en"], status: "active", timezone: "Asia/Baghdad" }];
        else if (path === "/dashboard/counters") data = { ai_paused: false, runs_active: { available: true, value: 0 }, approvals_waiting: { available: true, value: 0 }, ai_spend: { available: true, today_usd: "0", month_usd: "0", month_budget_usd: "100", estimate: true }, production_load: { available: false, reason: "not built", delivered_by: "p4.producer" } };
        else if (path === "/office/snapshot") data = { roles: [], active_runs: [], pending_approvals: [], last_seq: 0 };
        else if (path === "/office/events") data = { events: [], last_seq: 0, has_more: false };
        else if (path === "/director/turns") data = { turns: [] };
        else if (path === "/execution") data = { mode: "subscription_only", ready: false, authentication: "unverified", separately_billable: false, reason: "subscription_not_verified", subscription_limits: null, last_error: null, agency_monthly_ceiling_usd: "100.00" };
        else if (path === `/clients/${client}/creative`) data = { handoffs: [] };
        else return route.fulfill({ status: 500, json: { ok: false, error: { code: "fixture_unrouted", message: path } } });
        await route.fulfill({ json: { ok: true, data, error: null } });
    });
    await page.goto("/");
    await expect(page.getByTestId("execution-mode")).toContainText("Subscription only");
    await expect(page.getByTestId("execution-mode")).toContainText("API spending disabled");
    await expect(page.getByTestId("execution-mode")).toContainText("Blocked");
    mkdirSync(evidence, { recursive: true });
    await page.screenshot({ path: `${evidence}/fixture-subscription-blocked.png`, fullPage: true });
    await page.goto("/creative");
    const main = page.getByTestId("module-creative");
    await expect(main).toBeVisible();
    await main.getByRole("combobox").selectOption(client);
    await expect(page.getByTestId("creative-prepare")).toBeVisible();
    await page.getByTestId("creative-title").fill("UI fixture — no model execution");
    await page.getByTestId("creative-brief").fill("Synthetic sample brief for inspecting the owner-assisted form only.");
    await page.screenshot({ path: `${evidence}/fixture-creative-handoff.png`, fullPage: true });
});
