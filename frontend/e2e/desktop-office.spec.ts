import { test, expect } from "@playwright/test";
import { mkdirSync } from "node:fs";
import { resolve } from "node:path";

// Labelled UI fixtures only: no real login, model activity or provider calls.
test("full-page office keeps navigation exits and can reveal the Director", async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.route("**/api/v1/**", async route => {
        const path = new URL(route.request().url()).pathname.replace("/api/v1", "");
        let data: unknown;
        if (path === "/auth/me") data = { id: "00000000-0000-4000-8000-000000000001", name: "Fixture owner", email: "fixture@example.test", locale: "en", role: "owner", permissions: ["view-office", "view-costs", "control-ai"] };
        else if (path === "/clients") data = [];
        else if (path === "/dashboard/counters") data = { ai_paused: true, runs_active: { available: true, value: 0 }, approvals_waiting: { available: true, value: 0 }, ai_spend: { available: true, today_usd: "0", month_usd: "0", month_budget_usd: "100", estimate: true }, production_load: { available: false, reason: "fixture", delivered_by: "p4.producer" } };
        else if (path === "/office/snapshot") data = { roles: [], active_runs: [], pending_approvals: [], last_seq: 0 };
        else if (path === "/office/events") data = { events: [], last_seq: 0, has_more: false };
        else if (path === "/director/turns") data = { turns: [] };
        else if (path === "/roles/researcher") data = {
            role: { key: "researcher", name: "Researcher", department: "Research & Strategy", model: "claude-sonnet-5-5", state: "blocked", since_seq: 1,
                ask: { available: true, reason_code: null, reason: null, test_mode: false, agent: "live" } },
            tab: "now", data: { steps: [{ step_id: "fixture-step", run_id: "fixture-run", client_id: null, client_name: "Labelled proof fixture", definition_key: "w2_research", step_key: "research", status: "blocked", attempt: 2, started_at: null, heartbeat_at: null, last_tool: null, blocker: { reason_code: "policy", detail: { error: "definition_missing" } }, awaiting_approval_kind: null }] },
        };
        else if (path === "/execution") data = { mode: "subscription_only", ready: true, authentication: "native_subscription", separately_billable: false, reason: null, subscription_limits: null, last_error: null, agency_monthly_ceiling_usd: "100" };
        else return route.fulfill({ status: 500, json: { ok: false, error: { code: "fixture_unrouted", message: path } } });
        await route.fulfill({ json: { ok: true, data, error: null } });
    });
    await page.goto("/?office=full");
    const center = page.getByTestId("command-center");
    await expect(center).toHaveAttribute("data-full-office", "true");
    await expect(page.locator("nav")).toHaveCount(0);
    await expect(page.locator("#panel-director")).toHaveCount(0);
    await expect(page.getByTestId("paused-banner")).toBeVisible();
    await expect(page.getByTestId("office-mode")).toBeVisible();
    await expect(page.getByTestId("office-canvas")).toHaveAttribute("data-canvas", "ready", { timeout: 30_000 });
    const box = await center.boundingBox();
    expect(box?.width).toBe(1440);
    const evidence = resolve(import.meta.dirname, "../../docs/evidence/phase-8/desktop-office");
    mkdirSync(evidence, { recursive: true });
    await page.screenshot({ path: `${evidence}/fixture-full-page-office.png`, fullPage: true });
    const controls = page.getByTestId("office-view-controls");
    await controls.getByRole("button", { name: "Director", exact: true }).click();
    await expect(page.locator("#panel-director")).toBeVisible();
    await controls.getByRole("button", { name: "Command center", exact: true }).click();
    await expect(center).not.toHaveAttribute("data-full-office");
    await expect(page.locator("nav")).toBeVisible();
    await page.getByRole("button", { name: "Full-page office", exact: true }).click();
    await expect(center).toHaveAttribute("data-full-office", "true");
    await page.reload();
    await expect(center).toHaveAttribute("data-full-office", "true");
    await expect(page.locator("#panel-director")).toHaveCount(0);
    await page.goto("/?office=full&role=researcher&tab=now");
    const panel = page.getByTestId("agent-panel");
    await expect(panel).toHaveAttribute("data-docked", "true");
    await expect(page.getByTestId("blocker")).toHaveAttribute("data-kind", "workflow_unavailable");
    await expect(page.getByRole("link", { name: "Review this run" })).toHaveAttribute("href", "/history?run=fixture-run");
    await expect(page.getByTestId("pause-switch")).toBeVisible();
    const floorBox = await page.locator("#panel-office").boundingBox();
    const panelBox = await panel.boundingBox();
    expect(floorBox).not.toBeNull();
    expect(panelBox).not.toBeNull();
    expect(floorBox!.x + floorBox!.width).toBeLessThanOrEqual(panelBox!.x + 1);
    await expect(page.getByTestId("office-canvas")).toHaveAttribute("data-canvas", "ready");
    await page.screenshot({ path: `${evidence}/fixture-office-workflow-block.png`, fullPage: true });
});
