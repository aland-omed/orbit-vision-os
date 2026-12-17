import { readFileSync } from "node:fs";
import { expect, type Page, test } from "@playwright/test";

/**
 * p3.studio_ui acceptance: concept to exported graphic with two approvals.
 *
 * SKIPPED until the stack has what the flow needs, none of which exists on the build machine: a browser sign-in
 * (OWNER_PASSWORD_FILE), ANTHROPIC_API_KEY (Director and role sessions), OPENAI_API_KEY (imagery), CODEX_API_KEY is not
 * needed for this flow, and a render service reachable over https by Laravel. Run with ORBIT_E2E_STUDIO=1 once they exist:
 *
 *   ORBIT_E2E_STUDIO=1 OWNER_PASSWORD_FILE=... npx playwright test e2e/studio-flow.spec.ts
 *
 * The flow, all through the UI, nothing seeded by the spec:
 *  1. Ask the Director for a Newroz campaign for the demo client; an approval card of kind concept appears.
 *  2. Approve the concept (confirm, first approval).
 *  3. The Designer composes a feed post; the graphic approval card shows the design preview with size tabs and QA status.
 *  4. Switch size tabs, then approve the graphic (confirm, second approval).
 *  5. Creative Studio > Graphics: create an export set for the instagram_feed spec and download the zip.
 *  6. Archive: the graphic shows as approved with its version, and the asset history names the render.
 */
const EMAIL = process.env.OWNER_EMAIL ?? "owner@orbit.test";
const live = process.env.ORBIT_E2E_STUDIO === "1" && !!process.env.OWNER_PASSWORD_FILE;

async function signIn(page: Page) {
    const password = readFileSync(process.env.OWNER_PASSWORD_FILE!, "utf8").trim();
    await page.goto("/login");
    await page.getByTestId("login-email").fill(EMAIL);
    await page.getByTestId("login-password").fill(password);
    await page.getByTestId("login-submit").click();
    await expect(page.getByTestId("command-center")).toBeVisible();
}

async function approveFirstPending(page: Page) {
    await page.getByTestId("approval-approve").first().click();
    await expect(page.getByTestId("approval-confirm").first()).toBeVisible();
    await page.getByTestId("approval-confirm-yes").first().click();
    await expect(page.getByTestId("approval-result").first()).toBeVisible();
}

test.describe("p3.studio_ui acceptance", () => {
    test.skip(!live, "needs a browser sign-in, ANTHROPIC_API_KEY, OPENAI_API_KEY and an https asset origin; see the header");
    test.setTimeout(15 * 60_000);

    test("concept to exported graphic with two approvals", async ({ page }) => {
        await signIn(page);

        await page.getByTestId("composer-text").fill("Plan a Newroz feed post for the demo client and take it to a graphic.");
        await page.getByTestId("composer-send").click();

        const concept = page.locator('[data-testid="approval-card"][data-status="pending"]', { has: page.getByTestId("approval-concepts") });
        await expect(concept).toBeVisible({ timeout: 10 * 60_000 });
        await approveFirstPending(page);

        const graphic = page.locator('[data-testid="approval-card"][data-status="pending"]', { has: page.getByTestId("approval-design") });
        await expect(graphic).toBeVisible({ timeout: 10 * 60_000 });
        await expect(graphic.getByTestId("design-qa").first()).toHaveAttribute("data-status", "pass");
        const tabs = graphic.getByTestId("design-size-tab");
        await expect(tabs.first()).toBeVisible();
        if ((await tabs.count()) > 1) await tabs.nth(1).click();
        await expect(graphic.getByTestId("design-thumb").first()).toBeVisible();
        await approveFirstPending(page);

        await page.goto("/creative");
        await page.getByRole("tab", { name: /graphics/i }).click();
        await page.getByTestId("export-create").click();
        const download = page.waitForEvent("download");
        await page.getByRole("link", { name: /zip/i }).click();
        expect((await download).suggestedFilename()).toMatch(/\.zip$/);

        await page.goto("/archive");
        await expect(page.getByTestId("archive-version").first()).toHaveAttribute("data-status", "approved");
        await page.getByTestId("archive-history-open").first().click();
        await expect(page.getByTestId("archive-history-render")).toBeVisible();
    });
});
