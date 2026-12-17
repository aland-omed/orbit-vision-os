import { chmodSync, mkdirSync } from "node:fs";
import { join } from "node:path";
import { serve } from "@hono/node-server";
import { createApp, type Readiness } from "./app.js";
import { DeltaOutbox, RedisDeltaSink } from "./director/deltaOutbox.js";
import { FileDirectorLedger } from "./director/directorLedger.js";
import { DirectorRunner } from "./director/directorRunner.js";
import { loadEnv } from "./env.js";
import { imagesClientFromEnv } from "./images/imagesClient.js";
import { RedisEventSink } from "./events/sink.js";
import { InternalApi } from "./laravel/internalApi.js";
import { createLogger } from "./log.js";
import { ReportOutbox } from "./runner/outbox.js";
import { realQuery } from "./runner/sdk.js";
import { FileStartLedger } from "./runner/startLedger.js";
import { StepRunner } from "./runner/stepRunner.js";
import { PostgresSessionStore } from "./sessionStore/postgresSessionStore.js";
import { directorRegistry } from "./tools/directorTools.js";
import { executionMode } from "./executionMode.js";
import { nativeClaudeAuthenticated } from "./nativeAuth.js";
import { defaultRegistry } from "./tools/orbitTools.js";

const log = createLogger();

// Never crash the process on a stray rejection or exception: sessions, the outbox and the ledger
// are written so that a process that keeps running stays consistent; log and carry on.
process.on("unhandledRejection", (reason) =>
  log.error({ error: reason instanceof Error ? reason.message : String(reason) }, "unhandled rejection"),
);
process.on("uncaughtException", (error) => log.error({ error: error.message, name: error.name }, "uncaught exception"));

const env = loadEnv();
// Paid credentials are never supplied to a runner in subscription-only/unavailable mode.
if (env.ORBIT_EXECUTION_MODE !== "api" || !env.ORBIT_BILLABLE_ANTHROPIC_ENABLED) env.ANTHROPIC_API_KEY = undefined;
// Same for the Images API: without ORBIT_BILLABLE_OPENAI_ENABLED the tools answer not_configured (labelled test mode).
const images = { client: imagesClientFromEnv(env), spoolDir: join(env.ORBIT_AGENT_STATE_DIR, "image-spool") };
if (!env.ORBIT_BILLABLE_OPENAI_ENABLED || env.ORBIT_EXECUTION_MODE !== "api") env.OPENAI_API_KEY = undefined;
mkdirSync(env.ORBIT_AGENT_STATE_DIR, { recursive: true, mode: 0o700 });
chmodSync(env.ORBIT_AGENT_STATE_DIR, 0o700);
const nativeSubscription =
  env.ORBIT_EXECUTION_MODE === "subscription_only" && env.ORBIT_NATIVE_SUBSCRIPTIONS_ENABLED
    ? {
        configDir: env.ORBIT_NATIVE_CLAUDE_CONFIG_DIR ?? join(env.ORBIT_AGENT_STATE_DIR, "subscription", "claude"),
        executable: env.ORBIT_CLAUDE_BIN,
      }
    : undefined;
let nativeAuthenticated = false;
const refreshNativeAuth = async (): Promise<void> => {
  nativeAuthenticated = nativeSubscription
    ? await nativeClaudeAuthenticated(nativeSubscription.configDir, nativeSubscription.executable)
    : false;
};
await refreshNativeAuth();
if (nativeSubscription) setInterval(() => void refreshNativeAuth(), 10_000).unref();
const execution = () => executionMode(env, nativeAuthenticated);

const api = new InternalApi({ baseUrl: env.ORBIT_INTERNAL_API_URL, serviceToken: env.ORBIT_SERVICE_TOKEN });
const sink = new RedisEventSink(env.REDIS_URL, log);
const sessionStore = new PostgresSessionStore(env.SESSION_STORE_DATABASE_URL);
const outbox = new ReportOutbox({ dir: join(env.ORBIT_AGENT_STATE_DIR, "outbox"), api, log });
const ledger = new FileStartLedger(join(env.ORBIT_AGENT_STATE_DIR, "starts.jsonl"));
// Director deltas (docs/PROTOCOLS.md section 10): written in order per turn, held on disk when Redis fails.
const deltaSink = new RedisDeltaSink(env.REDIS_URL, log);
const deltaOutbox = new DeltaOutbox({ dir: join(env.ORBIT_AGENT_STATE_DIR, "director-outbox"), sink: deltaSink, log });
const directorLedger = new FileDirectorLedger(join(env.ORBIT_AGENT_STATE_DIR, "director.jsonl"));

// Reports left by an earlier process go out now (held ones after Laravel's recovery window).
outbox.boot();
deltaOutbox.boot();
for (const turn of directorLedger.unfinishedAtBoot())
  log.error(
    { turn_id: turn },
    "a Director turn of an earlier process never finished; its spend is unknown and Laravel ends it at its deadline",
  );
const reported = new Set(outbox.list().map((e) => e.id));
for (const key of ledger.unfinishedAtBoot()) {
  const id = key.replace(":", "-");
  if (!reported.has(id)) log.error({ start: key }, "a start of an earlier process has no report in the outbox; its spend is unknown");
}

// Dependencies are probed in the background so /health answers at once (Laravel's readiness check
// has a 3 s timeout). The session store must connect as orbit_sessions, or the service exits.
let readiness: Readiness = { redis: false, session_store: false, laravel: false, policy: false };
const storeReady = async (): Promise<boolean> => {
  try {
    await sessionStore.assertRole();
  } catch (e) {
    const message = (e as Error).message;
    if (message.includes("refusing to start")) {
      log.fatal({ error: message }, "session store role check failed");
      process.exit(1);
    }
    return false;
  }
  return sessionStore.ping();
};
const probe = async (): Promise<void> => {
  const [redis, session_store, laravel, policy] = await Promise.all([sink.ping(), storeReady(), api.health(), api.policyStateReady()]);
  readiness = { redis, session_store, laravel, policy };
};
void probe();
setInterval(() => void probe(), 10_000).unref();

const runner = new StepRunner({
  executionPolicy: execution,
  anthropicApiKey: env.ANTHROPIC_API_KEY ?? null,
  maxConcurrentSessions: env.ORBIT_MAX_CONCURRENT_SESSIONS,
  ledger,
  dependencies: () => readiness,
  deps: {
    queryFn: realQuery,
    api,
    sink,
    outbox,
    sessionStore,
    registry: defaultRegistry(),
    images,
    log,
    anthropicApiKey: env.ANTHROPIC_API_KEY ?? "",
    ...(nativeSubscription ? { nativeSubscription } : {}),
    internalApiUrl: env.ORBIT_INTERNAL_API_URL,
    scratchRoot: env.ORBIT_SCRATCH_ROOT,
    configDir: join(env.ORBIT_AGENT_STATE_DIR, "claude-config"),
    homeDir: join(env.ORBIT_AGENT_STATE_DIR, "home"),
    maxConcurrentSubagents: env.CLAUDE_CODE_MAX_CONCURRENT_SUBAGENTS,
    startTimeoutMs: env.ORBIT_START_TIMEOUT_MS,
    interruptGraceMs: 10_000,
  },
});

const director = new DirectorRunner({
  executionPolicy: execution,
  anthropicApiKey: env.ANTHROPIC_API_KEY ?? null,
  maxConcurrentTurns: env.ORBIT_MAX_CONCURRENT_DIRECTOR_TURNS,
  dependencies: () => readiness,
  deps: {
    queryFn: realQuery,
    api,
    outbox: deltaOutbox,
    ledger: directorLedger,
    sessionStore,
    registry: directorRegistry(),
    log,
    anthropicApiKey: env.ANTHROPIC_API_KEY ?? "",
    ...(nativeSubscription ? { nativeSubscription } : {}),
    scratchRoot: env.ORBIT_SCRATCH_ROOT,
    configDir: join(env.ORBIT_AGENT_STATE_DIR, "claude-config"),
    homeDir: join(env.ORBIT_AGENT_STATE_DIR, "home"),
    maxConcurrentSubagents: env.CLAUDE_CODE_MAX_CONCURRENT_SUBAGENTS,
    startTimeoutMs: env.ORBIT_START_TIMEOUT_MS,
    interruptGraceMs: 10_000,
  },
});

const server = serve(
  {
    fetch: createApp(env, { runner, director, readiness: () => readiness, log, execution }).fetch,
    hostname: "127.0.0.1",
    port: env.AGENT_PORT,
  },
  (info) => log.info({ port: info.port, test_mode: !execution().ready, pending_reports: outbox.size }, "agent service listening"),
);

/** Bounds for a graceful stop: sessions get their interrupt grace, reports a bounded drain. */
const SHUTDOWN_SESSIONS_MS = 12_000;
const SHUTDOWN_REPORTS_MS = 8_000;
let stopping = false;
const shutdown = (signal: string): void => {
  if (stopping) return;
  stopping = true;
  log.info({ signal, active: runner.active }, "agent service stopping");
  server.close();
  runner.stopAll();
  director.stopAll();
  const hard = setTimeout(() => process.exit(0), SHUTDOWN_SESSIONS_MS + SHUTDOWN_REPORTS_MS + 2_000);
  hard.unref();
  void (async () => {
    await Promise.race([Promise.all([runner.settle(), director.settle()]), new Promise((r) => setTimeout(r, SHUTDOWN_SESSIONS_MS))]);
    // What is not delivered stays in the outboxes and is sent on the next boot.
    await Promise.all([outbox.drain(SHUTDOWN_REPORTS_MS), deltaOutbox.drain(SHUTDOWN_REPORTS_MS)]);
    outbox.close();
    deltaOutbox.close();
    log.info({ pending_reports: outbox.size }, "agent service stopped");
    await Promise.allSettled([sink.close(), deltaSink.close(), sessionStore.close()]);
    process.exit(0);
  })();
};
process.on("SIGTERM", () => shutdown("SIGTERM"));
process.on("SIGINT", () => shutdown("SIGINT"));
