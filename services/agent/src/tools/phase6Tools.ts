import { z } from "zod";
import { Uuid } from "../contracts/stepStart.js";
import { inputKey } from "./directorTools.js";
import { defineTool, fromApi, toolError, type ToolSpec } from "./registry.js";

// Phase 6 tools (docs/TOOL-PERMISSIONS.md, docs/API-CONTRACTS.md "Phase 6 agent endpoints"). Every write goes
// through Laravel's gate: `publish_schedule` returns `scheduled` (a standing policy covers it) or
// `requires_approval`; `ads_propose_change` always returns `requires_approval`. None of them sends anything
// to a platform, and none approves. The key of a write comes from the input, so a retried step or a repeated
// call proposes the same thing once.

const Url = z.string().url().startsWith("https://").max(2000);

export const publishSchedule = defineTool({
  name: "publish_schedule",
  description:
    "Ask the platform to schedule one approved artifact for one connected account. The platform decides the gate in code: `scheduled` when a standing policy with room covers it, `requires_approval` when the owner must approve first. " +
    "You cannot approve, publish or call a platform. The answer says whether the account is in labelled test mode, where nothing is posted and the result is recorded as a test: never call such a publication published. " +
    "Only an approved artifact can be scheduled; a refusal (artifact_not_approved, invalid_schedule, format_not_supported, paused) is final.",
  scope: "publish:schedule",
  shape: {
    artifact_id: Uuid.describe("an approved graphic, carousel, copy, script or storyboard artifact of this client"),
    account_id: Uuid.describe("a connected account of this client"),
    format: z.enum(["image", "carousel", "reel", "story", "photo", "text", "video"]),
    caption: z.string().min(1).max(2200),
    media: z.array(z.strictObject({ url: Url, kind: z.enum(["image", "video"]) })).max(10),
    scheduled_for: z.string().datetime({ offset: true }).describe("ISO 8601 time with an offset"),
    work_item_id: Uuid.optional(),
  },
  handler: async (i, ctx) => {
    if (!ctx.stepId) return toolError("forbidden", "Publishing requests run only inside a step.");
    return fromApi(await ctx.api.call("POST", "/publications/schedule", ctx.capabilityToken, i, inputKey("publish", i)));
  },
});

export const adsRead = defineTool({
  name: "ads_read",
  description:
    "Read this client's ad campaigns: daily budgets, metrics, the authorized ceilings, anomalies flagged by code and the change history. Every campaign carries a `source`: `recorded_fixture` is a recorded sample, not real performance, and the answer's `notice` says so. " +
    "Connection details of accounts are not returned.",
  scope: "ads:read",
  shape: {},
  handler: async (_i, ctx) => fromApi(await ctx.api.call("GET", "/ads", ctx.capabilityToken)),
});

export const adsProposeChange = defineTool({
  name: "ads_propose_change",
  description:
    "Propose one change to a campaign: `budget_change` (with `to_daily_budget` as an amount such as 25.00), `pause` or `resume`. The platform checks the owner's authorized ceiling and the standing policy in code and refuses a budget above them " +
    "(ceiling_exceeded, no_policy, no_ceiling; a refusal is final, do not retry in another form). A proposal opens an approval for the owner and is never applied by you: the answer is always `requires_approval`.",
  scope: "ads:propose",
  shape: {
    campaign_id: Uuid,
    kind: z.enum(["budget_change", "pause", "resume"]),
    to_daily_budget: z
      .string()
      .regex(/^\d{1,10}(\.\d{1,2})?$/, "give an amount such as 25.00")
      .optional(),
    reason: z.string().min(3).max(2000).describe("a reason that cites figures from ads_read"),
  },
  handler: async (i, ctx) => {
    if (!ctx.stepId) return toolError("forbidden", "Ad proposals run only inside a step.");
    if (i.kind === "budget_change" && i.to_daily_budget === undefined)
      return toolError("invalid_input", "to_daily_budget is required for a budget_change.");
    return fromApi(await ctx.api.call("POST", "/ads/changes", ctx.capabilityToken, i, inputKey("ads-change", i)));
  },
});

export const reportRead = defineTool({
  name: "report_read",
  description:
    "Read the deterministic snapshot of one month (YYYY-MM) built by code from stored publications, metrics, baselines and ad snapshots, with its data sources and confidence notes. " +
    "Figures marked `recorded_fixture` are sample data, not real performance; test-mode publications were never posted. It submits and approves nothing.",
  scope: "ads:read",
  shape: { month: z.string().regex(/^\d{4}-(0[1-9]|1[0-2])$/, "month must look like 2026-10") },
  handler: async (i, ctx) => fromApi(await ctx.api.call("GET", `/reports/${i.month}`, ctx.capabilityToken)),
});

export const PHASE6_TOOLS: ToolSpec[] = [publishSchedule, adsRead, adsProposeChange, reportRead];
