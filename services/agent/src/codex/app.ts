import { timingSafeEqual } from "node:crypto";
import { Hono } from "hono";
import { bodyLimit } from "hono/body-limit";
import type { ContentfulStatusCode } from "hono/utils/http-status";
import { threadOptions, type CodexConfig } from "./codexRunner.js";
import { parseIdempotencyKey } from "./contracts.js";
import type { CodexWorker } from "./worker.js";
import type { CodexRunner } from "./codexRunner.js";

export const WORKER_VERSION = "0.1.0";

function tokenMatches(header: string | undefined, token: string): boolean {
  if (!header?.startsWith("Bearer ")) return false;
  const given = Buffer.from(header.slice(7));
  const expected = Buffer.from(token);
  return given.length === expected.length && timingSafeEqual(given, expected);
}

const err = (code: string, message: string) => ({ ok: false as const, error: { code, message } });

export function createCodexApp(opts: {
  serviceToken: string;
  worker: CodexWorker;
  runner: CodexRunner;
  config: CodexConfig;
  maxThreads: number;
  authentication?: "chatgpt_subscription" | "api_key_configured";
  executionMode?: string;
}): Hono {
  const app = new Hono();
  app.use("*", async (c, next) => {
    if (!tokenMatches(c.req.header("authorization"), opts.serviceToken))
      return c.json(err("unauthenticated", "Service token required."), 401);
    const requestedMode = c.req.header("x-orbit-execution-mode");
    if (c.req.method === "POST" && requestedMode && opts.executionMode && requestedMode !== opts.executionMode)
      return c.json(err("not_configured", "Execution modes disagree; nothing was started."), 409);
    await next();
  });

  app.get("/health", (c) => {
    const s = opts.runner.status;
    const t = threadOptions(opts.config, "<worktree>");
    return c.json({
      status: "ok",
      service: "codex-worker",
      version: WORKER_VERSION,
      node: process.version,
      codex: {
        ready: s.configured,
        authentication: s.configured ? (opts.authentication ?? "api_key_configured") : "unverified",
        reason: s.configured ? null : s.reason,
        test_mode: !s.configured,
        model: opts.config.model ?? null,
        sandbox: t.sandboxMode,
        network: t.networkAccessEnabled,
        approval: t.approvalPolicy,
      },
      threads: { active: opts.worker.active, max: opts.maxThreads },
    });
  });

  app.post(
    "/codex/tasks",
    bodyLimit({ maxSize: 512 * 1024, onError: (c) => c.json(err("invalid_input", "Body over 512 KB."), 413) }),
    async (c) => {
      const taskId = parseIdempotencyKey(c.req.header("idempotency-key"));
      if (!taskId) return c.json(err("invalid_input", "Idempotency-Key must be codex:{task_id}."), 422);
      const body: unknown = await c.req.json().catch(() => undefined);
      const a = await opts.worker.handle(taskId, body);
      return c.json(a.body, a.status as ContentfulStatusCode);
    },
  );

  app.notFound((c) => c.json(err("not_found", "No such endpoint."), 404));
  app.onError((_e, c) => c.json(err("server_error", "The Codex worker failed."), 500));
  return app;
}
