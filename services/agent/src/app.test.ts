import { describe, expect, it } from "vitest";
import { createApp } from "./app.js";
import { loadEnv } from "./env.js";

const env = loadEnv({
  ORBIT_SERVICE_TOKEN: "t".repeat(64),
  ORBIT_INTERNAL_API_URL: "http://127.0.0.1:8000/internal/v1",
  REDIS_URL: "redis://127.0.0.1:6379",
  SESSION_STORE_DATABASE_URL: "postgres://orbit_sessions:x@127.0.0.1:5432/orbit",
});

describe("agent service app", () => {
  it("rejects requests without the service token", async () => {
    const res = await createApp(env).request("/health");
    expect(res.status).toBe(401);
  });

  it("rejects a wrong token", async () => {
    const res = await createApp(env).request("/health", { headers: { authorization: "Bearer nope" } });
    expect(res.status).toBe(401);
  });

  it("reports health and credential presence without values", async () => {
    const res = await createApp(env).request("/health", {
      headers: { authorization: `Bearer ${env.ORBIT_SERVICE_TOKEN}` },
    });
    expect(res.status).toBe(200);
    const body: unknown = await res.json();
    expect(body).toMatchObject({ status: "ok", service: "agent", credentials: { anthropic: false } });
  });

  it("refuses to boot with an invalid env and names the key", () => {
    expect(() => loadEnv({})).toThrow(/ORBIT_SERVICE_TOKEN/);
  });
});
