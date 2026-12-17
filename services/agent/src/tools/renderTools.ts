import { randomUUID } from "node:crypto";
import { z } from "zod";
import { Uuid } from "../contracts/stepStart.js";
import { canonicalJson } from "./directorTools.js";
import { defineTool, toolError, toolJson, type ToolContext, type ToolSpec } from "./registry.js";

// `render_compose` and `render_preview` (docs/TOOL-PERMISSIONS.md, docs/API-CONTRACTS.md "Phase 3 designer").
// Both name a stored design_spec artifact. Laravel builds the render request from the spec (text, template commit,
// sizes, asset bindings), calls the render service, stores every output as a client asset and answers with asset ids
// and the render service's warnings. The model never supplies text, a template commit, a size or a URL here, and the
// agent service holds no render service credential. Text, logos and layout are composed by the render service,
// never by an image model (docs/PRINCIPLES.md section 9).

const Locale = z.enum(["ckb", "ar", "en"]);
const Size = z.string().regex(/^[0-9]{2,4}x[0-9]{2,4}$/, "size must look like 1080x1350");

const shape = {
  artifact_id: Uuid.describe("the design_spec artifact to render (the id artifact_write returned)"),
  locale: Locale.optional().describe("one locale of the spec; compose renders every locale when omitted, preview renders the first"),
  size: Size.optional().describe(
    "one size of the spec such as 1080x1350; compose renders every size when omitted, preview renders the first",
  ),
};

const Output = z.object({ size: z.string(), asset_id: z.string(), width_px: z.number(), height_px: z.number(), sha256: z.string() });
export const RenderAnswerSchema = z.object({
  jobs: z.array(
    z.object({
      job_id: z.string(),
      design_spec_id: z.string(),
      mode: z.enum(["compose", "preview"]),
      locale: Locale,
      status: z.enum(["succeeded", "failed"]),
      outputs: z.array(Output),
      a11y_text: z.array(z.object({ param: z.string(), text: z.string() })),
      warnings: z.array(z.string()),
      assets_bound: z.array(z.object({ key: z.string(), asset_id: z.string(), sha256: z.string() })),
      error_code: z.string().nullable(),
      error: z.string().nullable(),
      duration_ms: z.number(),
    }),
  ),
  replayed: z.boolean(),
});

async function run(mode: "compose" | "preview", tool: string, input: unknown, ctx: ToolContext) {
  if (!ctx.stepId || !ctx.clientId) return toolError("forbidden", "Render tools run only inside a client step.");
  const callId = ctx.callIds?.take(tool, canonicalJson(input)) ?? `x-${randomUUID()}`;
  const key = `render:${callId}`.slice(0, 200);
  const r = await ctx.api.call("POST", `/render/${mode}`, ctx.capabilityToken, input, key);
  if (!r.ok) return toolError(r.code, r.message);
  const parsed = RenderAnswerSchema.safeParse(r.data);
  if (!parsed.success) return toolError("tool_failed", "Laravel's render answer did not match the contract; treat nothing as rendered.");
  const jobs = parsed.data.jobs;
  if (jobs.length > 0 && jobs.every((j) => j.status === "failed")) {
    return toolError(
      "render_failed",
      `No output was produced: ${jobs.map((j) => `${j.locale}: ${j.error_code ?? "failed"} (${j.error ?? "no detail"})`).join("; ")}. Fix the design spec (write a new version) or report it; do not describe a graphic that does not exist.`,
    );
  }
  return toolJson({
    status: mode === "compose" ? "composed" : "previewed",
    jobs,
    replayed: parsed.data.replayed,
    note:
      mode === "compose"
        ? "Outputs are review_pending client assets (kind rendered_graphic). Any entry in warnings is a defect to fix in a new spec version."
        : "Outputs are low-resolution drafts (kind render_preview), not deliverables.",
  });
}

export const renderCompose = defineTool({
  name: "render_compose",
  description:
    "Compose the final graphic of a design_spec artifact through the render service: every locale and size of the spec at the template's full resolution. " +
    "Text, logo and layout come from the stored spec, never from this call. Returns client asset ids of the PNG outputs, the accessibility text and the render service's warnings (overflowing, covered or off-canvas slots). " +
    "Call it again after writing a new spec version; a repeat of the same call is safe.",
  scope: "render:use",
  shape,
  keyed: true,
  handler: (i, ctx) => run("compose", "render_compose", i, ctx),
});

export const renderPreview = defineTool({
  name: "render_preview",
  description:
    "Render ONE low-resolution draft of a design_spec artifact (one locale, one size, scale 1) to check fit before composing. Returns an asset id of the draft and the render service's warnings. Drafts are not deliverables.",
  scope: "render:use",
  shape,
  keyed: true,
  handler: (i, ctx) => run("preview", "render_preview", i, ctx),
});

export const RENDER_TOOLS: ToolSpec[] = [renderCompose, renderPreview];
