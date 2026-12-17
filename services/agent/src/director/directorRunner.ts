import { DirectorTurnStartSchema } from "../contracts/directorTurn.js";
import type { Log } from "../log.js";
import { InvalidCapability, readClaims, type CapabilityClaims } from "../policy/capability.js";
import type { Answer, Dependencies } from "../runner/stepRunner.js";
import { StartFailed } from "../runner/stepSession.js";
import { DirectorTurnSession, type DirectorDeps } from "./directorTurn.js";

// `POST /director/turns` and `POST /director/interrupt` (docs/API-CONTRACTS.md section C).
//
// One live turn per user: a second turn of the same user while one streams answers 409
// `session_busy`. Starts are keyed on `Idempotency-Key: director:{turn_id}:start`: a repeat
// returns the same answer, also after a restart (the ledger). An interrupt of a turn that never
// started tombstones it (fsynced before the 404), and its later start is refused with 409
// `not_started`. Everything from the tombstone check to putting the new turn in the map runs
// synchronously, so an interrupt can never slip between them.
//
// Order of checks: tombstone, body turn_id, recorded or live start for the key, test mode (key),
// body, token, dependencies, session busy, capacity, then the turn's own policy check.

export const DIRECTOR_SCOPES_REQUIRED = ["context:read", "graph:read"] as const;

export type DirectorRunnerOptions = {
  deps: DirectorDeps;
  /** null without ANTHROPIC_API_KEY: test mode, nothing starts (rule 8). */
  anthropicApiKey: string | null;
  executionPolicy?: () => { ready: boolean; reason: string | null };
  maxConcurrentTurns: number;
  dependencies?: () => Dependencies;
  now?: () => number;
};

const ok = (data: unknown, after?: () => void): Answer => ({ status: 200, body: { ok: true, data }, ...(after ? { after } : {}) });
const err = (status: number, code: string, message: string, reason?: string): Answer => ({
  status,
  body: { ok: false, error: { code, message, ...(reason ? { reason } : {}) } },
});
const isRecord = (v: unknown): v is Record<string, unknown> => typeof v === "object" && v !== null && !Array.isArray(v);

export class DirectorRunner {
  private readonly turns = new Map<string, DirectorTurnSession>();
  private readonly log: Log;

  constructor(private readonly o: DirectorRunnerOptions) {
    this.log = o.deps.log;
  }

  get active(): number {
    let n = 0;
    for (const t of this.turns.values()) if (t.state !== "finished") n++;
    return n;
  }

  get capacity(): number {
    return this.o.maxConcurrentTurns;
  }

  turn(turnId: string): DirectorTurnSession | undefined {
    return this.turns.get(turnId.toLowerCase());
  }

  async settle(): Promise<void> {
    await Promise.all([...this.turns.values()].map((t) => t.done));
  }

  async startTurn(turnId: string, body: unknown): Promise<Answer> {
    const recorded = this.o.deps.ledger.get(turnId);
    if (recorded?.state === "tombstone")
      return err(409, "not_started", "This turn was tombstoned by an earlier interrupt; nothing was started.");
    if (!isRecord(body) || typeof body["turn_id"] !== "string" || body["turn_id"].toLowerCase() !== turnId)
      return err(422, "invalid_input", "turn_id differs from the Idempotency-Key.");
    if (recorded?.state === "started") return ok({ turn_id: turnId, session_id: recorded.session_id, model: recorded.model });
    const live = this.turns.get(turnId);
    if (live) return this.answerFor(live);

    const policy = this.o.executionPolicy?.();
    if (policy && !policy.ready)
      return err(
        409,
        "test_mode",
        "Selected execution mode is unavailable; no API fallback was invoked.",
        policy.reason ?? "execution_disabled",
      );

    if (!this.o.anthropicApiKey && !(this.o.deps.nativeSubscription && policy?.ready))
      return err(
        409,
        "test_mode",
        "ANTHROPIC_API_KEY is not set; the agent service is in test mode and answers nothing.",
        "no_anthropic_key",
      );

    const parsed = DirectorTurnStartSchema.safeParse(body);
    if (!parsed.success)
      return err(422, "invalid_input", parsed.error.issues.map((i) => `${i.path.join(".") || "body"}: ${i.message}`).join("; "));
    const start = parsed.data;
    const userId = start.user_id.toLowerCase();

    let claims: CapabilityClaims;
    try {
      claims = readClaims(start.capability_token);
    } catch (e) {
      return err(422, "invalid_input", e instanceof InvalidCapability ? e.message : "capability_token is invalid");
    }
    // ADR 0013: a Director turn token is bound to its user and its turn.
    if (claims.role_key !== "director" || claims.client_id !== "*" || claims.user_id !== userId || claims.turn_id !== turnId)
      return err(422, "invalid_input", "capability_token was not issued for this Director turn and user.");
    if (DIRECTOR_SCOPES_REQUIRED.some((s) => !claims.scopes.includes(s)))
      return err(422, "invalid_input", "capability_token lacks context:read or graph:read.");
    if (claims.exp * 1000 <= (this.o.now ?? Date.now)()) return err(422, "invalid_input", "capability_token has expired.");

    const dep = this.o.dependencies?.();
    if (dep && (!dep.redis || !dep.session_store))
      return err(503, "busy", "The agent service's delta stream or session store is unreachable; try again later.");
    if (dep && !dep.policy)
      return err(
        409,
        "test_mode",
        "Laravel's policy state is unavailable, so tools would be refused; nothing was started.",
        "policy_unavailable",
      );

    for (const t of this.turns.values()) {
      if (t.userId === userId && t.state !== "finished")
        return err(409, "session_busy", "Another turn of this user's Director session is still streaming.");
    }
    if (this.active >= this.o.maxConcurrentTurns) return err(503, "busy", "The agent service is at its Director turn limit.");

    const session = new DirectorTurnSession(start, claims, { ...this.o.deps, anthropicApiKey: this.o.anthropicApiKey ?? "" });
    this.turns.set(turnId, session);
    void session.done.then(() => {
      try {
        if (session.sessionId !== null) this.o.deps.ledger.recordFinished(turnId);
      } catch (e) {
        this.log.error({ turn_id: turnId, error: (e as Error).message }, "director ledger write failed (finished)");
      }
      this.turns.delete(turnId);
    });
    session.begin().catch(() => undefined);
    return this.answerFor(session);
  }

  private async answerFor(session: DirectorTurnSession): Promise<Answer> {
    let a;
    try {
      a = await session.begin();
    } catch (e) {
      if (e instanceof StartFailed && e.code === "test_mode") return err(409, "test_mode", e.message, "policy_unavailable");
      return err(500, "start_failed", (e as Error).message);
    }
    try {
      if (this.o.deps.ledger.get(session.turnId)?.state !== "started")
        this.o.deps.ledger.recordStarted(session.turnId, session.userId, a.session_id, a.model);
    } catch (e) {
      this.log.error({ turn_id: session.turnId, error: (e as Error).message }, "director ledger write failed (started)");
    }
    return ok(a, () => session.acknowledged());
  }

  interrupt(turnId: string, userId: string): Answer {
    const live = this.turns.get(turnId);
    if (live && live.userId !== userId.toLowerCase()) return err(404, "not_found", "No such turn for this user.");
    if (live && live.sessionId === null) {
      live.stop("interrupted");
      this.o.deps.ledger.recordTombstone(turnId);
      return err(404, "not_found", "That turn had not begun; it is stopped and tombstoned and will never run.");
    }
    if (live && live.state !== "finished") {
      live.stop("interrupted");
      return ok({ state: "aborted" });
    }
    const recorded = this.o.deps.ledger.get(turnId);
    if (recorded?.state === "started") {
      if (recorded.user_id !== userId.toLowerCase()) return err(404, "not_found", "No such turn for this user.");
      return ok({ state: "finished" });
    }
    if (live) return ok({ state: "finished" });
    // Written and fsynced before the 404 leaves the process: a 404 proves the turn never ran.
    if (recorded?.state !== "tombstone") this.o.deps.ledger.recordTombstone(turnId);
    return err(404, "not_found", "That turn was never started; it is now tombstoned and will never run.");
  }

  /** Shutdown: every live turn stops; its terminal delta carries the spend when the SDK reports it. */
  stopAll(): void {
    for (const t of this.turns.values()) t.stop("shutdown");
  }
}
