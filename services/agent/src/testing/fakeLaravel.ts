import { randomUUID } from "node:crypto";
import { createServer, type IncomingMessage, type Server, type ServerResponse } from "node:http";
import type { AddressInfo } from "node:net";
import { StepCompleteSchema } from "../contracts/stepComplete.js";
import { StepFailSchema } from "../contracts/stepFail.js";
import { readClaims, type CapabilityClaims } from "../policy/capability.js";
import type { PolicyState } from "../contracts/policyState.js";

// A fake of Laravel's `/internal/v1` over real HTTP (docs/API-CONTRACTS.md section B), enough for
// the agent service's tests: the same envelope, the same authentication split (capability token on
// tool and heartbeat routes, service token plus X-Capability-Token on completion), the same scope
// and client isolation answers. It records every request so tests can assert what was sent.

export const SERVICE_TOKEN = "s".repeat(64);

export type Recorded = {
  method: string;
  path: string;
  auth: string | null;
  capability: string | null;
  idempotencyKey: string | null;
  body: unknown;
};

export type Reply = { status: number; body: unknown; raw?: { bytes: Buffer; headers: Record<string, string> } };

export type FakeLaravelOptions = {
  policy?: PolicyState | "missing" | "error";
  /** `/steps/{id}/fail` exists (it does not in Laravel yet). */
  failEndpoint?: boolean;
  /** Replies for successive /fail calls before the normal answer. */
  failReplies?: Reply[];
  /** Replies for successive heartbeats; the last one repeats. */
  heartbeats?: Reply[];
  /** Replies for successive completions before the normal answer. */
  completeReplies?: Reply[];
  runs?: Array<{ id: string; client_id: string; status: string }>;
  clients?: Array<{ id: string; name: string }>;
  approvals?: Array<{ id: string; status: string; run_id: string; step_id: string }>;
  /**
   * Answers a capability-token request before the built-in routes (p1.roles_v0 tools); null falls
   * through. `reply()` and `fail()` build the envelope.
   */
  respond?: (r: {
    method: string;
    path: string;
    query: URLSearchParams;
    body: unknown;
    claims: CapabilityClaims;
    idempotencyKey: string | null;
  }) => Reply | null;
};

export const reply = (data: unknown, status = 200): Reply => ok(data, status);
export const failReply = (status: number, code: string, message: string, extra: Record<string, unknown> = {}): Reply => ({
  status,
  body: { ok: false, data: null, error: { code, message, ...extra } },
});

const ok = (data: unknown, status = 200): Reply => ({
  status,
  body: { ok: true, data, error: null },
});
const err = (status: number, code: string, message: string): Reply => ({
  status,
  body: { ok: false, data: null, error: { code, message } },
});

export class FakeLaravel {
  readonly requests: Recorded[] = [];
  /** performance.now() when the first step report arrived. */
  firstReportAt: number | null = null;
  readonly completions: Array<{ stepId: string; body: unknown }> = [];
  readonly failures: Array<{ stepId: string; body: unknown }> = [];
  readonly packs = new Map<string, { step_id: string; run_id: string; client_id: string; content: unknown }>();
  private server: Server | null = null;
  private heartbeatCount = 0;
  private readonly completed = new Map<string, Reply>();

  constructor(public o: FakeLaravelOptions = {}) {}

  get baseUrl(): string {
    const port = (this.server?.address() as AddressInfo | null)?.port;
    return `http://127.0.0.1:${port}/internal/v1`;
  }

  async listen(): Promise<this> {
    this.server = createServer((req, res) => void this.handle(req, res));
    await new Promise<void>((r) => this.server?.listen(0, "127.0.0.1", r));
    return this;
  }

  async close(): Promise<void> {
    await new Promise<void>((r) => this.server?.close(() => r()) ?? r());
  }

  addPack(step_id: string, run_id: string, client_id: string, content: unknown): string {
    const id = randomUUID();
    this.packs.set(id, { step_id, run_id, client_id, content });
    return id;
  }

  private async handle(req: IncomingMessage, res: ServerResponse): Promise<void> {
    const chunks: Buffer[] = [];
    for await (const c of req) chunks.push(c as Buffer);
    const raw = Buffer.concat(chunks).toString("utf8");
    let body: unknown;
    try {
      body = raw ? JSON.parse(raw) : undefined;
    } catch {
      body = raw;
    }
    const url = new URL(req.url ?? "/", "http://x");
    const header = (n: string): string | null => {
      const v = req.headers[n];
      return typeof v === "string" ? v : null;
    };
    if (this.firstReportAt === null && /\/steps\/[^/]+\/(complete|fail)$/.test(url.pathname)) this.firstReportAt = performance.now();
    this.requests.push({
      method: req.method ?? "",
      path: url.pathname + url.search,
      auth: header("authorization"),
      capability: header("x-capability-token"),
      idempotencyKey: header("idempotency-key"),
      body,
    });
    const reply = this.route(req.method ?? "", url, header, body);
    if (reply.raw) {
      res.writeHead(reply.status, reply.raw.headers);
      res.end(reply.raw.bytes);
      return;
    }
    res.writeHead(reply.status, { "content-type": "application/json" });
    res.end(JSON.stringify(reply.body));
  }

  private bearerClaims(header: (n: string) => string | null): CapabilityClaims | null {
    const auth = header("authorization");
    if (!auth?.startsWith("Bearer ")) return null;
    try {
      return readClaims(auth.slice(7));
    } catch {
      return null;
    }
  }

  private route(method: string, url: URL, header: (n: string) => string | null, body: unknown): Reply {
    const p = url.pathname.replace(/^\/internal\/v1/, "");
    let m: RegExpExecArray | null;

    if (method === "GET" && p === "/health")
      return header("authorization") === `Bearer ${SERVICE_TOKEN}`
        ? ok({ app: "orbit-vision-os", database: true, redis: true })
        : err(401, "unauthenticated", "Service token required.");

    if (method === "POST" && (m = /^\/steps\/([^/]+)\/complete$/.exec(p))) return this.complete(m[1] ?? "", header, body);
    if (method === "POST" && (m = /^\/steps\/([^/]+)\/fail$/.exec(p))) {
      if (!this.o.failEndpoint) return err(404, "not_found", "Not found.");
      if (header("authorization") !== `Bearer ${SERVICE_TOKEN}` || !header("x-capability-token")) return err(401, "invalid_token", "x");
      const parsed = StepFailSchema.safeParse(body);
      if (!parsed.success) return err(422, "invalid_input", "bad fail body");
      const queuedFail = this.o.failReplies?.shift();
      if (queuedFail) return queuedFail;
      this.failures.push({ stepId: m[1] ?? "", body });
      const recovery = parsed.data.reason === "shutdown" || parsed.data.reason === "agent_restart";
      return ok({ step_id: m[1], status: recovery ? "recorded" : "failed" });
    }

    // C.1: the readiness probe reads the agency-level policy state with the service token.
    if (method === "GET" && p === "/policy/state" && header("authorization") === `Bearer ${SERVICE_TOKEN}`) {
      if (this.o.policy === "missing" || this.o.policy === undefined) return err(404, "not_found", "Not found.");
      if (this.o.policy === "error") return err(500, "server_error", "x");
      return ok({ ...this.o.policy, client_paused: false });
    }

    const claims = this.bearerClaims(header);
    if (!claims) return err(401, "invalid_token", "Capability token rejected.");
    const has = (scope: string): boolean => claims.scopes.includes(scope);
    // Laravel resolves the turn of a Director turn token on every request (L6).
    if (claims.turn_id) {
      const refused = this.directorTurnCheck(claims);
      if (refused) return refused;
    }

    const custom = this.o.respond?.({
      method,
      path: p,
      query: url.searchParams,
      body,
      claims,
      idempotencyKey: header("idempotency-key"),
    });
    if (custom) return custom;

    if (method === "POST" && (m = /^\/steps\/([^/]+)\/heartbeat$/.exec(p))) {
      if (!has("context:read")) return err(403, "scope", "x");
      if (claims.step_id !== m[1]) return err(403, "scope", "Token is not for this step.");
      const list = this.o.heartbeats ?? [];
      const r = list[Math.min(this.heartbeatCount++, list.length - 1)];
      return (
        r ??
        ok({
          status: "running",
          heartbeat_at: new Date().toISOString(),
        })
      );
    }
    if (method === "GET" && (m = /^\/context\/([^/]+)$/.exec(p))) {
      if (!has("context:read")) return err(403, "scope", "Token lacks scope context:read.");
      const pack = this.packs.get(m[1] ?? "");
      if (!pack) return err(404, "not_found", "Context pack not found.");
      if (pack.step_id !== claims.step_id || pack.run_id !== claims.run_id || pack.client_id !== claims.client_id)
        return err(403, "scope", "This context pack belongs to another step.");
      return ok({
        id: m[1],
        step_id: pack.step_id,
        version: 1,
        token_estimate: 100,
        included_refs: [],
        content: pack.content,
      });
    }
    if (method === "GET" && p === "/policy/state") {
      if (!has("context:read")) return err(403, "scope", "x");
      if (this.o.policy === "missing" || this.o.policy === undefined) return err(404, "not_found", "Not found.");
      if (this.o.policy === "error") return err(500, "server_error", "x");
      return ok(this.o.policy);
    }
    if (method === "GET" && p === "/runs") {
      if (!has("graph:read")) return err(403, "scope", "Token lacks scope graph:read.");
      const client = url.searchParams.get("client_id");
      if (client && claims.client_id !== "*" && client !== claims.client_id)
        return err(403, "client_isolation", "client_id is outside this token's client.");
      return ok((this.o.runs ?? []).filter((r) => claims.client_id === "*" || r.client_id === claims.client_id));
    }
    if (method === "GET" && (m = /^\/runs\/([^/]+)$/.exec(p))) {
      if (!has("graph:read")) return err(403, "scope", "x");
      const run = (this.o.runs ?? []).find((r) => r.id === m?.[1] && (claims.client_id === "*" || r.client_id === claims.client_id));
      if (!run) return err(404, "not_found", "Run not found.");
      return ok({
        ...run,
        steps: [],
        ...(claims.turn_id ? { card: this.card(claims, "graph_read_runs", "run", this.runBody(run, "read")) } : {}),
      });
    }
    if (claims.turn_id) return this.directorRoute(method, p, url, header, body, claims);
    return err(404, "not_found", "Not found.");
  }

  // ---- Director tool endpoints (docs/API-CONTRACTS.md section B, ADR 0013) ---------------------

  /** Turn status per turn id (default running), as `director_turns.status`. */
  readonly directorTurns = new Map<string, string>();
  /** Turns whose token was revoked (pause, interrupt, end): 401 invalid_token. */
  readonly revokedTurns = new Set<string>();
  /** Cards stored per turn, as `director_turns.cards`. */
  readonly directorCards = new Map<string, Array<Record<string, unknown>>>();
  /** Runs started through run_create: idempotency key → run, per turn. */
  readonly directorRuns = new Map<string, Map<string, { id: string; body: unknown }>>();
  /** Makes tool results carry a card of another turn (`other_turn`) or a malformed one (`invalid`). */
  forgedCard: null | "other_turn" | "invalid" = null;
  /** The next n Director tool calls answer 409 turn_not_running (Laravel still committing the start). */
  turnNotRunningFor = 0;

  private directorTurnCheck(claims: CapabilityClaims): Reply | null {
    const turn = claims.turn_id as string;
    if (this.revokedTurns.has(turn)) return err(401, "invalid_token", "Capability token rejected.");
    if (this.turnNotRunningFor > 0) {
      this.turnNotRunningFor--;
      return err(409, "turn_not_running", "This Director turn is not running.");
    }
    if ((this.directorTurns.get(turn) ?? "running") !== "running")
      return err(409, "turn_not_running", "This Director turn is not running.");
    return null;
  }

  private card(claims: CapabilityClaims, tool: string, type: string, body: Record<string, unknown>): Record<string, unknown> {
    const turn = claims.turn_id as string;
    const card = {
      card_id: randomUUID(),
      type,
      turn_id: this.forgedCard === "other_turn" ? randomUUID() : turn,
      created_at: new Date().toISOString(),
      source: { tool },
      ...body,
      ...(this.forgedCard === "invalid" ? { mood: "made up" } : {}),
    };
    const list = this.directorCards.get(turn) ?? [];
    list.push(card);
    this.directorCards.set(turn, list);
    return card;
  }

  private runBody(run: { id: string; client_id: string; status: string }, action: string): Record<string, unknown> {
    return {
      action,
      run: {
        id: run.id,
        client_id: run.client_id,
        client_name: this.clientName(run.client_id),
        definition_key: "occasion_brief",
        status: run.status,
        outcome: null,
        created_at: new Date().toISOString(),
        steps: [],
      },
    };
  }

  private clientName(id: string): string | null {
    return (this.o.clients ?? []).find((c) => c.id === id)?.name ?? null;
  }

  private directorRoute(
    method: string,
    p: string,
    url: URL,
    header: (n: string) => string | null,
    body: unknown,
    claims: CapabilityClaims,
  ): Reply {
    const has = (scope: string): boolean => claims.scopes.includes(scope);
    const paused = this.o.policy !== undefined && typeof this.o.policy === "object" && this.o.policy.ai_paused;
    const b = (typeof body === "object" && body !== null ? body : {}) as Record<string, unknown>;
    let m: RegExpExecArray | null;
    if (method === "GET" && p === "/roles") {
      if (!has("graph:read")) return err(403, "scope", "x");
      const data = {
        roles: [
          { key: "researcher", name: "Researcher", department: "Research & Strategy", state: "working", active_steps: 1 },
          { key: "strategist", name: "Strategist", department: "Research & Strategy", state: "idle", active_steps: 0 },
        ],
        runs_active: 1,
        approvals_waiting: (this.o.approvals ?? []).filter((a) => a.status === "pending").length,
        ai_paused: Boolean(paused),
        last_seq: 42,
      };
      return ok({ ...data, card: this.card(claims, "graph_read_roles", "status", data) });
    }
    if (method === "GET" && p === "/clients") return ok(this.o.clients ?? []);
    if (method === "GET" && (m = /^\/clients\/([^/]+)$/.exec(p))) {
      const c = (this.o.clients ?? []).find((x) => x.id === m?.[1]);
      return c ? ok(c) : err(404, "not_found", "Client not found.");
    }
    if (method === "GET" && p === "/steps") {
      const run = url.searchParams.get("run_id");
      if (!run) return err(422, "invalid_input", "run_id is required.");
      return (this.o.runs ?? []).some((r) => r.id === run) ? ok([]) : err(404, "not_found", "Run not found.");
    }
    if (method === "GET" && p === "/approvals") return ok(this.o.approvals ?? []);
    if (method === "POST" && p === "/knowledge/search") {
      if (!has("knowledge:read")) return err(403, "scope", "x");
      const q = (typeof b["query"] === "string" ? b["query"] : "").toLowerCase();
      const hits = (this.o.clients ?? [])
        .filter((c) => c.name.toLowerCase().includes(q))
        .map((c) => ({
          kind: "client_profile",
          id: c.id,
          client_id: c.id,
          score: null,
          fields: { name: c.name, sector: "food", city: "Erbil", languages: ["ckb"] },
        }));
      const note = "Knowledge search is a stub until the Phase 2 knowledge engine.";
      return ok({
        stub: true,
        source: "clients",
        note,
        hits,
        card: this.card(claims, "knowledge_search", "sources", {
          refs: hits.map((h) => ({ kind: "client_profile", ref: h.id, label: h.fields.name, fetched_at: null })),
          stub: true,
          note,
        }),
      });
    }
    if (method === "POST" && p === "/runs") {
      if (!has("run:create")) return err(403, "scope", "x");
      if (paused) return err(409, "paused", "All AI work is paused.");
      const key = header("idempotency-key");
      if (!key) return err(422, "invalid_input", "Idempotency-Key required.");
      const client = (this.o.clients ?? []).find((c) => c.id === b["client_id"]);
      if (!client) return err(404, "not_found", "Client not found.");
      const turn = claims.turn_id as string;
      const runs = this.directorRuns.get(turn) ?? new Map<string, { id: string; body: unknown }>();
      this.directorRuns.set(turn, runs);
      let run = runs.get(key);
      if (run && JSON.stringify(run.body) !== JSON.stringify(body)) return err(409, "idempotency_conflict", "x");
      if (!run) {
        if (runs.size >= 3) return err(409, "turn_run_limit", "A Director turn may start at most 3 runs.");
        run = { id: randomUUID(), body };
        runs.set(key, run);
      }
      const row = { id: run.id, client_id: client.id, status: "queued" };
      return ok({ run_id: run.id, status: "queued", card: this.card(claims, "run_create", "run", this.runBody(row, "created")) }, 201);
    }
    if (method === "POST" && (m = /^\/runs\/([^/]+)\/stop$/.exec(p))) {
      if (!has("run:stop")) return err(403, "scope", "x");
      const run = (this.o.runs ?? []).find((r) => r.id === m?.[1]);
      if (!run) return err(404, "not_found", "Not found.");
      const row = { ...run, status: "cancelled" };
      return ok({
        run_id: run.id,
        status: "cancelled",
        changed: true,
        card: this.card(claims, "run_stop", "run", this.runBody(row, "stopped")),
      });
    }
    if (method === "POST" && p === "/approvals/request") {
      if (!has("approval:request")) return err(403, "scope", "x");
      if (paused) return err(409, "paused", "All AI work is paused.");
      const a = (this.o.approvals ?? []).find((x) => x.id === b["approval_id"]);
      if (!a) return err(404, "not_found", "Approval not found.");
      if (a.status !== "pending") return err(409, "approval_not_pending", "x");
      const approval = {
        id: a.id,
        kind: "strategy",
        status: "pending",
        run_id: a.run_id,
        step_id: a.step_id,
        step_key: "strategy",
        role_key: "strategist",
        client_id: null,
        client_name: null,
        round: 1,
        summary: "Ready for review.",
        created_at: new Date().toISOString(),
      };
      return ok({
        approval,
        card: this.card(claims, "approval_request", "approval", {
          approval,
          actions: ["approve", "reject", "revise"],
          reason_codes: ["other"],
          concepts: null,
          design: null,
        }),
      });
    }
    if (method === "GET" && p === "/alerts") {
      if (!has("ops:read")) return err(403, "scope", "x");
      const note = "Open blockers stand in for alerts until the alerts table exists.";
      return ok({ source: "blockers", note, alerts: [], card: this.card(claims, "alert_list", "alerts", { alerts: [], note }) });
    }
    return err(404, "not_found", "Not found.");
  }

  private complete(stepId: string, header: (n: string) => string | null, body: unknown): Reply {
    if (header("authorization") !== `Bearer ${SERVICE_TOKEN}`) return err(401, "unauthenticated", "Service token required.");
    const jwt = header("x-capability-token");
    let claims: CapabilityClaims;
    try {
      claims = readClaims(jwt ?? "");
    } catch {
      return err(401, "invalid_token", "Capability token rejected.");
    }
    if (claims.step_id !== stepId) return err(403, "scope", "Token is not for this step.");
    const queued = this.o.completeReplies?.shift();
    if (queued) return queued;
    const parsed = StepCompleteSchema.safeParse(body);
    if (!parsed.success) return err(422, "invalid_input", "step_complete invalid");
    const key = `${stepId}:${parsed.data.session_id}`;
    const prior = this.completed.get(key);
    if (prior) return prior;
    this.completions.push({ stepId, body });
    const so = parsed.data.structured_output;
    const envelopeKeys = ["summary_for_next_role", "output", "evidence", "confidence", "open_questions", "requests"];
    const reply =
      Object.keys(so).every((k) => envelopeKeys.includes(k)) && envelopeKeys.every((k) => k in so)
        ? ok({ step_id: stepId, status: "completed" })
        : {
            status: 422,
            body: {
              ok: false,
              data: null,
              error: {
                code: "invalid_output",
                message: "Output fails the step schema.",
                fields: {},
              },
            },
          };
    this.completed.set(key, reply);
    return reply;
  }
}

/** An unsigned JWT with Laravel's claim set (the agent never verifies signatures). */
export function makeToken(
  c: Partial<CapabilityClaims> & {
    step_id: string;
    run_id: string;
    client_id: string;
    role_key: string;
  },
): string {
  const b64 = (o: unknown): string => Buffer.from(JSON.stringify(o)).toString("base64url");
  const claims = {
    iss: "orbit",
    aud: "orbit-internal",
    jti: randomUUID(),
    iat: 1,
    exp: 4102444800,
    scopes: ["context:read", "graph:read", "knowledge:read", "artifact:read"],
    image_budget_usd: "0.0000",
    ...c,
  };
  return `${b64({ alg: "HS256", typ: "JWT" })}.${b64(claims)}.${Buffer.from(randomUUID()).toString("base64url")}`;
}

/** The scopes of a Director turn token (ADR 0013). */
export const DIRECTOR_TURN_SCOPES = [
  "context:read",
  "graph:read",
  "knowledge:read",
  "artifact:read",
  "run:create",
  "run:stop",
  "approval:request",
  "ops:read",
];

/** An unsigned Director turn token: role director, client `*`, bound to one user and one turn. */
export function makeDirectorToken(c: {
  user_id: string;
  turn_id: string;
  scopes?: string[];
  exp?: number;
  role_key?: string;
  client_id?: string;
}): string {
  const b64 = (o: unknown): string => Buffer.from(JSON.stringify(o)).toString("base64url");
  const claims = {
    iss: "orbit",
    aud: "orbit-internal",
    jti: randomUUID(),
    iat: 1,
    exp: c.exp ?? 4102444800,
    run_id: null,
    step_id: null,
    client_id: c.client_id ?? "*",
    role_key: c.role_key ?? "director",
    scopes: c.scopes ?? DIRECTOR_TURN_SCOPES,
    image_budget_usd: "0.0000",
    user_id: c.user_id,
    turn_id: c.turn_id,
  };
  return `${b64({ alg: "HS256", typ: "JWT" })}.${b64(claims)}.${Buffer.from(randomUUID()).toString("base64url")}`;
}
