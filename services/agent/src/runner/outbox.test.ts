import { mkdtempSync, readdirSync, statSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { afterEach, describe, expect, it } from "vitest";
import { InternalApi } from "../laravel/internalApi.js";
import { createLogger } from "../log.js";
import { FakeLaravel, makeToken, SERVICE_TOKEN } from "../testing/fakeLaravel.js";
import { LogCapture, readFixture, until } from "../testing/harness.js";
import { isTerminal, MAX_AGE_MS, ReportOutbox } from "./outbox.js";

const STEP = "019a4b2c-7d11-7b4f-8e01-2d3e4f5a6b71";
const RUN = "019a4b2c-7d10-7a3e-9f00-1c2d3e4f5a60";
const CLIENT = "019a4b2c-7d12-7c50-9d02-3e4f5a6b7c82";
const token = makeToken({ step_id: STEP, run_id: RUN, client_id: CLIENT, role_key: "researcher" });

let laravel: FakeLaravel | null = null;
afterEach(async () => {
  await laravel?.close();
  laravel = null;
});

const make = async (o: ConstructorParameters<typeof FakeLaravel>[0], dir = mkdtempSync(join(tmpdir(), "orbit-outbox-"))) => {
  laravel = await new FakeLaravel(o).listen();
  const api = new InternalApi({ baseUrl: laravel.baseUrl, serviceToken: SERVICE_TOKEN, timeoutMs: 2_000 });
  const outbox = new ReportOutbox({ dir, api, log: createLogger(new LogCapture()), delaysMs: [20, 40], recoveryDelayMs: 50 });
  return { outbox, dir, api };
};

const failEntry = (reason = "max_turns", spend_known = true) => ({
  id: `${STEP}-1`,
  kind: "fail" as const,
  step_id: STEP,
  run_id: RUN,
  client_id: CLIENT,
  capability_token: token,
  payload: { ...readFixture("step_fail.json"), reason, spend_known } as never,
});

describe("report outbox", () => {
  it("classifies Laravel answers: retry on 0, 5xx, 429, 404 and session_pending; everything else is terminal", () => {
    const e = (status: number, code = "x") => ({ ok: false as const, status, code, message: "" });
    expect([0, 500, 503, 429, 404].map((s) => isTerminal(e(s)))).toEqual([false, false, false, false, false]);
    expect(isTerminal(e(409, "session_pending"))).toBe(false);
    expect([e(409, "step_not_running"), e(422), e(401), e(403), e(413)].map(isTerminal)).toEqual([true, true, true, true, true]);
    expect(isTerminal({ ok: true, status: 200, data: {} })).toBe(true);
  });

  it("writes the report (0600 in a 0700 dir) before the first attempt and deletes it once delivered", async () => {
    const { outbox, dir } = await make({ failEndpoint: true });
    expect(statSync(dir).mode & 0o777).toBe(0o700);
    const p = outbox.put(failEntry());
    // On disk before Laravel answered.
    const files = readdirSync(dir).filter((f) => f.endsWith(".json"));
    expect(files).toHaveLength(1);
    expect(statSync(join(dir, files[0]!)).mode & 0o777).toBe(0o600);
    expect(await p).toBe("delivered");
    expect(readdirSync(dir).filter((f) => f.endsWith(".json"))).toHaveLength(0);
    expect(laravel!.failures).toHaveLength(1);
  });

  it("survives a restart: a pending report is sent by the next process", async () => {
    const dir = mkdtempSync(join(tmpdir(), "orbit-outbox-"));
    const first = await make({ failEndpoint: false }, dir);
    expect(await first.outbox.put(failEntry())).toBe("retrying");
    first.outbox.close();
    await laravel!.close();

    const second = await make({ failEndpoint: true }, dir);
    second.outbox.boot();
    await until(() => second.outbox.size === 0);
    expect(laravel!.failures).toHaveLength(1);
    expect(readdirSync(dir).filter((f) => f.endsWith(".json"))).toHaveLength(0);
  });

  it("a held provisional report is not sent while its session lives, and is sent after the recovery delay on the next boot", async () => {
    const dir = mkdtempSync(join(tmpdir(), "orbit-outbox-"));
    const first = await make({ failEndpoint: true }, dir);
    first.outbox.hold(failEntry("agent_restart", false));
    await new Promise((r) => setTimeout(r, 100));
    expect(laravel!.failures).toHaveLength(0);
    first.outbox.close();
    await laravel!.close();

    const second = await make({ failEndpoint: true }, dir);
    const t0 = Date.now();
    second.outbox.boot();
    await until(() => laravel!.failures.length === 1);
    expect(Date.now() - t0).toBeGreaterThanOrEqual(40);
    expect(laravel!.failures[0]!.body).toMatchObject({ reason: "agent_restart", spend_known: false });
  });

  it("the real report replaces the held one", async () => {
    const { outbox } = await make({ failEndpoint: true });
    outbox.hold(failEntry("agent_restart", false));
    expect(await outbox.put(failEntry("deadline", true))).toBe("delivered");
    expect(outbox.size).toBe(0);
    expect(laravel!.failures.map((f) => (f.body as { reason: string }).reason)).toEqual(["deadline"]);
  });

  it("gives up after the retention window and says so in the log", async () => {
    laravel = await new FakeLaravel({ failEndpoint: false }).listen();
    const api = new InternalApi({ baseUrl: laravel.baseUrl, serviceToken: SERVICE_TOKEN, timeoutMs: 2_000 });
    const logs = new LogCapture();
    let now = Date.now();
    const outbox = new ReportOutbox({
      dir: mkdtempSync(join(tmpdir(), "orbit-outbox-")),
      api,
      log: createLogger(logs),
      delaysMs: [10],
      now: () => now,
    });
    expect(await outbox.put(failEntry())).toBe("retrying");
    now += MAX_AGE_MS + 1;
    await until(() => outbox.size === 0);
    expect(logs.lines.join("\n")).toContain("dropped after the outbox retention");
  });

  it("drain waits for attempts in flight, but only up to its bound", async () => {
    const { outbox } = await make({ failEndpoint: false });
    void outbox.put(failEntry());
    const t0 = Date.now();
    await outbox.drain(100);
    expect(Date.now() - t0).toBeLessThan(1_000);
    outbox.close();
    expect(outbox.size).toBe(1); // left for the next boot
  });
});
