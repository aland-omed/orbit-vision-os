import { Ajv2020, type ValidateFunction } from "ajv/dist/2020.js";
import { chromium, type Browser, type BrowserContext, type Page } from "playwright";
import sharp from "sharp";
import { AssetRefused, loadAssets, type LoadedAsset } from "./assets.js";
import type { BoundAsset, RenderRequest, RenderResponse, Slot } from "./contracts.js";
import { FONT_ORIGIN, fontFaceCss, fontFile } from "./fonts.js";
import { loadTemplate } from "./templates.js";

/** Errors the API maps to stable codes. */
export class RenderError extends Error {
  constructor(
    public readonly code: "invalid_input" | "template_invalid" | "busy" | "integrity_failed" | "asset_invalid" | "render_failed",
    message: string,
  ) {
    super(message);
  }
}

const DOC_URL = `${FONT_ORIGIN}/doc`;

/**
 * The page runs with JavaScript disabled and this policy as a response header, so it applies
 * before the template is parsed. Playwright's evaluate and CDP still work; template scripts do not.
 */
const CSP = [
  "default-src 'none'",
  "script-src 'none'",
  "style-src 'unsafe-inline'",
  `font-src ${FONT_ORIGIN}`,
  // Bound assets are served by the service's own route; the page has no other network.
  `img-src data: ${FONT_ORIGIN}`,
  "base-uri 'none'",
  "form-action 'none'",
].join("; ");

/** Nothing resolves: the page can reach only what the route serves (WebRTC needs JS, which is off). */
const CHROMIUM_ARGS = ["--host-resolver-rules=MAP * ~NOTFOUND", "--force-webrtc-ip-handling-policy=disable_non_proxied_udp"];

/** Patterns a template schema may use. Anything else could be a catastrophic regex. */
const SAFE_PATTERNS = new Set(["^#[0-9a-fA-F]{6}$"]);

/** A hostile template can trigger endless blocked requests; keep the report bounded. */
const MAX_WARNINGS = 50;

function warn(warnings: string[], message: string): void {
  if (warnings.length < MAX_WARNINGS) warnings.push(message);
  else if (warnings.length === MAX_WARNINGS) warnings.push("further warnings suppressed");
}

type SlotLayout = RenderResponse["layout"][number];
type Measured = Pick<RenderResponse, "a11y_text" | "fonts_used" | "layout">;

export type RendererOptions = {
  queueLimit?: number;
  deadlineMs?: number;
  /** https origins signed asset URLs may point to; empty means no asset can be bound. */
  assetOrigins?: readonly string[];
  /** Test only: replaces fetch for asset downloads. */
  assetFetch?: typeof fetch;
};

type RunState = { context: BrowserContext | null; aborted: boolean };

/** Compiled template schemas kept per commit and key; bounded so the cache cannot grow forever. */
const MAX_CACHED_VALIDATORS = 256;

async function withTimeout<T>(work: Promise<T>, ms: number, message: string): Promise<T> {
  let timer: NodeJS.Timeout | undefined;
  try {
    return await Promise.race([work, new Promise<never>((_, reject) => (timer = setTimeout(() => reject(new RenderError("render_failed", message)), ms)))]);
  } finally {
    clearTimeout(timer);
  }
}

/** Bounded pool: one Chromium, at most `size` renders at a time, a fresh context per output. */
export class Renderer {
  private browser: Promise<Browser> | null = null;
  private active = 0;
  private readonly waiting: (() => void)[] = [];
  private readonly validators = new Map<string, ValidateFunction>();
  private readonly queueLimit: number;
  private readonly deadlineMs: number;
  private readonly assetOrigins: readonly string[];
  private readonly assetFetch: typeof fetch | undefined;

  constructor(
    private readonly templatesRepo: string,
    private readonly size: number,
    options: RendererOptions = {},
  ) {
    this.queueLimit = options.queueLimit ?? size * 8;
    this.deadlineMs = options.deadlineMs ?? 60_000;
    this.assetOrigins = options.assetOrigins ?? [];
    this.assetFetch = options.assetFetch;
  }

  async chromiumVersion(): Promise<string> {
    return (await this.launch()).version();
  }

  async close(): Promise<void> {
    const browser = this.browser;
    this.browser = null;
    if (browser) await (await browser).close().catch(() => undefined);
  }

  async render(req: RenderRequest): Promise<RenderResponse> {
    await this.acquire();
    const run: RunState = { context: null, aborted: false };
    const work = this.renderNow(req, run);
    let timer: NodeJS.Timeout | undefined;
    try {
      const deadline = new Promise<never>((_, reject) => {
        timer = setTimeout(() => reject(new RenderError("render_failed", `render exceeded ${this.deadlineMs} ms`)), this.deadlineMs);
      });
      return await Promise.race([work, deadline]);
    } catch (e) {
      // On a deadline (or any failure) stop the work: closing the live context rejects every
      // in-flight Playwright call. The slot is released only after the work has settled.
      run.aborted = true;
      await run.context?.close().catch(() => undefined);
      await work.catch(() => undefined);
      throw e;
    } finally {
      clearTimeout(timer);
      this.release();
    }
  }

  private async renderNow(req: RenderRequest, run: RunState): Promise<RenderResponse> {
    const template = await loadTemplate(this.templatesRepo, req.template_key, req.template_version);
    // A refresh navigates away mid-render even when the navigation request is refused.
    if (/<meta[^>]+http-equiv\s*=\s*["']?refresh/i.test(template.html)) {
      throw new RenderError("template_invalid", "template.html may not contain a meta refresh");
    }
    this.validator(`${template.commit}:${req.template_key}`, template.schema)(req.params);
    // Verified before a browser is involved: any mismatch refuses the render, nothing is bound partially.
    let assets: LoadedAsset[];
    try {
      assets = await loadAssets(req.assets, { allowedOrigins: this.assetOrigins, ...(this.assetFetch ? { fetchImpl: this.assetFetch } : {}) });
    } catch (e) {
      if (e instanceof AssetRefused) throw new RenderError("asset_invalid", e.message);
      throw e;
    }

    const browser = await this.launch();
    const warnings: string[] = [];
    const outputs: RenderResponse["outputs"] = [];
    let measured: Measured | null = null;
    const html = this.document(template.html, template.css);

    for (const size of req.sizes) {
      if (run.aborted) throw new RenderError("render_failed", "render aborted");
      const label = `${size.w}x${size.h}@${size.scale}`;
      const context = await browser.newContext({
        viewport: { width: size.w, height: size.h },
        deviceScaleFactor: size.scale,
        javaScriptEnabled: false,
        serviceWorkers: "block",
      });
      run.context = context;
      context.setDefaultTimeout(15_000);
      try {
        await this.isolate(context, html, warnings, assets);
        const page = await context.newPage();
        await page.goto(DOC_URL, { waitUntil: "load" });
        await this.applyParams(page, req);
        const bound = await this.bindAssets(page, assets);
        await withTimeout(
          page.evaluate(async () => {
            await document.fonts.ready;
          }),
          10_000,
          "fonts did not load within 10 s",
        );

        // Every size is checked: a media query can hide or move text at one size only.
        const sizeMeasure = await this.measure(context, page);
        this.checkIntegrity(req, sizeMeasure, warnings, req.sizes.length > 1 ? `${label}: ` : "");
        measured ??= sizeMeasure;

        const png = await page.screenshot({ type: "png", animations: "disabled", caret: "hide" });
        const meta = await sharp(png).metadata();
        if (meta.width !== size.w * size.scale || meta.height !== size.h * size.scale) {
          throw new RenderError("render_failed", `screenshot is ${meta.width}x${meta.height}, expected ${size.w * size.scale}x${size.h * size.scale}`);
        }
        const clean = await sharp(png).png({ compressionLevel: 9 }).toBuffer();
        outputs.push({ size: label, width_px: meta.width, height_px: meta.height, png_base64: clean.toString("base64"), layout: sizeMeasure.layout, assets: bound });
      } finally {
        run.context = null;
        await context.close().catch(() => undefined);
      }
    }

    if (!measured) throw new RenderError("render_failed", "nothing was rendered");
    return { outputs, assets: outputs[0]?.assets ?? [], ...measured, warnings: [...new Set(warnings)] };
  }

  /** A failed or crashed browser is forgotten, so the next render launches a new one. */
  private launch(): Promise<Browser> {
    if (!this.browser) {
      const launching: Promise<Browser> = chromium.launch({ headless: true, args: CHROMIUM_ARGS }).then(
        (browser) => {
          browser.on("disconnected", () => {
            if (this.browser === launching) this.browser = null;
          });
          return browser;
        },
        (error: unknown) => {
          if (this.browser === launching) this.browser = null;
          throw error;
        },
      );
      this.browser = launching;
    }
    return this.browser;
  }

  private validator(cacheKey: string, schema: unknown): (params: RenderRequest["params"]) => void {
    let validate = this.validators.get(cacheKey);
    if (!validate) {
      const unsafe = unsafePatterns(schema);
      if (unsafe.length) throw new RenderError("template_invalid", `params.schema.json uses patterns outside the allowlist: ${unsafe.join(", ")}`);
      try {
        validate = new Ajv2020({ allErrors: true, strict: false }).compile(schema as object);
      } catch (e) {
        throw new RenderError("template_invalid", `params.schema.json does not compile: ${(e as Error).message}`);
      }
      this.validators.set(cacheKey, validate);
      if (this.validators.size > MAX_CACHED_VALIDATORS) this.validators.delete(this.validators.keys().next().value!);
    }
    const fn = validate;
    return (params) => {
      if (!fn(params)) {
        throw new RenderError("invalid_input", `params do not match the template schema: ${(fn.errors ?? []).map((e) => `${e.instancePath || "/"} ${e.message ?? "invalid"}`).join("; ")}`);
      }
    };
  }

  /** Font faces and template CSS go first, so a template cannot hide them inside a comment. */
  private document(html: string, css: string): string {
    const style = `<style>${fontFaceCss()}\n${css}</style>`;
    const doctype = /^\s*<!doctype html>/i.exec(html)?.[0]?.trim() ?? "<!doctype html>";
    return `${doctype}${style}${html.replace(/^\s*<!doctype html>/i, "")}`;
  }

  private async isolate(context: BrowserContext, html: string, warnings: string[], assets: readonly LoadedAsset[]): Promise<void> {
    await context.routeWebSocket(/.*/, (ws) => {
      warn(warnings, `blocked websocket: ${ws.url().split("?")[0]}`);
      void ws.close();
    });
    let documentServed = false;
    await context.route("**/*", async (route) => {
      const url = route.request().url();
      if (route.request().isNavigationRequest() && documentServed) {
        // Only the first navigation is the template; a meta refresh or similar is refused.
        warn(warnings, `blocked navigation: ${url.split("?")[0]}`);
        return route.abort("blockedbyclient");
      }
      if (url === DOC_URL) {
        documentServed = true;
        return route.fulfill({ status: 200, contentType: "text/html; charset=utf-8", headers: { "content-security-policy": CSP }, body: html });
      }
      if (url.startsWith(`${FONT_ORIGIN}/fonts/`)) {
        const body = fontFile(url.slice(`${FONT_ORIGIN}/fonts/`.length));
        if (body) return route.fulfill({ status: 200, contentType: "font/ttf", body });
      }
      if (url.startsWith(`${FONT_ORIGIN}/assets/`)) {
        const asset = assets[Number(url.slice(`${FONT_ORIGIN}/assets/`.length))];
        if (asset) return route.fulfill({ status: 200, contentType: asset.mime, body: asset.bytes });
      }
      warn(warnings, `blocked network request: ${url.split("?")[0]}`);
      return route.abort("blockedbyclient");
    });
  }

  /**
   * Draws each verified asset into the template's `data-asset-slot` region (exactly one per key, and visible for the
   * request's layout), then reports where each was drawn. An asset the template cannot show is an error, never ignored.
   */
  private async bindAssets(page: Page, assets: readonly LoadedAsset[]): Promise<BoundAsset[]> {
    if (assets.length === 0) return [];
    const result = await page.evaluate(
      async (list) => {
        const issues: string[] = [];
        const bound: Array<{ key: string; sha256: string; x: number; y: number; width: number; height: number }> = [];
        for (const [i, a] of list.entries()) {
          const regions = document.querySelectorAll<HTMLElement>(`[data-asset-slot="${a.key}"]`);
          if (regions.length !== 1) {
            issues.push(`template has ${regions.length === 0 ? "no" : "more than one"} region for asset ${a.key}`);
            continue;
          }
          const region = regions[0]!;
          if (getComputedStyle(region).display === "none") {
            issues.push(`the template does not show its ${a.key} region for this layout (set layout.logo_position or layout.product_slot)`);
            continue;
          }
          const img = document.createElement("img");
          img.alt = "";
          img.style.cssText = `display:block;inline-size:100%;block-size:100%;object-fit:${a.key === "logo" ? "contain" : "cover"}`;
          img.src = `https://render.local/assets/${i}`;
          region.replaceChildren(img);
          region.style.border = "0";
          region.dataset.assetSha256 = a.sha256;
          try {
            await img.decode();
          } catch {
            issues.push(`asset ${a.key} could not be decoded by the browser`);
            continue;
          }
          const r = region.getBoundingClientRect();
          bound.push({ key: a.key, sha256: a.sha256, x: Math.round(r.x), y: Math.round(r.y), width: Math.round(r.width), height: Math.round(r.height) });
        }
        return { issues, bound };
      },
      assets.map((a) => ({ key: a.key, sha256: a.sha256 })),
    );
    if (result.issues.length > 0) throw new RenderError("invalid_input", result.issues.join("; "));
    return result.bound;
  }

  private async applyParams(page: Page, req: RenderRequest): Promise<void> {
    const { colors, layout, ...slots } = req.params;
    const problems = await page.evaluate(
      ({ slots, colors, layout, locale, dir }) => {
        document.documentElement.lang = locale;
        document.documentElement.dir = dir;
        for (const [name, value] of Object.entries(colors ?? {})) {
          if (value) document.documentElement.style.setProperty(`--brand-${name}`, value);
        }
        if (layout?.logo_position) document.documentElement.dataset.logoPosition = layout.logo_position;
        if (layout?.product_slot) document.documentElement.dataset.productSlot = "on";
        const seen = new Set<string>();
        const issues: string[] = [];
        for (const el of document.querySelectorAll<HTMLElement>("[data-param]")) {
          const name = el.dataset.param ?? "";
          if (seen.has(name)) issues.push(`template has more than one slot named ${name}`);
          seen.add(name);
          const slot = (slots as Record<string, { text: string; lang: string; dir: string }>)[name];
          if (!slot) {
            issues.push(`/${name} has no value`);
            continue;
          }
          el.textContent = slot.text;
          el.lang = slot.lang;
          el.dir = slot.dir;
        }
        for (const name of Object.keys(slots)) if (!seen.has(name)) issues.push(`template has no slot for /${name}`);
        return issues;
      },
      { slots: slots as Record<string, Slot>, colors, layout, locale: req.locale, dir: req.dir },
    );
    if (problems.length > 0) throw new RenderError("invalid_input", problems.join("; "));
  }

  /** Rendered text and layout per slot in DOM order, and the platform fonts Chromium used. */
  private async measure(context: BrowserContext, page: Page): Promise<Measured> {
    const slots = await page.evaluate(() =>
      [...document.querySelectorAll<HTMLElement>("[data-param]")].map((el) => {
        const r = el.getBoundingClientRect();
        const cs = getComputedStyle(el);
        const visible =
          cs.display !== "none" && cs.visibility !== "hidden" && Number.parseFloat(cs.opacity) > 0 && Number.parseFloat(cs.fontSize) > 0 &&
          cs.color !== "rgba(0, 0, 0, 0)" && r.width > 0 && r.height > 0;
        const inViewport = r.left >= -0.5 && r.top >= -0.5 && r.right <= innerWidth + 0.5 && r.bottom <= innerHeight + 0.5;
        // Arabic-script marks below the baseline legitimately reach a few pixels past the line box;
        // allow 0.2em before calling it overflow (real overflow from long words is far larger).
        const slack = Number.parseFloat(cs.fontSize) * 0.2;
        const overflows = cs.display !== "inline" && (el.scrollWidth > el.clientWidth + slack || el.scrollHeight > el.clientHeight + slack);
        // Generated text is drawn but absent from innerText, so it would slip past the text check.
        const generatedContent = ["::before", "::after"].some((p) => !["none", "normal", '""'].includes(getComputedStyle(el, p).content));
        // Sample points inside the box; anything else on top means the slot is covered.
        const points = [[0.5, 0.5], [0.25, 0.3], [0.75, 0.3], [0.25, 0.7], [0.75, 0.7]] as const;
        const covered = points.some(([fx, fy]) => {
          const x = r.left + r.width * fx;
          const y = r.top + r.height * fy;
          if (x < 0 || y < 0 || x >= innerWidth || y >= innerHeight) return false;
          const top = document.elementFromPoint(x, y);
          return top !== null && top !== el && !el.contains(top);
        });
        return {
          param: el.dataset.param ?? "",
          text: el.innerText,
          layout: {
            x: Math.round(r.x), y: Math.round(r.y), width: Math.round(r.width), height: Math.round(r.height),
            visible, in_viewport: inViewport, overflows, generated_content: generatedContent, covered,
          },
        };
      }),
    );

    const cdp = await context.newCDPSession(page);
    try {
      await cdp.send("DOM.enable");
      await cdp.send("CSS.enable");
      const { root } = await cdp.send("DOM.getDocument", { depth: -1 });
      const { nodeIds } = await cdp.send("DOM.querySelectorAll", { nodeId: root.nodeId, selector: "[data-param]" });
      if (nodeIds.length !== slots.length) throw new RenderError("render_failed", "slot count changed while measuring");
      const fontsUsed: Measured["fonts_used"] = [];
      for (const [i, slot] of slots.entries()) {
        const { fonts } = await cdp.send("CSS.getPlatformFontsForNode", { nodeId: nodeIds[i]! });
        fontsUsed.push({ param: slot.param, fonts: fonts.map((f) => ({ family: f.familyName, custom: f.isCustomFont, glyphs: f.glyphCount })) });
      }
      return {
        a11y_text: slots.map(({ param, text }) => ({ param, text })),
        fonts_used: fontsUsed,
        layout: slots.map(({ param, layout }): SlotLayout => ({ param, ...layout })),
      };
    } finally {
      await cdp.detach().catch(() => undefined);
    }
  }

  /**
   * Text-content integrity: the service refuses a render whose slot text differs from the input
   * (NFC) or whose slots carry generated `::before`/`::after` text. Visual tampering that keeps the
   * text intact (contrast, clip-path, transforms) is reported where detectable and otherwise left
   * to the QA checks in p3.qa.
   */
  private checkIntegrity(req: RenderRequest, measured: Measured, warnings: string[], prefix = ""): void {
    const { colors: _colors, layout: _layout, ...slots } = req.params;
    for (const { param, text } of measured.a11y_text) {
      const expected = (slots as Record<string, Slot>)[param]?.text.normalize("NFC");
      if (text.normalize("NFC") !== expected) {
        throw new RenderError("integrity_failed", `${prefix}rendered text of slot ${param} differs from the input`);
      }
    }
    for (const l of measured.layout) {
      if (l.generated_content) throw new RenderError("integrity_failed", `${prefix}slot ${l.param} has generated ::before/::after content`);
      if (!l.visible) warn(warnings, `${prefix}slot ${l.param} is not visible`);
      if (!l.in_viewport) warn(warnings, `${prefix}slot ${l.param} extends outside the canvas`);
      if (l.overflows) warn(warnings, `${prefix}slot ${l.param} overflows its box`);
      if (l.covered) warn(warnings, `${prefix}slot ${l.param} is covered by another element`);
    }
    for (const slot of measured.fonts_used) {
      if (slot.fonts.length === 0) warn(warnings, `${prefix}slot ${slot.param} reported no fonts`);
      for (const f of slot.fonts.filter((x) => !x.custom)) warn(warnings, `${prefix}slot ${slot.param} drawn with system font ${f.family}`);
    }
  }

  private async acquire(): Promise<void> {
    if (this.active < this.size) {
      this.active++;
      return;
    }
    if (this.waiting.length >= this.queueLimit) throw new RenderError("busy", "render queue is full; retry later");
    // The releasing render hands its slot over directly, so `active` never exceeds `size`.
    await new Promise<void>((resolve) => this.waiting.push(resolve));
  }

  private release(): void {
    const next = this.waiting.shift();
    if (next) next();
    else this.active--;
  }
}

function unsafePatterns(schema: unknown): string[] {
  const found: string[] = [];
  const walk = (node: unknown): void => {
    if (Array.isArray(node)) return node.forEach(walk);
    if (node === null || typeof node !== "object") return;
    for (const [key, value] of Object.entries(node)) {
      if (key === "pattern" && typeof value === "string" && !SAFE_PATTERNS.has(value)) found.push(value);
      if (key === "patternProperties" && value && typeof value === "object") found.push(...Object.keys(value));
      walk(value);
    }
  };
  walk(schema);
  return found;
}
