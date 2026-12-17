import { z } from "zod";
import { api } from "./http";

// Creative archive and asset history (p3.studio_ui, docs/API-CONTRACTS.md "Phase 3 studio UI"). Stored rows only.

const locale = z.enum(["ckb", "ar", "en"]);
const iso = z.string().nullable();

const slide = z.object({
    artifact_id: z.string(),
    title: z.string(),
    version: z.number().int(),
    template_key: z.string(),
    template_commit: z.string(),
    locales: z.array(locale),
    qa: z.object({ status: z.enum(["pass", "fail", "not_run"]), failed: z.array(z.string()) }),
    sizes: z.array(z.object({ locale, size: z.string(), asset_id: z.string(), width_px: z.number().int(), height_px: z.number().int() })),
});
export type ArchiveSlide = z.infer<typeof slide>;

const version = z.object({
    artifact_id: z.string(),
    version: z.number().int(),
    status: z.enum(["draft", "pending_approval", "approved", "rejected"]),
    caption: z.string().nullable(),
    created_at: iso,
    decided_at: iso,
    approval_id: z.string().nullable(),
    slides: z.array(slide),
});
export type ArchiveVersion = z.infer<typeof version>;

const graphic = z.object({
    lineage_id: z.string(),
    kind: z.enum(["graphic", "carousel"]),
    title: z.string(),
    run_id: z.string(),
    latest_status: z.enum(["draft", "pending_approval", "approved", "rejected"]),
    versions: z.array(version),
});
export type ArchiveGraphic = z.infer<typeof graphic>;

export const archiveSchema = z.object({
    clients: z.array(z.object({ client_id: z.string(), client_name: z.string(), graphics: z.array(graphic) })),
});
export type Archive = z.infer<typeof archiveSchema>;

export const assetHistorySchema = z.object({
    asset: z.object({ id: z.string(), kind: z.string(), status: z.string(), mime: z.string(), width: z.number().int(), height: z.number().int(), sha256: z.string(), provenance: z.string(), created_at: iso }),
    origin: z.object({
        type: z.enum(["render", "generation", "upload"]),
        render_job: z.object({ id: z.string(), mode: z.string(), locale: z.string(), template_commit: z.string(), design_spec_artifact_id: z.string().nullable() }).nullable(),
        generation: z.object({ id: z.string(), operation: z.string(), model: z.string(), reference_asset_ids: z.array(z.string()), created_at: iso }).nullable(),
    }),
    used_in: z.array(z.object({ artifact_id: z.string(), kind: z.string(), version: z.number().int(), status: z.string(), created_at: iso })),
    exports: z.array(z.object({ id: z.string(), platform_spec: z.string(), created_at: iso })),
    ancestors: z.array(z.object({ asset_id: z.string(), relation: z.string(), kind: z.string(), status: z.string(), width: z.number().int(), height: z.number().int() })),
});
export type AssetHistory = z.infer<typeof assetHistorySchema>;

export const fetchArchive = () => api("/studio/archive", archiveSchema);
export const fetchAssetHistory = (assetId: string) => api(`/studio/assets/${encodeURIComponent(assetId)}/history`, assetHistorySchema);
