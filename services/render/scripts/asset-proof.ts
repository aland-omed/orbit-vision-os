/**
 * p3.designer proof: renders feed_post_v1 in ckb, ar and en with a logo bound from a signed https URL, and
 * carousel_cover_v1 with a logo and a product image, through the real renderer and the real Chromium. The
 * "origin" is a fake fetch (no network exists on the test path); the checks (origin allowlist, hash, size,
 * type) are the production ones. Writes PNGs and report.json to the output directory.
 *
 *   npx tsx scripts/asset-proof.ts <out-dir>
 */
import { createHash } from "node:crypto";
import { execFileSync } from "node:child_process";
import { mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { join } from "node:path";
import { fileURLToPath } from "node:url";
import sharp from "sharp";
import { RenderRequestSchema } from "../src/contracts.js";
import { Renderer } from "../src/renderer.js";

const here = fileURLToPath(new URL("..", import.meta.url));
const repo = process.env["TEMPLATES_REPO_PATH"] ?? join(here, "../templates-repo");
const out = process.argv[2];
if (!out) throw new Error("usage: asset-proof.ts <out-dir>");
mkdirSync(out, { recursive: true });

const ORIGIN = "https://assets.orbit.example";
const commit = execFileSync("git", ["-C", repo, "rev-parse", "HEAD"]).toString().trim();

// A synthetic mark (not a client's logo) and a synthetic product picture.
const logo = await sharp(
  Buffer.from(`<svg xmlns="http://www.w3.org/2000/svg" width="440" height="176"><rect width="440" height="176" rx="28" fill="#0b6e4f"/><circle cx="88" cy="88" r="52" fill="#f2c14e"/><rect x="170" y="62" width="220" height="18" rx="9" fill="#fff"/><rect x="170" y="98" width="150" height="18" rx="9" fill="#cfe8dd"/></svg>`),
).png().toBuffer();
const product = await sharp(
  Buffer.from(`<svg xmlns="http://www.w3.org/2000/svg" width="900" height="700"><defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#f2c14e"/><stop offset="1" stop-color="#b5532c"/></linearGradient></defs><rect width="900" height="700" fill="url(#g)"/><circle cx="450" cy="350" r="210" fill="#fff" opacity="0.85"/><circle cx="450" cy="350" r="150" fill="#6a994e"/></svg>`),
).jpeg({ quality: 88 }).toBuffer();

const files: Record<string, Buffer> = { "/logo.png": logo, "/product.jpg": product };
const fetchImpl = ((input: URL | string) => {
  const url = new URL(typeof input === "string" ? input : input.href);
  const bytes = files[url.pathname];
  return Promise.resolve(bytes ? new Response(new Uint8Array(bytes)) : new Response("not found", { status: 404 }));
}) as typeof fetch;
const ref = (key: string, path: string, bytes: Buffer, mime: string, width: number, height: number) => ({
  key,
  signed_url: `${ORIGIN}${path}?expires=1&signature=proof`,
  sha256: createHash("sha256").update(bytes).digest("hex"),
  mime,
  width,
  height,
  byte_length: bytes.length,
});
const logoRef = ref("logo", "/logo.png", logo, "image/png", 440, 176);
const productRef = ref("product", "/product.jpg", product, "image/jpeg", 900, 700);

const renderer = new Renderer(repo, 2, { assetOrigins: [ORIGIN], assetFetch: fetchImpl });
const report: Array<Record<string, unknown>> = [];
try {
  for (const locale of ["ckb", "ar", "en"] as const) {
    const fx = JSON.parse(readFileSync(join(repo, `templates/feed_post_v1/fixtures/${locale}.json`), "utf8")) as { dir: string; params: Record<string, unknown> };
    const req = RenderRequestSchema.parse({
      template_key: "feed_post_v1",
      template_version: commit,
      params: { ...fx.params, layout: { logo_position: "start" } },
      sizes: [{ w: 1080, h: 1080, scale: 1 }],
      locale,
      dir: fx.dir,
      assets: [logoRef],
    });
    const res = await renderer.render(req);
    const name = `feed_post_v1-${locale}-logo.png`;
    writeFileSync(join(out, name), Buffer.from(res.outputs[0]!.png_base64, "base64"));
    report.push({ file: name, assets: res.assets, warnings: res.warnings, a11y_text: res.a11y_text.map((s) => s.text) });
  }
  const cover = JSON.parse(readFileSync(join(repo, "templates/carousel_cover_v1/fixtures/en.json"), "utf8")) as { dir: string; params: Record<string, unknown> };
  const res = await renderer.render(
    RenderRequestSchema.parse({
      template_key: "carousel_cover_v1",
      template_version: commit,
      params: { ...cover.params, layout: { logo_position: "start", product_slot: true } },
      sizes: [{ w: 1080, h: 1350, scale: 1 }],
      locale: "en",
      dir: "ltr",
      assets: [logoRef, productRef],
    }),
  );
  writeFileSync(join(out, "carousel_cover_v1-en-logo-product.png"), Buffer.from(res.outputs[0]!.png_base64, "base64"));
  report.push({ file: "carousel_cover_v1-en-logo-product.png", assets: res.assets, warnings: res.warnings });
  // A tampered hash must refuse the render.
  let refused = "not refused";
  try {
    await renderer.render(RenderRequestSchema.parse({ template_key: "feed_post_v1", template_version: commit, params: { ...JSON.parse(readFileSync(join(repo, "templates/feed_post_v1/fixtures/en.json"), "utf8")).params, layout: { logo_position: "start" } }, sizes: [{ w: 400, h: 400, scale: 1 }], locale: "en", dir: "ltr", assets: [{ ...logoRef, sha256: "0".repeat(64) }] }));
  } catch (e) {
    refused = `${(e as { code?: string }).code}: ${(e as Error).message}`;
  }
  report.push({ tampered_hash: refused });
} finally {
  await renderer.close();
}
writeFileSync(join(out, "report.json"), JSON.stringify({ template_commit: commit, generated_at: new Date().toISOString(), results: report }, null, 2));
console.log(JSON.stringify(report, null, 2));
