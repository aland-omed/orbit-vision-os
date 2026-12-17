import { z } from "zod";
import { api } from "./http";

// Research tasks (p7.radar, docs/API-CONTRACTS.md "Phase 7"): stored rows only, agency-wide.

const taskSchema = z.object({
    id: z.string(),
    sector: z.string(),
    title: z.string(),
    instructions: z.string(),
    assignee_user_id: z.string().nullable(),
    due_at: z.string(),
    status: z.enum(["open", "captured", "closed"]),
    iso_week: z.string().nullable(),
});
export type ResearchTask = z.infer<typeof taskSchema>;

export const fetchResearchTasks = () =>
    api("/research-tasks", z.object({ tasks: z.array(taskSchema) })).then(
        (r) => r.tasks,
    );
