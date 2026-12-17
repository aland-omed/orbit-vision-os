import { z } from "zod";
import { api } from "./http";
import { costsSchema } from "./schemas";

const money = z.object({ amount: z.string(), currency: z.string(), minor: z.number().int() });
export const contactSchema = z.object({ id: z.uuid(), name: z.string(), role: z.string().nullable(), email: z.string().nullable(), phone: z.string().nullable(), preferred_language: z.string().nullable(), is_primary: z.boolean() });
export const deliverableSchema = z.object({ id: z.uuid(), contract_id: z.uuid(), kind: z.string(), quantity_per_period: z.number().int() });
export const contractSchema = z.object({
    id: z.uuid(), title: z.string(), starts_on: z.string(), ends_on: z.string().nullable(), period_unit: z.string(), value: money,
    status: z.enum(["draft", "active", "ended", "cancelled"]), notes: z.string().nullable(), deliverables: z.array(deliverableSchema),
});
export const entrySchema = z.object({
    id: z.uuid(), contract_id: z.uuid(), deliverable_id: z.uuid(), period_start: z.string(), occurred_on: z.string(),
    entry_type: z.enum(["planned", "delivered", "approved", "carried_over", "adjusted"]), quantity: z.number().int(), reason: z.string(), created_at: z.string().nullable(),
});
const rollupRow = z.object({
    deliverable_id: z.uuid(), kind: z.string(), quantity_per_period: z.number(), carried_in: z.number(), adjusted: z.number(), owed: z.number(), planned: z.number(),
    delivered: z.number(), approved: z.number(), carried_out: z.number(), remaining: z.number(), overdelivered: z.number(),
});
export const rollupSchema = z.object({
    contract_id: z.uuid(), as_of: z.string(),
    periods: z.array(z.object({ period_start: z.string(), period_end: z.string(), deliverables: z.array(rollupRow) })),
});
export const runSchema = z.object({
    id: z.uuid(), definition_key: z.string(), status: z.string(), outcome: z.string().nullable(), cost_usd: z.string(),
    created_at: z.string().nullable(), started_at: z.string().nullable(), finished_at: z.string().nullable(),
});
export const archiveSchema = z.object({
    artifacts: z.array(z.object({ id: z.uuid(), kind: z.string(), title: z.string(), version: z.number(), run_id: z.uuid(), decided_at: z.string().nullable() })),
});
export type Contact = z.infer<typeof contactSchema>;
export type Contract = z.infer<typeof contractSchema>;
export type LedgerEntry = z.infer<typeof entrySchema>;
export type Rollup = z.infer<typeof rollupSchema>;

const base = (client: string) => `/clients/${encodeURIComponent(client)}`;
export const getContacts = (c: string) => api(`${base(c)}/contacts`, z.object({ contacts: z.array(contactSchema) }));
export const saveContact = (c: string, body: unknown, key: string) => api(`${base(c)}/contacts`, z.object({ contact: contactSchema }), { method: "POST", body, idempotencyKey: key });
export const getContracts = (c: string) => api(`${base(c)}/contracts`, z.object({ contracts: z.array(contractSchema) }));
export const createContract = (c: string, body: unknown, key: string) => api(`${base(c)}/contracts`, z.object({ contract: contractSchema }), { method: "POST", body, idempotencyKey: key });
export const patchContract = (c: string, id: string, body: unknown, key: string) => api(`${base(c)}/contracts/${id}`, z.object({ contract: contractSchema }), { method: "PATCH", body, idempotencyKey: key });
export const addDeliverable = (c: string, id: string, body: unknown, key: string) => api(`${base(c)}/contracts/${id}/deliverables`, z.object({ deliverable: deliverableSchema }), { method: "POST", body, idempotencyKey: key });
export const getLedger = (c: string, id: string) => api(`${base(c)}/contracts/${id}/ledger`, z.object({ entries: z.array(entrySchema) }));
export const recordEntry = (c: string, id: string, body: unknown, key: string) => api(`${base(c)}/contracts/${id}/ledger`, z.object({ entry: entrySchema }), { method: "POST", body, idempotencyKey: key });
export const getRollup = (c: string, id: string) => api(`${base(c)}/contracts/${id}/rollup`, rollupSchema);
export const getWork = (c: string) => api(`${base(c)}/work`, z.object({ runs: z.array(runSchema) }));
export const getArchive = (c: string) => api(`${base(c)}/archive`, archiveSchema);
export const getClientCosts = (c: string) => api("/costs", costsSchema, { query: { client: c, limit: 100 } });
