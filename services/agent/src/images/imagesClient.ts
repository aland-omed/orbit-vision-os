import { z } from "zod";
import type { ImageModel, Quality } from "./cost.js";

// The OpenAI Images API behind an interface (ADR 0003). Only documented parameters are sent
// (developers.openai.com/api/docs/guides/image-generation and the API reference, fetched 2026-11-03):
//   POST /v1/images/generations  JSON: model, prompt, n, size, quality, background, output_format, moderation
//   POST /v1/images/edits        multipart: model, prompt, n, size, quality, background, output_format, moderation,
//                                image[] (one or more), mask
// A paid call is never retried by this client: a retry could bill twice.

export type ImageBackground = "transparent" | "opaque" | "auto";

export type ImageCall = {
  model: ImageModel;
  prompt: string;
  size: string;
  quality: Quality;
  background: ImageBackground;
  n: number;
};
export type InputImage = { bytes: Buffer; mime: string; name: string };
export type EditCall = ImageCall & { images: InputImage[]; mask?: InputImage };

export type ProviderUsage = { input_tokens: number; output_tokens: number; input_text_tokens?: number; input_image_tokens?: number };

export type ImageFailureCode =
  "moderation_blocked" | "rate_limited" | "auth_failed" | "invalid_request" | "provider_error" | "timeout" | "bad_response";

export type ImageResult =
  | {
      ok: true;
      images: Buffer[];
      /** Absent when the provider sent no usage; the caller then records its own upper-bound estimate. */
      usage: ProviderUsage | null;
    }
  | {
      ok: false;
      code: ImageFailureCode;
      message: string;
      /** Provider detail that is safe to show the model: `moderation_stage`, coarse `categories`. */
      details?: Record<string, unknown>;
    };

export type ImagesStatus = { configured: true } | { configured: false; reason: "no_openai_key" | "billing_disabled" };

export interface ImagesClient {
  readonly status: ImagesStatus;
  generate(call: ImageCall, signal?: AbortSignal): Promise<ImageResult>;
  edit(call: EditCall, signal?: AbortSignal): Promise<ImageResult>;
}

/** Labelled test mode: no key or billing not enabled. It cannot produce an image. */
export class NotConfiguredImagesClient implements ImagesClient {
  readonly status: ImagesStatus;
  constructor(reason: "no_openai_key" | "billing_disabled") {
    this.status = { configured: false, reason };
  }
  private refuse(): Promise<ImageResult> {
    return Promise.resolve({ ok: false, code: "auth_failed", message: "Image generation is not configured (test mode)." });
  }
  generate(): Promise<ImageResult> {
    return this.refuse();
  }
  edit(): Promise<ImageResult> {
    return this.refuse();
  }
}

/** `OPENAI_API_KEY` and `ORBIT_BILLABLE_OPENAI_ENABLED` must both be set; otherwise a NotConfigured client. */
export function imagesClientFromEnv(
  env: {
    OPENAI_API_KEY?: string | undefined;
    ORBIT_BILLABLE_OPENAI_ENABLED: boolean;
    ORBIT_EXECUTION_MODE: string;
  },
  options: Omit<OpenAiImagesOptions, "apiKey"> = {},
): ImagesClient {
  if (!env.ORBIT_BILLABLE_OPENAI_ENABLED || env.ORBIT_EXECUTION_MODE !== "api") return new NotConfiguredImagesClient("billing_disabled");
  if (!env.OPENAI_API_KEY) return new NotConfiguredImagesClient("no_openai_key");
  return new OpenAiImagesClient({ apiKey: env.OPENAI_API_KEY, ...options });
}

const UsageSchema = z.object({
  input_tokens: z.number().int().nonnegative(),
  output_tokens: z.number().int().nonnegative(),
  input_tokens_details: z.object({ text_tokens: z.number().int().nonnegative(), image_tokens: z.number().int().nonnegative() }).optional(),
});
const ImagesResponse = z.object({
  data: z.array(z.object({ b64_json: z.string().min(1) })).min(1),
  usage: UsageSchema.optional(),
});
const ErrorBody = z.object({
  error: z.object({
    message: z.string().optional(),
    code: z.string().nullable().optional(),
    type: z.string().nullable().optional(),
    moderation_details: z
      .object({ moderation_stage: z.string().optional(), categories: z.array(z.string()).optional() })
      .partial()
      .optional(),
  }),
});

export type OpenAiImagesOptions = {
  apiKey: string;
  baseUrl?: string;
  fetchImpl?: typeof fetch;
  timeoutMs?: number;
};

export class OpenAiImagesClient implements ImagesClient {
  readonly status: ImagesStatus = { configured: true };
  private readonly baseUrl: string;
  private readonly fetchImpl: typeof fetch;
  private readonly timeoutMs: number;

  constructor(private readonly o: OpenAiImagesOptions) {
    this.baseUrl = (o.baseUrl ?? "https://api.openai.com/v1").replace(/\/$/, "");
    this.fetchImpl = o.fetchImpl ?? fetch;
    this.timeoutMs = o.timeoutMs ?? 240_000;
  }

  generate(call: ImageCall, signal?: AbortSignal): Promise<ImageResult> {
    return this.send(
      "/images/generations",
      { "content-type": "application/json" },
      JSON.stringify({
        model: call.model,
        prompt: call.prompt,
        n: call.n,
        size: call.size,
        quality: call.quality,
        background: call.background,
        output_format: "png",
        moderation: "auto",
      }),
      call.n,
      signal,
    );
  }

  edit(call: EditCall, signal?: AbortSignal): Promise<ImageResult> {
    const form = new FormData();
    form.set("model", call.model);
    form.set("prompt", call.prompt);
    form.set("n", String(call.n));
    form.set("size", call.size);
    form.set("quality", call.quality);
    form.set("background", call.background);
    form.set("output_format", "png");
    form.set("moderation", "auto");
    for (const img of call.images) form.append("image[]", new Blob([new Uint8Array(img.bytes)], { type: img.mime }), img.name);
    if (call.mask) form.set("mask", new Blob([new Uint8Array(call.mask.bytes)], { type: call.mask.mime }), call.mask.name);
    return this.send("/images/edits", {}, form, call.n, signal);
  }

  private async send(
    path: string,
    headers: Record<string, string>,
    body: string | FormData,
    n: number,
    signal?: AbortSignal,
  ): Promise<ImageResult> {
    const timeout = AbortSignal.timeout(this.timeoutMs);
    let res: Response;
    try {
      res = await this.fetchImpl(`${this.baseUrl}${path}`, {
        method: "POST",
        headers: { authorization: `Bearer ${this.o.apiKey}`, ...headers },
        body,
        signal: signal ? AbortSignal.any([signal, timeout]) : timeout,
      });
    } catch (e) {
      const t = e instanceof Error && (e.name === "TimeoutError" || e.name === "AbortError");
      return {
        ok: false,
        code: t ? "timeout" : "provider_error",
        message: t ? "The Images API did not answer in time." : "The Images API could not be reached.",
      };
    }
    const json: unknown = await res.json().catch(() => null);
    if (!res.ok) return failure(res.status, json);
    const parsed = ImagesResponse.safeParse(json);
    if (!parsed.success || parsed.data.data.length !== n)
      return { ok: false, code: "bad_response", message: "The Images API answered 200 with an unexpected body." };
    const u = parsed.data.usage;
    return {
      ok: true,
      images: parsed.data.data.map((d) => Buffer.from(d.b64_json, "base64")),
      usage: u
        ? {
            input_tokens: u.input_tokens,
            output_tokens: u.output_tokens,
            ...(u.input_tokens_details
              ? { input_text_tokens: u.input_tokens_details.text_tokens, input_image_tokens: u.input_tokens_details.image_tokens }
              : {}),
          }
        : null,
    };
  }
}

function failure(status: number, json: unknown): ImageResult {
  const e = ErrorBody.safeParse(json);
  const code = e.success ? (e.data.error.code ?? "") : "";
  const message = e.success ? (e.data.error.message ?? "") : "";
  if (code === "moderation_blocked") {
    const d = e.success ? e.data.error.moderation_details : undefined;
    return {
      ok: false,
      code: "moderation_blocked",
      message: "The Images API blocked this request for safety. Do not retry it unchanged: change the prompt or the input images.",
      details: {
        ...(d?.moderation_stage ? { moderation_stage: d.moderation_stage } : {}),
        ...(d?.categories ? { categories: d.categories } : {}),
      },
    };
  }
  if (status === 429) return { ok: false, code: "rate_limited", message: "The Images API rate limit or quota was reached." };
  if (status === 401 || status === 403)
    return {
      ok: false,
      code: "auth_failed",
      message: "The Images API refused the key (check OPENAI_API_KEY and organization verification for image models).",
    };
  if (status >= 500) return { ok: false, code: "provider_error", message: `The Images API failed (${status}).` };
  // The provider's own message names the rejected parameter; it never contains our key.
  return {
    ok: false,
    code: "invalid_request",
    message: `The Images API rejected the request (${status})${message ? `: ${message.slice(0, 300)}` : "."}`,
  };
}
