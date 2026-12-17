import { chmodSync, mkdirSync, rmSync } from "node:fs";
import { join } from "node:path";
import type {
  AgentDefinition,
  HookCallback,
  HookCallbackMatcher,
  HookEvent,
  Options,
  SDKResultMessage,
  SessionStore,
} from "@anthropic-ai/claude-agent-sdk";
import { StepCompleteSchema, type StepComplete } from "../contracts/stepComplete.js";
import { RECOVERY_REASONS, StepFailSchema, type FailReason, type StepFail } from "../contracts/stepFail.js";
import type { StepStart } from "../contracts/stepStart.js";
import { stepEvent, type AgentEventType, type DenialReason, type StepEventContext } from "../events/agentEvent.js";
import { GatedEmitter, type EventSink } from "../events/sink.js";
import type { InternalApi } from "../laravel/internalApi.js";
import { startHeartbeat } from "../lifecycle/heartbeat.js";
import { stepLogger, type Log } from "../log.js";
import type { CapabilityClaims } from "../policy/capability.js";
import { PolicyGate, PolicyStateSource, STRUCTURED_OUTPUT_TOOL } from "../policy/gate.js";
import { buildOrbitServer, TOOL_PREFIX, ToolCallIds, type ToolContext, type ToolRegistry } from "../tools/registry.js";
import type { ReportOutbox } from "./outbox.js";
import { systemPromptFor, userPromptFor } from "./rolePrompt.js";
import { sessionEnv, SingleTurnInput, type QueryFn, type SessionQuery } from "./sdk.js";

export type SessionDeps = {
  queryFn: QueryFn;
  api: InternalApi;
  sink: EventSink;
  outbox: ReportOutbox;
  sessionStore?: SessionStore;
  registry: ToolRegistry;
  log: Log;
  anthropicApiKey: string;
  nativeSubscription?: { configDir: string; executable: string };
  internalApiUrl: string;
  scratchRoot: string;
  /** Parent of the per-start Claude config dirs (0700). */
  configDir: string;
  /** HOME of the Claude Code subprocess (0700). */
  homeDir: string;
  maxConcurrentSubagents: number;
  startTimeoutMs: number;
  /** After an interrupt, how long the SDK gets to emit its result before the session is aborted. */
  interruptGraceMs: number;
  heartbeatIntervalMs?: number;
  fetchImpl?: typeof fetch;
  /** Test only: safeFetch overrides for web_fetch. */
  safeFetchOptions?: ToolContext["safeFetchOptions"];
  /** The Images API client for image_generate / image_edit; absent means labelled test mode. */
  images?: ToolContext["images"];
  /** How long a session waits for its report's first attempt before it counts as done. */
  reportWaitMs?: number;
  /** Overrides the policy state source (tests). */
  policyFor?: (capabilityToken: string) => { get(): ReturnType<PolicyStateSource["get"]> };
};

export type SessionState = "starting" | "running" | "stopping" | "finished";

export type StartAnswer = { session_id: string; model: string };

/** Why a start did not happen; `code` is the answer's error code. */
export class StartFailed extends Error {
  constructor(
    message: string,
    readonly code: "start_failed" | "test_mode" = "start_failed",
  ) {
    super(message);
  }
}

const isPlainObject = (v: unknown): v is Record<string, unknown> => typeof v === "object" && v !== null && !Array.isArray(v);

/**
 * One role step: one SDK `query()` configured as docs/PRINCIPLES.md section 7 says, with streaming input so
 * that interrupt() works, its heartbeat, its deadline, its hooks (policy gate and events) and its
 * report to Laravel through the durable outbox when it ends.
 */
export class StepSession {
  state: SessionState = "starting";
  sessionId: string | null = null;
  model: string;
  /** Resolves when the session has ended and its report is in the outbox (and first sent). */
  readonly done: Promise<void>;

  private readonly abort = new AbortController();
  private readonly emitter: GatedEmitter;
  private readonly log: Log;
  private readonly gate: PolicyGate;
  private readonly policy: { get(): ReturnType<PolicyStateSource["get"]> };
  private readonly input: SingleTurnInput;
  private readonly configDir: string;
  private stopReason: { reason: FailReason; detail: string | null } | null = null;
  private q: SessionQuery | null = null;
  private stopHeartbeat: () => void = () => undefined;
  private deadlineTimer: NodeJS.Timeout | null = null;
  private resolveDone: () => void = () => undefined;
  private initWaiter: { resolve: (a: StartAnswer) => void; reject: (e: Error) => void } | null = null;
  private readonly callIds = new ToolCallIds();
  private readonly began: Promise<StartAnswer>;
  private begun = false;
  private toolsOk = 0;
  private toolsDenied = 0;
  private mirrorErrors = 0;
  private readonly activeChildren = new Set<string>();

  constructor(
    readonly start: StepStart,
    readonly startCount: number,
    readonly claims: CapabilityClaims,
    private readonly deps: SessionDeps,
  ) {
    this.model = start.model;
    this.done = new Promise((r) => (this.resolveDone = r));
    this.began = new Promise<StartAnswer>((resolve, reject) => (this.initWaiter = { resolve, reject }));
    // An unobserved rejection must not crash the process; callers observe it through begin().
    this.began.catch(() => undefined);
    this.emitter = new GatedEmitter(deps.sink);
    this.input = new SingleTurnInput(userPromptFor(start));
    this.configDir = join(deps.configDir, `${start.step_id}-${startCount}`);
    this.log = stepLogger(deps.log, {
      run_id: start.run_id,
      step_id: start.step_id,
      client_id: claims.client_id === "*" ? null : claims.client_id,
      start_count: startCount,
    });
    this.policy = deps.policyFor?.(start.capability_token) ?? new PolicyStateSource(deps.api, start.capability_token);
    this.gate = new PolicyGate({
      claims,
      registry: deps.registry,
      agents: Object.keys(start.agents),
      roleKey: start.role_key,
      policy: this.policy,
      imageBudgetUsd: Math.min(start.limits.image_budget_usd, claims.image_budget_usd ?? start.limits.image_budget_usd),
      callIds: this.callIds,
      onDenied: (tool, reason, message) => this.denied(tool, reason, message),
    });
  }

  private get clientId(): string | null {
    return this.claims.client_id === "*" ? null : this.claims.client_id;
  }

  private get outboxId(): string {
    return `${this.start.step_id}-${this.startCount}`;
  }

  /** The `query()` options for this step, exactly docs/PRINCIPLES.md section 7. */
  options(): Options {
    const s = this.start;
    const cwd = join(this.deps.scratchRoot, s.run_id);
    const toolCtx: ToolContext = {
      api: this.deps.api,
      policy: this.policy,
      callIds: this.callIds,
      ...(this.deps.safeFetchOptions ? { safeFetchOptions: this.deps.safeFetchOptions } : {}),
      ...(this.deps.images ? { images: this.deps.images } : {}),
      capabilityToken: s.capability_token,
      runId: s.run_id,
      stepId: s.step_id,
      clientId: this.claims.client_id === "*" ? null : this.claims.client_id,
      contextPackId: s.context_pack_id,
      log: this.log,
    };
    const hook = (h: HookCallback): HookCallbackMatcher[] => [{ hooks: [h] }];
    const hooks: Partial<Record<HookEvent, HookCallbackMatcher[]>> = {
      PreToolUse: hook(this.gate.preToolUse),
      PostToolUse: hook(this.onPostToolUse),
      PostToolUseFailure: hook(this.onPostToolUseFailure),
      SubagentStart: hook(this.onSubagentStart),
      SubagentStop: hook(this.onSubagentStop),
      Stop: hook(this.onStop),
    };
    const options: Options = {
      systemPrompt: systemPromptFor(s),
      model: s.model,
      effort: s.effort,
      // No built-in tools, except the subagent tool when the step declares subagents (the gate allows only those).
      tools: Object.keys(s.agents).length > 0 ? ["Agent"] : [],
      mcpServers: { orbit: buildOrbitServer(this.deps.registry.forScopes(this.claims.scopes), toolCtx) },
      strictMcpConfig: true,
      agents: agentDefinitions(s),
      hooks,
      permissionMode: "default",
      canUseTool: this.gate.canUseTool,
      outputFormat: { type: "json_schema", schema: sdkSchema(s.output_schema) },
      maxTurns: s.limits.max_turns,
      maxBudgetUsd: s.limits.max_budget_usd,
      abortController: this.abort,
      settingSources: [],
      ...(this.deps.nativeSubscription
        ? { settings: { forceLoginMethod: "claudeai" as const, syncClaudeAiPlugins: false, syncClaudeAiSkills: false } }
        : {}),
      cwd,
      env: sessionEnv({
        anthropicApiKey: this.deps.anthropicApiKey,
        roleKey: s.role_key,
        configDir: this.configDir,
        homeDir: this.deps.homeDir,
        maxConcurrentSubagents: this.deps.maxConcurrentSubagents,
        ...(this.deps.nativeSubscription ? { nativeConfigDir: this.deps.nativeSubscription.configDir } : {}),
      }),
      includePartialMessages: false,
    };
    if (this.deps.sessionStore) options.sessionStore = this.deps.sessionStore;
    return options;
  }

  /**
   * Starts the session; resolves with the SDK session id once its init message arrives. Before any
   * paid call, the policy state must be readable with this step's token (no paid session without
   * working tools); otherwise the start is refused as test mode.
   */
  begin(): Promise<StartAnswer> {
    if (this.begun) return this.began;
    this.begun = true;
    void this.run();
    return this.began;
  }

  private async run(): Promise<void> {
    try {
      const state = await this.policy.get();
      if (this.stopReason) {
        this.failInit(new StartFailed(`stopped before the session started (${this.stopReason.reason})`));
        return this.finish();
      }
      if (!state) {
        this.failInit(
          new StartFailed(
            "Laravel's policy state cannot be read with this step's token; the session would have no working tools.",
            "test_mode",
          ),
        );
        return this.finish();
      }
      const options = this.options();
      for (const dir of [options.cwd ?? this.deps.scratchRoot]) mkdirSync(dir, { recursive: true });
      for (const dir of [this.configDir, this.deps.homeDir]) {
        mkdirSync(dir, { recursive: true, mode: 0o700 });
        chmodSync(dir, 0o700);
      }
      this.log.info(
        {
          model: this.start.model,
          effort: this.start.effort,
          max_turns: this.start.limits.max_turns,
          max_budget_usd: this.start.limits.max_budget_usd,
        },
        "step session starting",
      );
      this.q = this.deps.queryFn({ prompt: this.input, options });
    } catch (e) {
      this.failInit(new StartFailed(`query() could not start: ${(e as Error).message}`));
      return this.finish();
    }
    const timer = setTimeout(() => {
      if (this.sessionId === null) {
        this.stopReason ??= { reason: "execution_error", detail: "init_timeout" };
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

  /** The start answer has been sent: Laravel stores the session id now, so events may flow. */
  acknowledged(): void {
    this.emitter.release();
  }

  /**
   * Ends the session early. The SDK first gets `interrupt()` and a grace period to emit its result
   * (which carries the spend); then the session is aborted.
   */
  stop(reason: FailReason, detail: string | null = null): void {
    if (this.state === "finished" || this.stopReason) return;
    this.stopReason = { reason, detail };
    this.log.info({ reason, detail }, "step session stopping");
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

  private async loop(): Promise<void> {
    let result: SDKResultMessage | null = null;
    let error: Error | null = null;
    let pendingChildrenAtResult = false;
    try {
      for await (const m of this.q ?? []) {
        if (m.type === "system" && m.subtype === "init") this.onInit(m.session_id, m.model);
        else if (m.type === "system" && m.subtype === "mirror_error") {
          this.mirrorErrors++;
          this.log.warn({ session_error: m.error }, "session store mirror_error");
        } else if (m.type === "result") {
          result = m;
          pendingChildrenAtResult = this.activeChildren.size > 0;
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
      this.stopHeartbeat();
      if (this.deadlineTimer) clearTimeout(this.deadlineTimer);
      // Every tool event of the session is written to the stream before Laravel gets the report.
      await this.emitter.drain();
      await this.report(result, error, pendingChildrenAtResult);
    } catch (e) {
      this.log.error({ error: (e as Error).message }, "building the step report failed; reporting unknown spend");
      await this.reportMinimal();
    } finally {
      this.finish();
    }
  }

  private onInit(sessionId: string, model: string): void {
    if (this.sessionId !== null) return;
    this.sessionId = sessionId;
    this.model = model || this.start.model;
    // Provisional report: if this process dies, the next boot reports the session from here.
    try {
      this.deps.outbox.hold({
        id: this.outboxId,
        kind: "fail",
        step_id: this.start.step_id,
        run_id: this.start.run_id,
        client_id: this.clientId,
        capability_token: this.start.capability_token,
        payload: this.unknownSpend("agent_restart", "process_died"),
      });
    } catch (e) {
      this.log.error({ error: (e as Error).message }, "could not hold the provisional report");
    }
    if (this.stopReason) return;
    this.state = "running";
    this.stopHeartbeat = startHeartbeat({
      internalApiUrl: this.deps.internalApiUrl,
      stepId: this.start.step_id,
      capabilityToken: this.start.capability_token,
      ...(this.deps.heartbeatIntervalMs ? { intervalMs: this.deps.heartbeatIntervalMs } : {}),
      ...(this.deps.fetchImpl ? { fetchImpl: this.deps.fetchImpl } : {}),
      onStop: (code) => this.stop("heartbeat_stop", code),
      onError: (e) => this.log.warn({ error: (e as Error).message }, "heartbeat failed; retrying on the next beat"),
    });
    this.deadlineTimer = setTimeout(() => this.stop("deadline", `${this.start.limits.deadline_s}s`), this.start.limits.deadline_s * 1000);
    this.deadlineTimer.unref();
    this.log.info({ session_id: sessionId, model: this.model }, "step session started");
    this.initWaiter?.resolve({ session_id: sessionId, model: this.model });
    this.initWaiter = null;
  }

  private failInit(e: Error): void {
    this.initWaiter?.reject(e);
    this.initWaiter = null;
  }

  private finish(): void {
    this.stopHeartbeat();
    if (this.deadlineTimer) clearTimeout(this.deadlineTimer);
    this.input.close();
    this.state = "finished";
    // The local transcript copy is pruned once the session store holds it.
    if (this.deps.sessionStore && this.mirrorErrors === 0) {
      try {
        rmSync(this.configDir, { recursive: true, force: true });
      } catch (e) {
        this.log.warn({ error: (e as Error).message }, "could not prune the local transcript copy");
      }
    }
    void this.emitter.drain().finally(() => this.resolveDone());
  }

  // ---- reporting -------------------------------------------------------------------------------

  private unknownSpend(reason: FailReason, detail: string | null, errors: string[] = []): StepFail {
    return StepFailSchema.parse({
      reason,
      detail,
      errors,
      spend_known: false,
      model_usage: {},
      total_cost_usd_estimate: 0,
      num_turns: 0,
      session_id: this.sessionId as string,
    });
  }

  private async reportMinimal(): Promise<void> {
    try {
      await this.enqueue("fail", this.unknownSpend(this.stopReason?.reason ?? "execution_error", "report_failed"));
    } catch (e) {
      this.log.error({ error: (e as Error).message }, "could not write the step report to the outbox");
    }
  }

  private async report(result: SDKResultMessage | null, error: Error | null, pendingChildrenAtResult: boolean): Promise<void> {
    const sessionId = this.sessionId as string;
    const costs = result ? costFields(result) : { model_usage: {}, total_cost_usd_estimate: 0, num_turns: 0 };

    if (!this.stopReason && result?.subtype === "success" && pendingChildrenAtResult) {
      // A background tail may still consume quota; observed usage is not its complete spend.
      this.abort.abort();
      await this.enqueue(
        "fail",
        StepFailSchema.parse({
          reason: "execution_error",
          detail: "pending_subagents",
          errors: [],
          spend_known: false,
          ...costs,
          session_id: sessionId,
        }),
      );
      return;
    }
    if (!this.stopReason && result?.subtype === "success" && isPlainObject(result.structured_output)) {
      if (this.toolsDenied > 0 && this.toolsOk === 0) {
        // Every tool call was denied: the output can only report denials, so it is no result.
        await this.enqueue(
          "fail",
          StepFailSchema.parse({
            reason: "tools_unavailable",
            detail: `${this.toolsDenied} denied, 0 succeeded`,
            errors: [],
            spend_known: true,
            ...costs,
            session_id: sessionId,
          }),
        );
        return;
      }
      const payload: StepComplete = StepCompleteSchema.parse({
        structured_output: result.structured_output,
        ...costs,
        session_id: sessionId,
      });
      await this.enqueue("complete", payload);
      return;
    }

    const reason: FailReason = this.stopReason?.reason ?? failReasonFor(result);
    const detail = this.stopReason?.detail ?? (result ? result.subtype : error ? "sdk_threw" : "no_result");
    const rawErrors: unknown =
      result && result.subtype !== "success" ? (result as { errors?: unknown }).errors : error ? [error.message] : [];
    const errors = Array.isArray(rawErrors) ? rawErrors.filter((e): e is string => typeof e === "string") : [];
    const payload: StepFail = StepFailSchema.parse({
      reason,
      detail: detail.slice(0, 200),
      errors: errors.slice(0, 10).map((e) => e.slice(0, 500)),
      spend_known: result !== null,
      ...costs,
      session_id: sessionId,
    });
    await this.enqueue("fail", payload);
  }

  private async enqueue(kind: "complete", payload: StepComplete): Promise<void>;
  private async enqueue(kind: "fail", payload: StepFail): Promise<void>;
  private async enqueue(kind: "complete" | "fail", payload: StepComplete | StepFail): Promise<void> {
    const base = {
      id: this.outboxId,
      step_id: this.start.step_id,
      run_id: this.start.run_id,
      client_id: this.clientId,
      capability_token: this.start.capability_token,
    };
    const entry =
      kind === "complete" ? { ...base, kind, payload: payload as StepComplete } : { ...base, kind, payload: payload as StepFail };
    const recovery = kind === "fail" && (RECOVERY_REASONS as readonly string[]).includes((payload as StepFail).reason);
    this.log.info({ report: kind, reason: kind === "fail" ? (payload as StepFail).reason : null, recovery }, "step report queued");
    // The first attempt is awaited (bounded) so the session counts as done when Laravel has it in
    // the common case; the outbox keeps retrying after that.
    const first = this.deps.outbox.put(entry);
    await Promise.race([first, new Promise((r) => setTimeout(r, this.deps.reportWaitMs ?? 15_000).unref())]);
  }

  // ---- hooks -> events -------------------------------------------------------------------------

  private ctx(): StepEventContext | null {
    if (!this.sessionId) return null;
    return { run_id: this.start.run_id, step_id: this.start.step_id, session_id: this.sessionId, role_key: this.start.role_key };
  }

  private emit(type: AgentEventType, summary: string, payload: Record<string, unknown>): void {
    const ctx = this.ctx();
    if (!ctx) return;
    try {
      this.emitter.emit(stepEvent(ctx, type, summary, payload));
    } catch (e) {
      this.log.error({ type, error: (e as Error).message }, "event not emitted: it fails the event schema");
    }
  }

  private denied(tool: string, reason: DenialReason, message: string): void {
    this.toolsDenied++;
    this.log.info({ tool, reason }, "tool denied by policy gate");
    this.emit("tool.denied", `${shortName(tool)} denied: ${reason}`, { tool, reason, message });
  }

  private readonly onPostToolUse: HookCallback = async (input) => {
    if (input.hook_event_name !== "PostToolUse") return {};
    // The SDK's own structured-output mechanism is not a step the agent chose (docs: skip it).
    if (input.tool_name === STRUCTURED_OUTPUT_TOOL) return {};
    const ok = !isErrorResponse(input.tool_response);
    if (ok) this.toolsOk++;
    this.emit("tool.invoked", `${shortName(input.tool_name)} ${ok ? "returned" : "returned an error"}`, {
      tool: input.tool_name,
      ok,
      duration_ms: input.duration_ms ?? null,
      ...(input.agent_id ? { subagent_id: input.agent_id } : {}),
    });
    return {};
  };

  private readonly onPostToolUseFailure: HookCallback = async (input) => {
    if (input.hook_event_name !== "PostToolUseFailure" || input.tool_name === STRUCTURED_OUTPUT_TOOL) return {};
    this.emit("tool.invoked", `${shortName(input.tool_name)} failed`, {
      tool: input.tool_name,
      ok: false,
      duration_ms: input.duration_ms ?? null,
    });
    return {};
  };

  private readonly onSubagentStart: HookCallback = async (input) => {
    if (input.hook_event_name !== "SubagentStart") return {};
    this.activeChildren.add(input.agent_id);
    this.gate.subagentStarted(input.agent_id);
    this.emit("subagent.started", `Subagent ${input.agent_type} started`, { name: input.agent_type, agent_id: input.agent_id });
    return {};
  };

  private readonly onSubagentStop: HookCallback = async (input) => {
    if (input.hook_event_name !== "SubagentStop") return {};
    this.activeChildren.delete(input.agent_id);
    this.emit("subagent.completed", `Subagent ${input.agent_type} finished`, { name: input.agent_type, agent_id: input.agent_id });
    return {};
  };

  private readonly onStop: HookCallback = async (input) => {
    if (input.hook_event_name === "Stop") this.log.info({}, "step session stop hook");
    return {};
  };
}

// ---- helpers -----------------------------------------------------------------------------------

/**
 * The SDK validates `outputFormat` schemas as JSON Schema draft-07 and rejects a schema that
 * declares a newer `$schema` (code.claude.com/docs/en/agent-sdk/structured-outputs). Laravel
 * composes a 2020-12 schema and validates the completion against it in full, so the declaration is
 * dropped for the SDK copy only.
 */
export function sdkSchema(schema: Record<string, unknown>): Record<string, unknown> {
  const { $schema: _declared, ...rest } = schema;
  return rest;
}

function agentDefinitions(s: StepStart): Record<string, AgentDefinition> {
  const out: Record<string, AgentDefinition> = {};
  for (const [name, a] of Object.entries(s.agents)) {
    const def: AgentDefinition = { description: a.description, prompt: a.prompt };
    if (a.tools) def.tools = a.tools;
    if (a.model) def.model = a.model;
    if (a.maxTurns) def.maxTurns = a.maxTurns;
    if (a.effort) def.effort = a.effort;
    out[name] = def;
  }
  return out;
}

function shortName(tool: string): string {
  return tool.startsWith(TOOL_PREFIX) ? tool.slice(TOOL_PREFIX.length) : tool;
}

function isErrorResponse(r: unknown): boolean {
  return isPlainObject(r) && r["isError"] === true;
}

const nonNegInt = (v: unknown): number => (typeof v === "number" && Number.isFinite(v) && v >= 0 ? Math.floor(v) : 0);
const nonNeg = (v: unknown): number => (typeof v === "number" && Number.isFinite(v) && v >= 0 ? v : 0);

/** Cost fields shared by step_complete and step_fail; SDK figures are estimates (docs/PRINCIPLES.md section 7). */
export function costFields(r: SDKResultMessage): Pick<StepComplete, "usage" | "model_usage" | "total_cost_usd_estimate" | "num_turns"> {
  const usage: Record<string, number> = {};
  for (const [k, v] of Object.entries(isPlainObject(r.usage) ? r.usage : {})) {
    if (typeof v === "number" && Number.isInteger(v) && v >= 0) usage[k] = v;
  }
  const modelUsage: StepComplete["model_usage"] = {};
  for (const [model, u] of Object.entries(isPlainObject(r.modelUsage) ? r.modelUsage : {})) {
    if (model === "" || !isPlainObject(u)) continue;
    modelUsage[model] = {
      inputTokens: nonNegInt(u["inputTokens"]),
      outputTokens: nonNegInt(u["outputTokens"]),
      cacheReadInputTokens: nonNegInt(u["cacheReadInputTokens"]),
      cacheCreationInputTokens: nonNegInt(u["cacheCreationInputTokens"]),
      webSearchRequests: nonNegInt(u["webSearchRequests"]),
      costUSD: nonNeg(u["costUSD"]),
    };
  }
  return { usage, model_usage: modelUsage, total_cost_usd_estimate: nonNeg(r.total_cost_usd), num_turns: nonNegInt(r.num_turns) };
}

function failReasonFor(r: SDKResultMessage | null): FailReason {
  if (!r) return "execution_error";
  switch (r.subtype) {
    case "error_max_turns":
      return "max_turns";
    case "error_max_budget_usd":
      return "max_budget";
    case "error_max_structured_output_retries":
      return "structured_output_retries";
    case "success":
      return "no_structured_output";
    default:
      return "execution_error";
  }
}
