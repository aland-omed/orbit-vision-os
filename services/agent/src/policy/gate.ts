import type { CanUseTool, HookCallback, PermissionResult, SyncHookJSONOutput } from "@anthropic-ai/claude-agent-sdk";
import { PolicyStateSchema, type PolicyState } from "../contracts/policyState.js";
import type { DenialReason } from "../events/agentEvent.js";
import type { InternalApi } from "../laravel/internalApi.js";
import { z } from "zod";
import { canonicalUrl, hostMatches } from "../net/url.js";
import { canonicalJson } from "../tools/directorTools.js";
import type { ToolCallIds, ToolRegistry } from "../tools/registry.js";
import type { CapabilityClaims } from "./capability.js";

// The PreToolUse policy gate (docs/TOOL-PERMISSIONS.md, "Policy gate"). Laravel stays the
// enforcement point: every tool calls an endpoint that checks the token again. The gate refuses
// early, records the refusal as a `tool.denied` event and tells the model why, so a denied call
// never leaves the process. Rule 5 (publishing) is decided by Laravel inside the tool.
//
// Order: 1 scope (with subagent rules), 2 client isolation, 6 paused, 3 image budget, 4 domain
// policy. If the policy state cannot be read the call is denied with `policy_unavailable`.

export type Decision = { allow: true; updatedInput?: Record<string, unknown> } | { allow: false; reason: DenialReason; message: string };

export type CallContext = { toolUseId?: string | undefined; agentId?: string | undefined };

/** The SDK's subagent tool. Allowed only for subagents the step declared in `agents`. */
export const SUBAGENT_TOOL_NAMES = ["Agent", "Task"] as const;
/** The only inputs a subagent call may carry. */
export const SUBAGENT_INPUT_KEYS = ["description", "prompt", "subagent_type"] as const;

/**
 * Added by the SDK when `outputFormat` is set: the model calls it to return its structured output
 * (code.claude.com/docs/en/agent-sdk/structured-outputs, "Recognize the StructuredOutput tool
 * call"). Always allowed, also while paused, so a step can still report what it could not do.
 */
export const STRUCTURED_OUTPUT_TOOL = "StructuredOutput";

export const POLICY_STATE_TTL_MS = 2_000;

/** Reads Laravel's policy state for one step token, cached briefly; null when it cannot be read. */
export class PolicyStateSource {
  private cached: { at: number; state: PolicyState } | null = null;
  private inFlight: Promise<PolicyState | null> | null = null;

  constructor(
    private readonly api: InternalApi,
    private readonly capabilityToken: string,
    private readonly ttlMs: number = POLICY_STATE_TTL_MS,
    private readonly now: () => number = Date.now,
  ) {}

  async get(): Promise<PolicyState | null> {
    if (this.cached && this.now() - this.cached.at < this.ttlMs) return this.cached.state;
    this.inFlight ??= this.fetch().finally(() => {
      this.inFlight = null;
    });
    return this.inFlight;
  }

  private async fetch(): Promise<PolicyState | null> {
    const r = await this.api.call("GET", "/policy/state", this.capabilityToken);
    if (!r.ok) return null;
    const parsed = PolicyStateSchema.safeParse(r.data);
    if (!parsed.success) return null;
    this.cached = { at: this.now(), state: parsed.data };
    return parsed.data;
  }
}

/** The agency-level policy state (service token), cached briefly; for Director turns. */
export class AgencyPolicyStateSource {
  private cached: { at: number; state: PolicyState } | null = null;
  private inFlight: Promise<PolicyState | null> | null = null;

  constructor(
    private readonly api: InternalApi,
    private readonly ttlMs: number = POLICY_STATE_TTL_MS,
    private readonly now: () => number = Date.now,
  ) {}

  async get(): Promise<PolicyState | null> {
    if (this.cached && this.now() - this.cached.at < this.ttlMs) return this.cached.state;
    this.inFlight ??= (async () => {
      const r = await this.api.agencyPolicyState();
      const parsed = r.ok ? PolicyStateSchema.safeParse(r.data) : null;
      if (!parsed?.success) return null;
      this.cached = { at: this.now(), state: parsed.data };
      return parsed.data;
    })().finally(() => {
      this.inFlight = null;
    });
    return this.inFlight;
  }
}

export type GateOptions = {
  claims: CapabilityClaims;
  registry: ToolRegistry;
  /** Subagent names the step declared (`agents` in the start request). */
  agents: readonly string[];
  /** The step's role; only the researcher may nest subagents (depth 2, docs/AGENTS.md). */
  roleKey: string;
  policy: { get(): Promise<PolicyState | null> };
  /** The step's image budget: min(limits.image_budget_usd, the token's image_budget_usd). */
  imageBudgetUsd: number;
  /** Receives the tool_use_id of every allowed URL tool call (web_fetch's idempotency key). */
  callIds?: ToolCallIds;
  onDenied: (toolName: string, reason: DenialReason, message: string) => void;
};

export class PolicyGate {
  /** Image spend committed by allowed calls, at their estimate. Advisory: Laravel enforces the budget. */
  private imageCommittedUsd = 0;
  private readonly committed = new Set<string>();
  /** Depth of each known subagent (1 = started by the main thread). */
  private readonly depth = new Map<string, number>();
  /** Depths of subagent calls allowed but not yet started, in order (SubagentStart pops them). */
  private readonly pendingDepths: number[] = [];

  constructor(private readonly o: GateOptions) {}

  get imageSpentUsd(): number {
    return this.imageCommittedUsd;
  }

  get maxDepth(): number {
    return this.o.roleKey === "researcher" ? 2 : 1;
  }

  /** SubagentStart: the subagent takes the depth of the oldest allowed, unstarted call. */
  subagentStarted(agentId: string): void {
    this.depth.set(agentId, this.pendingDepths.shift() ?? this.maxDepth);
  }

  /** Rules 1 and 2: no I/O. */
  checkStatic(toolName: string, input: unknown, ctx: CallContext = {}): Decision {
    if (toolName === STRUCTURED_OUTPUT_TOOL) return { allow: true };
    if ((SUBAGENT_TOOL_NAMES as readonly string[]).includes(toolName)) return this.checkSubagent(input, ctx);

    const spec = this.o.registry.byQualifiedName(toolName);
    if (!spec) return deny("scope", `${toolName} is not an Orbit tool available to this step.`);
    if (!this.o.claims.scopes.includes(spec.scope)) return deny("scope", `This step's token lacks scope ${spec.scope}.`);

    if (this.o.claims.client_id !== "*") {
      const found = clientIds(input);
      if (found === null) return deny("client_isolation", "The input's client ids could not be checked.");
      if (isRecord(input)) {
        for (const f of spec.clientFields) {
          const v = input[f];
          if (v !== undefined && v !== null && typeof v !== "string") return deny("client_isolation", `${f} must be a client id.`);
        }
      }
      for (const value of found) {
        if (value.toLowerCase() !== this.o.claims.client_id) return deny("client_isolation", "client_id is outside this step's client.");
      }
    }
    return { allow: true };
  }

  private checkSubagent(input: unknown, ctx: CallContext): Decision {
    if (!isRecord(input) || Object.keys(input).some((k) => !(SUBAGENT_INPUT_KEYS as readonly string[]).includes(k))) {
      return deny("scope", "A subagent call may carry only description, prompt and subagent_type.");
    }
    const type = input["subagent_type"];
    if (typeof type !== "string" || !this.o.agents.includes(type))
      return deny("scope", "Only the subagents declared for this step may be started.");
    const callerDepth = ctx.agentId === undefined ? 0 : (this.depth.get(ctx.agentId) ?? this.maxDepth);
    if (callerDepth + 1 > this.maxDepth)
      return deny("scope", `Subagents may not start subagents beyond depth ${this.maxDepth} for this role.`);
    return { allow: true };
  }

  async check(toolName: string, input: unknown, ctx: CallContext = {}): Promise<Decision> {
    const first = this.checkStatic(toolName, input, ctx);
    if (!first.allow || toolName === STRUCTURED_OUTPUT_TOOL) return first;

    const state = await this.o.policy.get();
    if (!state) return deny("policy_unavailable", "The policy state could not be read from Laravel; tool calls are refused until it can.");
    if (state.ai_paused) return deny("paused", "AI work is paused by the owner.");
    if (state.client_paused) return deny("paused", "Work for this client is paused.");

    if ((SUBAGENT_TOOL_NAMES as readonly string[]).includes(toolName)) {
      if (ctx.toolUseId === undefined || !this.committed.has(ctx.toolUseId)) {
        const callerDepth = ctx.agentId === undefined ? 0 : (this.depth.get(ctx.agentId) ?? this.maxDepth);
        this.pendingDepths.push(callerDepth + 1);
        if (ctx.toolUseId !== undefined) this.committed.add(ctx.toolUseId);
      }
      return { allow: true };
    }

    const spec = this.o.registry.byQualifiedName(toolName);
    let estimate = 0;
    if (spec?.budget) {
      estimate = spec.budget.estimateUsd(input);
      const already = ctx.toolUseId !== undefined && this.committed.has(ctx.toolUseId);
      const remaining = this.o.imageBudgetUsd - this.imageCommittedUsd + (already ? estimate : 0);
      if (!Number.isFinite(estimate) || estimate < 0 || estimate > remaining + 1e-9) {
        return deny("budget", `The image budget left for this step (${Math.max(0, remaining).toFixed(4)} USD) does not cover this call.`);
      }
    }
    let updatedInput: Record<string, unknown> | undefined;
    if (spec?.urlField) {
      const raw = isRecord(input) ? input[spec.urlField] : undefined;
      const c = typeof raw === "string" ? canonicalUrl(raw) : null;
      if (!c?.ok || !hostMatches(c.url, state.web_domains)) {
        return deny(
          "domain_policy",
          "This URL is not a canonical http(s) URL on port 80 or 443 of a host on the research allowlist or the client's own domains.",
        );
      }
      updatedInput = { ...(input as Record<string, unknown>), [spec.urlField]: c.url.href };
      if (ctx.toolUseId !== undefined) this.o.callIds?.note(spec.name, c.url.href, ctx.toolUseId);
    }
    // The tool takes its idempotency key from the call's tool_use_id (see ToolCallIds), keyed on the parsed input.
    if ((spec?.budget || spec?.keyed) && ctx.toolUseId !== undefined) {
      const parsed = z.strictObject(spec.shape).safeParse(input);
      if (parsed.success) this.o.callIds?.note(spec.name, canonicalJson(parsed.data), ctx.toolUseId);
    }
    // Committed once per call (the hook and canUseTool both run check()), after every rule passed.
    if (spec?.budget && !(ctx.toolUseId !== undefined && this.committed.has(ctx.toolUseId))) {
      this.imageCommittedUsd += estimate;
      if (ctx.toolUseId !== undefined) this.committed.add(ctx.toolUseId);
    }
    return updatedInput ? { allow: true, updatedInput } : { allow: true };
  }

  /** `hooks.PreToolUse`. A denial blocks the call; an allow falls through to canUseTool. */
  readonly preToolUse: HookCallback = async (input, toolUseId) => {
    if (input.hook_event_name !== "PreToolUse") return {};
    const d = await this.check(input.tool_name, input.tool_input, { toolUseId: toolUseId ?? input.tool_use_id, agentId: input.agent_id });
    if (d.allow) {
      if (!d.updatedInput) return {};
      const out: SyncHookJSONOutput = { hookSpecificOutput: { hookEventName: "PreToolUse", updatedInput: d.updatedInput } };
      return out;
    }
    this.o.onDenied(input.tool_name, d.reason, d.message);
    const out: SyncHookJSONOutput = {
      hookSpecificOutput: {
        hookEventName: "PreToolUse",
        permissionDecision: "deny",
        permissionDecisionReason: `Denied (${d.reason}): ${d.message}`,
      },
    };
    return out;
  };

  /** `canUseTool`: the full check again, whether or not the hook ran. */
  readonly canUseTool: CanUseTool = async (toolName, input, options) => {
    const d = await this.check(toolName, input, { toolUseId: options.toolUseID, agentId: options.agentID });
    if (d.allow) return { behavior: "allow", updatedInput: d.updatedInput ?? input } satisfies PermissionResult;
    this.o.onDenied(toolName, d.reason, d.message);
    return { behavior: "deny", message: `Denied (${d.reason}): ${d.message}` } satisfies PermissionResult;
  };
}

function deny(reason: DenialReason, message: string): Decision {
  return { allow: false, reason, message };
}

function isRecord(v: unknown): v is Record<string, unknown> {
  return typeof v === "object" && v !== null && !Array.isArray(v);
}

const SINGLE = new Set(["client_id", "clientId", "clientid"]);
const LIST = new Set(["client_ids", "clientIds", "clientids"]);
const MAX_DEPTH = 6;

/**
 * Every client id in the input: keys `client_id`/`clientId` (one string) and `client_ids`/`clientIds`
 * (a list of strings), anywhere up to depth 6. Null when the input cannot be checked: nested too
 * deep, or a client field that is not a string (or a list of strings). The gate denies on null.
 */
export function clientIds(input: unknown, depth = 0): string[] | null {
  if (typeof input !== "object" || input === null) return [];
  if (depth > MAX_DEPTH) return null;
  const found: string[] = [];
  const entries: Array<[string, unknown]> = Array.isArray(input) ? input.map((v, i) => [String(i), v]) : Object.entries(input);
  for (const [k, v] of entries) {
    if (!Array.isArray(input) && SINGLE.has(k)) {
      if (v === null || v === undefined) continue;
      if (typeof v !== "string") return null;
      found.push(v);
    } else if (!Array.isArray(input) && LIST.has(k)) {
      if (v === null || v === undefined) continue;
      if (!Array.isArray(v) || v.some((x) => typeof x !== "string")) return null;
      found.push(...(v as string[]));
    } else {
      const inner = clientIds(v, depth + 1);
      if (inner === null) return null;
      found.push(...inner);
    }
  }
  return found;
}

export { hostAllowed } from "../net/url.js";
