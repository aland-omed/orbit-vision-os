import { randomUUID } from "node:crypto";
import type {
  HookCallbackMatcher,
  HookEvent,
  HookInput,
  McpServerConfig,
  Options,
  SDKMessage,
  SDKUserMessage,
} from "@anthropic-ai/claude-agent-sdk";
import { Client } from "@modelcontextprotocol/sdk/client/index.js";
import { InMemoryTransport } from "@modelcontextprotocol/sdk/inMemory.js";
import { firstPromptText, type QueryFn, type SessionQuery } from "../runner/sdk.js";

// A stand-in for the SDK's `query()` used by every test without ANTHROPIC_API_KEY. It replays a
// script the way the SDK would and exercises the real pieces of a session: the PreToolUse and
// PostToolUse hooks (including `updatedInput`), canUseTool, and the real in-process MCP server
// (`createSdkMcpServer` + `tool()`), reached through an MCP client over an in-memory transport, so
// Zod input validation and the Laravel calls are the production code paths. Like the SDK,
// interrupt() works only in streaming input mode. Messages are minimal shapes of the SDK types.

export type FakeStep =
  | { kind: "tool"; name: string; input: Record<string, unknown>; agentId?: string }
  /**
   * Assistant text. With `includePartialMessages` it is streamed first as `stream_event` text
   * deltas of `chunk` characters (default 16), then delivered as the assembled assistant message,
   * as the SDK does.
   */
  | { kind: "text"; text: string; chunk?: number }
  /** A thinking block, streamed and delivered like text; it must never reach the user (rule 2). */
  | { kind: "thinking"; text: string }
  | { kind: "subagent"; agentType: string; agentId: string; phase: "start" | "stop" }
  /** The SDK's StructuredOutput tool call, through the hooks like any tool (no MCP). */
  | { kind: "structured"; input: Record<string, unknown> }
  /** Blocks until interrupt() or abort. */
  | { kind: "wait" }
  | { kind: "throw"; message: string }
  | { kind: "sleep"; ms: number };

export type ToolSeen = { name: string; input: Record<string, unknown>; denied: string | null; isError: boolean; text: string };

export type FakeResult =
  | { subtype: "success"; structured_output: unknown }
  | {
      subtype: "error_max_turns" | "error_max_budget_usd" | "error_max_structured_output_retries" | "error_during_execution";
      errors?: unknown;
    };

/** What the fake "model" remembers of its session: every user message, tool result and reply. */
export type FakeHistory = Array<{ role: "user" | "assistant" | "tool"; text: string }>;

export type FakeTurnContext = { prompt: string; history: FakeHistory; resumed: boolean };

/** One user turn of a streaming-input session: its steps, its result and what it spends. */
export type FakeTurn = {
  steps?: FakeStep[] | ((ctx: FakeTurnContext) => FakeStep[]);
  result?: FakeResult | ((seen: ToolSeen[]) => FakeResult);
  costUsd?: number;
};

export type FakeScript = {
  sessionId?: string;
  model?: string;
  /**
   * Streaming multi-turn: each user message read from the prompt runs the next turn and yields
   * its own result message. As in the SDK, `total_cost_usd` and `modelUsage` are running totals
   * for the query() call plus what a resumed session restored (code.claude.com/docs/en/agent-sdk/
   * cost-tracking, "Track costs in streaming input mode"). Without `turns`, the script is one turn.
   */
  turns?: FakeTurn[];
  /** No init message at all (the start must fail and leave nothing recorded). */
  noInit?: boolean;
  initDelayMs?: number;
  throwBeforeInit?: string;
  /** End the stream after the steps without any result message. */
  noResult?: boolean;
  /** Ignore interrupt(): only an abort ends the session (no result, spend unknown). */
  ignoreInterrupt?: boolean;
  steps?: FakeStep[];
  result?: FakeResult | ((seen: ToolSeen[]) => FakeResult);
  costUsd?: number;
  /** Entries mirrored to options.sessionStore, as the SDK's transcript mirror would. */
  transcript?: Array<{ type: string; uuid?: string; [k: string]: unknown }>;
};

export type FakeCall = {
  /** The first user message. */
  prompt: string;
  /** Every user message read, in order (streaming multi-turn). */
  prompts: string[];
  streaming: boolean;
  options: Options;
  seen: ToolSeen[];
  interrupted: boolean;
  /** The session id the call ran under (the resumed one, or a new one). */
  sessionId: string | null;
  /** History restored on resume, before this call's own turns. */
  restored: FakeHistory;
};

/** The SDK's projectKey: the working directory with every non-alphanumeric character as `-`. */
export const projectKeyFor = (cwd: string): string => cwd.replace(/[^A-Za-z0-9]/g, "-");

/** Transcript entry the fake mirrors to the session store with each turn's running cost. */
const COST_ENTRY = "orbit-fake-cost";

type FakeMemory = Map<string, { history: FakeHistory; totalUsd: number }>;

export function fakeQuery(script: FakeScript | ((n: number) => FakeScript)): QueryFn & { calls: FakeCall[]; memory: FakeMemory } {
  const calls: FakeCall[] = [];
  // Sessions this fake process remembers when no session store is configured.
  const memory: FakeMemory = new Map();
  const fn = ((params: { prompt: string | AsyncIterable<SDKUserMessage>; options: Options }): SessionQuery => {
    const s = typeof script === "function" ? script(calls.length) : script;
    const call: FakeCall = {
      prompt: "",
      prompts: [],
      streaming: typeof params.prompt !== "string",
      options: params.options,
      seen: [],
      interrupted: false,
      sessionId: null,
      restored: [],
    };
    calls.push(call);
    return new FakeSession(s, call, params.prompt, memory);
  }) as QueryFn & { calls: FakeCall[]; memory: FakeMemory };
  fn.calls = calls;
  fn.memory = memory;
  return fn;
}

class FakeSession implements SessionQuery {
  private wake: (() => void) | null = null;
  private sessionId: string;
  private history: FakeHistory = [];
  private totalUsd = 0;
  private messageN = 0;

  constructor(
    private readonly s: FakeScript,
    private readonly call: FakeCall,
    private readonly prompt: string | AsyncIterable<SDKUserMessage>,
    private readonly memory: FakeMemory,
  ) {
    this.sessionId = s.sessionId ?? randomUUID();
  }

  /**
   * `resume`: the transcript comes from the session store when one is configured (as the SDK
   * loads it before spawning, code.claude.com/docs/en/agent-sdk/session-storage), else from this
   * fake's memory. An unknown session fails before init, as the CLI does.
   */
  private async restore(): Promise<void> {
    const o = this.call.options;
    if (!o.resume) return;
    if (o.forkSession) throw new Error("the fake refuses forkSession: Orbit never forks");
    this.sessionId = o.resume;
    if (o.sessionStore) {
      const entries = await o.sessionStore.load({ projectKey: projectKeyFor(o.cwd ?? ""), sessionId: o.resume });
      if (!entries) throw new Error(`No conversation found with session ID: ${o.resume}`);
      for (const e of entries) {
        if (e.type === COST_ENTRY && typeof e["total"] === "number") this.totalUsd = e["total"];
        else if ((e.type === "user" || e.type === "assistant" || e.type === "tool") && typeof e["text"] === "string")
          this.history.push({ role: e.type, text: e["text"] });
      }
    } else {
      const m = this.memory.get(o.resume);
      if (!m) throw new Error(`No conversation found with session ID: ${o.resume}`);
      this.history = [...m.history];
      this.totalUsd = m.totalUsd;
    }
    this.call.restored = [...this.history];
  }

  private async mirror(entries: Array<{ type: string; [k: string]: unknown }>): Promise<void> {
    const o = this.call.options;
    if (o.sessionStore) {
      await o.sessionStore.append(
        { projectKey: projectKeyFor(o.cwd ?? ""), sessionId: this.sessionId },
        entries.map((e) => ({ uuid: randomUUID(), ...e })),
      );
    }
    this.memory.set(this.sessionId, { history: [...this.history], totalUsd: this.totalUsd });
  }

  interrupt(): Promise<unknown> {
    if (!this.call.streaming) return Promise.reject(new Error("interrupt() is only available in streaming input mode"));
    if (this.s.ignoreInterrupt) return Promise.resolve(undefined);
    this.call.interrupted = true;
    this.wake?.();
    return Promise.resolve(undefined);
  }

  [Symbol.asyncIterator](): AsyncIterator<SDKMessage> {
    return this.run();
  }

  private async *run(): AsyncGenerator<SDKMessage> {
    const o = this.call.options;
    const signal = o.abortController?.signal;
    const aborted = (): boolean => signal?.aborted === true;
    const abortError = (): Error => Object.assign(new Error("aborted by user"), { name: "AbortError" });

    const multi = this.s.turns !== undefined;
    // Streaming input: user messages are read one at a time, as the SDK reads its input stream.
    const it = typeof this.prompt === "string" ? null : this.prompt[Symbol.asyncIterator]();
    let stringUsed = false;
    const nextPrompt = async (): Promise<string | null> => {
      if (typeof this.prompt === "string") {
        if (stringUsed) return null;
        stringUsed = true;
        return this.prompt;
      }
      const r = await it?.next();
      if (!r || r.done) return null;
      const content = r.value.message.content;
      return typeof content === "string" ? content : JSON.stringify(content);
    };

    let prompt: string | null;
    if (multi) {
      prompt = await nextPrompt();
      this.call.prompt = prompt ?? "";
    } else {
      this.call.prompt = await firstPromptText(this.prompt);
      prompt = this.call.prompt;
    }
    if (prompt !== null) this.call.prompts.push(prompt);
    if (this.s.initDelayMs) await this.sleep(this.s.initDelayMs, signal);
    if (this.s.throwBeforeInit) throw new Error(this.s.throwBeforeInit);
    if (multi) await this.restore();
    if (aborted()) throw abortError();
    if (this.s.noInit) {
      await this.waitFor(signal, true);
      throw abortError();
    }
    this.call.sessionId = this.sessionId;
    yield msg({
      type: "system",
      subtype: "init",
      session_id: this.sessionId,
      model: this.s.model ?? o.model ?? "fake-model",
      tools: ["StructuredOutput"],
      mcp_servers: [{ name: "orbit", status: "connected", source: "sdk" }],
    });

    if (this.s.transcript && o.sessionStore) {
      await o.sessionStore.append({ projectKey: "fake-project", sessionId: this.sessionId }, this.s.transcript);
    }

    const turns: FakeTurn[] = this.s.turns ?? [
      {
        ...(this.s.steps ? { steps: this.s.steps } : {}),
        ...(this.s.result ? { result: this.s.result } : {}),
        ...(this.s.costUsd !== undefined ? { costUsd: this.s.costUsd } : {}),
      },
    ];
    const model = this.s.model ?? o.model ?? "fake-model";
    let callOwnUsd = 0;
    const mcp = await connect(o.mcpServers?.["orbit"]);
    try {
      for (let t = 0; t < turns.length; t++) {
        if (t > 0) {
          prompt = await nextPrompt();
          if (prompt === null) return;
          this.call.prompts.push(prompt);
        }
        const turn = turns[t] ?? {};
        if (multi) this.history.push({ role: "user", text: prompt ?? "" });
        const transcript: Array<{ type: string; [k: string]: unknown }> = multi ? [{ type: "user", text: prompt ?? "" }] : [];
        const steps =
          typeof turn.steps === "function"
            ? turn.steps({ prompt: prompt ?? "", history: [...this.history], resumed: Boolean(o.resume) })
            : turn.steps;
        const seenBefore = this.call.seen.length;
        for (const step of steps ?? []) {
          if (aborted()) throw abortError();
          if (this.call.interrupted) break;
          if (step.kind === "throw") throw new Error(step.message);
          if (step.kind === "sleep") await this.sleep(step.ms, signal);
          if (step.kind === "wait") {
            await this.waitFor(signal, this.s.ignoreInterrupt === true);
            if (aborted()) throw abortError();
            break;
          }
          if (step.kind === "text" || step.kind === "thinking") {
            yield* this.block(step.kind, step.text, step.kind === "text" ? (step.chunk ?? 16) : 16);
            if (step.kind === "text") {
              this.history.push({ role: "assistant", text: step.text });
              transcript.push({ type: "assistant", text: step.text });
            }
          }
          if (step.kind === "subagent") {
            const event: HookEvent = step.phase === "start" ? "SubagentStart" : "SubagentStop";
            await runHooks(o, event, {
              ...base(this.sessionId),
              hook_event_name: event,
              agent_id: step.agentId,
              agent_type: step.agentType,
              ...(step.phase === "stop" ? { stop_hook_active: false, agent_transcript_path: "" } : {}),
            } as HookInput);
          }
          if (step.kind === "tool") {
            const seen = await this.tool(step, mcp, signal ?? new AbortController().signal);
            this.call.seen.push(seen);
            if (multi && !seen.denied) {
              this.history.push({ role: "tool", text: seen.text });
              transcript.push({ type: "tool", text: seen.text });
            }
          }
          if (step.kind === "structured")
            this.call.seen.push(
              await this.tool({ name: "StructuredOutput", input: step.input }, null, signal ?? new AbortController().signal),
            );
        }
        if (aborted()) throw abortError();
        if (this.s.noResult) return;

        const turnCost = turn.costUsd ?? 0.0123;
        callOwnUsd += turnCost;
        this.totalUsd += turnCost;
        // Running totals for the call plus restored spend (cost-tracking docs); usage is per turn.
        const costs = {
          num_turns: 2 + (steps?.length ?? 0),
          total_cost_usd: multi ? this.totalUsd : turnCost,
          usage: {
            input_tokens: 1200,
            output_tokens: 340,
            cache_read_input_tokens: 0,
            cache_creation_input_tokens: 0,
            server_tool_use: { web_search_requests: 0 },
          },
          modelUsage: {
            [model]: {
              inputTokens: 1200,
              outputTokens: 340,
              cacheReadInputTokens: 0,
              cacheCreationInputTokens: 0,
              webSearchRequests: 0,
              costUSD: multi ? this.totalUsd : turnCost,
              contextWindow: 200000,
              maxOutputTokens: 32000,
            },
          },
        };
        if (multi) {
          transcript.push({ type: COST_ENTRY, total: this.totalUsd });
          await this.mirror(transcript);
        }
        if (this.call.interrupted) {
          yield msg({
            type: "result",
            subtype: "error_during_execution",
            is_error: true,
            errors: ["interrupted"],
            session_id: this.sessionId,
            ...costs,
          });
          if (!multi) return;
          this.call.interrupted = false;
          continue;
        }
        // maxBudgetUsd counts only this call's own spend, never restored totals.
        if (multi && o.maxBudgetUsd !== undefined && callOwnUsd > o.maxBudgetUsd) {
          yield msg({ type: "result", subtype: "error_max_budget_usd", is_error: true, errors: [], session_id: this.sessionId, ...costs });
          continue;
        }
        const raw =
          turn.result ??
          (multi
            ? { subtype: "success" as const, structured_output: null }
            : { subtype: "success" as const, structured_output: envelope("done") });
        const r = typeof raw === "function" ? raw(this.call.seen.slice(seenBefore)) : raw;
        if (r.subtype === "success") {
          yield msg({
            type: "result",
            subtype: "success",
            is_error: false,
            result: multi ? (this.history.filter((h) => h.role === "assistant").at(-1)?.text ?? "") : "",
            ...(r.structured_output === null ? {} : { structured_output: r.structured_output }),
            session_id: this.sessionId,
            ...costs,
          });
        } else {
          yield msg({ type: "result", subtype: r.subtype, is_error: true, errors: r.errors ?? [], session_id: this.sessionId, ...costs });
        }
      }
    } finally {
      await mcp?.close();
    }
  }

  /** A text or thinking block: partial stream events when asked for, then the assistant message. */
  private *block(kind: "text" | "thinking", text: string, chunk: number): Generator<SDKMessage> {
    const id = `msg_fake_${++this.messageN}`;
    if (this.call.options.includePartialMessages) {
      const ev = (event: Record<string, unknown>) =>
        msg({ type: "stream_event", event, parent_tool_use_id: null, session_id: this.sessionId });
      yield ev({ type: "message_start", message: { id, type: "message", role: "assistant", content: [], model: "fake" } });
      yield ev({
        type: "content_block_start",
        index: 0,
        content_block: kind === "text" ? { type: "text", text: "" } : { type: "thinking", thinking: "" },
      });
      const cps = Array.from(text);
      for (let i = 0; i < cps.length; i += Math.max(1, chunk)) {
        const piece = cps.slice(i, i + Math.max(1, chunk)).join("");
        yield ev({
          type: "content_block_delta",
          index: 0,
          delta: kind === "text" ? { type: "text_delta", text: piece } : { type: "thinking_delta", thinking: piece },
        });
      }
      yield ev({ type: "content_block_stop", index: 0 });
    }
    yield msg({
      type: "assistant",
      parent_tool_use_id: null,
      session_id: this.sessionId,
      message: {
        id,
        type: "message",
        role: "assistant",
        model: "fake",
        content: [kind === "text" ? { type: "text", text } : { type: "thinking", thinking: text, signature: "sig" }],
        stop_reason: null,
        usage: { input_tokens: 10, output_tokens: 1 },
      },
    });
  }

  private async tool(
    step: { name: string; input: Record<string, unknown>; agentId?: string },
    mcp: Client | null,
    signal: AbortSignal,
  ): Promise<ToolSeen> {
    const o = this.call.options;
    const toolUseId = `toolu_${randomUUID()}`;
    let input = step.input;
    const pre = await runHooks(o, "PreToolUse", {
      ...base(this.sessionId),
      hook_event_name: "PreToolUse",
      tool_name: step.name,
      tool_input: input,
      tool_use_id: toolUseId,
      ...(step.agentId ? { agent_id: step.agentId } : {}),
    });
    const denial = pre.find((r) => r.hookSpecificOutput?.permissionDecision === "deny");
    if (denial)
      return { name: step.name, input, denied: denial.hookSpecificOutput?.permissionDecisionReason ?? "denied", isError: true, text: "" };
    for (const r of pre) if (r.hookSpecificOutput?.updatedInput) input = r.hookSpecificOutput.updatedInput;

    const perm = o.canUseTool
      ? await o.canUseTool(step.name, input, {
          signal,
          toolUseID: toolUseId,
          requestId: toolUseId,
          ...(step.agentId ? { agentID: step.agentId } : {}),
        })
      : { behavior: "allow" as const };
    if (perm && perm.behavior === "deny") return { name: step.name, input, denied: perm.message, isError: true, text: "" };
    if (perm && perm.behavior === "allow" && perm.updatedInput) input = perm.updatedInput;

    const started = Date.now();
    let response: { content: Array<{ type: string; text?: string }>; isError?: boolean };
    if (step.name === "StructuredOutput") {
      response = { content: [{ type: "text", text: "Structured output provided successfully" }] };
    } else if (!mcp || !step.name.startsWith("mcp__orbit__")) {
      response = { content: [{ type: "text", text: `No such tool available: ${step.name}` }], isError: true };
    } else {
      response = (await mcp.callTool({ name: step.name.slice("mcp__orbit__".length), arguments: input })) as typeof response;
    }
    await runHooks(o, "PostToolUse", {
      ...base(this.sessionId),
      hook_event_name: "PostToolUse",
      tool_name: step.name,
      tool_input: input,
      tool_response: response,
      tool_use_id: toolUseId,
      duration_ms: Date.now() - started,
      ...(step.agentId ? { agent_id: step.agentId } : {}),
    });
    return {
      name: step.name,
      input,
      denied: null,
      isError: response.isError === true,
      text: response.content.map((c) => c.text ?? "").join(""),
    };
  }

  private waitFor(signal: AbortSignal | undefined, abortOnly = false): Promise<void> {
    return new Promise((resolve) => {
      if ((!abortOnly && this.call.interrupted) || signal?.aborted) return resolve();
      if (!abortOnly) this.wake = resolve;
      signal?.addEventListener("abort", () => resolve(), { once: true });
    });
  }

  private sleep(ms: number, signal: AbortSignal | undefined): Promise<void> {
    return new Promise((resolve) => {
      const t = setTimeout(resolve, ms);
      signal?.addEventListener(
        "abort",
        () => {
          clearTimeout(t);
          resolve();
        },
        { once: true },
      );
    });
  }
}

function base(sessionId: string) {
  return { session_id: sessionId, transcript_path: "", cwd: "" };
}

function msg(m: Record<string, unknown>): SDKMessage {
  return {
    uuid: randomUUID(),
    duration_ms: 1,
    duration_api_ms: 1,
    stop_reason: null,
    permission_denials: [],
    ...m,
  } as unknown as SDKMessage;
}

type HookOut = {
  hookSpecificOutput?: { permissionDecision?: string; permissionDecisionReason?: string; updatedInput?: Record<string, unknown> };
};

async function runHooks(o: Options, event: HookEvent, input: HookInput): Promise<HookOut[]> {
  const matchers: HookCallbackMatcher[] = o.hooks?.[event] ?? [];
  const out: HookOut[] = [];
  for (const m of matchers) {
    for (const h of m.hooks)
      out.push(
        (await h(input, "tool_use_id" in input ? String(input.tool_use_id) : undefined, {
          signal: new AbortController().signal,
        })) as HookOut,
      );
  }
  return out;
}

async function connect(server: McpServerConfig | undefined): Promise<Client | null> {
  if (!server || server.type !== "sdk" || !("instance" in server)) return null;
  const [a, b] = InMemoryTransport.createLinkedPair();
  await server.instance.connect(a);
  const client = new Client({ name: "fake-sdk", version: "0.0.0" });
  await client.connect(b);
  return client;
}

/** A valid structured output envelope (docs/PROTOCOLS.md section 4). */
export function envelope(
  summary: string,
  extra: Partial<Record<"output" | "open_questions" | "evidence", unknown>> = {},
): Record<string, unknown> {
  return { summary_for_next_role: summary, output: {}, evidence: [], confidence: "medium", open_questions: [], requests: [], ...extra };
}
