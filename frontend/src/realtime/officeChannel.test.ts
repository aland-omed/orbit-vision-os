import { afterEach, describe, expect, it, vi } from "vitest";
import { onUnauthorized } from "../api/http";
import { authorizeChannel, ChannelAuthError, reverbConfig } from "./officeChannel";

const json = (status: number, body: unknown) => new Response(JSON.stringify(body), { status, headers: { "content-type": "application/json" } });

afterEach(() => vi.restoreAllMocks());

describe("authorizeChannel", () => {
  it("refreshes the CSRF cookie and retries once on 419", async () => {
    document.cookie = "XSRF-TOKEN=old";
    const fetchMock = vi
      .spyOn(globalThis, "fetch")
      .mockResolvedValueOnce(json(419, { message: "CSRF token mismatch." }))
      .mockResolvedValueOnce(json(200, { ok: true, data: null, error: null })) // GET /api/v1/auth/csrf
      .mockResolvedValueOnce(json(200, { auth: "key:sig" }));
    await expect(authorizeChannel("1.2", "private-office")).resolves.toEqual({ auth: "key:sig" });
    const urls = fetchMock.mock.calls.map((c) => c[0] as string);
    expect(urls).toEqual(["/broadcasting/auth", "/api/v1/auth/csrf", "/broadcasting/auth"]);
  });

  it("does not retry a second 419", async () => {
    document.cookie = "XSRF-TOKEN=old";
    vi.spyOn(globalThis, "fetch")
      .mockResolvedValueOnce(json(419, {}))
      .mockResolvedValueOnce(json(200, { ok: true, data: null, error: null }))
      .mockResolvedValueOnce(json(419, {}));
    await expect(authorizeChannel("1.2", "private-office")).rejects.toMatchObject({ status: 419 });
  });

  it("signals the unauthorized state on 401", async () => {
    document.cookie = "XSRF-TOKEN=t";
    vi.spyOn(globalThis, "fetch").mockResolvedValueOnce(json(401, { message: "Unauthenticated." }));
    const listener = vi.fn();
    const off = onUnauthorized(listener);
    await expect(authorizeChannel("1.2", "private-office")).rejects.toBeInstanceOf(ChannelAuthError);
    expect(listener).toHaveBeenCalledTimes(1);
    off();
  });

  it("refuses a 403 without signalling session loss", async () => {
    document.cookie = "XSRF-TOKEN=t";
    vi.spyOn(globalThis, "fetch").mockResolvedValueOnce(json(403, {}));
    const listener = vi.fn();
    const off = onUnauthorized(listener);
    await expect(authorizeChannel("1.2", "private-office")).rejects.toMatchObject({ status: 403 });
    expect(listener).not.toHaveBeenCalled();
    off();
  });
});

describe("reverbConfig", () => {
  it("reads only the public VITE_ values and refuses incomplete settings", () => {
    expect(reverbConfig({ VITE_REVERB_APP_KEY: "k", VITE_REVERB_HOST: "127.0.0.1", VITE_REVERB_PORT: "8080", VITE_REVERB_SCHEME: "http" })).toEqual({ key: "k", host: "127.0.0.1", port: 8080, tls: false });
    expect(reverbConfig({ VITE_REVERB_APP_KEY: "" })).toBeNull();
  });
});
