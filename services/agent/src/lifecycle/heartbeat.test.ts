import { afterEach, describe, expect, it, vi } from "vitest";
import { HEARTBEAT_INTERVAL_MS, sendHeartbeat, startHeartbeat, type HeartbeatOptions } from "./heartbeat.js";

const json = (status: number, body: unknown) =>
  new Response(JSON.stringify(body), { status, headers: { "content-type": "application/json" } });
const alive = () => json(200, { ok: true, data: { status: "running", heartbeat_at: "2026-11-02T08:00:00.000Z" }, error: null });
const options = (fetchImpl: typeof fetch, extra: Partial<HeartbeatOptions> = {}): HeartbeatOptions => ({
  internalApiUrl: "http://127.0.0.1:8000/internal/v1",
  stepId: "01a19a60-286c-72ab-983e-9f11ae128ea9",
  capabilityToken: "token",
  onStop: () => undefined,
  fetchImpl,
  ...extra,
});

afterEach(() => vi.useRealTimers());

describe("step heartbeat", () => {
  it("posts to the step's heartbeat endpoint with the capability token", async () => {
    const fetchImpl = vi.fn(async () => alive());
    expect(await sendHeartbeat(options(fetchImpl))).toEqual({ kind: "alive" });
    expect(fetchImpl).toHaveBeenCalledWith(
      "http://127.0.0.1:8000/internal/v1/steps/01a19a60-286c-72ab-983e-9f11ae128ea9/heartbeat",
      expect.objectContaining({ method: "POST", headers: expect.objectContaining({ authorization: "Bearer token" }) }),
    );
  });

  it("tells the session to stop when Laravel says the step is not running", async () => {
    const fetchImpl = vi.fn(async () =>
      json(409, { ok: false, data: null, error: { code: "step_not_running", message: "Step is interrupted; stop the session." } }),
    );
    expect(await sendHeartbeat(options(fetchImpl))).toEqual({ kind: "stop", reason: "step_not_running" });
  });

  it("stops on a rejected or foreign token, and treats an unexpected success body as an error", async () => {
    const reject = (status: number, code: string) =>
      vi.fn(async () => json(status, { ok: false, data: null, error: { code, message: "x" } }));
    expect(await sendHeartbeat(options(reject(401, "invalid_token")))).toEqual({ kind: "stop", reason: "invalid_token" });
    expect(await sendHeartbeat(options(reject(403, "scope")))).toEqual({ kind: "stop", reason: "scope" });
    const unexpected = vi.fn(async () => json(200, { ok: true, data: { status: "paused" } }));
    expect((await sendHeartbeat(options(unexpected))).kind).toBe("error");
  });

  it("never sends overlapping beats when Laravel is slow", async () => {
    vi.useFakeTimers();
    let release: () => void = () => undefined;
    const fetchImpl = vi.fn(() => new Promise<Response>((resolve) => (release = () => resolve(alive()))));
    startHeartbeat(options(fetchImpl));
    await vi.advanceTimersByTimeAsync(HEARTBEAT_INTERVAL_MS * 3);
    expect(fetchImpl).toHaveBeenCalledTimes(1);
    release();
    await vi.advanceTimersByTimeAsync(HEARTBEAT_INTERVAL_MS);
    expect(fetchImpl).toHaveBeenCalledTimes(2);
  });

  it("keeps beating through network errors", async () => {
    const fetchImpl = vi.fn(async () => {
      throw new Error("ECONNREFUSED");
    });
    expect((await sendHeartbeat(options(fetchImpl))).kind).toBe("error");
  });

  it("beats every 15 seconds and stops for good after a stop answer", async () => {
    vi.useFakeTimers();
    let calls = 0;
    const fetchImpl = vi.fn(async () =>
      ++calls < 3 ? alive() : json(409, { ok: false, data: null, error: { code: "step_not_running", message: "x" } }),
    );
    const onStop = vi.fn();
    startHeartbeat(options(fetchImpl, { onStop }));

    await vi.advanceTimersByTimeAsync(0);
    await vi.advanceTimersByTimeAsync(HEARTBEAT_INTERVAL_MS * 2);
    expect(onStop).toHaveBeenCalledWith("step_not_running");
    await vi.advanceTimersByTimeAsync(HEARTBEAT_INTERVAL_MS * 4);
    expect(fetchImpl).toHaveBeenCalledTimes(3);
  });
});
