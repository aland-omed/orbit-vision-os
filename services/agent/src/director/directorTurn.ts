import { chmodSync, mkdirSync, rmSync } from "node:fs";
import { join } from "node:path";
import type {
  HookCallback,
  HookCallbackMatcher,
  HookEvent,
  Options,
  SDKAssistantMessage,
  SDKPartialAssistantMessage,
  SDKResultMessage,
  SessionStore,
} from "@anthropic-ai/claude-agent-sdk";
import type { DeltaResult, StopReason } from "../contracts/directorDelta.js";
import type { DirectorTurnStart } from "../contracts/directorTurn.js";
import type { PolicyState } from "../contracts/policyState.js";
import type { InternalApi } from "../laravel/internalApi.js";
import type { Log } from "../log.js";
import type { CapabilityClaims } from "../policy/capability.js";
import { AgencyPolicyStateSource, PolicyGate } from "../policy/gate.js";
import { sessionEnv, SingleTurnInput, type QueryFn, type SessionQuery } from "../runner/sdk.js";
import { StartFailed } from "../runner/stepSession.js";
import { buildOrbitServer, type ToolContext, type ToolRegistry } from "../tools/registry.js";
import type { DeltaOutbox } from "./deltaOutbox.js";
import { DirectorGate } from "./directorGate.js";
import type { DirectorLedger } from "./directorLedger.js";
import { directorSystemPrompt, directorUserMessage } from "./directorPrompt.js";
import { TurnDeltas } from "./turnDeltas.js";

// One Director turn (docs/AGENTS.md "Director session", docs/PROTOCOLS.md section 10).
//
// The Director is one SDK session per user, its transcript in the Postgres session store. Each
// turn is one query() call on that session: streaming input holding the turn's user message (so
// interrupt() works), `resume` with the stored session id (never `forkSession`), and its own
// options: the turn's capability token behind the orbit tools and the policy gate, `maxTurns` and
// `maxBudgetUsd` from the turn's limits, an abort controller and the turn's deadline. A query()
// kept open across turns would not give that: `maxBudgetUsd` counts the whole call's spend and
// never resets per turn, and the tools would stay bound to the first turn's token
// (code.claude.com/docs/en/agent-sdk/cost-tracking, "Track costs in streaming input mode").
//
// SDK messages become deltas: top-level text in order (thinking never), a card only from a tool
// result, and a terminal `done` or `error` with the turn's own spend.

export type DirectorDeps = {
  queryFn: QueryFn;
  api: InternalApi;
  outbox: DeltaOutbox;
  ledger: DirectorLedger;
  sessionStore?: SessionStore;
  registry: ToolRegistry;
  log: Log;
  anthropicApiKey: string;
  nativeSubscription?: { configDir: string; executable: string };
  scratchRoot: string;
  configDir: string;
  homeDir: string;
  maxConcurrentSubagents: number;
  startTimeoutMs: number;
  interruptGraceMs: number;
  textFlushMs?: number;
  /** Overrides the policy state source (tests). */
  policyFor?: (capabilityToken: string) => { get(): Promise<PolicyState | null> };
};

export type TurnState = "starting" | "running" | "stopping" | "finished";
export type TurnStopReason = "interrupted" | "deadline" | "paused" | "turn_not_running" | "token_refused" | "shutdown";
export type TurnAnswer = { turn_id: string; session_id: string; model: string };

/** Error codes Laravel maps to its own messages (docs/PROTOCOLS.md section 10, L11). */
const STOP_CODES: Record<TurnStopReason, { code: string; stop: StopReason; message: string }> = {
  interrupted: { code: "interrupted", stop: "interrupted", message: "The turn was interrupted." },
  deadline: { code: "deadline", stop: "deadline", message: "The turn reached its deadline." },
  paused: { code: "interrupted", stop: "interrupted", message: "AI work was paused; the turn stopped." },
  turn_not_running: { code: "interrupted", stop: "interrupted", message: "Laravel ended the turn; it stopped." },
  token_refused: { code: "interrupted", stop: "interrupted", message: "The turn's capability token was refused; it stopped." },
  shutdown: { code: "execution_error", stop: "interrupted", message: "The agent service stopped during the turn." },
};

const BASELINE_ATTEMPTS = 3;
const nonNeg = (v: unknown): number => (typeof v === "number" && Number.isFinite(v) && v >= 0 ? v : 0);
const nonNegInt = (v: unknown): number => Math.floor(nonNeg(v));

export class DirectorTurnSession {
  state: TurnState = "starting";
  sessionId: string | null = null;
  model: string;
  readonly done: Promise<void>;
  readonly deltas: TurnDeltas;

  private readonly abort = new AbortController();
  private readonly input: SingleTurnInput;
  private readonly configDir: string;
  private readonly cwd: string;
  private readonly policy: { get(): Promise<PolicyState | null> };
  private readonly gate: DirectorGate;
  private readonly log: Log;
  private readonly cards = new Set<string>();
  private stopReason: TurnStopReason | null = null;
  private q: SessionQuery | null = null;
  private deadlineTimer: NodeJS.Timeout | null = null;
  private resolveDone: () => void = () => undefined;
  private initWaiter: { resolve: (a: TurnAnswer) => void; reject: (e: Error) => void } | null = null;
  private readonly began: Promise<TurnAnswer>;
  private begun = false;
  private readyAt: number | null = null;
  private resolveReady: () => void = () => undefined;
  private readonly ready: Promise<void>;
  private partialText = false;
  private mirrorErrors = 0;

  constructor(
    readonly start: DirectorTurnStart,
    readonly claims: CapabilityClaims,
    private readonly deps: DirectorDeps,
  ) {
    this.model = start.model;
    this.done = new Promise((r) => (this.resolveDone = r));
    this.began = new Promise<TurnAnswer>((resolve, reject) => (this.initWaiter = { resolve, reject }));
    this.began.catch(() => undefined);
    this.ready = new Promise((r) => (this.resolveReady = r));
    this.log = deps.log.child({ user_id: start.user_id, turn_id: start.turn_id });
    this.input = new SingleTurnInput(directorUserMessage(start));
    this.deltas = new TurnDeltas(deps.outbox, start.stream_key, start.turn_id, this.log, deps.textFlushMs);
    this.configDir = join(deps.configDir, `director-${start.turn_id}`);
    // A stable working directory per user: the session store's projectKey encodes it, and resume
    // must run from the same one (code.claude.com/docs/en/agent-sdk/session-storage).
    this.cwd = join(deps.scratchRoot, "director", start.user_id.toLowerCase());
    // Agency-level state with the service token: Laravel refuses the turn token until the turn runs.
    this.policy = deps.policyFor?.(start.capability_token) ?? new AgencyPolicyStateSource(deps.api);
    this.gate = new DirectorGate({
      gate: new PolicyGate({
        claims,
        registry: deps.registry,
        agents: [],
        roleKey: "director",
        policy: this.policy,
        imageBudgetUsd: 0,
        onDenied: () => undefined,
      }),
      onDenied: (tool, reason) => {
        this.log.info({ tool, reason }, "director tool denied by the policy gate");
        if (reason === "paused") this.stop("paused");
      },
    });
  }

  get userId(): string {
    return this.start.user_id.toLowerCase();
  }

  get turnId(): string {
    return this.start.turn_id.toLowerCase();
  }

  /** The `query()` options of this turn: docs/PRINCIPLES.md section 7, the documented option names only. */
  options(): Options {
    const s = this.start;
    const toolCtx: ToolContext = {
      api: this.deps.api,
      capabilityToken: s.capability_token,
      runId: null,
      stepId: null,
      clientId: null,
      contextPackId: null,
      log: this.log,
      director: {
        turnId: this.turnId,
        ready: () => this.ready,
        sinceReadyMs: () => (this.readyAt === null ? null : Date.now() - this.readyAt),
        onCard: (card) => this.onCard(card.card_id),
        onRefused: (code) => this.stop(code === "paused" ? "paused" : code === "turn_not_running" ? "turn_not_running" : "token_refused"),
      },
    };
    const hook = (h: HookCallback): HookCallbackMatcher[] => [{ hooks: [h] }];
    const hooks: Partial<Record<HookEvent, HookCallbackMatcher[]>> = {
      PreToolUse: hook(this.gate.preToolUse),
      PostToolUse: hook(this.onPostToolUse),
      PostToolUseFailure: hook(this.onPostToolUse),
      Stop: hook(this.onStop),
    };
    const options: Options = {
      systemPrompt: directorSystemPrompt(s.limits),
      model: s.model,
      effort: s.effort,
      tools: [],
      mcpServers: { orbit: buildOrbitServer(this.deps.registry.forScopes(this.claims.scopes), toolCtx) },
      strictMcpConfig: true,
      agents: {},
      hooks,
      permissionMode: "default",
      canUseTool: this.gate.canUseTool,
      maxTurns: s.limits.max_turns,
      maxBudgetUsd: s.limits.max_budget_usd,
      abortController: this.abort,
      settingSources: [],
      ...(this.deps.nativeSubscription
        ? { settings: { forceLoginMethod: "claudeai" as const, syncClaudeAiPlugins: false, syncClaudeAiSkills: false } }
        : {}),
      cwd: this.cwd,
      env: sessionEnv({
        anthropicApiKey: this.deps.anthropicApiKey,
        roleKey: "director",
        configDir: this.configDir,
        homeDir: this.deps.homeDir,
        maxConcurrentSubagents: this.deps.maxConcurrentSubagents,
        ...(this.deps.nativeSubscription ? { nativeConfigDir: this.deps.nativeSubscription.configDir } : {}),
      }),
      includePartialMessages: true,
    };
    // Resume the user's one session by its stored id; never fork it (docs/PRINCIPLES.md section 7).
    if (s.session_id) options.resume = s.session_id;
    if (this.deps.sessionStore) options.sessionStore = this.deps.sessionStore;
    return options;
  }

  begin(): Promise<TurnAnswer> {
    if (this.begun) return this.began;
    this.begun = true;
    void this.run();
    return this.began;
  }

  /** The start answer has been sent: Laravel marks the turn running, so deltas and tools may flow. */
  acknowledged(): void {
    if (this.readyAt !== null) return;
    this.readyAt = Date.now();
    this.deltas.release();
    this.resolveReady();
  }

  /** Ends the turn early: interrupt() first (its result carries the spend), abort after the grace. */
  stop(reason: TurnStopReason): void {
    if (this.state === "finished" || this.stopReason) return;
    this.stopReason = reason;
    this.log.info({ reason }, "director turn stopping");
    if (this.sessionId === null) {
      this.failInit(new StartFailed(`stopped before the session started (${reason})`));
      this.input.close();
      this.abort.abort();
      return;
    }
    this.state = "stopping";
    const q = this.q;
    void (async () => {
      try {
        await q?.interrupt();
      } catch {
        // already ending
      }
    })();
    setTimeout(() => {
      if (this.state !== "finished") {
        this.input.close();
        this.abort.abort();
      }
    }, this.deps.interruptGraceMs).unref();
  }

  private async run(): Promise<void> {
    try {
      const state = await this.policy.get();
      if (this.stopReason) {
        this.failInit(new StartFailed(`stopped before the session started (${this.stopReason})`));
        return this.finish();
      }
      if (!state) {
        this.failInit(new StartFailed("Laravel's policy state cannot be read; the turn's tools would not work.", "test_mode"));
        return this.finish();
      }
      const options = this.options();
      mkdirSync(this.cwd, { recursive: true });
      for (const dir of [this.configDir, this.deps.homeDir]) {
        mkdirSync(dir, { recursive: true, mode: 0o700 });
        chmodSync(dir, 0o700);
      }
      this.log.info(
        {
          model: this.start.model,
          effort: this.start.effort,
          resume: this.start.session_id !== null,
          max_turns: this.start.limits.max_turns,
          max_budget_usd: this.start.limits.max_budget_usd,
        },
        "director turn starting",
      );
      this.q = this.deps.queryFn({ prompt: this.input, options });
    } catch (e) {
      this.failInit(new StartFailed(`query() could not start: ${(e as Error).message}`));
      return this.finish();
    }
    const timer = setTimeout(() => {
      if (this.sessionId === null) {
        this.failInit(new StartFailed("the SDK sent no init message in time"));
        this.input.close();
        this.abort.abort();
      }
    }, this.deps.startTimeoutMs);
    try {
      await this.loop();
    } finally {
      clearTimeout(timer);
    }
  }

  private async loop(): Promise<void> {
    let result: SDKResultMessage | null = null;
    let error: Error | null = null;
    try {
      for await (const m of this.q ?? []) {
        if (m.type === "system" && m.subtype === "init") this.onInit(m.session_id, m.model);
        else if (m.type === "system" && m.subtype === "mirror_error") {
          this.mirrorErrors++;
          this.log.warn({ session_error: m.error }, "session store mirror_error");
        } else if (m.type === "stream_event") this.onStreamEvent(m);
        else if (m.type === "assistant") this.onAssistant(m);
        else if (m.type === "result") {
          result = m;
          break;
        }
      }
    } catch (e) {
      error = e instanceof Error ? e : new Error(String(e));
    } finally {
      this.input.close();
    }
    if (this.sessionId === null) {
      this.failInit(new StartFailed(error ? `the SDK failed before init: ${error.message}` : "the SDK ended before init"));
      return this.finish();
    }
    try {
      this.end(result, error);
    } catch (e) {
      this.log.error({ error: (e as Error).message }, "building the terminal delta failed");
      this.deltas.end({ type: "error", error: { code: "execution_error", message: "The turn ended without a readable result." } });
    } finally {
      this.finish();
    }
  }

  private onInit(sessionId: string, model: string): void {
    if (this.sessionId !== null) return;
    this.sessionId = sessionId;
    this.model = model || this.start.model;
    if (this.start.session_id && sessionId !== this.start.session_id)
      this.log.warn({}, "the resumed Director session reported a different session id; Orbit never forks, so it is stored as the new one");
    if (this.stopReason) return;
    this.state = "running";
    this.deadlineTimer = setTimeout(() => this.stop("deadline"), this.start.limits.deadline_s * 1000);
    this.deadlineTimer.unref();
    this.log.info({ model: this.model, resumed: this.start.session_id !== null }, "director turn started");
    this.initWaiter?.resolve({ turn_id: this.turnId, session_id: sessionId, model: this.model });
    this.initWaiter = null;
  }

  private onStreamEvent(m: SDKPartialAssistantMessage): void {
    if (m.parent_tool_use_id !== null) return;
    const ev = m.event;
    if (ev.type === "content_block_start" && ev.content_block.type === "text") this.deltas.textBlockStart();
    else if (ev.type === "content_block_delta" && ev.delta.type === "text_delta") {
      this.partialText = true;
      this.deltas.text(ev.delta.text);
    }
    // thinking_delta, signature_delta, input_json_delta: never forwarded (rule 2).
  }

  private onAssistant(m: SDKAssistantMessage): void {
    if (m.parent_tool_use_id !== null) return;
    // Text already forwarded from partial stream events is not sent again.
    if (!this.partialText) {
      for (const block of m.message.content) {
        if (block.type !== "text") continue;
        this.deltas.textBlockStart();
        this.deltas.text(block.text);
      }
    }
    this.partialText = false;
  }

  private onCard(cardId: string): void {
    if (this.cards.has(cardId)) return;
    this.cards.add(cardId);
    this.deltas.card(cardId);
  }

  /**
   * The turn's own spend: a resumed query() reports the session's earlier spend too, so it is the
   * total minus the session's baseline. Null when the baseline is not trusted (an earlier turn was
   * interrupted, or a baseline write failed): the spend is then unknown (`spend_known: false` in
   * the log), never a guess that could count the earlier spend twice.
   */
  private spend(r: SDKResultMessage, stop: StopReason): DeltaResult | null {
    const total = nonNeg(r.total_cost_usd);
    const sessionId = this.sessionId as string;
    if (this.deps.ledger.baselineUnknown(sessionId)) {
      this.log.warn(
        { spend_known: false, total_cost_usd: total },
        "the session's cost baseline is not trusted; this turn's spend is unknown",
      );
      return null;
    }
    const base = this.deps.ledger.baseline(sessionId) ?? 0;
    // If the restored total is lower than the recorded baseline, the restore did not carry it:
    // the whole figure is then reported (an over-estimate rather than lost spend, rule 7).
    const own = total >= base ? total - base : total;
    const model = /^[a-z0-9.-]{1,64}$/.test(this.model) ? this.model : null;
    return {
      num_turns: nonNegInt(r.num_turns),
      total_cost_usd_estimate: Math.min(1000, Math.round(own * 1e6) / 1e6),
      model,
      stop_reason: stop,
    };
  }

  /**
   * Writes the turn's terminal delta and, only once it is durable (fsynced to the outbox or taken
   * by Redis), the session's cost baseline. A crash in between leaves the baseline marked unknown,
   * so the next turn reports an unknown spend rather than counting this one twice. A turn that was
   * stopped never records a baseline: whether the SDK saved its total in the transcript is unproven
   * (docs/LIMITATIONS.md), so the baseline stays unknown until the next normal turn.
   */
  private terminate(
    result: SDKResultMessage | null,
    body: (spend: DeltaResult | null) => Parameters<TurnDeltas["end"]>[0],
    stop: StopReason,
  ): void {
    const sessionId = this.sessionId as string;
    const spend = result ? this.spend(result, stop) : null;
    const record = result !== null && this.stopReason === null;
    if (result) this.markUnknown(sessionId);
    const t = this.deltas.end(body(spend));
    if (!record || !result) return;
    const total = nonNeg(result.total_cost_usd);
    if (t.durableNow) this.writeBaseline(sessionId, total);
    else
      void t.durable.then((ok) => {
        if (ok) this.writeBaseline(sessionId, total);
        else this.log.warn({ spend_known: false }, "the terminal delta was never durable; the cost baseline stays unknown");
      });
  }

  private markUnknown(sessionId: string): void {
    try {
      this.deps.ledger.recordBaselineUnknown(sessionId);
    } catch (e) {
      this.log.error({ error: (e as Error).message }, "could not record that the session's cost baseline is unknown");
    }
  }

  /** Two retries; if the write still fails the baseline stays marked unknown (next spend_known: false). */
  private writeBaseline(sessionId: string, total: number): void {
    for (let attempt = 1; attempt <= BASELINE_ATTEMPTS; attempt++) {
      try {
        this.deps.ledger.recordBaseline(sessionId, total);
        return;
      } catch (e) {
        this.log.error({ attempt, error: (e as Error).message }, "could not record the session's cost baseline");
      }
    }
    this.markUnknown(sessionId);
  }

  private end(result: SDKResultMessage | null, error: Error | null): void {
    if (this.stopReason) {
      const s = STOP_CODES[this.stopReason];
      this.terminate(
        result,
        (spend) => ({ type: "error", error: { code: s.code, message: s.message }, ...(spend ? { result: spend } : {}) }),
        s.stop,
      );
      return;
    }
    if (!result) {
      this.log.warn({ error: error?.message ?? null }, "director turn ended without a result; its spend is unknown");
      this.deltas.end({ type: "error", error: { code: "execution_error", message: "The turn ended without a result." } });
      return;
    }
    if (result.subtype === "success" && !result.is_error) {
      this.terminate(
        result,
        (spend) =>
          spend
            ? { type: "done", result: spend }
            : // Execution succeeded even when a reliable monetary estimate is unavailable.
              { type: "done", spend_known: false },
        "end_turn",
      );
      return;
    }
    const [code, stop, message]: [string, StopReason, string] =
      result.subtype === "error_max_turns"
        ? ["max_turns", "max_turns", "The turn reached its turn limit."]
        : result.subtype === "error_max_budget_usd"
          ? ["max_budget", "max_budget", "The turn reached its budget."]
          : ["execution_error", "interrupted", "The turn ended with an error."];
    this.terminate(result, (spend) => ({ type: "error", error: { code, message }, ...(spend ? { result: spend } : {}) }), stop);
  }

  private failInit(e: Error): void {
    this.initWaiter?.reject(e);
    this.initWaiter = null;
  }

  private finish(): void {
    if (this.deadlineTimer) clearTimeout(this.deadlineTimer);
    this.input.close();
    this.deltas.flush();
    this.state = "finished";
    if (this.deps.sessionStore && this.mirrorErrors === 0) {
      try {
        rmSync(this.configDir, { recursive: true, force: true });
      } catch (e) {
        this.log.warn({ error: (e as Error).message }, "could not prune the local transcript copy");
      }
    }
    this.resolveDone();
  }

  private readonly onPostToolUse: HookCallback = async (input) => {
    if (input.hook_event_name === "PostToolUse" || input.hook_event_name === "PostToolUseFailure")
      this.log.info({ tool: input.tool_name, ok: input.hook_event_name === "PostToolUse" }, "director tool returned");
    return {};
  };

  private readonly onStop: HookCallback = async (input) => {
    if (input.hook_event_name === "Stop") this.log.info({}, "director turn stop hook");
    return {};
  };
}
