import { execFileSync } from "node:child_process";
import { readFileSync, readdirSync } from "node:fs";
import { join } from "node:path";
import { fileURLToPath } from "node:url";
import { afterAll, beforeAll, describe, expect, it } from "vitest";
import { createApp } from "./app.js";
import { RenderRequestSchema } from "./contracts.js";
import { loadEnv } from "./env.js";
import { listTemplates, pixelDiff, runFixtures } from "./fixtures.js";
import { Renderer } from "./renderer.js";
import { tempTemplatesRepo, type TempRepo } from "./testing/templatesRepo.js";

const SEED = fileURLToPath(new URL("../../templates-seed/", import.meta.url));
const KEYS = ["carousel_cover_v1", "carousel_slide_v1", "feed_post_v1", "reel_cover_v1", "story_v1"];
const KURDISH = ["ڤ", "ۆ", "ێ", "ڕ", "ڵ", "ە"];

let repo: TempRepo;
let renderer: Renderer;
beforeAll(() => {
  repo = tempTemplatesRepo();
  renderer = new Renderer(repo.path, 2);
});
afterAll(async () => {
  await renderer.close();
  repo.remove();
});

describe("starter templates in the seed", () => {
  it("lists the five starter templates with their kinds, three locales and three sizes", async () => {
    const { commit, templates } = await listTemplates(repo.path, "HEAD");
    expect(commit).toBe(repo.head);
    expect(templates.map((t) => t.key).sort()).toEqual(KEYS);
    for (const t of templates) {
      expect(t.locales).toEqual(["ckb", "ar", "en"]);
      expect(t.sizes).toHaveLength(3);
      expect(new Set(t.sizes.map((s) => s.h)).size).toBe(3);
    }
  });

  it.each(KEYS)("%s has a Kurdish fixture with all six Kurdish letters, and uses only allowlisted schema patterns", (key) => {
    const ckb = JSON.parse(readFileSync(join(SEED, key, "fixtures/ckb.json"), "utf8")) as { params: Record<string, { text?: string }> };
    const text = Object.values(ckb.params).map((s) => s.text ?? "").join(" ");
    for (const letter of KURDISH) expect(text, `${key} lacks ${letter}`).toContain(letter);
    const schema = readFileSync(join(SEED, key, "params.schema.json"), "utf8");
    const patterns = [...schema.matchAll(/"pattern":\s*"([^"]+)"/g)].map((m) => m[1]);
    expect(patterns.every((p) => p === "^#[0-9a-fA-F]{6}$")).toBe(true);
    expect(readdirSync(join(SEED, key, "goldens")).sort()).toHaveLength(9);
  });
});

describe("fixture runner", () => {
  it.each(KEYS)("%s passes every locale at every size against its committed goldens", async (key) => {
    const run = await runFixtures(renderer, repo.path, key, repo.head);
    expect(run.total).toBe(9);
    expect(run.results.filter((r) => r.status !== "pass").map((r) => `${r.locale} ${r.size}: ${r.failures.join("|")}`)).toEqual([]);
    expect(run.status).toBe("pass");
    for (const r of run.results) {
      expect(r.slot_integrity.equal).toBe(true);
      expect(r.fonts).toEqual({ custom_only: true, system: [] });
      expect(r.golden.status).toBe("pass");
    }
  });

  it("fails a fixture without a golden instead of passing it", async () => {
    execFileSync("git", ["-C", repo.path, "rm", "-q", "templates/story_v1/goldens/en-1080x1080.png"]);
    const head = repo.commit({});
    const run = await runFixtures(renderer, repo.path, "story_v1", head);
    const missing = run.results.find((r) => r.locale === "en" && r.size === "1080x1080");
    expect(missing?.status).toBe("fail");
    expect(missing?.golden.status).toBe("missing");
    expect(run.status).toBe("fail");
    expect(run.passed).toBe(8);
  });

  it("fails when the template changes the picture beyond the tolerance, and when it hides a slot (integrity refuses it)", async () => {
    const css = readFileSync(join(SEED, "feed_post_v1/template.css"), "utf8");
    const recolored = repo.commit({ "templates/feed_post_v1/template.css": `${css}\n.post__headline { color: #ff0000; }\n` });
    const changed = await runFixtures(renderer, repo.path, "feed_post_v1", recolored);
    expect(changed.results.every((r) => r.golden.status === "fail" && r.status === "fail")).toBe(true);

    const hidden = repo.commit({ "templates/feed_post_v1/template.css": `${css}\n.post__cta { visibility: hidden; }\n` });
    const run = await runFixtures(renderer, repo.path, "feed_post_v1", hidden);
    expect(run.results.every((r) => r.status === "fail" && r.failures.some((f) => f.startsWith("integrity_failed:") && f.includes("slot cta")))).toBe(true);
  });

  it("reports an invalid fixture file as a failure for each size", async () => {
    const bad = repo.commit({ "templates/reel_cover_v1/fixtures/ar.json": JSON.stringify({ locale: "ar", dir: "rtl", params: { tag: { text: "x", lang: "ar", dir: "rtl" }, layout: { logo_position: "left" } } }) });
    const run = await runFixtures(renderer, repo.path, "reel_cover_v1", bad);
    const ar = run.results.filter((r) => r.locale === "ar");
    expect(ar).toHaveLength(3);
    expect(ar.every((r) => r.status === "fail" && r.failures[0]!.includes("invalid"))).toBe(true);
    expect(run.results.filter((r) => r.locale === "ckb").every((r) => r.status === "pass")).toBe(true);
  });

  it("detects a pixel difference above 24 per channel and ignores one below", async () => {
    const sharp = (await import("sharp")).default;
    const base = await sharp({ create: { width: 100, height: 100, channels: 3, background: { r: 100, g: 100, b: 100 } } }).png().toBuffer();
    const near = await sharp({ create: { width: 100, height: 100, channels: 3, background: { r: 120, g: 100, b: 100 } } }).png().toBuffer();
    const far = await sharp({ create: { width: 100, height: 100, channels: 3, background: { r: 130, g: 100, b: 100 } } }).png().toBuffer();
    expect((await pixelDiff(base, near)).differing).toBe(0);
    expect((await pixelDiff(base, far)).differing).toBe(10_000);
  });
});

describe("layout params and the fixture endpoints", () => {
  it("accepts layout with logo_position and product_slot and refuses unknown values or keys", () => {
    const base = { template_key: "story_v1", template_version: "a".repeat(40), sizes: [{ w: 1080, h: 1920, scale: 1 }], locale: "en", dir: "ltr" };
    const slot = { text: "x", lang: "en", dir: "ltr" };
    expect(RenderRequestSchema.safeParse({ ...base, params: { headline: slot, layout: { logo_position: "end", product_slot: true } } }).success).toBe(true);
    expect(RenderRequestSchema.safeParse({ ...base, params: { headline: slot, layout: { logo_position: "left" } } }).success).toBe(false);
    expect(RenderRequestSchema.safeParse({ ...base, params: { headline: slot, layout: { image_url: "https://x" } } }).success).toBe(false);
  });

  it("serves GET /templates and POST /fixtures behind the service token", async () => {
    const env = loadEnv({ ORBIT_SERVICE_TOKEN: "t".repeat(64), TEMPLATES_REPO_PATH: repo.path });
    const app = createApp(env, renderer);
    const auth = { authorization: `Bearer ${env.ORBIT_SERVICE_TOKEN}`, "content-type": "application/json" };
    expect((await app.request("/templates")).status).toBe(401);
    expect((await app.request("/fixtures", { method: "POST", body: "{}" })).status).toBe(401);

    const list = await (await app.request(`/templates?version=${repo.head}`, { headers: auth })).json();
    expect(list.data.templates).toHaveLength(5);
    expect((await app.request(`/templates?version=${"0".repeat(40)}`, { headers: auth })).status).toBe(404);
    expect((await app.request("/templates?version=main", { headers: auth })).status).toBe(404);

    const bad = await app.request("/fixtures", { method: "POST", headers: auth, body: JSON.stringify({ template_key: "../x", template_version: repo.head }) });
    expect(bad.status).toBe(422);
    const missing = await app.request("/fixtures", { method: "POST", headers: auth, body: JSON.stringify({ template_key: "nope_v1", template_version: repo.head }) });
    expect(missing.status).toBe(404);

    const ok = await app.request("/fixtures", { method: "POST", headers: auth, body: JSON.stringify({ template_key: "carousel_cover_v1", template_version: repo.head, include_images: true }) });
    const body = await ok.json();
    expect(ok.status).toBe(200);
    expect(body.data).toMatchObject({ status: "pass", passed: 9, total: 9 });
    expect(body.data.results[0].png_base64).toMatch(/^iVBOR/);
    const noImages = await (await app.request("/fixtures", { method: "POST", headers: auth, body: JSON.stringify({ template_key: "carousel_cover_v1", template_version: repo.head }) })).json();
    expect(noImages.data.results[0].png_base64).toBeUndefined();
  });
});
