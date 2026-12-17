import { mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { resolve } from "node:path";
import { loadEnv } from "vite";
import {
    type APIRequestContext,
    expect,
    type Page,
    request,
    test,
    type WebSocketRoute,
} from "@playwright/test";

// p1.shell flows against the real stack. Evidence goes to docs/evidence/phase-1/shell/.
const EVIDENCE = resolve(
    import.meta.dirname,
    "../../docs/evidence/phase-1/shell",
);
mkdirSync(EVIDENCE, { recursive: true });
const BASE = process.env.BASE_URL ?? "http://127.0.0.1:5173";
const EMAIL = process.env.OWNER_EMAIL ?? "owner@orbit.test";
// The Reverb port the SPA uses: the same public VITE_ value Vite reads from the repository root.
const REVERB_PORT = process.env.VITE_REVERB_PORT ?? loadEnv("development", resolve(import.meta.dirname, "../.."), "VITE_").VITE_REVERB_PORT ?? "8080";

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
    await expect(page.getByTestId("client-switcher")).toBeEnabled();
    await page.evaluate(() => document.fonts.ready);
}

/** A second, independent session: whatever it does can only reach the page through Reverb. */
async function apiSession(): Promise<{
    ctx: APIRequestContext;
    xsrf: () => Promise<string>;
}> {
    const ctx = await request.newContext({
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
    const res = await ctx.post("/api/v1/auth/login", {
        data: { email: EMAIL, password: ownerPassword() },
        headers: { "x-xsrf-token": await xsrf() },
    });
    expect(res.status()).toBe(200);
    return { ctx, xsrf };
}

async function readPaused(api: { ctx: APIRequestContext }): Promise<boolean> {
    const res = await api.ctx.get("/api/v1/dashboard/counters");
    return ((await res.json()) as { data: { ai_paused: boolean } }).data.ai_paused;
}

async function setPaused(api: { ctx: APIRequestContext; xsrf: () => Promise<string> }, paused: boolean) {
    const res = await api.ctx.post(paused ? "/api/v1/system/pause" : "/api/v1/system/resume", {
        headers: { "x-xsrf-token": await api.xsrf(), "idempotency-key": crypto.randomUUID() },
    });
    expect(res.status()).toBe(200);
}

test.describe("p1.shell", () => {
    // The flows pause and resume AI work; whatever state the owner had is put back afterwards.
    let originalPaused: boolean | null = null;
    test.beforeAll(async () => {
        const api = await apiSession();
        originalPaused = await readPaused(api);
        await api.ctx.dispose();
    });
    test.afterAll(async () => {
        if (originalPaused === null) return;
        const api = await apiSession();
        await setPaused(api, originalPaused);
        await api.ctx.dispose();
    });

    test("login shows real API errors", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.goto("/");
        await expect(page).toHaveURL(/\/login$/);
        await page.getByTestId("login-email").fill("nobody@orbit.test");
        await page.getByTestId("login-password").fill("definitely-wrong");
        await page.getByTestId("login-submit").click();
        await expect(page.getByTestId("login-error")).toHaveText(
            "Email or password is incorrect.",
        );
        await page.evaluate(() => document.fonts.ready);
        await page.screenshot({ animations: "disabled", path: `${EVIDENCE}/login-error-1440x900.png` });
    });

    test("command center at 1440x900 and 1100x800, live event in the ledger", async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        const frames: string[] = [];
        page.on("websocket", (ws) => {
            ws.on("framereceived", (f) => {
                const text =
                    typeof f.payload === "string"
                        ? f.payload
                        : f.payload.toString("utf8");
                if (text.includes("office.event")) frames.push(text);
            });
        });

        await signIn(page);
        await expect(page.getByTestId("role-researcher")).toBeVisible();
        await page.screenshot({ animations: "disabled",
            path: `${EVIDENCE}/command-center-1440x900.png`,
        });

        const topSeq = async () =>
            Number(
                (await page
                    .getByTestId("ledger-lines")
                    .locator("li")
                    .first()
                    .getAttribute("data-seq")) ?? 0,
            );
        const newestOf = (type: string, after: number) =>
            page.evaluate(
                ([t, a]) =>
                    Math.max(
                        0,
                        ...[
                            ...document.querySelectorAll<HTMLElement>(
                                `[data-testid="ledger-lines"] li[data-type="${t}"]`,
                            ),
                        ]
                            .map((li) => Number(li.dataset.seq))
                            .filter((seq) => seq > Number(a)),
                    ),
                [type, String(after)] as const,
            );

        // The flow needs AI work running at the start; a previous aborted run may have left it paused.
        const api = await apiSession();
        const withXsrf = async () => ({ "x-xsrf-token": await api.xsrf(), "idempotency-key": crypto.randomUUID() });
        await api.ctx.post("/api/v1/system/resume", { headers: await withXsrf() });
        await expect(page.getByTestId("pause-switch")).toHaveAttribute("aria-checked", "true", { timeout: 10_000 });
        const before = (await page.getByTestId("ledger-lines").count()) > 0 ? await topSeq() : 0;

        let pausedSeq = 0;
        let resumedSeq = 0;
        try {
            // 1. Pause through the UI switch (owner control).
            await page.getByTestId("pause-switch").click();
            await expect(page.getByTestId("paused-banner")).toBeVisible();
            await expect.poll(() => newestOf("system.ai_paused", before), { timeout: 15_000 }).toBeGreaterThan(before);
            pausedSeq = await newestOf("system.ai_paused", before);
            await page.screenshot({ animations: "disabled", path: `${EVIDENCE}/command-center-paused-1440x900.png` });

            // 2. Resume from the separate API session: the page learns about it only through Reverb.
            const resumed = await api.ctx.post("/api/v1/system/resume", { headers: await withXsrf() });
            expect(resumed.status()).toBe(200);
            await expect.poll(() => newestOf("system.ai_resumed", pausedSeq), { timeout: 15_000 }).toBeGreaterThan(pausedSeq);
            resumedSeq = await newestOf("system.ai_resumed", pausedSeq);
        } finally {
            // Leave the flow's own pause off; afterAll restores the owner's original state.
            await setPaused(api, false);
        }
        await expect(page.getByTestId("paused-banner")).toBeHidden({
            timeout: 5_000,
        });
        await expect(page.getByTestId("pause-switch")).toHaveAttribute(
            "aria-checked",
            "true",
        );
        await page.waitForTimeout(1000); // let the arrival highlight settle
        await page.screenshot({ animations: "disabled",
            path: `${EVIDENCE}/command-center-live-event-1440x900.png`,
        });

        const received = frames.map((f) => {
            const outer = JSON.parse(f) as {
                event: string;
                channel: string;
                data: string;
            };
            const row = JSON.parse(outer.data) as {
                seq: number;
                type: string;
                occurred_at: string;
                actor: string;
                summary: string;
                payload_omitted?: boolean;
            };
            return {
                channel: outer.channel,
                seq: row.seq,
                type: row.type,
                occurred_at: row.occurred_at,
                actor: row.actor,
                summary: row.summary,
                payload_omitted: row.payload_omitted ?? false,
            };
        });
        expect(
            received.some(
                (r) => r.seq === resumedSeq && r.type === "system.ai_resumed",
            ),
        ).toBe(true);
        writeFileSync(
            `${EVIDENCE}/live-event.json`,
            `${JSON.stringify({ recorded_at: new Date().toISOString(), ledger_top_seq_before: before, paused_seq: pausedSeq, resumed_seq: resumedSeq, resume_via: "separate API session, POST /api/v1/system/resume", websocket_office_events: received }, null, 2)}\n`,
        );
        await api.ctx.dispose();

        // 3. Reload: the same lines come back from snapshot plus backfill.
        await page.reload();
        await expect(page.getByTestId("sync-indicator")).toHaveAttribute(
            "data-phase",
            "live",
            { timeout: 15_000 },
        );
        await expect(
            page.locator(
                `[data-testid="ledger-lines"] li[data-seq="${resumedSeq}"]`,
            ),
        ).toBeVisible();
        await expect(
            page.locator(
                `[data-testid="ledger-lines"] li[data-seq="${pausedSeq}"]`,
            ),
        ).toBeVisible();

        // 4. 1100x800 keeps the two-pane layout (the card-list fallback starts below 1100).
        await page.setViewportSize({ width: 1100, height: 800 });
        await expect(page.getByTestId("director-pane")).toBeVisible();
        await page.screenshot({ animations: "disabled",
            path: `${EVIDENCE}/command-center-1100x800.png`,
        });

        // 5. Below 1100 the Director becomes a tab.
        await page.setViewportSize({ width: 1024, height: 768 });
        await expect(page.getByRole("tab", { name: "Director" })).toBeVisible();
        await page.screenshot({ animations: "disabled",
            path: `${EVIDENCE}/command-center-1024x768-office-tab.png`,
        });
        await page.getByRole("tab", { name: "Director" }).click();
        await expect(page.getByTestId("director-pane")).toBeVisible();
        await page.screenshot({ animations: "disabled",
            path: `${EVIDENCE}/command-center-1024x768-director-tab.png`,
        });
    });

    test("events recorded while disconnected are backfilled on reconnect", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        // Route the Reverb socket through Playwright so the test can drop it and hold reconnects.
        const wsSeqs: number[] = [];
        let blocked = false;
        const open: WebSocketRoute[] = [];
        await page.routeWebSocket(new RegExp(`:${REVERB_PORT}/`), (ws) => {
            if (blocked) {
                void ws.close({ code: 1006, reason: "test: network down" });
                return;
            }
            const server = ws.connectToServer();
            open.push(ws);
            ws.onMessage((m) => server.send(m));
            let alive = true;
            ws.onClose(() => {
                alive = false;
            });
            server.onMessage((m) => {
                // Frames for a socket the test already closed never reach the page; do not count them.
                if (!alive || blocked) return;
                const text = typeof m === "string" ? m : m.toString("utf8");
                if (text.includes("office.event")) wsSeqs.push((JSON.parse((JSON.parse(text) as { data: string }).data) as { seq: number }).seq);
                ws.send(m);
            });
        });
        await signIn(page);
        const api = await apiSession();
        const headers = async () => ({ "x-xsrf-token": await api.xsrf(), "idempotency-key": crypto.randomUUID() });
        try {
            blocked = true;
            for (const ws of open.splice(0)) await ws.close({ code: 1006, reason: "test: network down" });
            await expect(page.getByTestId("sync-indicator")).not.toHaveAttribute("data-phase", "live", { timeout: 15_000 });
            const phaseOffline = await page.getByTestId("sync-indicator").getAttribute("data-phase");
            await page.screenshot({ animations: "disabled", path: `${EVIDENCE}/command-center-reconnecting-1440x900.png` });

            // Two events committed while the page cannot receive anything.
            expect((await api.ctx.post("/api/v1/system/pause", { headers: await headers() })).status()).toBe(200);
            expect((await api.ctx.post("/api/v1/system/resume", { headers: await headers() })).status()).toBe(200);
            const snapshot = (await (await api.ctx.get("/api/v1/office/snapshot")).json()) as { data: { last_seq: number } };
            const page500 = await api.ctx.get(`/api/v1/office/events?after=${Math.max(0, snapshot.data.last_seq - 2)}&limit=500`);
            const missed = ((await page500.json()) as { data: { events: { seq: number; type: string }[] } }).data.events.slice(-2);
            expect(missed.map((e) => e.type)).toEqual(["system.ai_paused", "system.ai_resumed"]);
            await page.waitForTimeout(1500); // let the relay broadcast into the void
            for (const e of missed) await expect(page.locator(`[data-testid="ledger-lines"] li[data-seq="${e.seq}"]`)).toHaveCount(0);

            blocked = false;
            await expect(page.getByTestId("sync-indicator")).toHaveAttribute("data-phase", "live", { timeout: 45_000 });
            for (const e of missed) {
                await expect(page.locator(`[data-testid="ledger-lines"] li[data-seq="${e.seq}"]`)).toBeVisible({ timeout: 15_000 });
                expect(wsSeqs).not.toContain(e.seq);
            }
            await page.screenshot({ animations: "disabled", path: `${EVIDENCE}/command-center-after-reconnect-1440x900.png` });
            writeFileSync(
                `${EVIDENCE}/reconnect-backfill.json`,
                `${JSON.stringify({ recorded_at: new Date().toISOString(), phase_while_disconnected: phaseOffline, missed_while_disconnected: missed, delivered_over_websocket: wsSeqs, shown_in_ledger_after_reconnect: missed.map((e) => e.seq), how: "socket closed and reconnects refused via page.routeWebSocket; events recorded through a second API session; page backfilled GET /office/events?after=<last applied seq> on resubscribe" }, null, 2)}\n`,
            );
        } finally {
            blocked = false;
            await setPaused(api, false);
            await api.ctx.dispose();
        }
    });

    test("Kurdish Sorani is right-to-left with Vazirmatn", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await signIn(page);
        await page.getByTestId("user-menu").click();
        await page.getByTestId("locale-ckb").check({ force: true });
        await expect(page.locator("html")).toHaveAttribute("dir", "rtl");
        await expect(page.locator("html")).toHaveAttribute("lang", "ckb");
        await page.keyboard.press("Escape");
        await page.evaluate(() => document.fonts.ready);
        const font = await page.evaluate(
            () => getComputedStyle(document.body).fontFamily,
        );
        expect(font).toContain("Vazirmatn");
        const loaded = await page.evaluate(() =>
            [...document.fonts]
                .filter((f) => f.status === "loaded")
                .map((f) => f.family),
        );
        expect(loaded.some((f) => f.includes("Vazirmatn"))).toBe(true);
        await expect(
            page.getByRole("heading", { name: "نووسینگە" }),
        ).toBeVisible();
        // Ledger lines are written from the event type in Sorani, not copied from the English summary.
        const pausedLine = page.locator('[data-testid="ledger-lines"] li[data-type="system.ai_paused"]').first();
        await expect(pausedLine).toContainText("کاری AI ـی ڕاگرت");
        await page.screenshot({ animations: "disabled",
            path: `${EVIDENCE}/command-center-ckb-rtl-1440x900.png`,
        });

        await page.getByTestId("nav-group-clients").click();
        await page.getByTestId("nav-page-strategy").click();
        await expect(page.getByTestId("module-strategy")).toBeVisible();
        await page.screenshot({ animations: "disabled",
            path: `${EVIDENCE}/module-strategy-ckb-1440x900.png`,
        });

        // Arabic as well, then back to English for the other flows on this device.
        await page.getByTestId("user-menu").click();
        await page.getByTestId("locale-ar").check({ force: true });
        await expect(page.locator("html")).toHaveAttribute("lang", "ar");
        await page.keyboard.press("Escape");
        await page.goto("/");
        await expect(page.getByTestId("command-center")).toBeVisible();
        await expect(page.getByTestId("sync-indicator")).toHaveAttribute("data-phase", "live", { timeout: 15_000 });
        await expect(page.getByTestId("role-researcher")).toBeVisible();
        await page.evaluate(() => document.fonts.ready);
        await page.screenshot({ animations: "disabled",
            path: `${EVIDENCE}/command-center-ar-rtl-1440x900.png`,
        });
        await page.getByTestId("user-menu").click();
        await page.getByTestId("locale-en").check({ force: true });
        await expect(page.locator("html")).toHaveAttribute("dir", "ltr");
    });

    test("module pages: not-built empty state, keyboard navigation, costs", async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await signIn(page);

        // Reduced motion: transitions collapse to an instant state change.
        await page.emulateMedia({ reducedMotion: "reduce" });
        const duration = await page.getByTestId("ledger").evaluate((el) => getComputedStyle(el).transitionDuration);
        expect(duration).toBe("0s");
        await page.emulateMedia({ reducedMotion: "no-preference" });


        // Keyboard only: focus the Production group, open it, move to Videographer.
        await page.getByTestId("nav-group-production").focus();
        await page.keyboard.press("Enter");
        await expect(page.getByTestId("nav-page-production")).toBeFocused();
        await page.keyboard.press("ArrowDown");
        await expect(page.getByTestId("nav-page-videographer")).toBeFocused();
        await page.keyboard.press("Escape");
        await expect(page.getByTestId("nav-page-videographer")).toBeHidden();
        await expect(page.getByTestId("nav-group-production")).toBeFocused();

        await page.getByTestId("nav-group-clients").click();
        await page.getByTestId("nav-page-knowledge").click();
        await expect(page.getByTestId("module-knowledge")).toBeVisible();
        await expect(page.getByTestId("module-delivery")).toContainText(
            "p2.knowledge",
        );
        await page.screenshot({ animations: "disabled",
            path: `${EVIDENCE}/module-not-built-knowledge-1440x900.png`,
        });

        await page.goto("/settings");
        await expect(page.getByTestId("module-delivery")).toHaveText(
            "Not scheduled in the plan yet",
        );

        await page.goto("/costs");
        await expect(page.getByTestId("module-costs")).toBeVisible();
        await expect(page.getByTestId("client-switcher")).toBeEnabled();
        await expect(
            page.getByText("All amounts are estimates", { exact: false }),
        ).toBeVisible();
        // Either the ledger table or its designed empty state, never a load failure.
        await expect(page.getByText("The cost ledger could not be loaded.")).toBeHidden();
        await expect(page.getByRole("heading", { name: "Newest entries" })).toBeVisible();
        await expect(page.getByRole("table")).toBeVisible();
        await page.screenshot({ animations: "disabled", path: `${EVIDENCE}/costs-1440x900.png` });

        // Logout returns to login, and the guard keeps the shell closed afterwards.
        await page.getByTestId("user-menu").click();
        await page.getByTestId("logout").click();
        await expect(page).toHaveURL(/\/login$/);
        await page.goto("/");
        await expect(page).toHaveURL(/\/login$/);
    });
});
