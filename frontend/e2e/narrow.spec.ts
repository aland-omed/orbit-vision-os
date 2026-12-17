import { mkdirSync, readFileSync } from "node:fs";
import { resolve } from "node:path";
import { expect, type Page, test } from "@playwright/test";

// The shell's top bar at 360 x 740 in every locale (UI-UX "Top bar below 640 px"), against the
// real stack. Evidence goes to docs/evidence/phase-1/shell-narrow/.
const EVIDENCE = resolve(
    import.meta.dirname,
    "../../docs/evidence/phase-1/shell-narrow",
);
mkdirSync(EVIDENCE, { recursive: true });
const EMAIL = process.env.OWNER_EMAIL ?? "owner@orbit.test";
const WIDTH = 360;

function ownerPassword(): string {
    const file = process.env.OWNER_PASSWORD_FILE;
    if (!file) throw new Error("OWNER_PASSWORD_FILE is required");
    return readFileSync(file, "utf8").trim();
}

async function signIn(page: Page, collapsed = true) {
    await page.goto("/login");
    await page.getByTestId("login-email").fill(EMAIL);
    await page.getByTestId("login-password").fill(ownerPassword());
    await page.getByTestId("login-submit").click();
    await expect(page.getByTestId("command-center")).toBeVisible();
    await expect(page.getByTestId("client-switcher")).toBeEnabled();
    await expect(page.getByTestId("client-switcher")).toHaveAttribute(
        "aria-busy",
        "false",
    );
    await expect(page.getByTestId("sync-indicator")).toHaveAttribute(
        "data-phase",
        "live",
        { timeout: 15_000 },
    );
    if (collapsed)
        await expect(page.getByTestId("counters-toggle")).toBeVisible();
    await page.evaluate(() => document.fonts.ready);
}

async function setLocale(page: Page, locale: "en" | "ar" | "ckb") {
    await page.getByTestId("user-menu").click();
    await page.getByTestId(`locale-${locale}`).check({ force: true });
    await expect(page.locator("html")).toHaveAttribute("lang", locale);
    await page.keyboard.press("Escape");
    await expect(page.getByTestId("user-menu")).toHaveAttribute(
        "aria-expanded",
        "false",
    );
    await page.evaluate(() => document.fonts.ready);
}

type Box = { name: string; x: number; y: number; w: number; h: number };

/** Every rendered focusable control of the top bar, in DOM order (menus closed). */
async function topBarControls(page: Page): Promise<Box[]> {
    return page.getByTestId("top-bar").evaluate((header) => {
        const sel = "a[href], button, select, input, [tabindex='0']";
        return [...header.querySelectorAll<HTMLElement>(sel)]
            .filter((el) => {
                const r = el.getBoundingClientRect();
                return (
                    r.width > 0 &&
                    r.height > 0 &&
                    el.closest("[hidden]") === null
                );
            })
            .map((el) => {
                const r = el.getBoundingClientRect();
                return {
                    name:
                        el.dataset.testid ??
                        el.getAttribute("aria-label") ??
                        el.tagName.toLowerCase(),
                    x: r.x,
                    y: r.y,
                    w: r.width,
                    h: r.height,
                };
            });
    });
}

const intersects = (a: Box, b: Box) =>
    a.x < b.x + b.w && b.x < a.x + a.w && a.y < b.y + b.h && b.y < a.y + a.h;

async function shot(page: Page, name: string) {
    // Closing the account menu with Escape returns focus to its button; the evidence shows the
    // bar at rest, without that focus ring.
    await page.evaluate(() =>
        (document.activeElement as HTMLElement | null)?.blur(),
    );
    await page.screenshot({ path: `${EVIDENCE}/${name}.png` });
}

test.describe("narrow top bar", () => {
    test.use({ viewport: { width: WIDTH, height: 740 } });

    for (const locale of ["en", "ckb", "ar"] as const) {
        test(`top bar fits without overlap in ${locale}`, async ({ page }) => {
            await signIn(page);
            await setLocale(page, locale);
            await expect(page.locator("html")).toHaveAttribute(
                "dir",
                locale === "en" ? "ltr" : "rtl",
            );

            expect(
                await page.evaluate(() => document.documentElement.scrollWidth),
            ).toBeLessThanOrEqual(WIDTH);

            // The wide strip is gone; the logo, client focus, counters, pause and menu stay.
            await expect(page.getByTestId("counter-approvals")).toBeHidden();
            await expect(page.getByTestId("client-switcher")).toBeVisible();
            await expect(page.getByTestId("counters-toggle")).toBeVisible();
            const pause = page
                .getByTestId("pause-switch")
                .or(page.getByTestId("pause-readonly"));
            await expect(pause).toBeVisible();
            await expect(page.getByTestId("user-menu")).toBeVisible();

            const controls = await topBarControls(page);
            expect(controls.map((c) => c.name)).toEqual([
                expect.any(String), // the logo link, named "Home" in the locale
                "client-switcher",
                "counters-toggle",
                expect.stringMatching(/^pause-(switch|readonly)$/),
                "user-menu",
            ]);
            for (const c of controls) {
                expect(c.x, c.name).toBeGreaterThanOrEqual(0);
                expect(c.x + c.w, c.name).toBeLessThanOrEqual(WIDTH);
            }
            for (let i = 0; i < controls.length; i++)
                for (let j = i + 1; j < controls.length; j++)
                    expect(
                        intersects(controls[i]!, controls[j]!),
                        `${controls[i]!.name} overlaps ${controls[j]!.name}`,
                    ).toBe(false);

            // Visual order follows the reading direction, so Tab order (DOM order) matches it.
            const xs = controls.map((c) => c.x);
            const sorted = [...xs].sort((a, b) =>
                locale === "en" ? a - b : b - a,
            );
            expect(xs).toEqual(sorted);

            await shot(page, `topbar-360-${locale}`);

            // Keyboard: from the logo link, Tab walks the bar in that order.
            await page
                .getByTestId("top-bar")
                .locator("a[href]")
                .first()
                .focus();
            const order: string[] = [];
            for (let i = 1; i < controls.length; i++) {
                await page.keyboard.press("Tab");
                order.push(
                    await page.evaluate(
                        () =>
                            (document.activeElement as HTMLElement | null)
                                ?.dataset.testid ?? "",
                    ),
                );
            }
            expect(order).toEqual(controls.slice(1).map((c) => c.name));
        });
    }

    test("the counters open as a list with their honest states", async ({
        page,
    }) => {
        await signIn(page);
        await setLocale(page, "en");
        const toggle = page.getByTestId("counters-toggle");
        await toggle.focus();
        await page.keyboard.press("Enter");
        await expect(toggle).toHaveAttribute("aria-expanded", "true");
        const list = page.getByTestId("counters-list");
        await expect(list).toBeVisible();
        for (const id of [
            "counter-approvals-row",
            "counter-runs-row",
            "counter-spend-row",
            "counter-load-row",
            "counter-paused-row",
        ])
            await expect(page.getByTestId(id)).toBeVisible();

        // Whatever the server reports: an unavailable counter reads in words and never as a
        // number; available spend carries the Estimate mark.
        for (const id of ["counter-approvals-row", "counter-load-row"]) {
            const text = (await page.getByTestId(id).textContent()) ?? "";
            if (text.includes("Not available yet"))
                expect(text.replace(/p\d\.[a-z_]+/g, "")).not.toMatch(/\d/);
        }
        const spend = page.getByTestId("counter-spend-row");
        if (!((await spend.textContent()) ?? "").includes("Not available yet"))
            await expect(spend.getByTestId("spend-estimate")).toBeVisible();

        const paused = await page.evaluate(async () => {
            const res = await fetch("/api/v1/dashboard/counters", {
                headers: { accept: "application/json" },
                credentials: "include",
            });
            return ((await res.json()) as { data: { ai_paused: boolean } }).data
                .ai_paused;
        });
        await expect(page.getByTestId("counter-paused-row")).toContainText(
            paused ? "Paused" : "Allowed",
        );

        // The panel stays inside the viewport and the page still does not scroll sideways.
        const box = await page
            .locator(`#${await toggle.getAttribute("aria-controls")}`)
            .boundingBox();
        expect(box).not.toBeNull();
        expect(box!.x).toBeGreaterThanOrEqual(0);
        expect(box!.x + box!.width).toBeLessThanOrEqual(WIDTH);
        expect(
            await page.evaluate(() => document.documentElement.scrollWidth),
        ).toBeLessThanOrEqual(WIDTH);
        await shot(page, "topbar-360-counters-open-en");

        // Escape closes and returns focus to the button.
        await page.keyboard.press("Escape");
        await expect(list).toBeHidden();
        await expect(toggle).toBeFocused();

        // In Arabic, the list mirrors.
        await setLocale(page, "ar");
        await toggle.click();
        await expect(list).toBeVisible();
        await shot(page, "topbar-360-counters-open-ar");
        await page.keyboard.press("Escape");
    });

    // The counters collapse below 1024 px, where the strip would run into the pause switch (it
    // needs about 960 px in Sorani); the rest of the narrow layout starts below 640 px.
    for (const [width, collapsed] of [
        [480, true],
        [640, true],
        [1023, true],
        [1024, false],
    ] as const) {
        test(`at ${width} px the bar fits in every locale`, async ({
            page,
        }) => {
            await page.setViewportSize({ width, height: 740 });
            await signIn(page, collapsed);
            await expect(page.getByTestId("counter-approvals")).toBeVisible({
                visible: !collapsed,
            });
            await expect(page.getByTestId("counters-toggle")).toBeVisible({
                visible: collapsed,
            });
            for (const locale of ["en", "ckb", "ar"] as const) {
                await setLocale(page, locale);
                expect(
                    await page.evaluate(
                        () => document.documentElement.scrollWidth,
                    ),
                ).toBeLessThanOrEqual(width);
                const controls = await topBarControls(page);
                for (const c of controls) {
                    expect(c.x, `${locale} ${c.name}`).toBeGreaterThanOrEqual(
                        0,
                    );
                    expect(
                        c.x + c.w,
                        `${locale} ${c.name}`,
                    ).toBeLessThanOrEqual(width);
                }
                for (let i = 0; i < controls.length; i++)
                    for (let j = i + 1; j < controls.length; j++)
                        expect(
                            intersects(controls[i]!, controls[j]!),
                            `${locale}: ${controls[i]!.name} overlaps ${controls[j]!.name}`,
                        ).toBe(false);
                if (collapsed) {
                    // The open list stays inside the viewport.
                    const toggle = page.getByTestId("counters-toggle");
                    await toggle.click();
                    const box = await page
                        .locator(
                            `#${await toggle.getAttribute("aria-controls")}`,
                        )
                        .boundingBox();
                    expect(box!.x, locale).toBeGreaterThanOrEqual(0);
                    expect(box!.x + box!.width, locale).toBeLessThanOrEqual(
                        width,
                    );
                    if (width === 640 && locale === "ar")
                        await shot(page, "topbar-640-counters-open-ar");
                    await page.keyboard.press("Escape");
                }
            }
        });
    }
});
