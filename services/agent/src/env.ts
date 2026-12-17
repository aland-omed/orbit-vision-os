import { fileURLToPath } from "node:url";
import { z } from "zod";

// Vendor keys are optional at boot so the service can report itself as running without them;
// the steps that need them refuse to start and say which key is missing.
const here = (path: string): string => fileURLToPath(new URL(path, import.meta.url));

const optionalSecret = z
  .string()
  .optional()
  // An empty line in .env (`ANTHROPIC_API_KEY=`) means "absent", never a usable key.
  .transform((v) => (v === undefined || v.trim() === "" ? undefined : v));

export const EnvSchema = z.object({
  AGENT_PORT: z.coerce.number().int().positive().default(4100),
  ORBIT_SERVICE_TOKEN: z.string().min(32),
  ORBIT_INTERNAL_API_URL: z.url(),
  REDIS_URL: z.string().startsWith("redis://"),
  SESSION_STORE_DATABASE_URL: z.string().startsWith("postgres://"),
  ORBIT_EXECUTION_MODE: z.enum(["subscription_only", "api", "unavailable"]).default("subscription_only"),
  ORBIT_NATIVE_SUBSCRIPTIONS_ENABLED: z
    .enum(["true", "false"])
    .default("false")
    .transform((v) => v === "true"),
  ORBIT_CLAUDE_BIN: z.string().min(1).default("claude"),
  ORBIT_NATIVE_CLAUDE_CONFIG_DIR: optionalSecret,
  ORBIT_WORKSPACE_DATABASE: z
    .string()
    .regex(/^orbit_clean_[a-z0-9_]+$/)
    .optional(),
  ORBIT_WORKSPACE_REDIS_DB: z.coerce.number().int().min(2).max(14).optional(),
  ORBIT_BILLABLE_ANTHROPIC_ENABLED: z
    .enum(["true", "false"])
    .default("false")
    .transform((v) => v === "true"),
  ORBIT_BILLABLE_OPENAI_ENABLED: z
    .enum(["true", "false"])
    .default("false")
    .transform((v) => v === "true"),
  ANTHROPIC_API_KEY: optionalSecret,
  OPENAI_API_KEY: optionalSecret,
  CODEX_API_KEY: optionalSecret,
  ORBIT_MAX_CONCURRENT_SESSIONS: z.coerce.number().int().positive().default(3),
  /** Director turns streaming at once, across users (one per user at most). */
  ORBIT_MAX_CONCURRENT_DIRECTOR_TURNS: z.coerce.number().int().positive().default(4),
  ORBIT_MAX_CODEX_THREADS: z.coerce.number().int().positive().default(1),
  CLAUDE_CODE_MAX_CONCURRENT_SUBAGENTS: z.coerce.number().int().positive().default(6),
  /** Per-run scratch directories (`{root}/{run_id}`) used as the session cwd (docs/AGENTS.md). */
  ORBIT_SCRATCH_ROOT: z.string().min(1).default(here("../../../storage/app/orbit/scratch")),
  /** Service-local state: the start and tombstone ledger and the SDK config dir. Gitignored. */
  ORBIT_AGENT_STATE_DIR: z.string().min(1).default(here("../var")),
  /** How long `/steps/start` waits for the SDK's init message (the session id) before answering. */
  ORBIT_START_TIMEOUT_MS: z.coerce.number().int().positive().default(60_000),
});

export type Env = z.infer<typeof EnvSchema>;

export function loadEnv(source: NodeJS.ProcessEnv = process.env): Env {
  const parsed = EnvSchema.safeParse(source);
  if (!parsed.success) {
    // Report key names and issues only, never values.
    const keys = parsed.error.issues.map((i) => `${i.path.join(".")}: ${i.message}`);
    throw new Error(`services/agent/.env is invalid: ${keys.join("; ")}`);
  }
  const env = parsed.data;
  if (env.ORBIT_WORKSPACE_DATABASE) {
    const database = new URL(env.SESSION_STORE_DATABASE_URL);
    database.pathname = `/${env.ORBIT_WORKSPACE_DATABASE}`;
    database.searchParams.delete("database");
    database.searchParams.delete("dbname");
    env.SESSION_STORE_DATABASE_URL = database.toString();
  }
  if (env.ORBIT_WORKSPACE_REDIS_DB !== undefined) {
    const redis = new URL(env.REDIS_URL);
    redis.pathname = `/${env.ORBIT_WORKSPACE_REDIS_DB}`;
    redis.searchParams.delete("db");
    redis.searchParams.delete("database");
    env.REDIS_URL = redis.toString();
  }
  return env;
}
