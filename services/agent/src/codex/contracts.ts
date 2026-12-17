import { z } from "zod";

// The Codex worker contract (docs/API-CONTRACTS.md sections E and E.1). Shared fixture:
// contracts/fixtures/codex_task.json, read by the PHP side too.

export const Uuid = z
  .string()
  .regex(/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i)
  .transform((v) => v.toLowerCase());
export const TemplateKey = z.string().regex(/^[a-z0-9_]{3,64}$/);
export const KINDS = ["build", "repair", "variant", "lint"] as const;
export const LOCALES = ["ckb", "ar", "en"] as const;

const Text = (max: number) => z.string().max(max);

/**
 * The brand kit as Codex may see it (approved brand_kits row fields). No client name, no facts,
 * no assets: docs/PRINCIPLES.md section 8. Strict, so a field added on the PHP side is refused here first.
 */
export const BrandKitSchema = z.strictObject({
  colors: z.record(z.string().max(64), z.unknown()),
  typography: z.record(z.string().max(64), z.unknown()),
  tone: Text(2000),
  languages: z.array(z.enum(LOCALES)).max(3),
  restrictions: z.array(z.unknown()).max(40),
  disclaimers: z.array(z.unknown()).max(40),
});

export const FindingSchema = z.strictObject({
  summary: Text(500),
  detail: Text(2000).optional(),
  locale: z.enum(LOCALES).optional(),
  size: z
    .string()
    .regex(/^[0-9]{2,4}x[0-9]{2,4}$/)
    .optional(),
  severity: z.enum(["low", "medium", "high"]).optional(),
});

export const SpecSchema = z.strictObject({
  template_key: TemplateKey,
  template_kind: z.enum(["feed_post", "carousel_cover", "carousel_slide", "story", "reel_cover"]),
  languages: z.array(z.enum(LOCALES)).min(1).max(3),
  sizes: z
    .array(z.tuple([z.number().int().min(64).max(4096), z.number().int().min(64).max(4096)]))
    .min(1)
    .max(6),
  brand_kit: BrandKitSchema.nullable(),
  instruction: Text(1500).optional(),
  source_key: TemplateKey.optional(),
  finding: FindingSchema.optional(),
  fixture_params: z.record(z.string().max(64), z.unknown()).optional(),
});
export type CodexSpec = z.infer<typeof SpecSchema>;

export const CodexTaskRequestSchema = z
  .strictObject({
    task_id: Uuid,
    kind: z.enum(KINDS),
    template_key: TemplateKey,
    base_commit: z.string().regex(/^[0-9a-f]{40}$/),
    workdir: z.string().regex(/^\.worktrees\/[0-9a-f-]{36}$/),
    spec: SpecSchema,
    screenshot_path: z.string().min(1).max(1024).optional(),
  })
  .refine((v) => v.spec.template_key === v.template_key, { message: "spec.template_key must equal template_key" })
  .refine((v) => v.workdir === `.worktrees/${v.task_id}`, { message: "workdir must be .worktrees/<task_id>" })
  .refine((v) => v.kind !== "repair" || v.spec.finding !== undefined, {
    // The screenshot is optional since p8.security M6: Laravel sends the composed client graphic only when the owner allowed it.
    message: "repair needs a finding",
  })
  .refine((v) => v.kind !== "variant" || v.spec.source_key !== undefined, { message: "variant needs spec.source_key" });
export type CodexTaskRequest = z.infer<typeof CodexTaskRequestSchema>;

// docs/API-CONTRACTS.md section E, made strict for structured output (every property required).
export const CODEX_OUTPUT_SCHEMA = {
  type: "object",
  properties: {
    files_changed: { type: "array", items: { type: "string" } },
    template_version_notes: { type: "string" },
    fixture_results: {
      type: "array",
      items: {
        type: "object",
        properties: {
          size: { type: "string" },
          locale: { type: "string" },
          status: { type: "string", enum: ["pass", "fail"] },
          detail: { type: "string" },
        },
        required: ["size", "locale", "status", "detail"],
        additionalProperties: false,
      },
    },
    risks: { type: "array", items: { type: "string" } },
  },
  required: ["files_changed", "template_version_notes", "fixture_results", "risks"],
  additionalProperties: false,
} as const;

export const CodexOutputSchema = z.strictObject({
  files_changed: z.array(z.string().max(300)).max(100),
  template_version_notes: z.string().max(4000),
  fixture_results: z
    .array(
      z.strictObject({
        size: z.string().max(20),
        locale: z.string().max(8),
        status: z.enum(["pass", "fail"]),
        detail: z.string().max(1000),
      }),
    )
    .max(60),
  risks: z.array(z.string().max(1000)).max(40),
});
export type CodexOutput = z.infer<typeof CodexOutputSchema>;

export const UsageSchema = z.strictObject({
  input_tokens: z.number().int().min(0),
  cached_input_tokens: z.number().int().min(0),
  cache_write_input_tokens: z.number().int().min(0),
  output_tokens: z.number().int().min(0),
  reasoning_output_tokens: z.number().int().min(0),
});
export type CodexUsage = z.infer<typeof UsageSchema>;

export type WorkerEvent = {
  type: "codex.task.started" | "codex.file.changed" | "codex.task.completed" | "codex.task.failed";
  summary: string;
  payload: Record<string, unknown>;
};

export type CodexTaskResult = {
  task_id: string;
  status: "completed" | "output_invalid" | "failed";
  thread_id: string | null;
  model: string;
  usage: CodexUsage | null;
  output: CodexOutput | null;
  error: string | null;
  files_touched: string[];
  events: WorkerEvent[];
};

export function parseIdempotencyKey(header: string | undefined): string | null {
  const m = /^codex:([0-9a-f-]{36})$/i.exec(header ?? "");
  return m?.[1] && Uuid.safeParse(m[1]).success ? m[1].toLowerCase() : null;
}
