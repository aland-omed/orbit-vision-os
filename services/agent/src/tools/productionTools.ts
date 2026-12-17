import { randomUUID } from "node:crypto";
import { z } from "zod";
import { Uuid } from "../contracts/stepStart.js";
import { canonicalJson } from "./directorTools.js";
import { defineTool, fromApi, type ToolContext, type ToolSpec } from "./registry.js";

// p4.producer tools (docs/TOOL-PERMISSIONS.md, docs/API-CONTRACTS.md "Phase 4 production"). The Producer asks Laravel to
// book a shoot or an edit and to read capacity. Laravel enforces the rules (role of the person, one live assignment per
// work item, the shoot before the edit, capacity); a refusal for lack of capacity blocks the step, it is never retried
// around. The client is the token's, so the model supplies none.

const Day = z.string().regex(/^\d{4}-\d{2}-\d{2}$/, "dates look like 2026-11-12");

export const productionAssign = defineTool({
  name: "production_assign",
  description:
    "Book one shoot or one edit work item of this client to a videographer (shoot, in shoot_days) or an editor (edit, in edit_hours) on a date. " +
    "The platform checks the person's availability and existing bookings; if the booking does not fit, nothing is assigned and your step is blocked for a person to resolve. " +
    "Give the production_brief artifact you wrote as brief_artifact_id, and for an edit the shoot assignment it follows as source_assignment_id. Use capacity_read first.",
  scope: "production:write",
  shape: {
    work_item_id: Uuid.describe("a shoot or edit work item of this client"),
    assignee_user_id: Uuid.describe("a user from capacity_read: a videographer for a shoot, an editor for an edit"),
    shoot_days: z.number().min(0.5).max(10).optional().describe("shoots only, in days of 8 hours"),
    edit_hours: z.number().min(0.5).max(80).optional().describe("edits only, in hours"),
    scheduled_on: Day,
    due_on: Day.nullable().optional(),
    brief_artifact_id: Uuid.nullable().optional(),
    source_assignment_id: Uuid.nullable().optional().describe("an edit follows the shoot assignment named here"),
  },
  keyed: true,
  handler: async (i, ctx: ToolContext) => {
    const callId = ctx.callIds?.take("production_assign", canonicalJson(i)) ?? `x-${randomUUID()}`;
    return fromApi(
      await ctx.api.call("POST", "/production/assignments", ctx.capabilityToken, i, `production-assign:${callId}`.slice(0, 200)),
    );
  },
});

export const capacityRead = defineTool({
  name: "capacity_read",
  description:
    "Read the week's capacity of every videographer and editor: available, booked and free hours, shoot-days, and the days they are available. " +
    "With assignment_id it also returns that assignment's ingested footage metadata: the only source you may use to answer questions about footage. Anything not listed there is unknown, say so.",
  scope: "production:write",
  shape: {
    week_of: Day.describe("any date in the week; weeks run Monday to Sunday"),
    assignment_id: Uuid.optional(),
  },
  handler: async (i, ctx) => {
    const query = new URLSearchParams({ week_of: i.week_of, ...(i.assignment_id ? { assignment_id: i.assignment_id } : {}) });
    return fromApi(await ctx.api.call("GET", `/production/capacity?${query.toString()}`, ctx.capabilityToken));
  },
});

export const PRODUCTION_TOOLS: ToolSpec[] = [productionAssign, capacityRead];
