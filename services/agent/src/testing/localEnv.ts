import { existsSync } from "node:fs";
import { fileURLToPath } from "node:url";

// Integration tests against the local Docker Postgres and Redis read their connection settings
// from services/agent/.env (never printed). Without the file they are skipped, and say so.

const envPath = fileURLToPath(new URL("../../.env", import.meta.url));

export function localEnv(): {
  sessionStoreUrl: string | null;
  redisUrl: string | null;
  anthropicKey: string | null;
} {
  if (existsSync(envPath)) process.loadEnvFile(envPath);
  const v = (k: string): string | null => {
    const x = process.env[k];
    return x && x.trim() !== "" ? x : null;
  };
  return {
    sessionStoreUrl: v("SESSION_STORE_DATABASE_URL"),
    redisUrl: v("REDIS_URL"),
    anthropicKey: v("ANTHROPIC_API_KEY"),
  };
}
