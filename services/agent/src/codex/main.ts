import { join } from "node:path";
import { fileURLToPath } from "node:url";
import { serve } from "@hono/node-server";
import { z } from "zod";
import { createLogger } from "../log.js";
import { createCodexApp } from "./app.js";
import { createSdkCodex, createNativeCodex, NotConfiguredCodexRunner, SdkCodexRunner, type CodexRunner } from "./codexRunner.js";
import { nativeCodexAuthenticated } from "../nativeAuth.js";
import { CodexWorker } from "./worker.js";

// Separate entry point of the agent service process family (ADR 0003): `npm run codex`.
const here = (p: string): string => fileURLToPath(new URL(p, import.meta.url));
const optional = z
  .string()
  .optional()
  .transform((v) => (v === undefined || v.trim() === "" ? undefined : v));
const bool = z
  .enum(["true", "false"])
  .default("false")
  .transform((v) => v === "true");

export const CodexEnvSchema = z.object({
  AGENT_CODEX_PORT: z.coerce.number().int().positive().default(4101),
  ORBIT_SERVICE_TOKEN: z.string().min(32),
  ORBIT_EXECUTION_MODE: z.enum(["subscription_only", "api", "unavailable"]).default("subscription_only"),
  ORBIT_NATIVE_SUBSCRIPTIONS_ENABLED: bool,
  ORBIT_CODEX_BIN: z.string().min(1).default("codex"),
  ORBIT_BILLABLE_OPENAI_ENABLED: bool,
  CODEX_API_KEY: optional,
  CODEX_MODEL: optional,
  CODEX_REASONING_EFFORT: z.enum(["minimal", "low", "medium", "high", "xhigh"]).default("medium"),
  ORBIT_MAX_CODEX_THREADS: z.coerce.number().int().positive().default(1),
  CODEX_TASK_DEADLINE_S: z.coerce.number().int().positive().default(1200),
  TEMPLATES_REPO_PATH: z.string().min(1).default(here("../../../templates-repo")),
  ORBIT_TASK_INPUT_ROOT: z.string().min(1).default(here("../../../../storage/app/private/orbit/template-tasks")),
  ORBIT_AGENT_STATE_DIR: z.string().min(1).default(here("../../var")),
});
export type CodexEnv = z.infer<typeof CodexEnvSchema>;

/** Paid credentials are used only when the owner explicitly enabled separately billed OpenAI execution. */
export function runnerFromEnv(env: CodexEnv, nativeAuthenticated: () => boolean = () => false): CodexRunner {
  if (env.ORBIT_EXECUTION_MODE === "subscription_only" && env.ORBIT_NATIVE_SUBSCRIPTIONS_ENABLED) {
    return new SdkCodexRunner(
      { model: env.CODEX_MODEL, reasoningEffort: env.CODEX_REASONING_EFFORT },
      createNativeCodex(env.ORBIT_CODEX_BIN),
      nativeAuthenticated,
    );
  }
  if (env.ORBIT_EXECUTION_MODE !== "api" || !env.ORBIT_BILLABLE_OPENAI_ENABLED) return new NotConfiguredCodexRunner("billing_disabled");
  if (!env.CODEX_API_KEY) return new NotConfiguredCodexRunner("no_codex_key");
  const config = { model: env.CODEX_MODEL, reasoningEffort: env.CODEX_REASONING_EFFORT };
  return new SdkCodexRunner(
    config,
    createSdkCodex(env.CODEX_API_KEY, join(env.ORBIT_AGENT_STATE_DIR, "codex-home"), process.env.PATH ?? ""),
  );
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const log = createLogger();
  const parsed = CodexEnvSchema.safeParse(process.env);
  if (!parsed.success) {
    log.fatal({ issues: parsed.error.issues.map((i) => `${i.path.join(".")}: ${i.message}`) }, "codex worker env invalid");
    process.exit(1);
  }
  const env = parsed.data;
  let nativeAuthenticated = false;
  if (env.ORBIT_EXECUTION_MODE === "subscription_only" && env.ORBIT_NATIVE_SUBSCRIPTIONS_ENABLED) {
    const refresh = async () => {
      nativeAuthenticated = await nativeCodexAuthenticated(env.ORBIT_CODEX_BIN);
    };
    await refresh();
    setInterval(() => void refresh(), 10_000).unref();
  }
  const runner = runnerFromEnv(env, () => nativeAuthenticated);
  const worker = new CodexWorker({
    runner,
    log,
    repoRoot: env.TEMPLATES_REPO_PATH,
    inputRoot: env.ORBIT_TASK_INPUT_ROOT,
    resultsDir: join(env.ORBIT_AGENT_STATE_DIR, "codex-results"),
    maxThreads: env.ORBIT_MAX_CODEX_THREADS,
    deadlineMs: env.CODEX_TASK_DEADLINE_S * 1000,
  });
  const app = createCodexApp({
    serviceToken: env.ORBIT_SERVICE_TOKEN,
    worker,
    runner,
    config: { model: env.CODEX_MODEL, reasoningEffort: env.CODEX_REASONING_EFFORT },
    maxThreads: env.ORBIT_MAX_CODEX_THREADS,
    authentication: env.ORBIT_EXECUTION_MODE === "subscription_only" ? "chatgpt_subscription" : "api_key_configured",
    executionMode: env.ORBIT_EXECUTION_MODE,
  });
  serve({ fetch: app.fetch, port: env.AGENT_CODEX_PORT, hostname: "127.0.0.1" }, (i) =>
    log.info(
      { port: i.port, ready: runner.status.configured, reason: runner.status.configured ? null : runner.status.reason },
      "codex worker listening",
    ),
  );
}
