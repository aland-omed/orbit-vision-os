import { randomUUID } from "node:crypto";
import type { CallToolResult } from "@modelcontextprotocol/sdk/types.js";
import { z } from "zod";
import { Uuid } from "../contracts/stepStart.js";
import { canonicalJson } from "./directorTools.js";
import { defineTool, fromApi, toolError, type ToolContext, type ToolSpec } from "./registry.js";

// p3.qa tools (docs/TOOL-PERMISSIONS.md, docs/API-CONTRACTS.md "Phase 3 QA"). The deterministic checks are computed by
// Laravel; the model cannot supply a score, a verdict for the checks, a path or a URL. `qa_view` is how the Reviewer
// sees pixels: the stored composition, downscaled, as an image content block. Whether it looked is recorded by Laravel
// (a view served to the step), not claimed by the model.

const Locale = z.enum(["ckb", "ar", "en"]);
const Size = z.string().regex(/^[0-9]{2,4}x[0-9]{2,4}$/, "size must look like 1080x1350");

export const qaCheck = defineTool({
  name: "qa_check",
  description:
    "Run (or read) the platform's deterministic checks on a design_spec, graphic or carousel artifact of this run: logo present at its declared position, accessibility text equal to the approved copy, brand colour distance, safe zones, pixel size, licence fields and expired facts. " +
    "Returns pass or fail per check with evidence numbers. Results are computed by the platform from the stored renders, not by you. A failing check stops the graphic from reaching the owner; fix the design spec (new version) and compose again.",
  scope: "qa:run",
  shape: { artifact_id: Uuid.describe("a design_spec, graphic or carousel artifact id of this run") },
  handler: async (i, ctx) => fromApi(await ctx.api.call("POST", "/qa/checks", ctx.capabilityToken, i)),
});

const ViewAnswer = z.object({
  asset_id: z.string(),
  locale: Locale,
  size: z.string(),
  width_px: z.number(),
  height_px: z.number(),
  mime: z.literal("image/png"),
  png_base64: z.string().min(8),
  downscaled: z.boolean(),
});

export const qaView = defineTool({
  name: "qa_view",
  description:
    "Look at one composed graphic: the stored PNG of a design_spec for one locale and size, downscaled to at most 1024 px, returned as an image. " +
    "Use it to judge what the deterministic checks cannot: balance, hierarchy, legibility, imagery fit. Describe only what you see in the image.",
  scope: "qa:run",
  shape: {
    artifact_id: Uuid.describe("the design_spec artifact"),
    locale: Locale.optional().describe("defaults to the spec's first locale"),
    size: Size.optional().describe("defaults to the spec's first size"),
  },
  handler: async (i, ctx): Promise<CallToolResult> => {
    const query = new URLSearchParams({
      artifact_id: i.artifact_id,
      ...(i.locale ? { locale: i.locale } : {}),
      ...(i.size ? { size: i.size } : {}),
    });
    const r = await ctx.api.call("GET", `/qa/view?${query.toString()}`, ctx.capabilityToken);
    if (!r.ok) return toolError(r.code, r.message);
    const p = ViewAnswer.safeParse(r.data);
    if (!p.success) return toolError("tool_failed", "Laravel's view answer did not match the contract; you have not seen the graphic.");
    return {
      content: [
        {
          type: "text",
          text: JSON.stringify({
            asset_id: p.data.asset_id,
            locale: p.data.locale,
            size: p.data.size,
            original_px: `${p.data.width_px}x${p.data.height_px}`,
            downscaled: p.data.downscaled,
          }),
        },
        { type: "image", data: p.data.png_base64, mimeType: p.data.mime },
      ],
    };
  },
});

const Finding = z.strictObject({
  severity: z.enum(["low", "medium", "high"]),
  area: z.enum(["brand", "language", "culture", "facts", "layout", "other"]),
  location: z.string().min(1).max(200),
  issue: z.string().min(1).max(500),
  suggestion: z.string().min(1).max(500),
});

export const qaReviewRecord = defineTool({
  name: "qa_review_record",
  description:
    "Store your review of a design_spec (or graphic) next to its deterministic check results: the verdict (pass, revise or block), up to 20 findings, which of brand, language and culture you checked, and whether a native speaker should confirm Kurdish or Arabic. " +
    "Call it once, after qa_check, before you finish. Laravel records whether you were shown the pixels (qa_view); you cannot claim it. It rewrites nothing and approves nothing.",
  scope: "qa:run",
  shape: {
    artifact_id: Uuid,
    verdict: z.enum(["pass", "revise", "block"]),
    findings: z.array(Finding).max(20),
    checks_run: z.array(z.enum(["brand", "language", "culture"])).max(3),
    needs_native_review: z.boolean(),
  },
  keyed: true,
  handler: async (i, ctx: ToolContext) => {
    const callId = ctx.callIds?.take("qa_review_record", canonicalJson(i)) ?? `x-${randomUUID()}`;
    return fromApi(await ctx.api.call("POST", "/qa/reviews", ctx.capabilityToken, i, `qa-review:${callId}`.slice(0, 200)));
  },
});

export const templateRequestChange = defineTool({
  name: "template_request_change",
  description:
    "Ask for a repair of the TEMPLATE behind a design_spec when a defect comes from the template, not from the spec (for example text that overflows in every language, or a logo region that is always covered). " +
    "Laravel queues a Codex repair task with the stored composition as its screenshot; a person merges or rejects the result. Without a Codex key the task stays in labelled test mode. Do not use it for copy, colour or imagery problems.",
  scope: "template:request",
  shape: {
    artifact_id: Uuid.describe("the design_spec artifact whose composition shows the defect"),
    locale: Locale.optional(),
    size: Size.optional(),
    finding: z.strictObject({
      summary: z.string().min(1).max(500),
      detail: z.string().max(2000).optional(),
      severity: z.enum(["low", "medium", "high"]).optional(),
    }),
  },
  handler: async (i, ctx) => {
    if (!ctx.stepId) return toolError("forbidden", "Template change requests run only inside a step.");
    return fromApi(await ctx.api.call("POST", "/templates/tasks", ctx.capabilityToken, i));
  },
});

export const QA_TOOLS: ToolSpec[] = [qaCheck, qaView, qaReviewRecord, templateRequestChange];
