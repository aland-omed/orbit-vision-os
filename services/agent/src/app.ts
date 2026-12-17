import { executionMode } from "./executionMode.js";
import { timingSafeEqual } from "node:crypto";
import { Hono, type Context } from "hono";
import type { ContentfulStatusCode } from "hono/utils/http-status";
import type { Log } from "./log.js";
import { bodyLimit } from "hono/body-limit";
import { InterruptBodySchema, parseInterruptKey, parseStartKey } from "./contracts/stepStart.js";
import type { Env } from "./env.js";
import type { Answer, StepRunner } from "./runner/stepRunner.js";
import { DirectorInterruptSchema, parseDirectorInterruptKey, parseDirectorStartKey } from "./contracts/directorTurn.js";
import type { DirectorRunner } from "./director/directorRunner.js";

export const VERSION = "0.1.0";

/** Readiness of what the service depends on, probed in the background (never on the request path). */
export type Readiness = {
  redis: boolean;
  session_store: boolean;
  laravel: boolean;
  /** Laravel answers GET /internal/v1/policy/state; without it every tool would be denied. */
  policy: boolean;
};

export type AppDeps = {
  runner: StepRunner;
  /** The Director turns (p1.director); absent in tests that only run steps. */
  director?: DirectorRunner;
  readiness: () => Readiness;
  log: Log;
  execution?: () => ReturnType<typeof executionMode>;
};

function tokenMatches(header: string | undefined, token: string): boolean {
  if (!header?.startsWith("Bearer ")) return false;
  const given = Buffer.from(header.slice(7));
  const expected = Buffer.from(token);
  return given.length === expected.length && timingSafeEqual(given, expected);
}

const error = (code: string, message: string) => ({
  ok: false as const,
  error: { code, message },
});

export function createApp(env: Env, deps?: AppDeps): Hono {
  const app = new Hono();

  app.use("*", async (c, next) => {
    if (!tokenMatches(c.req.header("authorization"), env.ORBIT_SERVICE_TOKEN)) {
      return c.json(error("unauthenticated", "Service token required."), 401);
    }
    const requestedMode = c.req.header("x-orbit-execution-mode");
    if (
      c.req.method === "POST" &&
      ["/steps/start", "/director/turns"].includes(c.req.path) &&
      requestedMode &&
      requestedMode !== env.ORBIT_EXECUTION_MODE
    ) {
      return c.json(error("test_mode", "Execution modes disagree; nothing was started."), 409);
    }
    await next();
  });

  // Reports only facts this process knows. `credentials` are booleans, never values; Laravel's
  // dispatcher reads `credentials.anthropic` to choose live or test mode.
  app.get("/health", (c) => {
    const r = deps?.readiness();
    const degraded = r !== undefined && (!r.redis || !r.session_store || !r.laravel || !r.policy);
    return c.json({
      status: degraded ? "degraded" : "ok",
      service: "agent",
      version: VERSION,
      node: process.version,
      execution: deps?.execution?.() ?? executionMode(env),
      credentials: {
        anthropic: (deps?.execution?.() ?? executionMode(env)).ready,
        openai: Boolean(env.OPENAI_API_KEY),
        codex: Boolean(env.CODEX_API_KEY),
      },
      ...(deps
        ? {
            sessions: {
              active: deps.runner.active,
              max: deps.runner.capacity,
            },
            dependencies: r,
          }
        : {}),
    });
  });

  if (!deps) return app;
  const { runner } = deps;

  const send = (c: Context, a: Answer): Response => {
    // Events of a started session flow only once its start answer is on its way to Laravel.
    if (a.after) setImmediate(a.after);
    return c.json(a.body, a.status as ContentfulStatusCode);
  };

  const limit = bodyLimit({
    maxSize: 1024 * 1024,
    onError: (c) => c.json(error("invalid_input", "Body over 1 MB."), 413),
  });

  app.post("/steps/start", limit, async (c) => {
    const key = parseStartKey(c.req.header("idempotency-key"));
    if (!key) return c.json(error("invalid_input", "Idempotency-Key must be step:{step_id}:start:{start_count}."), 422);
    const body: unknown = await c.req.json().catch(() => undefined);
    return send(c, await runner.start(key.stepId, key.startCount, body));
  });

  app.post("/steps/:id/interrupt", limit, async (c) => {
    const key = parseInterruptKey(c.req.header("idempotency-key"));
    const id = c.req.param("id").toLowerCase();
    if (!key || key.stepId !== id)
      return c.json(error("invalid_input", "Idempotency-Key must be step:{id}:interrupt:{start_count} for this step."), 422);
    const body = InterruptBodySchema.safeParse(await c.req.json().catch(() => undefined));
    if (!body.success || body.data.start_count !== key.startCount)
      return c.json(error("invalid_input", "start_count must match the Idempotency-Key."), 422);
    return send(c, runner.interrupt(id, key.startCount));
  });

  const { director } = deps;
  if (director) {
    // A Director turn (docs/API-CONTRACTS.md section C): keyed on director:{turn_id}:start.
    app.post("/director/turns", limit, async (c) => {
      const turnId = parseDirectorStartKey(c.req.header("idempotency-key"));
      if (!turnId) return c.json(error("invalid_input", "Idempotency-Key must be director:{turn_id}:start."), 422);
      const body: unknown = await c.req.json().catch(() => undefined);
      return send(c, await director.startTurn(turnId, body));
    });

    app.post("/director/interrupt", limit, async (c) => {
      const turnId = parseDirectorInterruptKey(c.req.header("idempotency-key"));
      const body = DirectorInterruptSchema.safeParse(await c.req.json().catch(() => undefined));
      if (!turnId || !body.success || body.data.turn_id.toLowerCase() !== turnId)
        return c.json(error("invalid_input", "Idempotency-Key must be director:{turn_id}:interrupt for the body turn_id."), 422);
      return send(c, director.interrupt(turnId, body.data.user_id.toLowerCase()));
    });
  }

  app.notFound((c) => c.json(error("not_found", "No such endpoint."), 404));
  app.onError((e, c) => {
    deps.log.error({ error: e.message }, "unhandled error");
    return c.json(error("server_error", "The agent service failed."), 500);
  });

  return app;
}
