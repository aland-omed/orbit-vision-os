import type { z } from "zod";
import { envelopeSchema } from "./schemas";

/** An API failure with the envelope's error code, or a transport/contract failure. */
export class ApiError extends Error {
    readonly status: number;
    readonly code: string;
    readonly fields: Record<string, string[]> | undefined;
    readonly reasonCode: string | undefined;

    constructor(
        status: number,
        code: string,
        message: string,
        fields?: Record<string, string[]>,
        reasonCode?: string,
    ) {
        super(message);
        this.name = "ApiError";
        this.status = status;
        this.code = code;
        this.fields = fields;
        this.reasonCode = reasonCode;
    }
}

type UnauthorizedListener = () => void;
const unauthorizedListeners = new Set<UnauthorizedListener>();

/** A 401 anywhere means the session is gone; the auth provider listens and returns to login. */
export function onUnauthorized(listener: UnauthorizedListener): () => void {
    unauthorizedListeners.add(listener);
    return () => unauthorizedListeners.delete(listener);
}

/** Tells the auth provider the session is gone (also used by the Reverb channel authorizer). */
export function signalUnauthorized(): void {
    for (const listener of unauthorizedListeners) listener();
}

export function readXsrfToken(): string | null {
    for (const part of document.cookie.split(";")) {
        const [rawName, ...rest] = part.trim().split("=");
        if (rawName === "XSRF-TOKEN") return decodeURIComponent(rest.join("="));
    }
    return null;
}

let csrfPromise: Promise<void> | null = null;

/** Sets the XSRF-TOKEN cookie (GET /api/v1/auth/csrf). Concurrent callers share one request. */
export function ensureCsrf(force = false): Promise<void> {
    if (!force && readXsrfToken() !== null) return Promise.resolve();
    csrfPromise ??= fetch("/api/v1/auth/csrf", {
        credentials: "same-origin",
        headers: { accept: "application/json" },
    })
        .then(() => undefined)
        .finally(() => {
            csrfPromise = null;
        });
    return csrfPromise;
}

interface RequestOptions {
    method?: "GET" | "POST" | "PUT" | "PATCH";
    body?: unknown;
    query?: Record<string, string | number | undefined>;
    /** When false, a 401 is returned to the caller without signalling session loss. */
    signalUnauthorized?: boolean;
    signal?: AbortSignal;
    /** A caller-owned key for a write the caller may repeat (a resubmitted form); one per call otherwise. */
    idempotencyKey?: string;
}

function buildUrl(path: string, query: RequestOptions["query"]): string {
    const url = new URL(`/api/v1${path}`, window.location.origin);
    for (const [key, value] of Object.entries(query ?? {})) {
        if (value !== undefined) url.searchParams.set(key, String(value));
    }
    return url.pathname + url.search;
}

async function send(path: string, options: RequestOptions, idempotencyKey: string): Promise<Response> {
    const method = options.method ?? "GET";
    const headers: Record<string, string> = { accept: "application/json" };
    if (method !== "GET") {
        await ensureCsrf();
        if (!(options.body instanceof FormData)) headers["content-type"] = "application/json";
        const token = readXsrfToken();
        if (token !== null) headers["x-xsrf-token"] = token;
        headers["idempotency-key"] = idempotencyKey;
    }
    const init: RequestInit = { method, headers, credentials: "same-origin" };
    if (options.body !== undefined) init.body = options.body instanceof FormData ? options.body : JSON.stringify(options.body);
    if (options.signal) init.signal = options.signal;
    return fetch(buildUrl(path, options.query), init);
}

/**
 * Calls /api/v1, unwraps the `{ok, data, error}` envelope and validates `data` with `schema`.
 * A 419 refreshes the CSRF cookie and retries once.
 */
export async function api<S extends z.ZodType>(
    path: string,
    schema: S,
    options: RequestOptions = {},
): Promise<z.infer<S>> {
    // One key per logical request: the 419 retry repeats the same write, so it reuses it.
    const idempotencyKey = options.idempotencyKey ?? crypto.randomUUID();
    let res: Response;
    try {
        res = await send(path, options, idempotencyKey);
        if (res.status === 419) {
            await ensureCsrf(true);
            res = await send(path, options, idempotencyKey);
        }
    } catch (err) {
        if (err instanceof DOMException && err.name === "AbortError") throw err;
        throw new ApiError(
            0,
            "network",
            "The Orbit server could not be reached.",
        );
    }

    let json: unknown;
    try {
        json = await res.json();
    } catch {
        throw new ApiError(
            res.status,
            "bad_response",
            `The server answered ${res.status} without a JSON envelope.`,
        );
    }
    const envelope = envelopeSchema.safeParse(json);
    if (!envelope.success) {
        throw new ApiError(
            res.status,
            "bad_response",
            "The server response did not match the API envelope.",
        );
    }
    const { ok, data, error } = envelope.data;
    if (!ok || !res.ok) {
        if (res.status === 401 && options.signalUnauthorized !== false) {
            signalUnauthorized();
        }
        throw new ApiError(
            res.status,
            error?.code ?? "http_error",
            error?.message ?? `Request failed (${res.status}).`,
            error?.fields,
            error?.reason_code,
        );
    }
    const parsed = schema.safeParse(data);
    if (!parsed.success) {
        throw new ApiError(
            res.status,
            "contract_mismatch",
            `Unexpected response shape from ${path}.`,
        );
    }
    return parsed.data;
}
