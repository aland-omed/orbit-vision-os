import { createHash } from "node:crypto";
import type { CallToolResult } from "@modelcontextprotocol/sdk/types.js";
import { z } from "zod";
import { DirectorCardSchema, TOOL_CARD_TYPES } from "../contracts/directorCard.js";
import { Uuid } from "../contracts/stepStart.js";
import type { ApiResult } from "../laravel/internalApi.js";
import { defineTool, toolError, toolJson, ToolRegistry, type ToolContext, type ToolSpec } from "./registry.js";

// The Director's orbit tools (docs/API-CONTRACTS.md section B, docs/TOOL-PERMISSIONS.md, ADR 0013).
// Each calls one Laravel `/internal/v1` endpoint with the current turn's own capability token;
// Laravel re-checks the turn (running), the user's RBAC, RLS, pause and the per-turn limits.
//
// - A call waits until the turn's start answer has been sent: Laravel marks the turn `running`
//   only then, and answers 409 `turn_not_running` before. A 409 `turn_not_running` within the
//   first START_GRACE_MS after that is retried briefly (Laravel may still be committing).
// - 409 `paused`, 409 `turn_not_running` and 401 mean the turn is over: the tool tells the model
//   and the turn is stopped.
// - A `card` in Laravel's answer is checked against the card schema and must belong to this turn;
//   only then does the turn write a `card` delta naming its `card_id`. The model sees that a card
//   was shown, never a card it could alter. Cards come only from here (docs/PROTOCOLS.md section 10).

export const START_GRACE_MS = 5_000;
export const TURN_START_RETRIES = 3;
export const TURN_START_RETRY_MS = 300;
export const READY_TIMEOUT_MS = 15_000;

const isRecord = (v: unknown): v is Record<string, unknown> => typeof v === "object" && v !== null && !Array.isArray(v);
const sleep = (ms: number): Promise<void> => new Promise((r) => setTimeout(r, ms));

/** Stable JSON (sorted keys), so the same input always gives the same idempotency key. */
export function canonicalJson(v: unknown): string {
  if (Array.isArray(v)) return `[${v.map(canonicalJson).join(",")}]`;
  if (isRecord(v))
    return `{${Object.keys(v)
      .sort()
      .filter((k) => v[k] !== undefined)
      .map((k) => `${JSON.stringify(k)}:${canonicalJson(v[k])}`)
      .join(",")}}`;
  return JSON.stringify(v);
}

export const inputKey = (tool: string, input: unknown): string =>
  `${tool}:${createHash("sha256").update(canonicalJson(input)).digest("hex").slice(0, 48)}`;

async function call(
  ctx: ToolContext,
  tool: string,
  method: "GET" | "POST",
  path: string,
  body?: unknown,
  idempotencyKey?: string,
): Promise<CallToolResult> {
  const d = ctx.director;
  if (!d) return toolError("forbidden", "Director tools run only inside a Director turn.");
  const ready = await Promise.race([d.ready().then(() => true), sleep(READY_TIMEOUT_MS).then(() => false)]);
  if (!ready) return toolError("turn_not_running", "This Director turn is not running yet.");

  let r: ApiResult = await ctx.api.call(method, path, ctx.capabilityToken, body, idempotencyKey);
  for (
    let i = 0;
    i < TURN_START_RETRIES && !r.ok && r.status === 409 && r.code === "turn_not_running" && (d.sinceReadyMs() ?? 0) < START_GRACE_MS;
    i++
  ) {
    await sleep(TURN_START_RETRY_MS);
    r = await ctx.api.call(method, path, ctx.capabilityToken, body, idempotencyKey);
  }
  if (!r.ok) {
    const over = r.status === 401 || (r.status === 409 && (r.code === "paused" || r.code === "turn_not_running"));
    if (over) d.onRefused(r.code);
    ctx.log.info({ tool, status: r.status, code: r.code, turn_over: over }, "director tool refused by Laravel");
    return toolError(r.code, over ? `${r.message} This turn is ending; do not call more tools.` : r.message);
  }
  return toolJson(withCard(ctx, tool, r.data));
}

/**
 * Takes the card out of Laravel's answer: a valid card of this turn is announced (a `card` delta)
 * and replaced by `{card_id, type, shown: true}`; anything else is dropped and logged.
 */
function withCard(ctx: ToolContext, tool: string, data: unknown): unknown {
  if (!isRecord(data) || !("card" in data)) return data;
  const { card, ...rest } = data;
  const d = ctx.director;
  const parsed = DirectorCardSchema.safeParse(card);
  if (!d || !parsed.success || parsed.data.turn_id !== d.turnId || !TOOL_CARD_TYPES.includes(parsed.data.type)) {
    ctx.log.warn(
      { tool, valid: parsed.success, same_turn: parsed.success && d ? parsed.data.turn_id === d.turnId : null },
      "director tool result carried a card that was not shown",
    );
    return rest;
  }
  d.onCard(parsed.data);
  return { ...rest, card: { card_id: parsed.data.card_id, type: parsed.data.type, shown: true } };
}

const DateYmd = z.string().regex(/^\d{4}-\d{2}-\d{2}$/, "a date YYYY-MM-DD");
const Key = z.string().regex(/^[a-z][a-z0-9_]{0,63}$/);
const cardNote = "Laravel shows the owner a card built from the rows; do not repeat its contents, refer to it.";

export const graphReadRoles = defineTool({
  name: "graph_read_roles",
  description:
    "Read the office: every role's real state (idle, queued, working, blocked, failed) and active steps, runs active, approvals waiting and whether AI is paused. " +
    `Use this before saying what anyone is working on. ${cardNote}`,
  scope: "graph:read",
  shape: {},
  handler: (_i, ctx) => call(ctx, "graph_read_roles", "GET", "/roles"),
});

export const graphReadClients = defineTool({
  name: "graph_read_clients",
  description: "List the agency's clients (profile fields only), or read one client when client_id is given.",
  scope: "graph:read",
  shape: { client_id: Uuid.optional() },
  clientFields: ["client_id"],
  handler: (i, ctx) => call(ctx, "graph_read_clients", "GET", i.client_id ? `/clients/${i.client_id.toLowerCase()}` : "/clients"),
});

export const graphReadRuns = defineTool({
  name: "graph_read_runs",
  description: `List the latest workflow runs (optionally for one client), or read one run with its steps when run_id is given. Reading one run shows a run card. ${cardNote}`,
  scope: "graph:read",
  shape: { client_id: Uuid.optional(), run_id: Uuid.optional() },
  clientFields: ["client_id"],
  handler: (i, ctx) => {
    if (i.run_id) return call(ctx, "graph_read_runs", "GET", `/runs/${i.run_id.toLowerCase()}`);
    const q = i.client_id ? `?client_id=${encodeURIComponent(i.client_id.toLowerCase())}` : "";
    return call(ctx, "graph_read_runs", "GET", `/runs${q}`);
  },
});

export const graphReadSteps = defineTool({
  name: "graph_read_steps",
  description: "Read the steps of one run: key, role, status, attempt, approval waiting, start and finish times.",
  scope: "graph:read",
  shape: { run_id: Uuid },
  handler: (i, ctx) => call(ctx, "graph_read_steps", "GET", `/steps?run_id=${encodeURIComponent(i.run_id.toLowerCase())}`),
});

export const graphReadApprovals = defineTool({
  name: "graph_read_approvals",
  description: "List approvals, newest first (at most 50), optionally by status or run.",
  scope: "graph:read",
  shape: {
    status: z.enum(["pending", "approved", "rejected", "revise_requested", "cancelled"]).optional(),
    run_id: Uuid.optional(),
  },
  handler: (i, ctx) => {
    const q = new URLSearchParams();
    if (i.status) q.set("status", i.status);
    if (i.run_id) q.set("run_id", i.run_id.toLowerCase());
    const s = q.toString();
    return call(ctx, "graph_read_approvals", "GET", `/approvals${s ? `?${s}` : ""}`);
  },
});

export const knowledgeSearch = defineTool({
  name: "knowledge_search",
  description:
    "Search the agency's knowledge. Until the Phase 2 knowledge engine this is a labelled stub that matches client profile rows (name, sector, city); " +
    `its hits are not approved facts and must not be presented as facts. Shows a sources card. ${cardNote}`,
  scope: "knowledge:read",
  shape: { query: z.string().min(1).max(500), client_id: Uuid.optional(), k: z.number().int().min(1).max(20).optional() },
  clientFields: ["client_id"],
  handler: (i, ctx) =>
    call(ctx, "knowledge_search", "POST", "/knowledge/search", {
      query: i.query,
      filters: i.client_id ? { client_id: i.client_id.toLowerCase() } : {},
      ...(i.k ? { k: i.k } : {}),
    }),
});

export const runCreate = defineTool({
  name: "run_create",
  description:
    "Start a workflow run as the owner for one client: occasion_brief needs a date window; client_onboarding takes no window and optional urls (at most 5 http(s) pages to read); " +
    "monthly_plan takes an optional window (default: next month); concepts and script_package take no window and work from the note (say which approved strategy or concept to use); graphic and carousel take no window and work from the note (say which approved script package or copy to place). " +
    "At most 3 runs per turn; the same request twice in a turn returns the same run. Refused while AI is paused. " +
    `Shows a run card. ${cardNote}`,
  scope: "run:create",
  shape: {
    definition_key: Key,
    client_id: Uuid,
    window: z.strictObject({ from: DateYmd, to: DateYmd }).optional(),
    urls: z.array(z.string().min(1).max(2048)).max(5).optional(),
    note: z.string().max(1000).optional(),
  },
  clientFields: ["client_id"],
  handler: (i, ctx) => {
    const body = {
      definition_key: i.definition_key,
      client_id: i.client_id.toLowerCase(),
      ...(i.window ? { window: { from: i.window.from, to: i.window.to } } : {}),
      ...(i.urls ? { urls: i.urls } : {}),
      ...(i.note ? { note: i.note } : {}),
    };
    return call(ctx, "run_create", "POST", "/runs", body, inputKey("run_create", body));
  },
});

export const runStop = defineTool({
  name: "run_stop",
  description: `Stop a run as the owner. Allowed while AI is paused. Shows a run card. ${cardNote}`,
  scope: "run:stop",
  shape: { run_id: Uuid },
  handler: (i, ctx) => {
    const id = i.run_id.toLowerCase();
    return call(ctx, "run_stop", "POST", `/runs/${id}/stop`, {}, `run_stop:${id}`);
  },
});

export const approvalRequest = defineTool({
  name: "approval_request",
  description:
    "Surface an existing pending approval to the owner as an approval card with its actions. It creates no approval and never decides one: " +
    `only the owner decides. Refused while AI is paused. ${cardNote}`,
  scope: "approval:request",
  shape: { approval_id: Uuid },
  handler: (i, ctx) => {
    const id = i.approval_id.toLowerCase();
    return call(ctx, "approval_request", "POST", "/approvals/request", { approval_id: id }, `approval_request:${id}`);
  },
});

export const alertList = defineTool({
  name: "alert_list",
  description: `List open alerts (open blockers until the alerts table exists), newest first. Shows an alerts card. ${cardNote}`,
  scope: "ops:read",
  shape: {},
  handler: (_i, ctx) => call(ctx, "alert_list", "GET", "/alerts"),
});

export const DIRECTOR_TOOLS: ToolSpec[] = [
  graphReadRoles,
  graphReadClients,
  graphReadRuns,
  graphReadSteps,
  graphReadApprovals,
  knowledgeSearch,
  runCreate,
  runStop,
  approvalRequest,
  alertList,
];

/** Tools that change state; they count toward the per-turn write limit. */
export const DIRECTOR_WRITE_TOOLS = ["run_create", "run_stop", "approval_request"] as const;

export function directorRegistry(): ToolRegistry {
  return new ToolRegistry(DIRECTOR_TOOLS);
}
