import { expect, it } from "vitest";
import { loadEnv } from "./env.js";

it("isolates transcripts and streams while preserving the native execution mode", () => {
  const env = loadEnv({
    ORBIT_SERVICE_TOKEN: "x".repeat(64),
    ORBIT_INTERNAL_API_URL: "http://localhost",
    SESSION_STORE_DATABASE_URL: "postgres://fixture:unused@localhost/orbit?dbname=orbit",
    REDIS_URL: "redis://localhost/0?db=0",
    ORBIT_WORKSPACE_DATABASE: "orbit_clean_test",
    ORBIT_WORKSPACE_REDIS_DB: "8",
    ORBIT_NATIVE_SUBSCRIPTIONS_ENABLED: "true",
  });
  expect(new URL(env.SESSION_STORE_DATABASE_URL).pathname).toBe("/orbit_clean_test");
  expect(new URL(env.SESSION_STORE_DATABASE_URL).password).toBe("unused");
  expect(new URL(env.SESSION_STORE_DATABASE_URL).search).toBe("");
  expect(new URL(env.REDIS_URL).pathname).toBe("/8");
  expect(new URL(env.REDIS_URL).search).toBe("");
  expect(env.ORBIT_EXECUTION_MODE).toBe("subscription_only");
  expect(env.ORBIT_NATIVE_SUBSCRIPTIONS_ENABLED).toBe(true);
});
