import { z } from "zod";
import { PolicyStateSchema } from "../contracts/policyState.js";
import type { StepComplete } from "../contracts/stepComplete.js";
import type { StepFail } from "../contracts/stepFail.js";

// Client for Laravel's `/internal/v1` (docs/API-CONTRACTS.md section B). Every response uses the
// `{ok, data, error: {code, message}}` envelope. Tokens travel in headers only and are never
// returned in errors or logged.

const Envelope = z.union([
  z.object({ ok: z.literal(true), data: z.unknown() }),
  z.object({
    ok: z.literal(false),
    error: z.object({ code: z.string(), message: z.string() }),
  }),
]);

export type ApiResult<T = unknown> = { ok: true; status: number; data: T } | { ok: false; status: number; code: string; message: string };

export const DEFAULT_TIMEOUT_MS = 15_000;

export type InternalApiOptions = {
  baseUrl: string;
  serviceToken: string;
  fetchImpl?: typeof fetch;
  timeoutMs?: number;
};

export class InternalApi {
  private readonly fetchImpl: typeof fetch;

  constructor(private readonly o: InternalApiOptions) {
    this.fetchImpl = o.fetchImpl ?? fetch;
  }

  /** A tool call or read under the step's capability token (`Authorization: Bearer <jwt>`). */
  async call(method: "GET" | "POST", path: string, capabilityToken: string, body?: unknown, idempotencyKey?: string): Promise<ApiResult> {
    const headers: Record<string, string> = {
      authorization: `Bearer ${capabilityToken}`,
      accept: "application/json",
    };
    if (body !== undefined) headers["content-type"] = "application/json";
    if (idempotencyKey) headers["idempotency-key"] = idempotencyKey;
    return this.send(method, path, headers, body);
  }

  /**
   * The bytes behind a signed URL from `POST /images/authorize` (`GET /internal/v1/images/references/{asset}`),
   * with the step's token. The URL is resolved against Laravel's own base URL and refused when it points
   * anywhere else, so a reply can never make the service fetch an outside address.
   */
  async fetchSigned(
    url: string,
    capabilityToken: string,
  ): Promise<{ ok: true; bytes: Buffer; sha256: string | null } | { ok: false; code: string }> {
    const base = new URL(this.o.baseUrl);
    let target: URL;
    try {
      target = new URL(url, base);
    } catch {
      return { ok: false, code: "bad_url" };
    }
    if (target.origin !== base.origin || !target.pathname.startsWith("/internal/v1/images/references/"))
      return { ok: false, code: "foreign_url" };
    try {
      const res = await this.fetchImpl(target, {
        headers: { authorization: `Bearer ${capabilityToken}`, accept: "image/*" },
        signal: AbortSignal.timeout(this.o.timeoutMs ?? DEFAULT_TIMEOUT_MS),
        redirect: "error",
      });
      if (!res.ok) return { ok: false, code: `http_${res.status}` };
      return { ok: true, bytes: Buffer.from(await res.arrayBuffer()), sha256: res.headers.get("x-content-sha256") };
    } catch {
      return { ok: false, code: "unreachable" };
    }
  }

  /**
   * `POST /steps/{id}/complete`: the service token **and** the step's JWT in `X-Capability-Token`
   * (docs/API-CONTRACTS.md section B).
   */
  async complete(stepId: string, capabilityToken: string, payload: StepComplete): Promise<ApiResult> {
    return this.send(
      "POST",
      `/steps/${stepId}/complete`,
      this.lifecycleHeaders(capabilityToken, `step:${stepId}:complete:${payload.session_id}`),
      payload,
    );
  }

  /** `POST /steps/{id}/fail` (specified in docs/API-CONTRACTS.md section C; built by Laravel). */
  async fail(stepId: string, capabilityToken: string, payload: StepFail): Promise<ApiResult> {
    return this.send(
      "POST",
      `/steps/${stepId}/fail`,
      this.lifecycleHeaders(capabilityToken, `step:${stepId}:fail:${payload.session_id}`),
      payload,
    );
  }

  /** Laravel's own `/internal/v1/health` (service token). */
  async health(): Promise<boolean> {
    const r = await this.send(
      "GET",
      "/health",
      {
        authorization: `Bearer ${this.o.serviceToken}`,
        accept: "application/json",
      },
      undefined,
      3_000,
    );
    return r.ok;
  }

  /**
   * Readiness probe of `GET /policy/state` with the service token (agency-level state, docs/API-
   * CONTRACTS.md C.1). True only for an answer that matches the policy_state contract.
   */
  async policyStateReady(): Promise<boolean> {
    const r = await this.send(
      "GET",
      "/policy/state",
      { authorization: `Bearer ${this.o.serviceToken}`, accept: "application/json" },
      undefined,
      3_000,
    );
    return r.ok && PolicyStateSchema.safeParse(r.data).success;
  }

  /**
   * The agency-level policy state with the service token (docs/API-CONTRACTS.md C.1), for Director
   * turns: a turn token is refused (409 `turn_not_running`) until Laravel has marked its turn
   * running, and for a `*` token the answer is the same agency-level state.
   */
  async agencyPolicyState(): Promise<ApiResult> {
    return this.send(
      "GET",
      "/policy/state",
      { authorization: `Bearer ${this.o.serviceToken}`, accept: "application/json" },
      undefined,
      3_000,
    );
  }

  private lifecycleHeaders(capabilityToken: string, idempotencyKey: string): Record<string, string> {
    return {
      authorization: `Bearer ${this.o.serviceToken}`,
      "x-capability-token": capabilityToken,
      "idempotency-key": idempotencyKey,
      accept: "application/json",
      "content-type": "application/json",
    };
  }

  private async send(method: string, path: string, headers: Record<string, string>, body: unknown, timeoutMs?: number): Promise<ApiResult> {
    let res: Response;
    try {
      res = await this.fetchImpl(`${this.o.baseUrl.replace(/\/$/, "")}${path}`, {
        method,
        headers,
        ...(body === undefined ? {} : { body: JSON.stringify(body) }),
        signal: AbortSignal.timeout(timeoutMs ?? this.o.timeoutMs ?? DEFAULT_TIMEOUT_MS),
      });
    } catch (e) {
      const timeout = e instanceof Error && (e.name === "TimeoutError" || e.name === "AbortError");
      return {
        ok: false,
        status: 0,
        code: timeout ? "timeout" : "unreachable",
        message: timeout ? "Laravel did not answer in time." : "Laravel is unreachable.",
      };
    }
    const json: unknown = await res.json().catch(() => null);
    const env = Envelope.safeParse(json);
    if (!env.success)
      return {
        ok: false,
        status: res.status,
        code: `http_${res.status}`,
        message: "Laravel answered outside the envelope.",
      };
    if (env.data.ok && res.ok) return { ok: true, status: res.status, data: env.data.data };
    if (!env.data.ok)
      return {
        ok: false,
        status: res.status,
        code: env.data.error.code,
        message: env.data.error.message,
      };
    return {
      ok: false,
      status: res.status,
      code: `http_${res.status}`,
      message: "Laravel answered ok with an error status.",
    };
  }
}
