import { z } from "zod";
import { api } from "./http";

// Production calendar (p4.calendar, docs/API-CONTRACTS.md "Phase 4 calendar"). Stored rows only.

export const STAGES = ["shoot", "edit", "publish"] as const;
export type Stage = (typeof STAGES)[number];

const date = z.string().regex(/^\d{4}-\d{2}-\d{2}$/);

export const workItemSchema = z.object({
    id: z.string(),
    kind: z.string(),
    stage: z.enum(STAGES),
    title: z.string(),
    status: z.enum(["unscheduled", "scheduled", "in_progress", "done", "cancelled"]),
    scheduled_on: date.nullable(),
    deliverable_id: z.string().nullable(),
    period_start: date.nullable(),
    depends_on: z.array(z.string()),
    notes: z.string().nullable(),
});
export type WorkItem = z.infer<typeof workItemSchema>;

const remainingSchema = z.object({
    contract_id: z.string(),
    deliverable_id: z.string(),
    kind: z.string(),
    period_start: date,
    period_end: date,
    owed: z.number().int(),
    carried_out: z.number().int(),
    scheduled: z.number().int(),
    delivered: z.number().int(),
    left_to_schedule: z.number().int(),
});
export type Remaining = z.infer<typeof remainingSchema>;

const occasionSchema = z.object({
    name: z.string(),
    tier: z.string(),
    date: date.optional(),
    requires_announcement: z.boolean(),
    source_url: z.string(),
    checked_at: z.string(),
});
export type CalendarOccasion = z.infer<typeof occasionSchema>;

export const calendarSchema = z.object({
    from: date,
    to: date,
    items: z.array(workItemSchema),
    remaining: z.array(remainingSchema),
    occasions: z.array(occasionSchema),
    occasions_undated: z.array(occasionSchema),
    occasions_note: z.string().nullable(),
});
export type CalendarData = z.infer<typeof calendarSchema>;

export const fetchCalendar = (clientId: string, from: string, to: string) =>
    api(`/clients/${clientId}/calendar`, calendarSchema, { query: { from, to } });

const movedSchema = z.object({ item: z.object({ id: z.string(), scheduled_on: date.nullable(), status: z.string() }).passthrough() });

/** Schedules, reschedules (a date) or unschedules (null). A refusal arrives as an ApiError whose message is localized by the server. */
export const rescheduleItem = (clientId: string, itemId: string, scheduledOn: string | null, locale: string, idempotencyKey?: string) =>
    api(`/clients/${clientId}/work-items/${itemId}/schedule`, movedSchema, {
        method: "POST",
        body: { scheduled_on: scheduledOn },
        query: { locale },
        ...(idempotencyKey ? { idempotencyKey } : {}),
    });
