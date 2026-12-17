import { readFileSync } from "node:fs";
import {
    type APIRequestContext,
    expect,
    type Page,
    request,
    test,
} from "@playwright/test";

/**
 * p5 against the real stack: events are fired through the local-only test endpoint
 * `POST /api/v1/testing/office` (docs/API-CONTRACTS.md A.1) and the spec asserts the overlay
 * anchors, the Flow view and the Replay bar. Skipped unless ORBIT_TESTING_ENDPOINTS=1 and
 * OWNER_PASSWORD_FILE are set (the Playwright browser cannot sign in otherwise). `review.*`,
 * `consultation.*` and `assignment.*` have no test-endpoint action, so their movement is covered
 * by the reducer tests and the fixture-preview recording.
 */
const BASE = process.env.BASE_URL ?? "http://127.0.0.1:5173";
const EMAIL = process.env.OWNER_EMAIL ?? "owner@orbit.test";
const password = () =>
    readFileSync(process.env.OWNER_PASSWORD_FILE ?? "", "utf8").trim();
const openRuns = new Set<string>();

async function api(): Promise<{
    ctx: APIRequestContext;
    fire: (
        b: Record<string, unknown>,
    ) => Promise<{ run_id: string; step_id: string | null; seq: number }>;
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
    const login = await ctx.post("/api/v1/auth/login", {
        data: { email: EMAIL, password: password() },
        headers: { "x-xsrf-token": await xsrf() },
    });
    expect(login.status()).toBe(200);
    const fire = async (body: Record<string, unknown>) => {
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
        const data = (
            (await res.json()) as {
                data: { run_id: string; step_id: string | null; seq: number };
            }
        ).data;
        if (body.action === "run.create") openRuns.add(data.run_id);
        if (body.action === "run.cancel") openRuns.delete(data.run_id);
        return data;
    };
    return { ctx, fire };
}

async function signIn(page: Page) {
    await page.goto("/login");
    await page.getByTestId("login-email").fill(EMAIL);
    await page.getByTestId("login-password").fill(password());
    await page.getByTestId("login-submit").click();
    await expect(page.getByTestId("command-center")).toBeVisible();
    await expect(page.getByTestId("sync-indicator")).toHaveAttribute(
        "data-phase",
        "live",
        { timeout: 15_000 },
    );
}

test.describe("p5 office v1", () => {
    test.skip(
        process.env.ORBIT_TESTING_ENDPOINTS !== "1" ||
            !process.env.OWNER_PASSWORD_FILE,
        "needs ORBIT_TESTING_ENDPOINTS=1 and OWNER_PASSWORD_FILE (the browser must be able to sign in)",
    );
    test.afterAll(async () => {
        const { fire } = await api();
        for (const run_id of [...openRuns])
            await fire({ action: "run.cancel", run_id }).catch(() => undefined);
    });

    test("a block walks the role to the Director's office, the Flow view shows the run, replay reaches the same end", async ({
        page,
    }) => {
        const a = await api();
        await signIn(page);
        const run = await a.fire({ action: "run.create" });
        const step = await a.fire({
            action: "step.queue",
            run_id: run.run_id,
            step: "research",
        });
        await a.fire({ action: "step.start", step_id: step.step_id });
        const stack = page.getByTestId("office-stack-researcher");
        await expect(stack).toHaveAttribute("data-anchor", "seat:researcher");
        await a.fire({
            action: "step.block",
            step_id: step.step_id,
            reason_code: "budget",
            summary: "p5 e2e block",
        });
        await expect(stack).toHaveAttribute("data-anchor", /^director:/);

        await page.getByTestId("office-mode-flow").click();
        await expect(page.getByTestId(`flow-open-${run.run_id}`)).toBeVisible();
        await expect(
            page
                .locator(
                    `[data-testid^="flow-node-"][data-role="researcher"][data-state="blocked"]`,
                )
                .first(),
        ).toBeVisible();
        await page.getByTestId("office-mode-office").click();

        const end = await a.fire({ action: "run.cancel", run_id: run.run_id });
        await expect(stack).toHaveAttribute("data-anchor", "seat:researcher");

        await page.getByTestId("office-mode-replay").click();
        const requests: string[] = [];
        await page.getByTestId("replay-load").click();
        await expect(page.getByTestId("replay-scrubber")).toBeVisible();
        page.on("request", (r) => requests.push(r.url()));
        const total = await page
            .getByTestId("replay-scrubber")
            .getAttribute("max");
        await page.getByTestId("replay-scrubber").fill(String(total));
        await expect(page.getByTestId("replay-position")).toContainText(
            String(total),
        );
        expect(requests.filter((u) => u.includes("/office/events"))).toEqual(
            [],
        );
        expect(end.seq).toBeGreaterThan(0);
    });
});
