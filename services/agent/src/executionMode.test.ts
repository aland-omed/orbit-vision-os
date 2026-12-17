import { randomUUID } from "node:crypto";
import { harness } from "./testing/harness.js";
import { fakeQuery } from "./testing/fakeSdk.js";
import { describe, expect, it } from "vitest";
import { createApp } from "./app.js";
import { loadEnv } from "./env.js";
import { executionMode } from "./executionMode.js";

const base = {
  ORBIT_SERVICE_TOKEN: "x".repeat(64),
  ORBIT_INTERNAL_API_URL: "http://127.0.0.1:8000/internal/v1",
  REDIS_URL: "redis://localhost",
  SESSION_STORE_DATABASE_URL: "postgres://unused",
  ANTHROPIC_API_KEY: "fake-never-send",
};
describe("explicit execution policy", () => {
  it("defaults to blocked subscription-only even with an API key", () => {
    expect(executionMode(loadEnv(base))).toMatchObject({
      mode: "subscription_only",
      ready: false,
      separately_billable: false,
      reason: "subscription_not_verified",
    });
  });
  it("requires both API selection and separate billing consent", () => {
    expect(executionMode(loadEnv({ ...base, ORBIT_EXECUTION_MODE: "api" })).ready).toBe(false);
    expect(executionMode(loadEnv({ ...base, ORBIT_EXECUTION_MODE: "api", ORBIT_BILLABLE_ANTHROPIC_ENABLED: "true" })).ready).toBe(true);
    expect(executionMode(loadEnv({ ...base, ORBIT_EXECUTION_MODE: "unavailable", ORBIT_BILLABLE_ANTHROPIC_ENABLED: "true" })).ready).toBe(
      false,
    );
  });
  it("does not reveal credentials or claim subscription authentication", async () => {
    const env = loadEnv(base);
    const res = await createApp(env).request("/health", { headers: { authorization: `Bearer ${env.ORBIT_SERVICE_TOKEN}` } });
    const text = await res.text();
    expect(text).not.toContain(base.ANTHROPIC_API_KEY);
    expect(JSON.parse(text)).toMatchObject({
      credentials: { anthropic: false },
      execution: { authentication: "unverified", subscription_limits: null },
    });
  });
});

it("preserves idempotent acknowledgements after mode changes and blocks new paid starts", async () => {
  const q = fakeQuery(() => ({ turns: [{ steps: [{ kind: "text", text: "fake" }] }] }));
  const h = await harness({ queryFn: q });
  try {
    const step = randomUUID();
    const body = h.startBody(step);
    const first = await h.start(step, 1, body);
    expect(first.status).toBe(200);
    const ack: unknown = await first.json();
    h.env.ORBIT_EXECUTION_MODE = "subscription_only";
    const replay = await h.start(step, 1, body);
    expect(await replay.json()).toEqual(ack);
    const fresh = randomUUID();
    expect((await h.start(fresh, 1, h.startBody(fresh))).status).toBe(409);
    expect(q.calls).toHaveLength(1);
  } finally {
    await h.close();
  }
});
