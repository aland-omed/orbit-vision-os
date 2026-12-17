import { timingSafeEqual } from "node:crypto";
import { existsSync, readdirSync } from "node:fs";
import { Hono, type Context } from "hono";
import pino from "pino";
import type { ZodType } from "zod";
import { PreviewRequestSchema, RenderRequestSchema, type RenderRequest } from "./contracts.js";
import type { Env } from "./env.js";
import { FONT_FACES, FONTS_DIR, kurdishCmapReport } from "./fonts.js";
import { RenderError, Renderer } from "./renderer.js";
import { TemplateInvalid, TemplateNotFound } from "./templates.js";
import { listTemplates, runFixtures } from "./fixtures.js";
import { z } from "zod";
import { QaInputError, QaPixelsRequestSchema, measurePixels } from "./qa.js";

const VERSION = "0.1.0";
const log = pino({ base: { service: "render" } });

function tokenMatches(header: string | undefined, token: string): boolean {
  if (!header?.startsWith("Bearer ")) return false;
  const given = Buffer.from(header.slice(7));
  const expected = Buffer.from(token);
  return given.length === expected.length && timingSafeEqual(given, expected);
}

export function fontFiles(dir: string = FONTS_DIR): string[] {
  return existsSync(dir) ? readdirSync(dir).filter((f) => /\.(ttf|otf|woff2?)$/.test(f)).sort() : [];
}

type Status = 401 | 404 | 422 | 500 | 503;
const error = (c: Context, code: string, message: string, status: Status) => c.json({ ok: false, data: null, error: { code, message } }, status);

const RENDER_ERROR_STATUS: Record<RenderError["code"], Status> = {
  invalid_input: 422,
  template_invalid: 422,
  integrity_failed: 422,
  asset_invalid: 422,
  busy: 503,
  render_failed: 500,
};

export function createApp(
  env: Env,
  renderer: Renderer = new Renderer(env.TEMPLATES_REPO_PATH, env.RENDER_POOL_SIZE, { assetOrigins: env.RENDER_ASSET_ORIGINS }),
  options: { fontsDir?: string } = {},
): Hono {
  const app = new Hono();
  // Font files do not change while the service runs; parse them once. A broken file shows as degraded.
  const files = fontFiles(options.fontsDir);
  const cmap = kurdishCmapReport(options.fontsDir);

  app.use("*", async (c, next) => {
    if (!tokenMatches(c.req.header("authorization"), env.ORBIT_SERVICE_TOKEN)) {
      return error(c, "unauthenticated", "Service token required.", 401);
    }
    await next();
  });

  app.get("/health", async (c) => {
    let chromium: string | null = null;
    try {
      chromium = await renderer.chromiumVersion();
    } catch {
      chromium = null;
    }
    const fonts = FONT_FACES.map((f) => ({
      family: f.family,
      file: f.file,
      present: files.includes(f.file),
      kurdish_letters: cmap.find((r) => r.file === f.file)?.letters.every((l) => l.glyph) ?? false,
    }));
    const templatesRepo = existsSync(`${env.TEMPLATES_REPO_PATH}/.git`);
    const fontsOk = fonts.every((f) => f.present && (f.family === "Inter" || f.kurdish_letters));
    return c.json({
      status: chromium && fontsOk && templatesRepo ? "ok" : "degraded",
      service: "render",
      version: VERSION,
      node: process.version,
      chromium,
      fonts,
      templates_repo: templatesRepo,
    });
  });

  const handle = (schema: ZodType<RenderRequest>) => async (c: Context) => {
    const parsed = schema.safeParse(await c.req.json().catch(() => null));
    if (!parsed.success) {
      return error(c, "invalid_input", parsed.error.issues.map((i) => `${i.path.join(".")}: ${i.message}`).join("; "), 422);
    }
    const req = parsed.data;
    const ids = { run_id: req.run_id, step_id: req.step_id, client_id: req.client_id, template_key: req.template_key };
    const started = Date.now();
    try {
      const data = await renderer.render(req);
      log.info({ ...ids, outputs: data.outputs.length, warnings: data.warnings.length, ms: Date.now() - started }, "render completed");
      return c.json({ ok: true, data, error: null });
    } catch (e) {
      if (e instanceof TemplateNotFound) return error(c, "template_not_found", e.message, 404);
      if (e instanceof TemplateInvalid) return error(c, "template_invalid", e.message, 422);
      if (e instanceof RenderError) {
        log.warn({ ...ids, code: e.code, reason: e.message }, "render refused");
        return error(c, e.code, e.message, RENDER_ERROR_STATUS[e.code]);
      }
      log.error({ ...ids, err: String(e) }, "render failed");
      return error(c, "render_failed", "Render failed. The error was logged.", 500);
    }
  };

  const FixturesRequestSchema = z
    .object({
      template_key: z.string().regex(/^[a-z0-9_]+$/),
      template_version: z.string().regex(/^[0-9a-f]{40}$/),
      include_images: z.boolean().default(false),
    })
    .strict();

  const mapped = (c: Context, e: unknown) => {
    if (e instanceof TemplateNotFound) return error(c, "template_not_found", e.message, 404);
    if (e instanceof TemplateInvalid) return error(c, "template_invalid", e.message, 422);
    if (e instanceof RenderError) return error(c, e.code, e.message, RENDER_ERROR_STATUS[e.code]);
    log.error({ err: String(e) }, "templates request failed");
    return error(c, "render_failed", "Request failed. The error was logged.", 500);
  };

  app.get("/templates", async (c) => {
    const version = c.req.query("version") ?? "HEAD";
    try {
      return c.json({ ok: true, data: await listTemplates(env.TEMPLATES_REPO_PATH, version), error: null });
    } catch (e) {
      return mapped(c, e);
    }
  });

  app.post("/fixtures", async (c) => {
    const parsed = FixturesRequestSchema.safeParse(await c.req.json().catch(() => null));
    if (!parsed.success) {
      return error(c, "invalid_input", parsed.error.issues.map((i) => `${i.path.join(".")}: ${i.message}`).join("; "), 422);
    }
    const { template_key, template_version, include_images } = parsed.data;
    const started = Date.now();
    try {
      const { renders: _renders, ...run } = await runFixtures(renderer, env.TEMPLATES_REPO_PATH, template_key, template_version, { includeImages: include_images });
      log.info({ template_key, status: run.status, passed: run.passed, total: run.total, ms: Date.now() - started }, "fixtures completed");
      return c.json({ ok: true, data: run, error: null });
    } catch (e) {
      return mapped(c, e);
    }
  });

  app.post("/qa/pixels", async (c) => {
    const parsed = QaPixelsRequestSchema.safeParse(await c.req.json().catch(() => null));
    if (!parsed.success) {
      return error(c, "invalid_input", parsed.error.issues.map((i) => `${i.path.join(".")}: ${i.message}`).join("; "), 422);
    }
    try {
      return c.json({ ok: true, data: await measurePixels(parsed.data), error: null });
    } catch (e) {
      if (e instanceof QaInputError) return error(c, "invalid_input", e.message, 422);
      log.error({ err: String(e) }, "qa pixels failed");
      return error(c, "render_failed", "QA measurement failed. The error was logged.", 500);
    }
  });

  app.post("/render", handle(RenderRequestSchema));
  app.post("/preview", handle(PreviewRequestSchema));

  return app;
}
