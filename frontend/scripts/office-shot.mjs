// Quick screenshot of the fixture preview: node scripts/office-shot.mjs <url> <out.png> [scale]
import { chromium } from "@playwright/test";

const [url, out, scale = "2"] = process.argv.slice(2);
const browser = await chromium.launch({ args: ["--use-angle=swiftshader", "--enable-unsafe-swiftshader"] });
const context = await browser.newContext({ viewport: { width: 1280, height: 860 }, deviceScaleFactor: Number(scale), colorScheme: "dark" });
const page = await context.newPage();
page.on("console", (m) => { if (m.type() === "error") console.log("console error:", m.text()); });
page.on("pageerror", (e) => console.log("page error:", e.message));
await page.goto(url);
await page.waitForSelector('[data-testid="office-canvas"][data-canvas="ready"]', { timeout: 30_000 });
await page.waitForTimeout(1200);
await page.screenshot({ path: out });
await browser.close();
