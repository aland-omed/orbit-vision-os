import { StepStartSchema } from "../contracts/stepStart.js";
import { InvalidCapability, readClaims, type CapabilityClaims } from "../policy/capability.js";
import type { Log } from "../log.js";
import { startKey, type StartLedger } from "./startLedger.js";
import { StartFailed, StepSession, type SessionDeps } from "./stepSession.js";

// `POST /steps/start` and `POST /steps/{id}/interrupt` (docs/API-CONTRACTS.md section C).
//
// Starts are keyed on the Idempotency-Key header `step:{step_id}:start:{start_count}`, never the
// body (a retry carries a fresh capability token). Everything from the tombstone check to putting
// the new session in the map runs synchronously, so an interrupt can never slip between them.

export type Answer = {
  status: number;
  body: { ok: true; data: unknown } | { ok: false; error: { code: string; message: string; reason?: string } };
  after?: () => void;
};

const ok = (data: unknown, after?: () => void): Answer => ({ status: 200, body: { ok: true, data }, ...(after ? { after } : {}) });
const err = (status: number, code: string, message: string, reason?: string): Answer => ({
  status,
  body: { ok: false, error: { code, message, ...(reason ? { reason } : {}) } },
});

/** What the service depends on, from the background probe (main.ts). */
export type Dependencies = { redis: boolean; session_store: boolean; policy: boolean };

export type RunnerOptions = {
  deps: SessionDeps;
  ledger: StartLedger;
  /** null without ANTHROPIC_API_KEY: the service is in test mode and starts nothing (rule 8). */
  anthropicApiKey: string | null;
  executionPolicy?: () => { ready: boolean; reason: string | null };
  maxConcurrentSessions: number;
  dependencies?: () => Dependencies;
  now?: () => number;
};

const isRecord = (v: unknown): v is Record<string, unknown> => typeof v === "object" && v !== null && !Array.isArray(v);

export class StepRunner {
  private readonly sessions = new Map<string, StepSession>();
  private readonly log: Log;

  constructor(private readonly o: RunnerOptions) {
    this.log = o.deps.log;
  }

  /** Sessions that are starting, running or stopping. */
  get active(): number {
    let n = 0;
    for (const s of this.sessions.values()) if (s.state !== "finished") n++;
    return n;
  }

  get capacity(): number {
    return this.o.maxConcurrentSessions;
  }

  /** Waits for every session to end and queue its report (tests, shutdown). */
  async settle(): Promise<void> {
    await Promise.all([...this.sessions.values()].map((s) => s.done));
  }

  session(stepId: string, startCount: number): StepSession | undefined {
    return this.sessions.get(startKey(stepId, startCount));
  }

  async start(stepId: string, startCount: number, body: unknown): Promise<Answer> {
    const key = startKey(stepId, startCount);

    const recorded = this.o.ledger.get(key);
    if (recorded?.state === "tombstone")
      return err(409, "not_started", "This start was tombstoned by an earlier interrupt; nothing was started.");

    // Even a repeat must be for the step of its key (the body may otherwise differ).
    if (!isRecord(body) || typeof body["step_id"] !== "string" || body["step_id"].toLowerCase() !== stepId) {
      return err(422, "invalid_input", "step_id differs from the Idempotency-Key.");
    }
    if (recorded?.state === "started") return ok({ session_id: recorded.session_id, model: recorded.model });

    const existing = this.sessions.get(key);
    if (existing) return this.answerFor(existing, key);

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
        "ANTHROPIC_API_KEY is not set; the agent service is in test mode and starts nothing.",
        "no_anthropic_key",
      );

    const parsed = StepStartSchema.safeParse(body);
    if (!parsed.success)
      return err(422, "invalid_input", parsed.error.issues.map((i) => `${i.path.join(".") || "body"}: ${i.message}`).join("; "));
    const start = parsed.data;

    let claims: CapabilityClaims;
    try {
      claims = readClaims(start.capability_token);
    } catch (e) {
      return err(422, "invalid_input", e instanceof InvalidCapability ? e.message : "capability_token is invalid");
    }
    if (claims.step_id !== stepId || claims.run_id !== start.run_id.toLowerCase() || claims.role_key !== start.role_key) {
      return err(422, "invalid_input", "capability_token was not issued for this step, run and role.");
    }
    if (!claims.scopes.includes("context:read")) return err(422, "invalid_input", "capability_token lacks context:read.");
    if (claims.exp * 1000 <= (this.o.now ?? Date.now)()) return err(422, "invalid_input", "capability_token has expired.");

    const dep = this.o.dependencies?.();
    if (dep && (!dep.redis || !dep.session_store))
      return err(503, "busy", "The agent service's event stream or session store is unreachable; try again later.");
    if (dep && !dep.policy) {
      return err(
        409,
        "test_mode",
        "Laravel's policy state is unavailable, so tools would be refused; nothing was started.",
        "policy_unavailable",
      );
    }

    if (this.active >= this.o.maxConcurrentSessions) return err(503, "busy", "The agent service is at its session limit.");

    const session = new StepSession(start, startCount, claims, { ...this.o.deps, anthropicApiKey: this.o.anthropicApiKey ?? "" });
    this.sessions.set(key, session);
    void session.done.then(() => {
      try {
        if (session.sessionId !== null) this.o.ledger.recordFinished(key);
      } catch (e) {
        this.log.error({ step_id: stepId, error: (e as Error).message }, "ledger write failed (finished)");
      }
      this.sessions.delete(key);
    });
    session.begin().catch(() => undefined);
    return this.answerFor(session, key);
  }

  private async answerFor(session: StepSession, key: string): Promise<Answer> {
    let a;
    try {
      a = await session.begin();
    } catch (e) {
      if (e instanceof StartFailed && e.code === "test_mode") return err(409, "test_mode", e.message, "policy_unavailable");
      // Nothing reached Laravel and no session id exists: a retry under the same key starts again.
      return err(500, "start_failed", (e as Error).message);
    }
    // Recorded before the answer leaves, so a repeat after a restart gets this session back.
    try {
      if (this.o.ledger.get(key)?.state !== "started") this.o.ledger.recordStarted(key, a.session_id, a.model);
    } catch (e) {
      this.log.error({ error: (e as Error).message }, "ledger write failed (started)");
    }
    return ok(a, () => session.acknowledged());
  }

  interrupt(stepId: string, startCount: number): Answer {
    const key = startKey(stepId, startCount);
    const live = this.sessions.get(key);
    // No session id yet (starting, or its start failed): that start never ran. Stop it, tombstone it,
    // and answer 404 so Laravel may release the reservation.
    if (live && live.sessionId === null) {
      live.stop("interrupted", "laravel");
      this.tombstone(key);
      return err(404, "not_found", "That start had not begun; it is stopped and tombstoned and will never run.");
    }
    if (live && live.state !== "finished") {
      live.stop("interrupted", "laravel");
      return ok({ state: "aborted" });
    }
    const recorded = this.o.ledger.get(key);
    if (recorded?.state === "started" || live) return ok({ state: "finished" });
    if (recorded?.state !== "tombstone") this.tombstone(key);
    return err(404, "not_found", "That start was never recorded; it is now tombstoned and will never run.");
  }

  private tombstone(key: string): void {
    // If this write fails the 404 must not be sent: a 404 releases the reservation.
    this.o.ledger.recordTombstone(key);
  }

  /** Stops every session (shutdown): reason `shutdown`, which never fails the step. */
  stopAll(): void {
    for (const s of this.sessions.values()) s.stop("shutdown", "service_stopping");
  }
}
