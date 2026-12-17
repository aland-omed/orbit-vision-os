import { z } from "zod";
import { api } from "./http";

const reference = z.object({ index: z.number().int().nonnegative(), sha256: z.string().length(64), original_sha256: z.string().length(64), width: z.number(), height: z.number(), approved_by: z.string(), approved_at: z.string() });
const output = z.object({ version: z.number().int().positive(), sha256: z.string().length(64), original_sha256: z.string().length(64), width: z.number(), height: z.number(), source: z.literal("owner_declared_codex_interactive"), provenance_note: z.string(), imported_by: z.string(), imported_at: z.string(), status: z.literal("review_pending") });
export const handoffSchema = z.object({ id: z.uuid(), client_id: z.uuid(), run_id: z.uuid().nullable(), step_id: z.uuid().nullable(), title: z.string(), brief: z.string(), brand_kit: z.string(), operation: z.literal("image"), provider: z.literal("codex_interactive"), mode: z.literal("human_assisted"), status: z.enum(["awaiting_owner", "review_pending"]), created_at: z.string(), created_by: z.uuid(), references: z.array(reference), outputs: z.array(output) });
export type CreativeHandoff = z.infer<typeof handoffSchema>;
const base = (client: string) => `/clients/${encodeURIComponent(client)}/creative`;
export const listCreative = (client: string) => api(base(client), z.object({ handoffs: z.array(handoffSchema) }));
export const prepareCreative = (client: string, body: FormData, idempotencyKey: string) => api(base(client), z.object({ handoff: handoffSchema }), { method: "POST", body, idempotencyKey });
export const importCreative = (client: string, id: string, body: FormData, idempotencyKey: string) => api(`${base(client)}/${encodeURIComponent(id)}/outputs`, z.object({ handoff: handoffSchema }), { method: "POST", body, idempotencyKey });
export const creativeUrl = (client: string, id: string, suffix: string) => `/api/v1${base(client)}/${encodeURIComponent(id)}/${suffix}`;
