import { test, expect } from "@playwright/test";
import { mkdirSync } from "node:fs";
import { resolve } from "node:path";

// Dedicated dev fixture page. No backend, authentication, model call or real event writes.
const evidence = resolve(
    import.meta.dirname,
    "../../docs/evidence/phase-5/office-atmosphere",
);
test.use({
    launchOptions: {
        args: ["--use-angle=swiftshader", "--enable-unsafe-swiftshader"],
    },
});
test("studio gestures are decorative, optional, persistent and stop when hidden", async ({
    page,
}) => {
    mkdirSync(evidence, { recursive: true });
    const errors: string[] = [];
    page.on("pageerror", (e) => errors.push(e.message));
    await page.setViewportSize({ width: 1500, height: 1060 });
    await page.goto("/office-preview.html?at=0");
    await expect(page.getByTestId("fixture-banner")).toBeVisible();
    await expect(page.getByTestId("office-canvas")).toHaveAttribute(
        "data-canvas",
        "ready",
        { timeout: 30000 },
    );
    const scene = page.locator(".office-atmosphere");
    await expect(scene).toHaveAttribute("data-ambient", "on");
    const states = () =>
        page
            .locator("[data-testid^=office-tag-]")
            .evaluateAll((nodes) =>
                nodes.map((node) => node.getAttribute("data-state")),
            );
    const before = await states();
    const canvas = page.locator("canvas");
    const frameA = await canvas.screenshot();
    await page.waitForTimeout(900);
    expect((await canvas.screenshot()).equals(frameA)).toBe(false);
    await page.getByTestId("office-cat-pet").click();
    await page.waitForTimeout(200);
    await page.screenshot({
        path: `${evidence}/fixture-studio-cat.png`,
        fullPage: true,
    });
    expect(await states()).toEqual(before);
    expect(before.every((state) => state === "idle")).toBe(true);
    await page.getByTestId("office-lighting-toggle").click();
    await expect(scene).toHaveAttribute("data-light", "night");
    await page.getByTestId("office-atmosphere-toggle").click();
    await expect(scene).toHaveAttribute("data-ambient", "off");
    await page.waitForTimeout(800);
    const still = await canvas.screenshot();
    await page.waitForTimeout(700);
    expect((await canvas.screenshot()).equals(still)).toBe(true);
    await page.reload();
    await expect(page.getByTestId("office-canvas")).toHaveAttribute(
        "data-canvas",
        "ready",
    );
    await expect(scene).toHaveAttribute("data-ambient", "off");
    await expect(scene).toHaveAttribute("data-light", "night");
    await page.getByTestId("office-atmosphere-toggle").click();
    // Exercise the actual renderer's visibility listener without relying on headless window focus.
    await page.evaluate(() => {
        Object.defineProperty(document, "hidden", {
            configurable: true,
            get: () => true,
        });
        document.dispatchEvent(new Event("visibilitychange"));
    });
    await page.waitForTimeout(150);
    const hidden = await canvas.screenshot();
    await page.waitForTimeout(700);
    expect((await canvas.screenshot()).equals(hidden)).toBe(true);
    await page.evaluate(() => {
        Object.defineProperty(document, "hidden", {
            configurable: true,
            get: () => false,
        });
        document.dispatchEvent(new Event("visibilitychange"));
    });
    await page.waitForTimeout(700);
    expect((await canvas.screenshot()).equals(hidden)).toBe(false);
    expect(errors).toEqual([]);
});

test("reduced motion keeps the studio still, and RTL/narrow controls remain available", async ({
    browser,
}) => {
    const context = await browser.newContext({
        reducedMotion: "reduce",
        viewport: { width: 430, height: 850 },
        deviceScaleFactor: 2,
    });
    const page = await context.newPage();
    await page.goto(
        `${test.info().project.use.baseURL}/office-preview.html?at=13&locale=ckb`,
    );
    await expect(page.getByTestId("office-canvas")).toHaveAttribute(
        "data-canvas",
        "ready",
        { timeout: 30000 },
    );
    await expect(page.locator(".office-atmosphere")).toHaveAttribute(
        "data-ambient",
        "off",
    );
    await expect(page.getByTestId("office-atmosphere-toggle")).toBeDisabled();
    await expect(page.getByTestId("office-lighting-toggle")).toBeVisible();
    await expect(page.getByTestId("office-cat-pet")).toBeDisabled();
    await page.screenshot({
        path: `${evidence}/fixture-reduced-ckb-mobile-2x.png`,
        fullPage: true,
    });
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBe(true);
    const still = await page.locator("canvas").screenshot();
    await page.waitForTimeout(700);
    expect((await page.locator("canvas").screenshot()).equals(still)).toBe(
        true,
    );
    await context.close();
});

test("redesigned studio preserves the real app’s full-page navigation", async ({
    page,
}) => {
    const roles = [
        ["director", "Agency Director", "Management"],
        ["account_lead", "Account Lead", "Management"],
        ["researcher", "Researcher", "Research & Strategy"],
        ["strategist", "Strategist", "Research & Strategy"],
        ["creative_director", "Creative Director", "Creative"],
        ["writer", "Writer", "Creative"],
        ["localizer", "Localizer", "Creative"],
        ["designer", "Graphic Designer", "Creative"],
        ["reviewer", "Quality Reviewer", "Creative"],
        ["producer", "Producer", "Production"],
        ["ads_analyst", "Ads & Analytics", "Advertising & Analytics"],
        ["template_studio", "Template Studio", "Creative"],
    ].map(([key, name, department]) => ({
        key,
        name,
        department,
        state: "idle",
        active_steps: 0,
        since_seq: null,
    }));
    await page.routeWebSocket("**", (socket) => socket.close());
    await page.route("**/api/v1/**", async (route) => {
        const path = new URL(route.request().url()).pathname.replace(
            "/api/v1",
            "",
        );
        const replies: Record<string, unknown> = {
            "/auth/me": {
                id: "00000000-0000-4000-8000-000000000001",
                name: "Fixture owner",
                email: "fixture@example.test",
                locale: "en",
                role: "owner",
                permissions: ["view-office", "view-costs", "control-ai"],
            },
            "/clients": [],
            "/dashboard/counters": {
                ai_paused: false,
                runs_active: { available: true, value: 0 },
                approvals_waiting: { available: true, value: 0 },
                ai_spend: {
                    available: true,
                    today_usd: "0",
                    month_usd: "0",
                    month_budget_usd: "100",
                    estimate: true,
                },
                production_load: {
                    available: false,
                    reason: "fixture",
                    delivered_by: "p4.producer",
                },
            },
            "/office/snapshot": {
                roles,
                active_runs: [],
                pending_approvals: [],
                last_seq: 0,
            },
            "/office/events": { events: [], last_seq: 0, has_more: false },
            "/director/turns": { turns: [] },
            "/execution": {
                mode: "subscription_only",
                ready: true,
                authentication: "native_subscription",
                separately_billable: false,
                reason: null,
                subscription_limits: null,
                last_error: null,
                agency_monthly_ceiling_usd: "100",
            },
        };
        if (!(path in replies))
            return route.fulfill({
                status: 404,
                json: {
                    ok: false,
                    error: { code: "fixture_unrouted", message: path },
                },
            });
        await route.fulfill({
            json: { ok: true, data: replies[path], error: null },
        });
    });
    await page.setViewportSize({ width: 1680, height: 1050 });
    await page.goto("/?office=full");
    await expect(page.getByTestId("command-center")).toHaveAttribute(
        "data-full-office",
        "true",
    );
    await expect(page.getByTestId("office-canvas")).toHaveAttribute(
        "data-canvas",
        "ready",
        { timeout: 30000 },
    );
    await expect(page.getByTestId("office-atmosphere-controls")).toBeVisible();
    await page.waitForTimeout(1000);
    await page.screenshot({
        path: `${evidence}/fixture-full-page-studio.png`,
        fullPage: true,
    });
    const bounds = await page.locator(".office-atmosphere").boundingBox();
    const mount = await page.locator("#office-stage").boundingBox();
    expect(bounds).not.toBeNull();
    expect(mount).not.toBeNull();
    expect(bounds!.y + bounds!.height).toBeLessThanOrEqual(
        mount!.y + mount!.height + 1,
    );

    await page
        .getByTestId("office-view-controls")
        .getByRole("button", { name: "Director", exact: true })
        .click();
    await expect(page.locator("#panel-director")).toBeVisible();
    await page
        .getByTestId("office-view-controls")
        .getByRole("button", { name: "Command center", exact: true })
        .click();
    await expect(page.locator("nav")).toBeVisible();
});
