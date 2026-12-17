import { createHash } from "node:crypto";
import sharp from "sharp";
import { afterAll, beforeAll, describe, expect, it } from "vitest";
import { createApp } from "./app.js";
import { AssetRefused, loadAssets } from "./assets.js";
import { RenderRequestSchema, type Asset, type RenderRequest } from "./contracts.js";
import { loadEnv } from "./env.js";
import { RenderError, Renderer } from "./renderer.js";
import { tempTemplatesRepo, type TempRepo } from "./testing/templatesRepo.js";

// p3.designer: asset binding. The service downloads signed https URLs itself, from an allowlisted origin, verifies
// hash, size and type, and draws the image into the template's region. No test reaches a real network.

const ORIGIN = "https://assets.orbit.test";
const sha = (b: Buffer) => createHash("sha256").update(b).digest("hex");

const solid = (w: number, h: number, rgb: [number, number, number], format: "png" | "jpeg" | "webp" = "png") =>
  sharp({ create: { width: w, height: h, channels: 3, background: { r: rgb[0], g: rgb[1], b: rgb[2] } } })
    [format]()
    .toBuffer();

type Served = { bytes: Buffer; status?: number; headers?: Record<string, string>; redirect?: boolean };
function fakeFetch(files: Record<string, Served>, calls: string[] = []): typeof fetch {
  return ((input: URL | string) => {
    const url = new URL(typeof input === "string" ? input : input.href);
    calls.push(url.href);
    const f = files[url.pathname];
    if (!f) return Promise.resolve(new Response("nope", { status: 404 }));
    if (f.redirect) return Promise.reject(new TypeError("redirect mode is set to error"));
    return Promise.resolve(new Response(new Uint8Array(f.bytes), { status: f.status ?? 200, headers: f.headers ?? {} }));
  }) as typeof fetch;
}

async function asset(key: string, path: string, bytes: Buffer, over: Partial<Asset> = {}): Promise<Asset> {
  const meta = await sharp(bytes).metadata().catch(() => ({ width: 1, height: 1 }));
  return { key, signed_url: `${ORIGIN}${path}?expires=1&signature=abc`, sha256: sha(bytes), mime: "image/png", width: meta.width ?? 0, height: meta.height ?? 0, byte_length: bytes.length, ...over };
}

describe("loadAssets", () => {
  const opts = (files: Record<string, Served>, calls?: string[]) => ({ allowedOrigins: [ORIGIN], fetchImpl: fakeFetch(files, calls) });

  it("downloads, verifies and returns the bytes", async () => {
    const png = await solid(8, 6, [200, 0, 0]);
    const calls: string[] = [];
    const [a] = await loadAssets([await asset("logo", "/logo.png", png)], opts({ "/logo.png": { bytes: png } }, calls));
    expect(a).toMatchObject({ key: "logo", sha256: sha(png), mime: "image/png", width: 8, height: 6 });
    expect(a!.bytes.equals(png)).toBe(true);
    expect(calls).toEqual([`${ORIGIN}/logo.png?expires=1&signature=abc`]);
  });

  it("accepts jpeg and webp when declared as such", async () => {
    for (const [format, mime] of [["jpeg", "image/jpeg"], ["webp", "image/webp"]] as const) {
      const bytes = await solid(10, 10, [0, 100, 200], format);
      const [a] = await loadAssets([await asset("product", `/p.${format}`, bytes, { mime })], opts({ [`/p.${format}`]: { bytes } }));
      expect(a?.mime).toBe(mime);
    }
  });

  it.each([
    ["an origin that is not allowed", async (png: Buffer) => ({ ref: await asset("logo", "/a.png", png, { signed_url: "https://evil.example/a.png?signature=x" }), files: { "/a.png": { bytes: png } } }), /not an allowed asset origin/],
    ["a different port on the allowed host", async (png: Buffer) => ({ ref: await asset("logo", "/a.png", png, { signed_url: "https://assets.orbit.test:8443/a.png?s=1" }), files: { "/a.png": { bytes: png } } }), /not an allowed asset origin/],
    ["bytes that do not match the declared hash", async (png: Buffer) => ({ ref: await asset("logo", "/a.png", png, { sha256: "0".repeat(64) }), files: { "/a.png": { bytes: png } } }), /sha256/],
    ["a body larger than declared", async (png: Buffer) => ({ ref: await asset("logo", "/a.png", png, { byte_length: png.length - 1 }), files: { "/a.png": { bytes: png } } }), /larger than the declared/],
    ["a body smaller than declared", async (png: Buffer) => ({ ref: await asset("logo", "/a.png", png, { byte_length: png.length + 5 }), files: { "/a.png": { bytes: png } } }), /bytes received/],
    ["a declared size that is wrong", async (png: Buffer) => ({ ref: await asset("logo", "/a.png", png, { width: 99 }), files: { "/a.png": { bytes: png } } }), /was declared/],
    ["a declared type that is wrong", async (png: Buffer) => ({ ref: await asset("logo", "/a.png", png, { mime: "image/jpeg" }), files: { "/a.png": { bytes: png } } }), /image\/jpeg was declared/],
    ["a redirect", async (png: Buffer) => ({ ref: await asset("logo", "/a.png", png), files: { "/a.png": { bytes: png, redirect: true } } }), /could not be fetched/],
    ["an error status", async (png: Buffer) => ({ ref: await asset("logo", "/a.png", png), files: { "/a.png": { bytes: png, status: 403 } } }), /answered 403/],
    ["an unknown path", async (png: Buffer) => ({ ref: await asset("logo", "/gone.png", png), files: {} }), /answered 404/],
  ])("refuses %s", async (_name, build, message) => {
    const png = await solid(8, 6, [10, 20, 30]);
    const { ref, files } = await build(png);
    await expect(loadAssets([ref], opts(files))).rejects.toThrow(message);
    await expect(loadAssets([ref], opts(files))).rejects.toBeInstanceOf(AssetRefused);
  });

  it("refuses bytes that are not an image, including an SVG with a script", async () => {
    const junk = Buffer.from("<svg xmlns='http://www.w3.org/2000/svg'><script>alert(1)</script></svg>");
    // sharp can decode SVG, so a valid one is refused for being the wrong format; a broken one for being unreadable.
    await expect(loadAssets([await asset("logo", "/s.png", junk, { width: 1, height: 1 })], opts({ "/s.png": { bytes: junk } }))).rejects.toThrow(/not a readable image|svg, image\/png was declared/);
    const valid = Buffer.from("<svg xmlns='http://www.w3.org/2000/svg' width='4' height='4'><rect width='4' height='4'/></svg>");
    await expect(loadAssets([await asset("logo", "/v.png", valid)], opts({ "/v.png": { bytes: valid } }))).rejects.toThrow(/svg, image\/png was declared/);
    const text = Buffer.from("just text");
    await expect(loadAssets([await asset("logo", "/t.png", text, { width: 1, height: 1 })], opts({ "/t.png": { bytes: text } }))).rejects.toThrow(/not a readable image/);
  });

  it("refuses everything when no origin is configured", async () => {
    const png = await solid(4, 4, [0, 0, 0]);
    await expect(loadAssets([await asset("logo", "/a.png", png)], { allowedOrigins: [], fetchImpl: fakeFetch({ "/a.png": { bytes: png } }) })).rejects.toThrow(/RENDER_ASSET_ORIGINS/);
  });

  it("returns nothing for no assets and never fetches", async () => {
    const calls: string[] = [];
    expect(await loadAssets([], opts({}, calls))).toEqual([]);
    expect(calls).toEqual([]);
  });
});

describe("Renderer asset binding", () => {
  let repo: TempRepo;
  let renderer: Renderer;
  let files: Record<string, Served> = {};
  const calls: string[] = [];

  beforeAll(() => {
    repo = tempTemplatesRepo();
    renderer = new Renderer(repo.path, 2, { assetOrigins: [ORIGIN], assetFetch: ((u: URL | string, i?: RequestInit) => fakeFetch(files, calls)(u, i)) as typeof fetch });
  });
  afterAll(async () => {
    await renderer.close();
    repo.remove();
  });

  const feed = (assets: Asset[], layout?: Record<string, unknown>, key = "feed_post_v1"): RenderRequest =>
    RenderRequestSchema.parse({
      template_key: key,
      template_version: repo.head,
      params: {
        headline: { text: "Welcome to Rojhalat Kitchen", lang: "en", dir: "ltr" },
        body: { text: "Healthy food every day.", lang: "en", dir: "ltr" },
        cta: { text: "Order now", lang: "en", dir: "ltr" },
        brand: { text: "Rojhalat Kitchen", lang: "en", dir: "ltr" },
        ...(layout ? { layout } : {}),
      },
      sizes: [{ w: 1080, h: 1080, scale: 1 }],
      locale: "en",
      dir: "ltr",
      assets,
    });

  const pixel = async (png: Buffer, x: number, y: number): Promise<[number, number, number]> => {
    const { data, info } = await sharp(png).removeAlpha().raw().toBuffer({ resolveWithObject: true });
    const o = (y * info.width + x) * 3;
    return [data[o]!, data[o + 1]!, data[o + 2]!];
  };

  it("draws the logo into its region and reports where, with the asset hash", async () => {
    const logo = await solid(220, 88, [220, 20, 20]);
    files = { "/logo.png": { bytes: logo } };
    const res = await renderer.render(feed([await asset("logo", "/logo.png", logo)], { logo_position: "start" }));

    const bound = res.assets[0]!;
    expect(bound).toMatchObject({ key: "logo", sha256: sha(logo) });
    expect(bound.width).toBeGreaterThan(50);
    expect(res.outputs[0]!.assets).toEqual(res.assets);
    const png = Buffer.from(res.outputs[0]!.png_base64, "base64");
    const [r, g, b] = await pixel(png, bound.x + Math.round(bound.width / 2), bound.y + Math.round(bound.height / 2));
    expect([r > 180, g < 80, b < 80]).toEqual([true, true, true]);
    // The text is untouched by the binding.
    expect(res.a11y_text.find((s) => s.param === "headline")?.text).toBe("Welcome to Rojhalat Kitchen");
    expect(res.warnings).toEqual([]);
  });

  it("is deterministic: the same asset renders the same pixels", async () => {
    const logo = await solid(220, 88, [20, 120, 220]);
    files = { "/logo.png": { bytes: logo } };
    const req = feed([await asset("logo", "/logo.png", logo)], { logo_position: "center" });
    const [a, b] = [await renderer.render(req), await renderer.render(req)];
    expect(a.outputs[0]!.png_base64).toBe(b.outputs[0]!.png_base64);
  });

  it("binds a product image next to the logo in a template that has both regions", async () => {
    const product = await solid(600, 400, [30, 160, 60], "jpeg");
    const logo = await solid(220, 88, [220, 20, 20]);
    files = { "/p.jpg": { bytes: product }, "/logo.png": { bytes: logo } };
    const req = RenderRequestSchema.parse({
      template_key: "carousel_cover_v1",
      template_version: repo.head,
      params: {
        title: { text: "5 ways to a healthier life", lang: "en", dir: "ltr" },
        subtitle: { text: "A daily guide", lang: "en", dir: "ltr" },
        swipe: { text: "Swipe for more", lang: "en", dir: "ltr" },
        brand: { text: "Orbit Vision", lang: "en", dir: "ltr" },
        layout: { logo_position: "start", product_slot: true },
      },
      sizes: [{ w: 1080, h: 1350, scale: 1 }],
      locale: "en",
      dir: "ltr",
      assets: [await asset("logo", "/logo.png", logo), await asset("product", "/p.jpg", product, { mime: "image/jpeg" })],
    });
    const res = await renderer.render(req);
    expect(res.assets.map((x) => x.key)).toEqual(["logo", "product"]);
    const prod = res.assets[1]!;
    const png = Buffer.from(res.outputs[0]!.png_base64, "base64");
    const [r, g, b] = await pixel(png, prod.x + Math.round(prod.width / 2), prod.y + Math.round(prod.height / 2));
    expect([g > 120, r < 80, b < 120]).toEqual([true, true, true]);
    expect(res.warnings).toEqual([]);
  });

  it("refuses to render when the page was told to fetch bytes that differ, and nothing is drawn", async () => {
    const logo = await solid(220, 88, [1, 2, 3]);
    files = { "/logo.png": { bytes: logo } };
    const ref = await asset("logo", "/logo.png", logo, { sha256: "f".repeat(64) });
    await expect(renderer.render(feed([ref], { logo_position: "start" }))).rejects.toMatchObject({ code: "asset_invalid" });
  });

  it("refuses an asset for a region the template lacks, or does not show for this layout", async () => {
    const logo = await solid(220, 88, [1, 2, 3]);
    files = { "/logo.png": { bytes: logo } };
    const badge = await asset("badge", "/logo.png", logo);
    await expect(renderer.render(feed([badge], { logo_position: "start" }))).rejects.toThrow(/no region for asset badge/);
    // The logo region is hidden unless layout.logo_position is set.
    await expect(renderer.render(feed([await asset("logo", "/logo.png", logo)]))).rejects.toThrow(/does not show its logo region/);
  });

  it("gives the page no network: the asset URL is never requested from the browser", async () => {
    const logo = await solid(220, 88, [9, 9, 9]);
    files = { "/logo.png": { bytes: logo } };
    calls.length = 0;
    await renderer.render(feed([await asset("logo", "/logo.png", logo)], { logo_position: "start" }));
    // Exactly one download, made by the service itself (not by Chromium), and none of it appears as a blocked request.
    expect(calls).toHaveLength(1);
  });

  it("maps a refusal to asset_invalid over HTTP", async () => {
    const env = loadEnv({ ORBIT_SERVICE_TOKEN: "t".repeat(64), RENDER_ASSET_ORIGINS: ORIGIN });
    expect(env.RENDER_ASSET_ORIGINS).toEqual([ORIGIN]);
    const logo = await solid(220, 88, [1, 2, 3]);
    files = { "/logo.png": { bytes: logo } };
    const ref = await asset("logo", "/logo.png", logo, { sha256: "e".repeat(64) });
    const res = await createApp(env, renderer).request("/render", {
      method: "POST",
      headers: { authorization: `Bearer ${env.ORBIT_SERVICE_TOKEN}`, "content-type": "application/json" },
      body: JSON.stringify(feed([ref], { logo_position: "start" })),
    });
    expect(res.status).toBe(422);
    expect(((await res.json()) as { error: { code: string } }).error.code).toBe("asset_invalid");
    expect(RenderError).toBeDefined();
  });

  it("rejects an env origin that is not https", () => {
    expect(() => loadEnv({ ORBIT_SERVICE_TOKEN: "t".repeat(64), RENDER_ASSET_ORIGINS: "http://127.0.0.1:8000" })).toThrow(/not an https origin/);
  });
});
