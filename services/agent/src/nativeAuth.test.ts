import { randomUUID } from "node:crypto";
import { mkdtempSync, writeFileSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { afterEach, expect, it } from "vitest";
import { nativeEnvironment, nativeClaudeAuthenticated, nativeCodexAuthenticated } from "./nativeAuth.js";
import { executionMode } from "./executionMode.js";
import { loadEnv } from "./env.js";
import { sessionEnv } from "./runner/sdk.js";
import { fakeQuery } from "./testing/fakeSdk.js";
import { harness } from "./testing/harness.js";
import { nativeCodexOptions } from "./codex/codexRunner.js";
import { CodexEnvSchema, runnerFromEnv } from "./codex/main.js";

const dirs: string[] = [];
afterEach(() => {
  for (const dir of dirs.splice(0)) rmSync(dir, { recursive: true, force: true });
});
function cli(body: string): string {
  const dir = mkdtempSync(join(tmpdir(), "orbit-native-auth-fake-"));
  dirs.push(dir);
  const path = join(dir, "fake-cli");
  writeFileSync(path, `#!/bin/sh\n${body}\n`, { mode: 0o700 });
  return path;
}

it("drops every ambient billing/token override from native subprocesses", () => {
  const base = {
    PATH: "/bin",
    ANTHROPIC_API_KEY: "never",
    OPENAI_API_KEY: "never",
    CODEX_API_KEY: "never",
    CLAUDE_CODE_OAUTH_TOKEN: "never",
    CLAUDE_SECURESTORAGE_CONFIG_DIR: "/wrong-account",
    ENABLE_CLAUDEAI_MCP_SERVERS: "true",
    CODEX_ACCESS_TOKEN: "never",
    ORBIT_SERVICE_TOKEN: "never",
  };
  expect(Object.keys(nativeEnvironment(base)).sort()).toEqual(["HOME", "PATH"]);
  const env = sessionEnv({
    anthropicApiKey: "never",
    nativeConfigDir: "/native",
    roleKey: "director",
    configDir: "/scratch",
    homeDir: "/home",
    maxConcurrentSubagents: 1,
    base,
  });
  expect(env.CLAUDE_CONFIG_DIR).toBe("/native");
  expect(env.ENABLE_CLAUDEAI_MCP_SERVERS).toBe("false");
  expect(env.CLAUDE_SECURESTORAGE_CONFIG_DIR).toBe("/native");
  expect(
    sessionEnv({ anthropicApiKey: "fake", roleKey: "director", configDir: "/scratch", homeDir: "/home", maxConcurrentSubagents: 1, base })
      .CLAUDE_SECURESTORAGE_CONFIG_DIR,
  ).toBeUndefined();
  expect(Object.keys(env).filter((k) => /TOKEN|API_KEY/.test(k))).toEqual([]);
  const options = nativeCodexOptions("/official-codex");
  expect(options.config.forced_login_method).toBe("chatgpt");
  expect(Object.keys(options.env).filter((k) => /TOKEN|API_KEY/.test(k))).toEqual([]);
});

it("accepts only official subscription status and fails closed on malformed/failed checks", async () => {
  expect(await nativeClaudeAuthenticated("/unused", cli(`printf '%s' '{"loggedIn":true,"authMethod":"claude.ai"}'`))).toBe(true);
  expect(await nativeClaudeAuthenticated("/unused", cli(`printf '%s' '{"loggedIn":true,"authMethod":"api_key"}'`))).toBe(false);
  expect(await nativeClaudeAuthenticated("/unused", cli("printf broken"))).toBe(false);
  expect(await nativeClaudeAuthenticated("/unused", cli("exit 1"))).toBe(false);
  expect(await nativeCodexAuthenticated(cli("echo 'Logged in using ChatGPT' >&2"))).toBe(true);
  expect(await nativeCodexAuthenticated(cli("echo 'Logged in using an API key' >&2"))).toBe(false);
  expect(await nativeCodexAuthenticated(cli("echo 'Logged in using ChatGPT'; exit 1"))).toBe(false);
});

it("requires the explicit opt-in and real status independently of API keys", () => {
  const base = {
    ORBIT_SERVICE_TOKEN: "x".repeat(64),
    ORBIT_INTERNAL_API_URL: "http://localhost",
    REDIS_URL: "redis://localhost",
    SESSION_STORE_DATABASE_URL: "postgres://unused",
    ANTHROPIC_API_KEY: "never",
  };
  expect(executionMode(loadEnv(base), true).ready).toBe(false);
  const env = loadEnv({ ...base, ORBIT_NATIVE_SUBSCRIPTIONS_ENABLED: "true" });
  expect(executionMode(env, false)).toMatchObject({ ready: false, reason: "subscription_login_required" });
  expect(executionMode(env, true)).toMatchObject({
    ready: true,
    authentication: "native_subscription",
    separately_billable: false,
    subscription_limits: null,
  });
  const codex = CodexEnvSchema.parse({
    ORBIT_SERVICE_TOKEN: "x".repeat(64),
    ORBIT_NATIVE_SUBSCRIPTIONS_ENABLED: "true",
    CODEX_API_KEY: "never",
  });
  let authenticated = false;
  const runner = runnerFromEnv(codex, () => authenticated);
  expect(runner.status).toEqual({ configured: false, reason: "subscription_login_required" });
  authenticated = true;
  expect(runner.status).toEqual({ configured: true });
  authenticated = false;
  expect(runner.status.configured).toBe(false);
});

it("starts a fake SDK step without an API key and blocks new starts after native sign-out", async () => {
  const q = fakeQuery({ sessionId: "native-fake-session" });
  let authenticated = true;
  const h = await harness({
    queryFn: q,
    apiKey: null,
    nativeSubscription: {
      configDir: "/native-auth-not-a-real-credential",
      executable: "/fake-native-cli",
      authenticated: () => authenticated,
    },
  });
  try {
    const id = randomUUID();
    expect((await h.start(id, 1, h.startBody(id))).status).toBe(200);
    expect(q.calls[0]?.options.env?.ANTHROPIC_API_KEY).toBeUndefined();
    expect(q.calls[0]?.options.env?.CLAUDE_CONFIG_DIR).toBe("/native-auth-not-a-real-credential");
    // Use the SDK's pinned runtime, never an outdated system CLI override.
    expect(q.calls[0]?.options.pathToClaudeCodeExecutable).toBeUndefined();
    expect(q.calls[0]?.options.settings).toMatchObject({ forceLoginMethod: "claudeai", syncClaudeAiPlugins: false });
    expect(
      (
        await h.app.request("/steps/start", {
          method: "POST",
          headers: { authorization: `Bearer ${h.env.ORBIT_SERVICE_TOKEN}`, "x-orbit-execution-mode": "api" },
        })
      ).status,
    ).toBe(409);
    authenticated = false;
    const next = randomUUID();
    expect((await h.start(next, 1, h.startBody(next))).status).toBe(409);
    expect(q.calls).toHaveLength(1);
  } finally {
    await h.close();
  }
});
