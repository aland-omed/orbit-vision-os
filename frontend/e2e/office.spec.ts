import { mkdirSync, readFileSync, renameSync, writeFileSync } from "node:fs";
import { resolve } from "node:path";
import {
    type APIRequestContext,
    expect,
    type Page,
    request,
    test,
} from "@playwright/test";

/**
 * p1.office_v0 against the real stack. Persisted events are produced through the local-only test
 * endpoint `POST /api/v1/testing/office` (docs/API-CONTRACTS.md section A.1), which drives the
 * `testing_office` definition (research → strategy → write → review, no gates) through the
 * engine's own actions, so `run_steps`, `handoffs`, `blockers` and `events` agree with
 * `/office/snapshot`. The page only learns about them over Reverb, from a second session.
 *
 * Engine facts the assertions rely on:
 * - `handoff.created` and `run.completed` are written inside `step.complete`; `handoff.create` and
 *   `run.complete` only return the seq of the event already written. So the dossier animation
 *   follows `step.complete`, and the spec records which transitions the canvas played.
 * - A blocked run cannot complete in v0; it is cleaned up with `run.cancel`.
 *
 * Approvals are not exercised here: there is no approvals table and no approval action until
 * p1.approval, which adds the owner-desk badge flow to this spec.
 *
 * Needs ORBIT_TESTING_ENDPOINTS=1 on the Laravel process (the route does not exist otherwise).
 * Evidence: docs/evidence/phase-1/office_v0/ (recording, live screenshots, handoff timing).
 */
const EVIDENCE = resolve(
    import.meta.dirname,
    "../../docs/evidence/phase-1/office_v0",
);
mkdirSync(EVIDENCE, { recursive: true });
const BASE = process.env.BASE_URL ?? "http://127.0.0.1:5173";
const EMAIL = process.env.OWNER_EMAIL ?? "owner@orbit.test";

const STEPS = [
    { key: "research", role: "researcher", tool: "mcp__orbit__web_search" },
    {
        key: "strategy",
        role: "strategist",
        tool: "mcp__orbit__knowledge_search",
    },
    { key: "write", role: "writer", tool: "mcp__orbit__artifact_write" },
    { key: "review", role: "reviewer", tool: "mcp__orbit__qa_check" },
] as const;

function ownerPassword(): string {
    const file = process.env.OWNER_PASSWORD_FILE;
    if (!file) throw new Error("OWNER_PASSWORD_FILE is required");
    return readFileSync(file, "utf8").trim();
}

async function signIn(page: Page) {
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
    await expect(page.getByTestId("office-canvas")).toHaveAttribute(
        "data-canvas",
        "ready",
        { timeout: 15_000 },
    );
}

/**
 * Records every value the canvas' `data-transition` attribute takes, so a 400 ms dossier slide is
 * observed even when it starts and ends between two assertions.
 */
async function watchTransitions(page: Page) {
    await page.evaluate(() => {
        const el = document.querySelector('[data-testid="office-canvas"]');
        const seen: string[] = [];
        // How long each transition was shown, from the attribute appearing to it clearing.
        const shown: Record<string, number> = {};
        let current: { id: string; at: number } | null = null;
        const w = window as unknown as {
            __officeTransitions: string[];
            __officeTransitionMs: Record<string, number>;
        };
        w.__officeTransitions = seen;
        w.__officeTransitionMs = shown;
        if (!el) return;
        new MutationObserver(() => {
            const v = el.getAttribute("data-transition");
            const now = performance.now();
            if (current && current.id !== v) {
                shown[current.id] = Math.round(now - current.at);
                current = null;
            }
            if (v && !current) {
                seen.push(v);
                current = { id: v, at: now };
            }
        }).observe(el, {
            attributes: true,
            attributeFilter: ["data-transition"],
        });
    });
}
const transitionsSeen = (page: Page) =>
    page.evaluate(
        () =>
            (window as unknown as { __officeTransitions?: string[] })
                .__officeTransitions ?? [],
    );
const transitionMs = (page: Page) =>
    page.evaluate(
        () =>
            (
                window as unknown as {
                    __officeTransitionMs?: Record<string, number>;
                }
            ).__officeTransitionMs ?? {},
    );

interface Fired {
    seq: number;
    run_id: string;
    step_id: string | null;
}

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
    const headers = async () => ({
        "x-xsrf-token": await xsrf(),
        "idempotency-key": crypto.randomUUID(),
    });
    const fire = async (body: Record<string, unknown>): Promise<Fired> => {
        const res = await ctx.post("/api/v1/testing/office", {
            data: body,
            headers: await headers(),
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
    const readPaused = async (): Promise<boolean> => {
        const res = await ctx.get("/api/v1/dashboard/counters");
        return ((await res.json()) as { data: { ai_paused: boolean } }).data
            .ai_paused;
    };
    return { ctx, fire, readPaused };
}

/** Runs created by a test and not yet ended; afterAll cancels them so a failure leaves nothing open. */
const openRuns = new Set<string>();

const tag = (page: Page, role: string) =>
    page.getByTestId(`office-tag-${role}`);
const workingRings = (page: Page) =>
    page.locator('[data-testid^="office-ring-"][data-state="working"]');
const runChip = (page: Page, runId: string) =>
    page.locator(`[data-testid="active-run"][data-run-id="${runId}"]`);
const ledgerLine = (page: Page, seq: number) =>
    page.locator(`[data-testid="ledger-lines"] li[data-seq="${seq}"]`);

/**
 * The office shows every run, and the database may hold other runs with open steps for these
 * roles (for example earlier proof runs whose steps wait for an agent service that is not
 * running). "Back to idle" therefore means back to the state the role had before the test run:
 * idle for a role with nothing open, still queued for a role with steps queued elsewhere. A role
 * already working or blocked elsewhere would make the test ambiguous, so it fails up front.
 */
async function baselineOf(page: Page): Promise<Record<string, string>> {
    const out: Record<string, string> = {};
    for (const { role } of STEPS) {
        await expect(tag(page, role)).toBeVisible();
        const state = await tag(page, role).getAttribute("data-state");
        expect(
            ["idle", "queued"],
            `${role} must start idle or queued, not ${state}`,
        ).toContain(state);
        out[role] = state ?? "idle";
    }
    return out;
}

async function expectBack(
    page: Page,
    baseline: Record<string, string>,
    role: string,
) {
    const state = baseline[role] ?? "idle";
    await expect(tag(page, role)).toHaveAttribute("data-state", state);
    if (state === "idle")
        await expect(page.getByTestId(`office-ring-${role}`)).toHaveCount(0);
    else
        await expect(page.getByTestId(`office-ring-${role}`)).toHaveAttribute(
            "data-state",
            state,
        );
    await expect(page.getByTestId(`office-tool-${role}`)).toHaveCount(0);
    await expect(page.getByTestId(`office-blocked-${role}`)).toHaveCount(0);
}

/** Pairs of visible `office-tag-*` boxes that intersect. */
async function tagOverlaps(page: Page): Promise<string[]> {
    return page.evaluate(() => {
        const boxes = [
            ...document.querySelectorAll<HTMLElement>(
                '[data-testid^="office-tag-"], [data-station-label]',
            ),
        ]
            .filter((el) => el.offsetParent !== null)
            .map((el) => ({
                id: el.dataset.testid ?? "",
                r: el.getBoundingClientRect(),
            }))
            .filter((b) => b.r.width > 0 && b.r.height > 0);
        const hits: string[] = [];
        for (let i = 0; i < boxes.length; i++)
            for (let j = i + 1; j < boxes.length; j++) {
                const a = boxes[i]?.r;
                const b = boxes[j]?.r;
                if (!a || !b) continue;
                if (
                    a.left < b.right &&
                    b.left < a.right &&
                    a.top < b.bottom &&
                    b.top < a.bottom
                )
                    hits.push(`${boxes[i]?.id} x ${boxes[j]?.id}`);
            }
        return hits;
    });
}

async function setLocale(page: Page, locale: "en" | "ar" | "ckb") {
    await page.getByTestId("user-menu").click();
    await page.getByTestId(`locale-${locale}`).check({ force: true });
    await expect(page.locator("html")).toHaveAttribute("lang", locale);
    await page.keyboard.press("Escape");
}

test.describe("p1.office_v0", () => {
    test.skip(
        process.env.ORBIT_TESTING_ENDPOINTS !== "1",
        "needs POST /api/v1/testing/office (ORBIT_TESTING_ENDPOINTS=1, local env only)",
    );

    // step.start is refused while AI work is paused. The pause is the owner's decision: the
    // spec never lifts it, it skips instead.
    test.beforeEach(async () => {
        const api = await testingApi();
        const paused = await api.readPaused();
        await api.ctx.dispose();
        test.skip(
            paused,
            "AI work is paused. This spec never resumes it; turn AI work on in the top bar to run the office test.",
        );
    });
    test.afterAll(async () => {
        const api = await testingApi();
        for (const runId of [...openRuns]) {
            // Cleanup only: a run that already ended answers 409, which is fine here.
            await api.ctx.post("/api/v1/testing/office", {
                data: { action: "run.cancel", run_id: runId },
                headers: {
                    "x-xsrf-token": decodeURIComponent(
                        (await api.ctx.storageState()).cookies.find(
                            (c) => c.name === "XSRF-TOKEN",
                        )?.value ?? "",
                    ),
                    "idempotency-key": crypto.randomUUID(),
                },
            });
            openRuns.delete(runId);
        }
        await api.ctx.dispose();
    });

    test("the office follows persisted events: queued, working, tool, handoff, idle, completed; then blocked and cancelled", async ({
        browser,
    }) => {
        test.setTimeout(150_000);
        const context = await browser.newContext({
            viewport: { width: 1440, height: 900 },
            recordVideo: { dir: EVIDENCE, size: { width: 1440, height: 900 } },
        });
        const page = await context.newPage();
        await signIn(page);
        await watchTransitions(page);
        const api = await testingApi();
        // Paces the recording only; the assertions do the waiting.
        const pause = (ms = 600) => page.waitForTimeout(ms);

        // Nothing has happened: no role works and no working ring is drawn.
        await expect(workingRings(page)).toHaveCount(0);
        const baseline = await baselineOf(page);

        // Run 1: the four steps in order.
        const run = await api.fire({ action: "run.create" });
        let prev: Fired | null = null;
        for (const [i, step] of STEPS.entries()) {
            const queued = await api.fire({
                action: "step.queue",
                run_id: run.run_id,
                step: step.key,
            });
            expect(queued.step_id).not.toBeNull();
            if (prev) {
                // The handoff into this step was written by the previous step.complete.
                const handoff = await api.fire({
                    action: "handoff.create",
                    from_step_id: prev.step_id,
                    to_step_id: queued.step_id,
                });
                await expect
                    .poll(() => transitionsSeen(page), { timeout: 5000 })
                    .toContain(`handoff:${handoff.seq}`);
                await expect(
                    page.getByTestId("office-canvas"),
                ).not.toHaveAttribute("data-transition", /.+/, {
                    timeout: 3000,
                });
            }
            await expect(tag(page, step.role)).toHaveAttribute(
                "data-state",
                "queued",
            );
            // Queued is not running: no working ring anywhere.
            await expect(workingRings(page)).toHaveCount(0);
            await pause();

            await api.fire({ action: "step.start", step_id: queued.step_id });
            await expect(tag(page, step.role)).toHaveAttribute(
                "data-state",
                "working",
            );
            await expect(
                page.getByTestId(`office-ring-${step.role}`),
            ).toHaveAttribute("data-state", "working");
            await expect(page.getByTestId(`role-${step.role}`)).toHaveAttribute(
                "data-state",
                "working",
            ); // the DOM mirror for screen readers
            // Only the role with a running step works.
            await expect(workingRings(page)).toHaveCount(1);
            await expect(
                page.locator(
                    '[data-testid^="office-tag-"][data-state="working"]',
                ),
            ).toHaveCount(1);
            await pause();

            await api.fire({
                action: "tool.invoke",
                step_id: queued.step_id,
                tool: step.tool,
                ok: true,
                duration_ms: 420,
            });
            await expect(
                page.getByTestId(`office-tool-${step.role}`),
            ).toHaveAttribute("data-tool", step.tool);
            // The run chip says a step is working only while one is.
            await expect(runChip(page, run.run_id)).toHaveAttribute(
                "data-working",
                "true",
            );
            if (i === 1)
                await page.screenshot({
                    animations: "disabled",
                    path: `${EVIDENCE}/office-live-mid-run.png`,
                });
            await pause();

            const done = await api.fire({
                action: "step.complete",
                step_id: queued.step_id,
                summary_for_next_role: `Office e2e: ${step.key} done`,
                note: `office e2e ${step.key}`,
            });
            expect(done.step_id).toBe(queued.step_id);
            // Back to idle (or to what other runs hold for the role): no working ring, no tool chip.
            await expectBack(page, baseline, step.role);
            await expect(workingRings(page)).toHaveCount(0);
            prev = queued;
        }
        // The last handoff announcement named the reviewer as the receiver.
        await expect(page.getByTestId("office-announcement")).toContainText(
            "Reviewer",
        );

        // run.completed was written by the last step.complete.
        const completed = await api.fire({
            action: "run.complete",
            run_id: run.run_id,
        });
        await expect(ledgerLine(page, completed.seq)).toBeVisible();
        await expect(runChip(page, run.run_id)).toHaveCount(0);
        for (const step of STEPS) await expectBack(page, baseline, step.role);
        // Three handoffs, three dossier slides, each for its own event.
        expect(
            (await transitionsSeen(page)).filter((t) =>
                t.startsWith("handoff:"),
            ),
        ).toHaveLength(3);
        // Each dossier slide is shown for about 400 ms (--dur-office) and cleared in the frame the
        // dossier hides; the bound leaves room for a busy CI frame.
        const timing = await transitionMs(page);
        const slides = Object.entries(timing).filter(([id]) =>
            id.startsWith("handoff:"),
        );
        expect(slides).toHaveLength(3);
        for (const [id, ms] of slides) {
            expect(ms, id).toBeGreaterThanOrEqual(380);
            expect(ms, id).toBeLessThan(560);
        }
        writeFileSync(
            `${EVIDENCE}/office-live-handoff-timing.json`,
            `${JSON.stringify({ recorded_at: new Date().toISOString(), shown_ms: timing }, null, 2)}\n`,
        );
        await pause();

        // Run 2: a blocked step shows the blocked marker; cancelling the run clears it.
        const run2 = await api.fire({ action: "run.create" });
        const research = await api.fire({
            action: "step.queue",
            run_id: run2.run_id,
            step: "research",
        });
        await api.fire({ action: "step.start", step_id: research.step_id });
        await expect(tag(page, "researcher")).toHaveAttribute(
            "data-state",
            "working",
        );
        await pause();
        await api.fire({
            action: "step.block",
            step_id: research.step_id,
            reason_code: "budget",
            summary: "Office e2e: budget block",
        });
        await expect(tag(page, "researcher")).toHaveAttribute(
            "data-state",
            "blocked",
        );
        await expect(
            page.getByTestId("office-blocked-researcher"),
        ).toHaveAttribute("data-reason", "budget");
        await expect(
            page.getByTestId("office-ring-researcher"),
        ).toHaveAttribute("data-state", "blocked");
        await expect(workingRings(page)).toHaveCount(0);
        await expect(runChip(page, run2.run_id)).not.toHaveAttribute(
            "data-working",
            /.*/,
        );
        await expect(page.getByTestId("role-researcher")).toHaveAttribute(
            "data-state",
            "blocked",
        );
        await page.screenshot({
            animations: "disabled",
            path: `${EVIDENCE}/office-live-blocked.png`,
        });
        await pause(800);

        const cancelled = await api.fire({
            action: "run.cancel",
            run_id: run2.run_id,
        });
        await expect(ledgerLine(page, cancelled.seq)).toBeVisible();
        await expect(runChip(page, run2.run_id)).toHaveCount(0);
        // The blocked marker clears and the researcher is back where it was before the test.
        await expectBack(page, baseline, "researcher");
        await expect(workingRings(page)).toHaveCount(0);
        await pause(800);

        const video = page.video();
        await context.close();
        await api.ctx.dispose();
        if (video)
            renameSync(
                await video.path(),
                `${EVIDENCE}/office-live-recording.webm`,
            );
    });

    test("reduced motion: the handoff changes state at once and no transition plays", async ({
        browser,
    }) => {
        const context = await browser.newContext({
            viewport: { width: 1440, height: 900 },
            reducedMotion: "reduce",
        });
        const page = await context.newPage();
        await signIn(page);
        await watchTransitions(page);
        await expect(page.getByTestId("office-canvas")).toHaveAttribute(
            "data-reduced-motion",
            "true",
        );
        const baseline = await baselineOf(page);
        const api = await testingApi();
        const run = await api.fire({ action: "run.create" });
        const research = await api.fire({
            action: "step.queue",
            run_id: run.run_id,
            step: "research",
        });
        await api.fire({ action: "step.start", step_id: research.step_id });
        await expect(tag(page, "researcher")).toHaveAttribute(
            "data-state",
            "working",
        );
        await api.fire({
            action: "step.complete",
            step_id: research.step_id,
            note: "office e2e reduced motion",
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
        await expect(page.getByTestId("office-announcement")).toContainText(
            "Strategist",
        );
        await expectBack(page, baseline, "researcher");
        await expect(tag(page, "strategist")).toHaveAttribute(
            "data-state",
            "queued",
        );
        expect(await transitionsSeen(page)).toEqual([]);
        await api.fire({ action: "run.cancel", run_id: run.run_id });
        await context.close();
        await api.ctx.dispose();
    });

    test("layout: name tags never overlap; below about 860 px of pane width the list is the office", async ({
        browser,
    }) => {
        test.setTimeout(120_000);
        const context = await browser.newContext({
            viewport: { width: 1440, height: 900 },
        });
        const page = await context.newPage();
        await signIn(page);
        const api = await testingApi();
        // A live tag with a tool chip under it, so the stack is more than a tick.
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
        });
        await expect(page.getByTestId("office-tool-researcher")).toBeVisible();

        // 1440: the office pane is about 865 px wide, so the canvas shows.
        await expect(page.getByTestId("office-stage-wrap")).toBeVisible();
        expect(await tagOverlaps(page)).toEqual([]);

        // 1100: two panes, the office pane is about 650 px: the list is the office.
        await page.setViewportSize({ width: 1100, height: 900 });
        await expect(page.getByTestId("office-stage-wrap")).toBeHidden();
        await expect(page.getByTestId("role-researcher")).toBeVisible();
        expect(await tagOverlaps(page)).toEqual([]);
        await page.screenshot({
            animations: "disabled",
            path: `${EVIDENCE}/office-1100.png`,
        });

        // 1099: the Director becomes a tab and the office pane is full width: the canvas returns.
        await page.setViewportSize({ width: 1099, height: 900 });
        await expect(page.getByTestId("office-stage-wrap")).toBeVisible();
        await expect(page.getByTestId("office-tool-researcher")).toBeVisible();
        expect(await tagOverlaps(page)).toEqual([]);
        await page.screenshot({
            animations: "disabled",
            path: `${EVIDENCE}/office-1099.png`,
        });

        await api.fire({ action: "run.cancel", run_id: run.run_id });
        await context.close();
        await api.ctx.dispose();

        // Worst case, every role expanded (fixture preview, dev only): the collision pass keeps
        // all twelve tags apart at the canvas widths of 1440 (865 px) and 1099 (1011 px).
        for (const width of [865, 1011]) {
            const preview = await browser.newContext({
                viewport: { width: width + 32, height: 800 },
            });
            const p = await preview.newPage();
            await p.goto("/office-preview.html?busy=1");
            await expect(p.getByTestId("office-canvas")).toHaveAttribute(
                "data-canvas",
                "ready",
                { timeout: 15_000 },
            );
            await expect(
                p.locator('[data-testid^="office-tag-"][data-state="working"]'),
            ).toHaveCount(12);
            expect(await tagOverlaps(p), `width ${width}`).toEqual([]);
            await preview.close();
        }
    });

    test("right-to-left: overlay chips follow the page direction and the tag dot sits right of the name", async ({
        browser,
    }) => {
        test.setTimeout(120_000);
        const context = await browser.newContext({
            viewport: { width: 1440, height: 900 },
        });
        const page = await context.newPage();
        await signIn(page);
        const api = await testingApi();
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
        });
        try {
            for (const locale of ["ar", "ckb"] as const) {
                await setLocale(page, locale);
                const tagEl = tag(page, "researcher");
                await expect(tagEl).toHaveAttribute("data-state", "working");
                await expect(tagEl).toHaveAttribute("dir", "rtl");
                const dot = await page
                    .getByTestId("office-dot-researcher")
                    .boundingBox();
                const name = await tagEl.locator("bdi").boundingBox();
                expect(dot && name).toBeTruthy();
                if (dot && name)
                    expect(dot.x, locale).toBeGreaterThan(
                        name.x + name.width - 1,
                    );
                await expect(
                    page.getByTestId("office-tool-researcher"),
                ).toHaveAttribute("dir", "rtl");
                await expect(
                    page.getByTestId("office-tool-researcher").locator("code"),
                ).toHaveAttribute("dir", "ltr");
                // The canvas does not mirror.
                await expect(page.getByTestId("office-canvas")).toHaveAttribute(
                    "dir",
                    "ltr",
                );
                expect(await tagOverlaps(page), locale).toEqual([]);
                if (locale === "ar") {
                    await page.evaluate(() => document.fonts.ready);
                    await page.screenshot({
                        animations: "disabled",
                        path: `${EVIDENCE}/office-mid-run-ar-rtl.png`,
                    });
                }
            }
        } finally {
            await setLocale(page, "en");
            await api.fire({ action: "run.cancel", run_id: run.run_id });
            await context.close();
            await api.ctx.dispose();
        }
    });

    test("keyboard: arrow keys move through roles in seat order, mirrored on the canvas; Enter opens the agent panel", async ({
        browser,
    }) => {
        const context = await browser.newContext({
            viewport: { width: 1440, height: 900 },
        });
        const page = await context.newPage();
        await signIn(page);
        const focused = () =>
            page.evaluate(() =>
                document.activeElement?.getAttribute("data-testid"),
            );
        // One tile is in the tab order (roving tabindex).
        await expect(
            page.locator('[data-testid^="role-"][tabindex="0"]'),
        ).toHaveCount(1);
        await page.getByTestId("role-director").focus();
        await expect(tag(page, "director")).toHaveAttribute(
            "data-focused",
            "true",
        );
        await expect(tag(page, "director")).toContainText("Director");
        await page.keyboard.press("ArrowRight");
        expect(await focused()).toBe("role-account_lead");
        await expect(tag(page, "account_lead")).toHaveAttribute(
            "data-focused",
            "true",
        );
        await expect(tag(page, "director")).not.toHaveAttribute(
            "data-focused",
            /.*/,
        );
        await page.keyboard.press("ArrowDown");
        expect(await focused()).toBe("role-researcher");
        await page.keyboard.press("ArrowLeft");
        expect(await focused()).toBe("role-account_lead");
        await page.keyboard.press("End");
        expect(await focused()).toBe("role-producer");
        await page.keyboard.press("Home");
        expect(await focused()).toBe("role-director");
        await page.keyboard.press("Enter");
        await expect(page.getByTestId("agent-panel")).toHaveAttribute(
            "data-role",
            "director",
        );
        await page.keyboard.press("Escape");
        await expect(page.getByTestId("agent-panel")).toHaveCount(0);
        expect(await focused()).toBe("role-director");
        await context.close();
    });

    test("no WebGL: the stage is hidden and the list is shown with the reason", async ({
        browser,
    }) => {
        const context = await browser.newContext({
            viewport: { width: 1440, height: 900 },
        });
        // A browser where WebGL cannot start.
        await context.addInitScript(() => {
            const proto = HTMLCanvasElement.prototype;
            const original = Reflect.get(proto, "getContext") as (
                this: HTMLCanvasElement,
                ...args: unknown[]
            ) => unknown;
            Reflect.set(
                proto,
                "getContext",
                function (this: HTMLCanvasElement, ...args: unknown[]) {
                    const type = args[0];
                    if (type === "webgl" || type === "webgl2") return null;
                    return original.apply(this, args);
                },
            );
        });
        const page = await context.newPage();
        await page.goto("/login");
        await page.getByTestId("login-email").fill(EMAIL);
        await page.getByTestId("login-password").fill(ownerPassword());
        await page.getByTestId("login-submit").click();
        await expect(page.getByTestId("office-canvas")).toHaveAttribute(
            "data-canvas",
            "unavailable",
            { timeout: 15_000 },
        );
        await expect(page.getByTestId("office-stage-wrap")).toBeHidden();
        await expect(
            page.getByTestId("office-canvas-unavailable"),
        ).toBeVisible();
        // The list is the office, visibly (not only for screen readers).
        const tile = page.getByTestId("role-director");
        await expect(tile).toBeVisible();
        expect((await tile.boundingBox())?.width ?? 0).toBeGreaterThan(100);
        await context.close();
    });
});
