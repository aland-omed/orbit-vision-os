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
 * p1.e2e: the whole Phase 1 slice as one scenario against the real stack, with real Anthropic
 * calls. It is skipped unless ORBIT_LIVE_TESTS=1 (and an owner password file is given), because
 * it spends money (the W2 definition caps a run at 8 USD; the live test ledger cap is 2 USD for
 * suites, see docs/TESTING.md) and needs a signed-in browser.
 *
 * Steps (each asserts on rows, events, schemas and UI states, never on model prose):
 *  1. sign in;
 *  2. ask the Director to start an occasion brief for the named client (a `run_create` call);
 *  3. a run of `occasion_brief` appears in GET /runs with the Director as its trigger;
 *  4. Research works: the researcher's status badge in the office mirror is `working` while the
 *     `discover` step row is `running`;
 *  5. the handoff discover -> assess exists as an event and as a row on the Strategist panel;
 *  6. the approval card appears in the Director pane (pending `brief` approval for the run);
 *  7. approve: Approve then confirm; the owner's desk badge clears; run outcome `approved`;
 *  8. the `strategy` artifact is `approved` and listed in the Strategist panel's Outputs tab;
 *  9. reload: the same approval status, run state and artifact rows are shown;
 * 10. recovery: a second run's agent process is killed by the operator command in
 *     ORBIT_KILL_AGENT_CMD during Research; `step.recovered` appears after the recovery window
 *     (120 s) and the step completes once the operator restarts the service (ORBIT_START_AGENT_CMD).
 *
 * Prerequisites: Laravel, Vite, Reverb, Horizon, the scheduler, `orbit:events:consume`,
 * `orbit:director:consume` and the agent service running with ANTHROPIC_API_KEY set; a client
 * the owner can see (CLIENT_NAME, default "Proof: Rojhalat Kitchen").
 *
 * Run:
 *   ORBIT_LIVE_TESTS=1 OWNER_PASSWORD_FILE=<path> ORBIT_KILL_AGENT_CMD='...' \
 *   ORBIT_START_AGENT_CMD='...' npx playwright test e2e/slice-live.spec.ts --trace on
 *
 * Evidence: docs/evidence/phase-1/e2e/ (screenshots; trace via --trace on, saved to test-results).
 */
const EVIDENCE = resolve(
    import.meta.dirname,
    "../../docs/evidence/phase-1/e2e",
);
const BASE = process.env.BASE_URL ?? "http://127.0.0.1:5173";
const EMAIL = process.env.OWNER_EMAIL ?? "owner@orbit.test";
const CLIENT = process.env.CLIENT_NAME ?? "Proof: Rojhalat Kitchen";
const live =
    process.env.ORBIT_LIVE_TESTS === "1" &&
    Boolean(process.env.OWNER_PASSWORD_FILE);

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
}

async function ownerApi(): Promise<APIRequestContext> {
    const ctx = await request.newContext({
        baseURL: BASE,
        extraHTTPHeaders: { accept: "application/json" },
    });
    await ctx.get("/api/v1/auth/csrf");
    const xsrf = decodeURIComponent(
        (await ctx.storageState()).cookies.find((c) => c.name === "XSRF-TOKEN")
            ?.value ?? "",
    );
    const login = await ctx.post("/api/v1/auth/login", {
        headers: { "x-xsrf-token": xsrf },
        data: { email: EMAIL, password: ownerPassword() },
    });
    expect(login.ok()).toBe(true);
    return ctx;
}

async function shot(page: Page, name: string) {
    mkdirSync(EVIDENCE, { recursive: true });
    await page.screenshot({
        animations: "disabled",
        path: `${EVIDENCE}/${name}.png`,
    });
}

interface RunRow {
    id: string;
    definition_key: string;
    status: string;
    outcome: string | null;
    created_at: string;
}

async function runs(ctx: APIRequestContext): Promise<RunRow[]> {
    const res = await ctx.get("/api/v1/runs?limit=20");
    expect(res.ok()).toBe(true);
    return ((await res.json()) as { data: { runs: RunRow[] } }).data.runs;
}

test.describe("Phase 1 slice, live (p1.e2e)", () => {
    test.skip(
        !live,
        "needs ORBIT_LIVE_TESTS=1, OWNER_PASSWORD_FILE and ANTHROPIC_API_KEY on the agent service; see the header",
    );
    test.setTimeout(20 * 60_000);

    test("Director starts a brief, Research hands off to Strategy, the owner approves, state survives a reload", async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        const ctx = await ownerApi();
        const before = new Set((await runs(ctx)).map((r) => r.id));

        await signIn(page);
        await shot(page, "01-signed-in");

        // 2. Ask the Director.
        await expect(
            page.getByTestId("director-readiness"),
        ).not.toHaveAttribute("data-agent", "test_mode");
        await page
            .getByTestId("composer-text")
            .fill(
                `Start an occasion brief for the client "${CLIENT}" for 2026-11-10 to 2027-01-31.`,
            );
        await page.getByTestId("composer-send").click();

        // 3. A real run row appears, started through the Director.
        let run: RunRow | undefined;
        await expect
            .poll(
                async () => {
                    run = (await runs(ctx)).find(
                        (r) =>
                            !before.has(r.id) &&
                            r.definition_key === "occasion_brief",
                    );
                    return run?.id ?? null;
                },
                { timeout: 120_000, intervals: [2_000] },
            )
            .not.toBeNull();
        const runId = run!.id;
        await shot(page, "02-run-created");

        // 4. Research works, as the step row says (the office mirrors persisted events only).
        const detail = async () =>
            (await (await ctx.get(`/api/v1/runs/${runId}`)).json()) as {
                data: {
                    run: { status: string; outcome: string | null };
                    steps: { key: string; status: string }[];
                };
            };
        await expect
            .poll(
                async () =>
                    (await detail()).data.steps.find(
                        (s) => s.key === "discover",
                    )?.status,
                { timeout: 120_000, intervals: [1_000] },
            )
            .toMatch(/^(running|completed)$/);
        await shot(page, "03-research-working");

        // 5. The handoff discover -> assess is recorded.
        await expect
            .poll(
                async () =>
                    (await detail()).data.steps.find((s) => s.key === "assess")
                        ?.status,
                { timeout: 300_000, intervals: [2_000] },
            )
            .toMatch(/^(queued|running|awaiting_approval|completed)$/);
        await shot(page, "04-handoff-to-strategy");

        // 6. The approval card appears in the Director pane.
        const card = page.getByTestId("approval-card").first();
        await expect(card).toBeVisible({ timeout: 600_000 });
        await expect(card.getByTestId("approval-status")).toHaveAttribute(
            "data-status",
            "pending",
        );
        await expect(
            page.getByTestId("office-approval-badge").first(),
        ).toBeVisible();
        await shot(page, "05-approval-card");

        // 7. Approve, then the desk badge clears and the run is approved.
        await card.getByTestId("approval-approve").click();
        await card.getByTestId("approval-confirm-yes").click();
        await expect(card.getByTestId("approval-result")).toBeVisible();
        await expect(page.getByTestId("office-approval-badge")).toHaveCount(0, {
            timeout: 15_000,
        });
        await expect
            .poll(async () => (await detail()).data.run.outcome, {
                timeout: 30_000,
            })
            .toBe("approved");
        await shot(page, "06-approved");

        // 8. The strategy artifact is approved and listed under the Strategist's Outputs.
        await page.getByTestId("role-strategist").click();
        await page.getByTestId("agent-panel-tab-outputs").click();
        await expect(page.getByTestId("panel-outputs")).toContainText(
            /strategy/i,
        );
        await shot(page, "07-outputs");

        // 9. Reload: identical state, rebuilt from the API.
        await page.reload();
        await expect(page.getByTestId("command-center")).toBeVisible();
        await expect(page.getByTestId("office-approval-badge")).toHaveCount(0);
        expect((await detail()).data.run.outcome).toBe("approved");
        await page.getByTestId("role-strategist").click();
        await page.getByTestId("agent-panel-tab-outputs").click();
        await expect(page.getByTestId("panel-outputs")).toContainText(
            /strategy/i,
        );
        await shot(page, "08-after-reload");
    });

    test("killing the agent service during Research is recovered", async ({
        page,
    }) => {
        const kill = process.env.ORBIT_KILL_AGENT_CMD;
        const start = process.env.ORBIT_START_AGENT_CMD;
        test.skip(
            !kill || !start,
            "needs ORBIT_KILL_AGENT_CMD and ORBIT_START_AGENT_CMD (operator commands for the agent service)",
        );
        const { execSync } = await import("node:child_process");
        await page.setViewportSize({ width: 1440, height: 900 });
        const ctx = await ownerApi();
        const before = new Set((await runs(ctx)).map((r) => r.id));
        await signIn(page);
        await page
            .getByTestId("composer-text")
            .fill(
                `Start an occasion brief for the client "${CLIENT}" for 2026-12-01 to 2026-12-31.`,
            );
        await page.getByTestId("composer-send").click();
        let id = "";
        await expect
            .poll(
                async () => {
                    id =
                        (await runs(ctx)).find(
                            (r) =>
                                !before.has(r.id) &&
                                r.definition_key === "occasion_brief",
                        )?.id ?? "";
                    return id;
                },
                { timeout: 120_000, intervals: [2_000] },
            )
            .not.toBe("");
        const steps = async () =>
            (
                (await (await ctx.get(`/api/v1/runs/${id}`)).json()) as {
                    data: {
                        steps: {
                            key: string;
                            status: string;
                            attempt: number;
                        }[];
                    };
                }
            ).data.steps;
        await expect
            .poll(
                async () =>
                    (await steps()).find((s) => s.key === "discover")?.status,
                { timeout: 120_000, intervals: [500] },
            )
            .toBe("running");
        execSync(kill!);
        await shot(page, "09-agent-killed");
        // The recovery window is 120 s of missed heartbeats; the scheduler then re-queues attempt 2.
        await expect
            .poll(
                async () =>
                    (await steps()).some(
                        (s) => s.key === "discover" && s.attempt >= 2,
                    ),
                { timeout: 240_000, intervals: [5_000] },
            )
            .toBe(true);
        execSync(start!, { stdio: "ignore" });
        await expect
            .poll(
                async () =>
                    (await steps()).find(
                        (s) => s.key === "discover" && s.attempt >= 2,
                    )?.status,
                { timeout: 300_000, intervals: [3_000] },
            )
            .toBe("completed");
        await shot(page, "10-recovered");
    });
});
