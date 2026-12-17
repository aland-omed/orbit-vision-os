import { z } from "zod";
import { api } from "./http";

// Codex Template Studio tasks (p3.codex_studio, docs/API-CONTRACTS.md E.2). Every value comes from persisted rows.

export const TASK_STATUSES = ["queued", "running", "succeeded", "needs_review", "failed", "merged", "rejected"] as const;
export const taskStatus = z.enum(TASK_STATUSES);
export type TaskStatus = z.infer<typeof taskStatus>;

const usage = z
    .object({
        input_tokens: z.number().int(),
        cached_input_tokens: z.number().int(),
        cache_write_input_tokens: z.number().int(),
        output_tokens: z.number().int(),
        reasoning_output_tokens: z.number().int(),
    })
    .nullable();

export const taskSummarySchema = z.object({
    id: z.string(),
    kind: z.enum(["build", "repair", "variant", "lint"]),
    status: taskStatus,
    template_key: z.string(),
    template_kind: z.string(),
    client_id: z.string().nullable(),
    template_id: z.string().nullable(),
    base_commit: z.string(),
    head_commit: z.string().nullable(),
    branch: z.string(),
    review_reason: z.enum(["golden_review", "fixtures_failing", "risks_reported", "output_mismatch"]).nullable(),
    failure_code: z.string().nullable(),
    failure_detail: z.string().nullable(),
    test_mode: z.boolean(),
    files_changed: z.array(z.string()),
    model: z.string().nullable(),
    usage,
    accounting_status: z.enum(["not_incurred", "unknown", "estimated"]),
    usd_estimate: z.string().nullable(),
    before_status: z.string().nullable(),
    after_status: z.string().nullable(),
    merged_version_id: z.string().nullable(),
    created_at: z.string(),
    started_at: z.string().nullable(),
    finished_at: z.string().nullable(),
});
export type TaskSummary = z.infer<typeof taskSummarySchema>;

export const workerSchema = z.object({
    state: z.enum(["live", "test_mode", "unreachable"]),
    reason: z.string().nullable(),
    model: z.string().nullable(),
});
export type WorkerState = z.infer<typeof workerSchema>;

export const taskListSchema = z.object({ tasks: z.array(taskSummarySchema), worker: workerSchema });
export type TaskList = z.infer<typeof taskListSchema>;

const result = z.object({
    locale: z.string(),
    size: z.string(),
    status: z.enum(["pass", "fail"]),
    failures: z.array(z.string()),
    warnings: z.array(z.string()),
    golden_status: z.enum(["pass", "fail", "missing"]),
    image: z.boolean(),
});
const side = z
    .object({
        commit: z.string().nullable(),
        status: z.string(),
        passed: z.number().int(),
        total: z.number().int(),
        error: z.string().nullable(),
        results: z.array(result),
    })
    .nullable();
export type FixtureSide = NonNullable<z.infer<typeof side>>;

export const taskDetailSchema = z.object({
    task: taskSummarySchema.extend({
        spec: z.record(z.string(), z.unknown()),
        diff: z.string().nullable(),
        diff_truncated: z.boolean(),
        output: z
            .object({
                template_version_notes: z.string(),
                risks: z.array(z.string()),
                files_changed: z.array(z.string()),
            })
            .passthrough()
            .nullable(),
        before: side,
        after: side,
        events: z.array(z.object({ seq: z.number().int(), type: z.string(), summary: z.string(), occurred_at: z.string() })),
    }),
});
export type TaskDetail = z.infer<typeof taskDetailSchema>["task"];

export const fetchTasks = () => api("/template-tasks", taskListSchema);
export const fetchTask = (id: string) => api(`/template-tasks/${encodeURIComponent(id)}`, taskDetailSchema);
export const mergeTask = (id: string, acceptGoldens: boolean, idempotencyKey: string) =>
    api(`/template-tasks/${encodeURIComponent(id)}/merge`, z.object({ task: taskSummarySchema }), {
        method: "POST",
        body: { accept_goldens: acceptGoldens },
        idempotencyKey,
    });
export const rejectTask = (id: string, reason: string, idempotencyKey: string) =>
    api(`/template-tasks/${encodeURIComponent(id)}/reject`, z.object({ task: taskSummarySchema }), {
        method: "POST",
        body: reason === "" ? {} : { reason },
        idempotencyKey,
    });
export const taskImageUrl = (id: string, sideName: "before" | "after", locale: string, size: string) =>
    `/api/v1/template-tasks/${encodeURIComponent(id)}/fixtures/${sideName}/${encodeURIComponent(locale)}/${encodeURIComponent(size)}/image`;
