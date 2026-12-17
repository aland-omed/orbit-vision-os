/**
 * p3.qa proof on real renders: feed_post_v1 through the real renderer and real Chromium with a logo bound from a fake
 * https origin (the production hash, size and type checks run), then the pixel measurements of src/qa.ts on the real
 * PNGs. A clean render must pass; each defect is made by changing one input of a real render and must fail the check it
 * targets: the logo drawn on the other side than the box being checked (wrong position), a different logo in the box,
 * an off-brand primary colour, and a render at the wrong scale. Writes the PNGs, the region crops and report.json.
 *
 *   npx tsx scripts/qa-proof.ts <out-dir>
 */
import { createHash } from "node:crypto";
import { execFileSync } from "node:child_process";
import { mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { join } from "node:path";
import { fileURLToPath } from "node:url";
import sharp from "sharp";
import { RenderRequestSchema, type RenderRequest } from "../src/contracts.js";
import { measurePixels, QaPixelsRequestSchema } from "../src/qa.js";
import { Renderer } from "../src/renderer.js";

const here = fileURLToPath(new URL("..", import.meta.url));
const repo = process.env["TEMPLATES_REPO_PATH"] ?? join(here, "../templates-repo");
const out = process.argv[2];
if (!out) throw new Error("usage: qa-proof.ts <out-dir>");
mkdirSync(out, { recursive: true });

const ORIGIN = "https://assets.orbit.example";
const commit = execFileSync("git", ["-C", repo, "rev-parse", "HEAD"]).toString().trim();
const BRAND = { primary: "#e8b04b", background: "#121417", text: "#f4efe6" };

// Synthetic marks (not a client's logo): the brand mark, and a different one for the wrong-logo defect.
const svg = (body: string) => sharp(Buffer.from(`<svg xmlns="http://www.w3.org/2000/svg" width="440" height="176">${body}</svg>`)).png().toBuffer();
const logo = await svg(`<rect width="440" height="176" rx="28" fill="#0b6e4f"/><circle cx="88" cy="88" r="52" fill="#f2c14e"/><rect x="170" y="62" width="220" height="18" rx="9" fill="#fff"/><rect x="170" y="98" width="150" height="18" rx="9" fill="#cfe8dd"/>`);
const otherLogo = await svg(`<rect width="440" height="176" rx="28" fill="#264653"/><polygon points="60,150 150,20 240,150" fill="#e76f51"/><rect x="270" y="40" width="120" height="96" fill="#2a9d8f"/>`);
const files: Record<string, Buffer> = { "/logo.png": logo };
const fetchImpl = ((input: URL | string) => {
  const url = new URL(typeof input === "string" ? input : input.href);
  const bytes = files[url.pathname];
  return Promise.resolve(bytes ? new Response(new Uint8Array(bytes)) : new Response("not found", { status: 404 }));
}) as typeof fetch;
const ref = {
  key: "logo",
  signed_url: `${ORIGIN}/logo.png?expires=1&signature=proof`,
  sha256: createHash("sha256").update(logo).digest("hex"),
  mime: "image/png" as const,
  width: 440,
  height: 176,
  byte_length: logo.length,
};

const fixture = (locale: string) => JSON.parse(readFileSync(join(repo, `templates/feed_post_v1/fixtures/${locale}.json`), "utf8")) as { dir: string; params: Record<string, unknown> };
const request = (locale: string, o: { position?: "start" | "end"; scale?: number; primary?: string } = {}): RenderRequest => {
  const fx = fixture(locale);
  return RenderRequestSchema.parse({
    template_key: "feed_post_v1",
    template_version: commit,
    params: { ...fx.params, colors: { ...BRAND, ...(o.primary ? { primary: o.primary } : {}) }, layout: { logo_position: o.position ?? "start" } },
    sizes: [{ w: 1080, h: 1080, scale: o.scale ?? 2 }],
    locale,
    dir: fx.dir,
    assets: [ref],
  });
};

const renderer = new Renderer(repo, 2, { assetOrigins: [ORIGIN], assetFetch: fetchImpl });
type Case = { name: string; targets: string; expected: "pass" | "fail"; result: Record<string, unknown> };
const cases: Case[] = [];
const color = (key: keyof typeof BRAND, min: number) => ({ key, hex: BRAND[key], max_delta_e: 3, min_coverage: min });
const COLORS = [color("primary", 0.0002), color("background", 0.05), color("text", 0.0002)];

async function measure(png: Buffer, box: { x: number; y: number; width: number; height: number }, logoBytes: Buffer, expected = 2160) {
  return measurePixels(
    QaPixelsRequestSchema.parse({
      image_base64: png.toString("base64"),
      expected: { width: expected, height: expected },
      logo: { image_base64: logoBytes.toString("base64"), box, min_correlation: 0.9, max_mad: 0.1 },
      colors: COLORS,
    }),
  );
}
const scaled = (b: { x: number; y: number; width: number; height: number }, s: number) => ({ x: b.x * s, y: b.y * s, width: b.width * s, height: b.height * s });

try {
  for (const locale of ["ckb", "ar", "en"] as const) {
    const res = await renderer.render(request(locale));
    const png = Buffer.from(res.outputs[0]!.png_base64, "base64");
    writeFileSync(join(out, `clean-${locale}.png`), png);
    const box = scaled(res.assets[0]!, 2);
    const m = await measure(png, box, logo);
    writeFileSync(join(out, `clean-${locale}-logo-crop.png`), Buffer.from(m.logo!.crop_png_base64!, "base64"));
    writeFileSync(join(out, `clean-${locale}-logo-expected.png`), Buffer.from(m.logo!.expected_png_base64!, "base64"));
    const { crop_png_base64: _c, expected_png_base64: _e, ...logoNumbers } = m.logo!;
    cases.push({ name: `clean ${locale}`, targets: "all", expected: "pass", result: { reported_box_css_px: res.assets[0], logo: logoNumbers, colors: m.colors, dimensions: m.dimensions } });
  }

  // Wrong position: the render draws the logo at the END side, but the box being checked is where START puts it.
  const startBox = scaled((await renderer.render(request("en", { position: "start", scale: 1 }))).assets[0]!, 2);
  const endRender = await renderer.render(request("en", { position: "end" }));
  const endPng = Buffer.from(endRender.outputs[0]!.png_base64, "base64");
  writeFileSync(join(out, "defect-logo-position-en.png"), endPng);
  const wrongPos = await measure(endPng, startBox, logo);
  writeFileSync(join(out, "defect-logo-position-crop.png"), Buffer.from(wrongPos.logo!.crop_png_base64!, "base64"));
  const { crop_png_base64: _c1, expected_png_base64: _e1, ...wp } = wrongPos.logo!;
  cases.push({ name: "logo drawn at the end side, start box checked", targets: "logo", expected: "fail", result: { declared_box: startBox, logo: wp } });

  // Wrong logo: another mark is bound where the brand mark is expected.
  files["/logo.png"] = otherLogo;
  const otherRef = { ...ref, sha256: createHash("sha256").update(otherLogo).digest("hex"), byte_length: otherLogo.length };
  const fx = fixture("en");
  const wrongLogoRender = await renderer.render(RenderRequestSchema.parse({ ...request("en"), params: { ...fx.params, colors: BRAND, layout: { logo_position: "start" } }, assets: [otherRef] }));
  const wrongLogoPng = Buffer.from(wrongLogoRender.outputs[0]!.png_base64, "base64");
  writeFileSync(join(out, "defect-wrong-logo-en.png"), wrongLogoPng);
  const wrongLogo = await measure(wrongLogoPng, scaled(wrongLogoRender.assets[0]!, 2), logo);
  writeFileSync(join(out, "defect-wrong-logo-crop.png"), Buffer.from(wrongLogo.logo!.crop_png_base64!, "base64"));
  const { crop_png_base64: _c2, expected_png_base64: _e2, ...wl } = wrongLogo.logo!;
  cases.push({ name: "a different logo bound in the logo box", targets: "logo", expected: "fail", result: { logo: wl } });
  files["/logo.png"] = logo;

  // Off-brand colour: the render uses red where the brand primary is gold; the gold is not in the pixels.
  const redRender = await renderer.render(request("en", { primary: "#d62828" }));
  const redPng = Buffer.from(redRender.outputs[0]!.png_base64, "base64");
  writeFileSync(join(out, "defect-off-brand-color-en.png"), redPng);
  const red = await measure(redPng, scaled(redRender.assets[0]!, 2), logo);
  cases.push({ name: "primary colour red instead of brand gold", targets: "color", expected: "fail", result: { colors: red.colors } });

  // Wrong size: the file is rendered at scale 1 (1080) where the template and spec call for scale 2 (2160).
  const smallRender = await renderer.render(request("en", { scale: 1 }));
  const smallPng = Buffer.from(smallRender.outputs[0]!.png_base64, "base64");
  const small = await measure(smallPng, scaled(smallRender.assets[0]!, 1), logo, 2160);
  cases.push({ name: "rendered at scale 1, 2160 px expected", targets: "dimensions", expected: "fail", result: { dimensions: small.dimensions } });
} finally {
  await renderer.close();
}

const verdict = (c: Case): boolean => {
  const r = c.result as { logo?: { passed: boolean }; colors?: Array<{ passed: boolean }>; dimensions?: { matches: boolean } };
  const passed =
    c.targets === "all" ? Boolean(r.logo?.passed) && (r.colors ?? []).every((x) => x.passed) && Boolean(r.dimensions?.matches)
    : c.targets === "logo" ? Boolean(r.logo?.passed)
    : c.targets === "color" ? (r.colors ?? []).every((x) => x.passed)
    : Boolean(r.dimensions?.matches);
  return passed;
};
const rows = cases.map((c) => ({ ...c, observed: verdict(c) ? "pass" : "fail", as_expected: (verdict(c) ? "pass" : "fail") === c.expected }));
writeFileSync(join(out, "report.json"), JSON.stringify({ template_commit: commit, generated_at: new Date().toISOString(), cases: rows }, null, 2));
for (const r of rows) console.log(`${r.as_expected ? "ok  " : "FAIL"} ${r.name}: expected ${r.expected}, observed ${r.observed}`);
if (rows.some((r) => !r.as_expected)) process.exit(1);
