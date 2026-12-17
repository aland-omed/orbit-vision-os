import { afterEach, describe, expect, it, vi } from "vitest";
import { z } from "zod";
import { api, ApiError, onUnauthorized } from "./http";

function respond(status: number, body: unknown) {
  return vi.spyOn(globalThis, "fetch").mockResolvedValue(new Response(JSON.stringify(body), { status, headers: { "content-type": "application/json" } }));
}

afterEach(() => vi.restoreAllMocks());

describe("api()", () => {
  it("unwraps the envelope and validates data", async () => {
    respond(200, { ok: true, data: { n: 1 }, error: null });
    await expect(api("/x", z.object({ n: z.number() }))).resolves.toEqual({ n: 1 });
  });

  it("surfaces the API error code and message", async () => {
    respond(422, { ok: false, data: null, error: { code: "invalid_credentials", message: "Email or password is incorrect." } });
    const err = await api("/auth/login", z.null(), { signalUnauthorized: false }).catch((e: unknown) => e);
    expect(err).toBeInstanceOf(ApiError);
    expect((err as ApiError).code).toBe("invalid_credentials");
    expect((err as ApiError).status).toBe(422);
  });

  it("signals session loss on any 401", async () => {
    respond(401, { ok: false, data: null, error: { code: "unauthenticated", message: "Sign in required." } });
    const listener = vi.fn();
    const off = onUnauthorized(listener);
    await expect(api("/office/snapshot", z.unknown())).rejects.toBeInstanceOf(ApiError);
    expect(listener).toHaveBeenCalledTimes(1);
    off();
  });

  it("rejects data that does not match the contract", async () => {
    respond(200, { ok: true, data: { n: "one" }, error: null });
    await expect(api("/x", z.object({ n: z.number() }))).rejects.toMatchObject({ code: "contract_mismatch" });
  });

  it("sends the XSRF token and an idempotency key on writes", async () => {
    document.cookie = "XSRF-TOKEN=abc%3D";
    const spy = respond(200, { ok: true, data: { ai_paused: true }, error: null });
    await api("/system/pause", z.object({ ai_paused: z.boolean() }), { method: "POST" });
    const headers = spy.mock.calls[0]?.[1]?.headers as Record<string, string>;
    expect(headers["x-xsrf-token"]).toBe("abc=");
    expect(headers["idempotency-key"]).toMatch(/^[0-9a-f-]{36}$/);
  });
});

describe("api() idempotency", () => {
  it("reuses the same idempotency key for the 419 retry of a write", async () => {
    document.cookie = "XSRF-TOKEN=t";
    const spy = vi
      .spyOn(globalThis, "fetch")
      .mockResolvedValueOnce(new Response(JSON.stringify({ ok: false, data: null, error: { code: "csrf_mismatch", message: "x" } }), { status: 419 }))
      .mockResolvedValueOnce(new Response(JSON.stringify({ ok: true, data: null, error: null }), { status: 200 }))
      .mockResolvedValueOnce(new Response(JSON.stringify({ ok: true, data: { ai_paused: true }, error: null }), { status: 200 }));
    await api("/system/pause", z.object({ ai_paused: z.boolean() }), { method: "POST" });
    const writes = spy.mock.calls.filter((c) => c[1]?.method === "POST");
    expect(writes).toHaveLength(2);
    const keys = writes.map((c) => ((c[1] as RequestInit).headers as Record<string, string>)["idempotency-key"]);
    expect(keys[0]).toBeDefined();
    expect(keys[1]).toBe(keys[0]);
  });
});

it("sends multipart uploads with CSRF and lets the browser set the boundary", async () => {
  document.cookie = "XSRF-TOKEN=upload-token";
  const spy = respond(201, { ok: true, data: null, error: null });
  const body = new FormData();
  body.set("image", new File(["image bytes"], "output.png", { type: "image/png" }));
  await api("/creative", z.null(), { method: "POST", body, idempotencyKey: "upload-key-1" });
  const request = spy.mock.calls[0]?.[1];
  const headers = request?.headers as Record<string, string>;
  expect(request?.body).toBe(body);
  expect(headers["content-type"]).toBeUndefined();
  expect(headers["x-xsrf-token"]).toBe("upload-token");
  expect(headers["idempotency-key"]).toBe("upload-key-1");
});
