import { z } from "zod";
import { api } from "./http";

// Creative Studio graphics (p3.designer, docs/API-CONTRACTS.md "Phase 3 designer"). Every value comes from persisted rows.

const iso = z.string();
const output = z.object({ size: z.string(), asset_id: z.string(), width_px: z.number().int(), height_px: z.number().int(), sha256: z.string() });

const render = z.object({
    job_id: z.string(),
    mode: z.enum(["compose", "preview"]),
    locale: z.enum(["ckb", "ar", "en"]),
    status: z.enum(["succeeded", "failed"]),
    template_commit: z.string(),
    outputs: z.array(output),
    warnings: z.array(z.string()),
    a11y_text: z.array(z.object({ param: z.string(), text: z.string() })),
    assets_bound: z.array(z.object({ key: z.string(), asset_id: z.string(), sha256: z.string() })),
    error_code: z.string().nullable(),
    error: z.string().nullable(),
    created_at: iso.nullable(),
});
export type Render = z.infer<typeof render>;

const candidate = z.object({
    asset_id: z.string(),
    width: z.number().int(),
    height: z.number().int(),
    status: z.string(),
    kind: z.string(),
    provenance: z.string(),
});
export type Candidate = z.infer<typeof candidate>;

const spec = z.object({
    artifact_id: z.string(),
    design_spec_id: z.string(),
    title: z.string(),
    version: z.number().int(),
    versions: z.number().int(),
    status: z.enum(["draft", "pending_approval", "approved", "rejected"]),
    template_key: z.string(),
    template_commit: z.string(),
    brief: z.string(),
    locales: z.array(z.enum(["ckb", "ar", "en"])),
    sizes: z.array(z.object({ w: z.number().int(), h: z.number().int() })),
    slots: z.record(z.string(), z.record(z.string(), z.string())),
    assets: z.object({ logo: z.string().nullable(), product: z.string().nullable() }),
    imagery: z.object({ candidates: z.array(candidate), chosen_asset_id: z.string().nullable(), notes: z.string().nullable() }),
    created_at: iso.nullable(),
    renders: z.array(render),
});
export type Spec = z.infer<typeof spec>;

const exportItem = z.object({
    design_spec_artifact_id: z.string(),
    slide: z.number().int().nullable(),
    locale: z.string(),
    size: z.string(),
    format: z.string(),
    asset_id: z.string(),
    sha256: z.string(),
    width_px: z.number().int(),
    height_px: z.number().int(),
    filename: z.string(),
});
const exportSet = z.object({
    id: z.string(),
    artifact_id: z.string(),
    platform_spec: z.string(),
    label: z.string(),
    items: z.array(exportItem),
    missing: z.array(z.object({ design_spec_artifact_id: z.string(), locale: z.string(), size: z.string(), reason: z.string() })),
    created_at: iso.nullable(),
});
export type ExportSet = z.infer<typeof exportSet>;

const graphic = z.object({
    run_id: z.string(),
    client_id: z.string().nullable(),
    client_name: z.string().nullable(),
    definition_key: z.string(),
    run_status: z.string(),
    brief: z.string().nullable(),
    specs: z.array(spec),
    graphic: z
        .object({
            artifact_id: z.string(),
            kind: z.enum(["graphic", "carousel"]),
            title: z.string(),
            status: z.enum(["draft", "pending_approval", "approved", "rejected"]),
            version: z.number().int(),
            design_spec_artifact_ids: z.array(z.string()),
            caption: z.string().nullable(),
        })
        .nullable(),
    revision_rounds_limit: z.number().int(),
    revisions: z.array(
        z.object({
            approval_id: z.string(),
            round: z.number().int(),
            status: z.string(),
            reason_code: z.string().nullable(),
            decision_note: z.string().nullable(),
            created_at: iso.nullable(),
            decided_at: iso.nullable(),
        }),
    ),
    exports: z.array(exportSet),
});
export type Graphic = z.infer<typeof graphic>;

export const graphicsSchema = z.object({
    graphics: z.array(graphic),
    platform_specs: z.array(z.object({ key: z.string(), label: z.string(), sizes: z.array(z.string()), format: z.string() })),
});
export type GraphicsList = z.infer<typeof graphicsSchema>;

export const fetchGraphics = () => api("/studio/graphics", graphicsSchema);
export const createExportSet = (artifactId: string, platformSpec: string, idempotencyKey: string) =>
    api("/export-sets", exportSet, { method: "POST", body: { artifact_id: artifactId, platform_spec: platformSpec }, idempotencyKey });
export const studioImageUrl = (assetId: string) => `/api/v1/studio/assets/${encodeURIComponent(assetId)}/image`;
export const exportItemUrl = (setId: string, index: number) => `/api/v1/export-sets/${encodeURIComponent(setId)}/items/${index}`;
export const exportZipUrl = (setId: string) => `/api/v1/export-sets/${encodeURIComponent(setId)}/zip`;
