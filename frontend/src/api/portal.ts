import { z } from "zod";
import { type Decision, type ReasonCode } from "./director";
import { api } from "./http";

// Client review packs (p4.client_approvals, docs/API-CONTRACTS.md "Phase 4 client approvals"). A client viewer reads the
// packs sent to their client and decides on each item; the API scopes everything to that one client.

export const ITEM_STATUSES = [
    "pending",
    "approved",
    "rejected",
    "revise_requested",
] as const;

const itemSchema = z.object({
    id: z.string(),
    pack_id: z.string(),
    artifact_id: z.string(),
    kind: z.string().nullable(),
    title: z.string().nullable(),
    version: z.number().int(),
    status: z.enum(ITEM_STATUSES),
    reason_code: z.string().nullable(),
    note: z.string().nullable(),
    preview: z.record(z.string(), z.string()).optional(),
});
export type ReviewItem = z.infer<typeof itemSchema>;

const packSchema = z.object({
    id: z.string(),
    client_id: z.string(),
    title: z.string(),
    status: z.enum(["draft", "sent", "decided"]),
    items: z.array(itemSchema),
});
export type ReviewPack = z.infer<typeof packSchema>;

export const fetchPortalPacks = () =>
    api("/portal/review-packs", z.object({ packs: z.array(packSchema) })).then(
        (r) => r.packs,
    );

export const decideItem = (
    itemId: string,
    body: {
        decision: Decision;
        reason_code: ReasonCode | null;
        note: string | null;
    },
    key: string,
) =>
    api(
        `/portal/review-pack-items/${itemId}/decision`,
        z.object({ item: itemSchema }),
        { method: "POST", body, idempotencyKey: key },
    );
