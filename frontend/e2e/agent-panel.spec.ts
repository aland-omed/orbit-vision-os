import { mkdirSync, readFileSync } from "node:fs";
import { resolve } from "node:path";
import {
    type APIRequestContext,
    expect,
    type Page,
    request,
    test,
} from "@playwright/test";

/**
 * p1.agent_panel against the real stack. A run of the `testing_office` definition is driven
 * through the local-only `POST /api/v1/testing/office` endpoint (docs/API-CONTRACTS.md A.1) from a
 * second session; the page learns about it only over Reverb, and every panel tab reads
 * `GET /api/v1/roles/{key}` (testing runs are included only while the endpoint is enabled).
 *
 * "Ask this role" creates a real one-step ask run. Whatever state it reaches is captured as it is
 * (queued while the agent service is unreachable, blocked in test mode without an Anthropic key)
 * and the run is stopped through the panel's own "Stop this ask" (POST /runs/{id}/stop), with an
 * API stop as the fallback cleanup.
 *
 * Needs ORBIT_TESTING_ENDPOINTS=1 on the Laravel process.
 * Evidence: docs/evidence/phase-1/agent_panel/.
 */
const EVIDENCE = resolve(
    import.meta.dirname,
    "../../docs/evidence/phase-1/agent_panel",
);
mkdirSync(EVIDENCE, { recursive: true });
const BASE = process.env.BASE_URL ?? "http://127.0.0.1:5173";
const EMAIL = process.env.OWNER_EMAIL ?? "owner@orbit.test";
const TABS = ["now", "history", "outputs", "interactions", "cost"] as const;

function ownerPassword(): string {
    const file = process.env.OWNER_PASSWORD_FILE;
    if (!file) throw new Error("OWNER_PASSWORD_FILE is required");
    return readFileSync(file, "utf8").trim();
}

async function signIn(page: Page, canvas = true) {
    await page.goto("/login");
    await page.getByTestId("login-email").fill(EMAIL);
    await page.getByTestId("login-password").fill(ownerPassword());
    await page.getByTestId("login-submit").click();
    await expect(page.getByTestId("command-center")).toBeVisible();
    await expect(page.getByTestId("sync-indicator")).toHaveAttribute(
        "data-phase",
        "live",
        { timeout: 15_000 },
    );
    if (canvas)
        await expect(page.getByTestId("office-canvas")).toHaveAttribute(
            "data-canvas",
            "ready",
            { timeout: 15_000 },
        );
}

interface Fired {
    seq: number;
    run_id: string;
    step_id: string | null;
}

const openRuns = new Set<string>();
const askRuns = new Set<string>();

/** A second session: whatever it does reaches the page only through Reverb. */
async function testingApi() {
    const ctx: APIRequestContext = await request.newContext({
        baseURL: BASE,
        extraHTTPHeaders: { accept: "application/json" },
    });
    await ctx.get("/api/v1/auth/csrf");
    const xsrf = async () =>
        decodeURIComponent(
            (await ctx.storageState()).cookies.find(
                (c) => c.name === "XSRF-TOKEN",
            )?.value ?? "",
        );
    const login = await ctx.post("/api/v1/auth/login", {
        data: { email: EMAIL, password: ownerPassword() },
        headers: { "x-xsrf-token": await xsrf() },
    });
    expect(login.status()).toBe(200);
    const fire = async (body: Record<string, unknown>): Promise<Fired> => {
        const res = await ctx.post("/api/v1/testing/office", {
            data: body,
            headers: {
                "x-xsrf-token": await xsrf(),
                "idempotency-key": crypto.randomUUID(),
            },
        });
        expect(
            res.status(),
            `${String(body.action)}: ${await res.text()}`,
        ).toBe(201);
        const data = ((await res.json()) as { data: Fired }).data;
        if (body.action === "run.create") openRuns.add(data.run_id);
        if (body.action === "run.complete" || body.action === "run.cancel")
            openRuns.delete(data.run_id);
        return data;
    };
    const stopRun = async (runId: string) =>
        ctx.post(`/api/v1/runs/${runId}/stop`, {
            headers: {
                "x-xsrf-token": await xsrf(),
                "idempotency-key": crypto.randomUUID(),
            },
        });
    const readPaused = async (): Promise<boolean> => {
        const res = await ctx.get("/api/v1/dashboard/counters");
        return ((await res.json()) as { data: { ai_paused: boolean } }).data
            .ai_paused;
    };
    return { ctx, fire, readPaused, xsrf, stopRun };
}

const panel = (page: Page) => page.getByTestId("agent-panel");
const tabButton = (page: Page, tab: string) =>
    page.getByTestId(`agent-panel-tab-${tab}`);

/** The panel shows its own read for `tab`, not a dimmed previous tab, and nothing is updating. */
async function settled(page: Page, tab: string) {
    await expect(page.getByTestId(`panel-body-${tab}`)).toBeVisible();
    await expect(page.getByTestId("panel-body-stale")).toHaveCount(0);
    await expect(page.getByTestId("agent-panel-status")).toHaveText("");
}

const shot = (page: Page, name: string) =>
    page.screenshot({
        animations: "disabled",
        path: `${EVIDENCE}/${name}.png`,
    });

async function showTab(page: Page, tab: (typeof TABS)[number]) {
    await tabButton(page, tab).click();
    await expect(panel(page)).toHaveAttribute("data-tab", tab);
    await expect(page).toHaveURL(new RegExp(`[?&]tab=${tab}(&|$)`));
    await settled(page, tab);
}

async function setLocale(page: Page, locale: "en" | "ar" | "ckb") {
    await page.getByTestId("user-menu").click();
    await page.getByTestId(`locale-${locale}`).check({ force: true });
    await expect(page.locator("html")).toHaveAttribute("lang", locale);
    await page.keyboard.press("Escape");
}

async function openRole(page: Page, role: string) {
    await page.getByTestId(`role-${role}`).focus();
    await page.keyboard.press("Enter");
    await expect(panel(page)).toHaveAttribute("data-role", role);
}

test.describe("p1.agent_panel", () => {
    test.skip(
        process.env.ORBIT_TESTING_ENDPOINTS !== "1",
        "needs POST /api/v1/testing/office (ORBIT_TESTING_ENDPOINTS=1, local env only)",
    );

    // step.start is refused while AI work is paused. The pause is the owner's decision: the spec
    // never lifts it, it skips instead.
    test.beforeEach(async () => {
        const api = await testingApi();
        const paused = await api.readPaused();
        await api.ctx.dispose();
        test.skip(
            paused,
            "AI work is paused. This spec never resumes it; turn AI work on to run the agent panel test.",
        );
    });
    test.afterAll(async () => {
        const api = await testingApi();
        for (const runId of [...openRuns]) {
            // Cleanup only: a run that already ended answers 409, which is fine here.
            await api.ctx.post("/api/v1/testing/office", {
                data: { action: "run.cancel", run_id: runId },
                headers: {
                    "x-xsrf-token": await api.xsrf(),
                    "idempotency-key": crypto.randomUUID(),
                },
            });
            openRuns.delete(runId);
        }
        for (const runId of [...askRuns]) {
            await api.stopRun(runId);
            askRuns.delete(runId);
        }
        await api.ctx.dispose();
    });

    test("opens from the roster by keyboard and from a canvas tag; every tab during and after a run", async ({
        browser,
    }) => {
        test.setTimeout(180_000);
        const context = await browser.newContext({
            viewport: { width: 1440, height: 900 },
        });
        const page = await context.newPage();
        await signIn(page);
        const api = await testingApi();

        // A research step that is running and has used a tool.
        const run = await api.fire({ action: "run.create" });
        const research = await api.fire({
            action: "step.queue",
            run_id: run.run_id,
            step: "research",
        });
        await api.fire({ action: "step.start", step_id: research.step_id });
        await api.fire({
            action: "tool.invoke",
            step_id: research.step_id,
            tool: "mcp__orbit__web_search",
            ok: true,
            duration_ms: 380,
        });
        await expect(page.getByTestId("office-tool-researcher")).toBeVisible();

        // Keyboard: the roster is the canvas' screen-reader mirror; Enter opens the panel.
        await openRole(page, "researcher");
        await expect(page).toHaveURL(/\?role=researcher&tab=now$/);
        await expect(
            page.getByRole("dialog", { name: "Researcher" }),
        ).toBeVisible();
        // Non-modal: no aria-modal; focus moved in for the user's open.
        await expect(panel(page)).not.toHaveAttribute("aria-modal", /.*/);
        await expect(tabButton(page, "now")).toBeFocused();

        // During the run: Now shows the running step with its last tool (short name, live).
        const step = page.locator(
            `[data-testid="panel-now-steps"] li[data-step-id="${research.step_id}"]`,
        );
        await expect(step).toHaveAttribute("data-status", "running");
        await expect(step.getByTestId("panel-last-tool")).toHaveText(
            "web_search",
        );
        await expect(step.getByTestId("panel-last-tool")).toHaveAttribute(
            "data-live",
            "true",
        );
        await settled(page, "now");
        await shot(page, "agent-panel-now-during");
        for (const tab of TABS.slice(1)) {
            await showTab(page, tab);
            await shot(page, `agent-panel-${tab}-during`);
        }

        // Tab wraps inside the panel; F6 leaves to the role and comes back; Escape closes.
        for (let i = 0; i < 12; i++) await page.keyboard.press("Tab");
        expect(
            await page.evaluate(() =>
                Boolean(
                    document.activeElement?.closest(
                        "[data-testid=agent-panel]",
                    ),
                ),
            ),
        ).toBe(true);
        await page.keyboard.press("F6");
        await expect(page.getByTestId("role-researcher")).toBeFocused();
        await page.keyboard.press("F6");
        await expect(tabButton(page, "cost")).toBeFocused();
        await page.keyboard.press("Escape");
        await expect(panel(page)).toHaveCount(0);
        await expect(page.getByTestId("role-researcher")).toBeFocused();
        await expect(page).not.toHaveURL(/role=/);

        // The step completes: a handoff to the strategy step, an output, a history row.
        await api.fire({
            action: "step.complete",
            step_id: research.step_id,
            summary_for_next_role: "Agent panel e2e: research done",
            note: "agent panel e2e research",
        });
        const strategy = await api.fire({
            action: "step.queue",
            run_id: run.run_id,
            step: "strategy",
        });
        await api.fire({
            action: "handoff.create",
            from_step_id: research.step_id,
            to_step_id: strategy.step_id,
        });
        await expect(page.getByTestId("office-tool-researcher")).toHaveCount(0);

        // Pointer: a click on the canvas name tag opens the same panel.
        await page.getByTestId("office-tag-researcher").click();
        await expect(panel(page)).toHaveAttribute("data-role", "researcher");
        await expect(panel(page)).toHaveAttribute("data-animated", "true");
        await settled(page, "now");
        await expect(
            page.locator(
                `[data-testid="panel-now-steps"] li[data-step-id="${research.step_id}"]`,
            ),
        ).toHaveCount(0);
        await shot(page, "agent-panel-now-after");

        await showTab(page, "history");
        await expect(
            page.locator(
                `[data-testid="panel-history-steps"] li[data-step-id="${research.step_id}"]`,
            ),
        ).toHaveAttribute("data-status", "completed");
        await shot(page, "agent-panel-history-after");

        await showTab(page, "outputs");
        const output = page.locator(
            `[data-testid="panel-outputs"] li[data-step-id="${research.step_id}"]`,
        );
        await expect(output.getByTestId("output-summary")).toHaveText(
            "Agent panel e2e: research done",
        );
        await expect(output).toContainText("agent panel e2e research");
        await expect(output.getByTestId("output-raw")).toBeHidden(); // collapsed until asked for
        await shot(page, "agent-panel-outputs-after");

        await showTab(page, "interactions");
        const out = page
            .locator('[data-testid="panel-handoffs"] li[data-direction="out"]')
            .first();
        await expect(out).toContainText("To Strategist");
        await expect(out.getByTestId("handoff-steps")).toHaveText(
            "Research to Strategy",
        );
        await shot(page, "agent-panel-interactions-after");
        await page
            .getByTestId("panel-consultations-unavailable")
            .scrollIntoViewIfNeeded();
        await expect(
            page.getByTestId("panel-consultations-unavailable"),
        ).toContainText("in a later release");
        await shot(page, "agent-panel-interactions-consultations-note");

        await showTab(page, "cost");
        await expect(page.getByTestId("panel-cost")).toContainText("Estimate");
        await shot(page, "agent-panel-cost-after");

        // A reload restores the panel and its tab from the URL, without motion or focus moves.
        await showTab(page, "outputs");
        await page.reload();
        await expect(page.getByTestId("sync-indicator")).toHaveAttribute(
            "data-phase",
            "live",
            { timeout: 15_000 },
        );
        await expect(panel(page)).toHaveAttribute("data-role", "researcher");
        await expect(panel(page)).toHaveAttribute("data-tab", "outputs");
        await expect(panel(page)).not.toHaveAttribute("data-animated", /.*/);
        await expect(output).toContainText("agent panel e2e research");

        // The receiving role sees the handoff coming in; a role switch keeps the drawer.
        await openRole(page, "strategist");
        await expect(panel(page)).not.toHaveAttribute("data-animated", /.*/);
        await showTab(page, "interactions");
        const incoming = page
            .locator('[data-testid="panel-handoffs"] li[data-direction="in"]')
            .first();
        await expect(incoming).toContainText("From Researcher");
        await shot(page, "agent-panel-interactions-incoming-strategist");

        // Widths: 1100 (two panes, list office), 1099 and 900 (the panel covers the work area).
        await openRole(page, "researcher");
        await showTab(page, "outputs");
        for (const width of [1100, 1099, 900]) {
            await page.setViewportSize({ width, height: 800 });
            await settled(page, "outputs");
            if (width < 1100)
                await expect(
                    page.getByRole("tab", { name: "Director" }),
                ).toHaveCount(0);
            await shot(page, `agent-panel-outputs-${width}`);
        }
        await page.setViewportSize({ width: 1440, height: 900 });

        // Sorani and Arabic, right to left: the drawer sits on the Director's side, the left.
        for (const locale of ["ckb", "ar"] as const) {
            await setLocale(page, locale);
            await expect(page.locator("html")).toHaveAttribute("dir", "rtl");
            await expect(panel(page)).toHaveAttribute("data-tab", "outputs");
            const box = await panel(page).boundingBox();
            expect(box?.x ?? 999).toBeLessThan(10);
            await settled(page, "outputs");
            await shot(page, `agent-panel-outputs-after-${locale}-rtl`);
        }
        await setLocale(page, "en");

        // Ask is not offered for the Director (asked through the Director chat), and says why.
        await openRole(page, "director");
        await page.getByTestId("ask-toggle").click();
        await expect(page.getByTestId("ask-unavailable")).toHaveAttribute(
            "data-reason-code",
            "director_session",
        );
        await expect(page.getByTestId("ask-unavailable")).toContainText(
            "Director chat",
        );
        await shot(page, "agent-panel-ask-unavailable-director");

        // An unknown role: the error state, worded, with no retry.
        await page.goto("/?role=no_such_role&tab=now");
        await expect(page.getByTestId("panel-error")).toHaveAttribute(
            "data-code",
            "not_found",
        );
        await shot(page, "agent-panel-error-unknown-role");

        await api.fire({ action: "run.cancel", run_id: run.run_id });
        await context.close();
        await api.ctx.dispose();
    });

    test("Ask this role: the real state of the created step, honestly labelled, then stopped", async ({
        browser,
    }) => {
        test.setTimeout(120_000);
        const context = await browser.newContext({
            viewport: { width: 1440, height: 900 },
        });
        const page = await context.newPage();
        await signIn(page);
        await openRole(page, "researcher");
        await page.getByTestId("ask-toggle").click();
        await expect(page.getByTestId("ask-form")).toBeVisible();
        // What the agent service would do with the question is said before submit.
        const agentLine = page.getByTestId("ask-agent-state");
        const agent = (await agentLine.count())
            ? await agentLine.getAttribute("data-agent")
            : "live";
        await page.getByTestId("ask-submit").click();
        await expect(page.getByTestId("ask-error")).toHaveText(
            "Write a question first.",
        );
        await page
            .getByTestId("ask-question")
            .fill(
                "Which occasions in the next 30 days matter for this client?",
            );
        await page.getByTestId("ask-client").selectOption({ index: 1 });
        await shot(page, `agent-panel-ask-form-agent-${agent}`);
        await page.getByTestId("ask-submit").click();

        const follow = page.getByTestId("ask-follow");
        await expect(follow).toBeVisible();
        const runId = await follow.getAttribute("data-run-id");
        if (runId) askRuns.add(runId);
        await expect(follow).toHaveAttribute(
            "data-phase",
            /open|completed|ended/,
            { timeout: 20_000 },
        );
        const phase = await follow.getAttribute("data-phase");
        const state =
            (await follow
                .locator("[data-ask-state]")
                .first()
                .getAttribute("data-ask-state")) ?? "unknown";
        // An answer is shown only for a completed step with an answer-shaped output.
        if (phase !== "completed")
            await expect(page.getByTestId("ask-answer")).toHaveCount(0);
        if (agent === "unreachable") expect(state).toBe("queued");
        if (agent === "test_mode")
            await expect(follow.getByTestId("blocker")).toHaveAttribute(
                "data-kind",
                "test_mode",
                { timeout: 20_000 },
            );
        await shot(page, `agent-panel-ask-${state}-agent-${agent}`);

        // Stop it through the panel: confirmation first, then the run is cancelled.
        if (phase === "open") {
            await follow.getByTestId("ask-stop").click();
            await expect(follow.getByTestId("ask-stop-confirm")).toBeVisible();
            await shot(page, "agent-panel-ask-stop-confirm");
            await follow.getByTestId("ask-stop-yes").click();
            await expect(follow).toHaveAttribute("data-phase", "ended", {
                timeout: 15_000,
            });
            await expect(follow).toContainText("Cancelled");
            await shot(page, "agent-panel-ask-stopped");
            if (runId) askRuns.delete(runId);
        }
        await context.close();
    });

    test("tabs at 360 px in Sorani and Arabic stay reachable", async ({
        browser,
    }) => {
        const context = await browser.newContext({
            viewport: { width: 360, height: 740 },
        });
        const page = await context.newPage();
        await signIn(page, false);
        await page.goto("/?role=researcher&tab=now");
        await expect(panel(page)).toBeVisible();
        for (const locale of ["ckb", "ar"] as const) {
            await setLocale(page, locale);
            for (const tab of TABS) {
                await tabButton(page, tab).scrollIntoViewIfNeeded();
                await expect(tabButton(page, tab)).toBeInViewport();
            }
            await tabButton(page, "now").click();
            await settled(page, "now");
            await shot(page, `agent-panel-360-${locale}`);
        }
        await context.close();
    });
});
