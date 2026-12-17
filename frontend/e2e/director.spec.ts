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
 * p1.director and p1.approval (frontend half) against the real stack: Laravel, Reverb,
 * `orbit:director:consume`, the queue worker and the agent service without an Anthropic key.
 * Without a key Laravel ends every turn at once in labelled test mode with its own system card
 * (docs/API-CONTRACTS.md, POST /director/turns), so this spec checks what is real:
 *
 * - a turn is created by the composer and stored (read back from GET /director/turns);
 * - the test-mode system card appears with Laravel's wording and is labelled;
 * - the conversation survives a reload;
 * - interrupt: with nothing running Laravel answers `changed: false`, and the pane offers no
 *   Interrupt button (interrupting a running turn needs a live session; vitest covers it).
 *
 * Approvals: there is no local way to create a pending approval yet (the testing endpoint has no
 * approval action), so the approval card is covered by vitest, not here.
 *
 * Evidence: docs/evidence/phase-1/director/.
 */
const EVIDENCE = resolve(
    import.meta.dirname,
    "../../docs/evidence/phase-1/director",
);
const BASE = process.env.BASE_URL ?? "http://127.0.0.1:5173";
const EMAIL = process.env.OWNER_EMAIL ?? "owner@orbit.test";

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

/** A second session, to read what Laravel stored (never to drive the page). */
async function ownerApi(): Promise<{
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
    const login = await ctx.post("/api/v1/auth/login", {
        headers: { "x-xsrf-token": await xsrf() },
        data: { email: EMAIL, password: ownerPassword() },
    });
    expect(login.ok()).toBe(true);
    return { ctx, xsrf };
}

async function setLocale(page: Page, locale: "en" | "ar" | "ckb") {
    await page.getByTestId("user-menu").click();
    await page.getByTestId(`locale-${locale}`).check({ force: true });
    await expect(page.locator("html")).toHaveAttribute("lang", locale);
    await page.keyboard.press("Escape");
}

async function shot(page: Page, name: string) {
    mkdirSync(EVIDENCE, { recursive: true });
    await page.screenshot({
        animations: "disabled",
        path: `${EVIDENCE}/${name}.png`,
    });
}

/** The Director pane, as a tab below 1100 px. */
async function showDirector(page: Page) {
    const tab = page.getByRole("tab", { name: /Director|بەڕێوەبەر|المدير/ });
    if ((await tab.count()) > 0) await tab.click();
    await expect(page.getByTestId("director-pane")).toBeVisible();
}

test.describe("Director chat (p1.director)", () => {
    test("a test-mode turn is created, labelled, and survives a reload", async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await signIn(page);
        const pane = page.getByTestId("director-pane");
        // Readiness as Laravel's own check reports it: the agent service has no Anthropic key.
        await expect(pane.getByTestId("director-readiness")).toHaveAttribute(
            "data-agent",
            "test_mode",
        );
        await expect(page.getByTestId("composer-note")).toHaveAttribute(
            "data-kind",
            "test_mode",
        );
        await expect(page.getByTestId("composer-send")).toHaveText(
            "Send (test mode, no answer)",
        );

        const text = `What is everyone working on? (e2e ${Date.now()})`;
        await page.getByTestId("composer-text").fill(text);
        const answer = page.waitForResponse(
            (r) =>
                r.url().endsWith("/api/v1/director/turns") &&
                r.request().method() === "POST",
        );
        await page.getByTestId("composer-send").click();
        const res = await answer;
        expect(res.status()).toBe(201);
        const body = (await res.json()) as {
            data: { turn: { id: string; status: string } };
        };
        const turnId = body.data.turn.id;
        expect(body.data.turn.status).toBe("test_mode");
        // The key was sent from sessionStorage and is spent after the 201.
        expect(res.request().headers()["idempotency-key"]).toMatch(
            /^[0-9a-f-]{36}$/,
        );

        const turn = page.locator(`[data-turn-id="${turnId}"]`);
        await expect(turn).toHaveAttribute("data-status", "test_mode");
        await expect(turn.getByTestId("turn-user")).toContainText(text);
        const card = turn.getByTestId("card-system");
        await expect(card).toHaveAttribute(
            "data-code",
            "director_not_connected",
        );
        await expect(card.getByTestId("test-mode-chip")).toHaveText(
            "Test mode",
        );
        await expect(card).toContainText("The Director is not connected");
        await expect(card).toContainText("nothing was answered");
        // Nothing invented: no reply text in a test-mode turn.
        await expect(turn.getByTestId("turn-text")).toHaveCount(0);
        await expect(page.getByTestId("composer-text")).toHaveValue("");
        await shot(page, "director-test-mode-1440-en");

        // Stored by Laravel: the second session reads the same turn.
        const { ctx, xsrf } = await ownerApi();
        const stored = (await (
            await ctx.get("/api/v1/director/turns?limit=5")
        ).json()) as {
            data: {
                turns: {
                    id: string;
                    status: string;
                    text: string;
                    cards: { type: string; code?: string }[];
                }[];
            };
        };
        const row = stored.data.turns.find((t) => t.id === turnId);
        expect(row?.status).toBe("test_mode");
        expect(row?.text).toBe(text);
        expect(row?.cards.map((c) => [c.type, c.code])).toEqual([
            ["system", "director_not_connected"],
        ]);

        // History survives a reload, rebuilt from GET /director/turns.
        await page.reload();
        await expect(page.getByTestId("command-center")).toBeVisible();
        await expect(
            page.locator(
                `[data-turn-id="${turnId}"] [data-testid="card-system"]`,
            ),
        ).toHaveAttribute("data-code", "director_not_connected");
        await expect(
            page.locator(
                `[data-turn-id="${turnId}"] [data-testid="turn-user"]`,
            ),
        ).toContainText(text);

        // Interrupt: nothing is running, so Laravel changes nothing and the pane offers no button.
        await expect(page.getByTestId("director-interrupt")).toHaveCount(0);
        const interrupt = await ctx.post("/api/v1/director/interrupt", {
            headers: {
                "x-xsrf-token": await xsrf(),
                "idempotency-key": `e2e-interrupt-${Date.now()}`,
            },
            data: {},
        });
        expect(interrupt.status()).toBe(200);
        expect(((await interrupt.json()) as { data: unknown }).data).toEqual({
            turn_id: null,
            status: null,
            changed: false,
        });
        // Naming the ended turn changes nothing either.
        const named = await ctx.post("/api/v1/director/interrupt", {
            headers: {
                "x-xsrf-token": await xsrf(),
                "idempotency-key": `e2e-interrupt-named-${Date.now()}`,
            },
            data: { turn_id: turnId },
        });
        expect(named.status()).toBe(200);
        expect(
            ((await named.json()) as { data: { changed: boolean } }).data
                .changed,
        ).toBe(false);
        await ctx.dispose();
    });

    test("screenshots at 1440, 1099 and 360 in English, Sorani and Arabic", async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await signIn(page);
        await expect(page.getByTestId("director-turns")).toBeVisible();
        for (const locale of ["en", "ckb", "ar"] as const) {
            await page.setViewportSize({ width: 1440, height: 900 });
            await setLocale(page, locale);
            await expect(page.locator("html")).toHaveAttribute(
                "dir",
                locale === "en" ? "ltr" : "rtl",
            );
            for (const width of [1440, 1099, 360]) {
                await page.setViewportSize({
                    width,
                    height: width === 360 ? 780 : 900,
                });
                await showDirector(page);
                await expect(
                    page.getByTestId("card-system").last(),
                ).toBeVisible();
                if (locale !== "en") {
                    // The pane mirrors: the composer's send button sits at the inline end, the left.
                    const send = await page
                        .getByTestId("composer-send")
                        .boundingBox();
                    const paneBox = await page
                        .getByTestId("director-pane")
                        .boundingBox();
                    expect((send?.x ?? 0) - (paneBox?.x ?? 0)).toBeLessThan(
                        (paneBox?.width ?? 0) / 2,
                    );
                }
                await shot(page, `director-${width}-${locale}`);
            }
        }
        await page.setViewportSize({ width: 1440, height: 900 });
        await setLocale(page, "en");
    });

    test("the attachment picker lists only what is visible and the composer keeps its draft", async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await signIn(page);
        await page.getByTestId("composer-attach").click();
        const options = page.getByTestId("attach-option");
        const count = await options.count();
        if (count === 0) {
            await expect(
                page.getByText("Nothing to attach yet."),
            ).toBeVisible();
        } else {
            await options.first().click();
            await expect(page.getByTestId("composer-attachment")).toHaveCount(
                1,
            );
        }
        await shot(page, "director-attach-1440-en");
        await page.keyboard.press("Escape");
        await page
            .getByTestId("composer-text")
            .fill("Draft kept across a reload");
        await page.reload();
        await expect(page.getByTestId("composer-text")).toHaveValue(
            "Draft kept across a reload",
        );
        // Clean up the draft so later runs start empty.
        await page.getByTestId("composer-text").fill("");
        if (count > 0)
            await page
                .getByTestId("composer-attachment")
                .getByRole("button")
                .click();
    });
});
