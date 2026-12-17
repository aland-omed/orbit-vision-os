import type { CanUseTool, HookCallback, PermissionResult, SyncHookJSONOutput } from "@anthropic-ai/claude-agent-sdk";
import type { CallContext, PolicyGate } from "../policy/gate.js";
import { DIRECTOR_WRITE_TOOLS, inputKey } from "../tools/directorTools.js";
import { TOOL_PREFIX } from "../tools/registry.js";

// The policy gate of a Director turn (docs/TOOL-PERMISSIONS.md, "Director turn token"). It runs
// the shared PolicyGate (rule 1 scope against the turn token, rule 6 paused, policy_unavailable;
// rule 2 passes a `*` token) and adds the per-turn limits Laravel enforces too (L4):
//
// - `run_create`: at most RUNS_PER_TURN distinct requests per turn (a repeat of the same input is
//   the same idempotent run and does not count), reason `turn_run_limit`;
// - write tools (`run_create`, `run_stop`, `approval_request`): at most WRITES_PER_MINUTE per turn
//   token in any 60 s, reason `throttled`.
//
// A denial while AI is paused (or with the policy state unreadable) stops the turn: the Director
// must not keep working while the owner has paused AI. Laravel remains the enforcement point.

export const RUNS_PER_TURN = 3;
export const WRITES_PER_MINUTE = 30;

/** A DenialReason of the shared gate, or `turn_run_limit` / `throttled` from the per-turn limits. */
export type DirectorDenial = string;

export type DirectorGateOptions = {
  gate: PolicyGate;
  onDenied: (tool: string, reason: DirectorDenial, message: string) => void;
  now?: () => number;
};

type Decision = { allow: true } | { allow: false; reason: DirectorDenial; message: string };

const short = (tool: string): string => (tool.startsWith(TOOL_PREFIX) ? tool.slice(TOOL_PREFIX.length) : tool);
const isWrite = (tool: string): boolean => (DIRECTOR_WRITE_TOOLS as readonly string[]).includes(short(tool));

export class DirectorGate {
  private readonly runKeys = new Set<string>();
  private readonly writes: number[] = [];
  /** Calls already counted (the hook and canUseTool both check the same call). */
  private readonly counted = new Set<string>();
  private readonly now: () => number;

  constructor(private readonly o: DirectorGateOptions) {
    this.now = o.now ?? Date.now;
  }

  get runsRequested(): number {
    return this.runKeys.size;
  }

  async check(toolName: string, input: unknown, ctx: CallContext = {}): Promise<Decision> {
    const already = ctx.toolUseId !== undefined && this.counted.has(ctx.toolUseId);
    const limit = already ? null : this.limit(toolName, input);
    if (limit) return limit;
    const d = await this.o.gate.check(toolName, input, ctx);
    if (!d.allow) return { allow: false, reason: d.reason, message: d.message };
    if (!already) this.count(toolName, input, ctx.toolUseId);
    return { allow: true };
  }

  private limit(toolName: string, input: unknown): Decision | null {
    const name = short(toolName);
    if (name === "run_create" && this.runKeys.size >= RUNS_PER_TURN && !this.runKeys.has(runKey(input))) {
      return { allow: false, reason: "turn_run_limit", message: `A Director turn may start at most ${RUNS_PER_TURN} runs.` };
    }
    if (isWrite(toolName)) {
      const since = this.now() - 60_000;
      while (this.writes.length > 0 && (this.writes[0] ?? 0) <= since) this.writes.shift();
      if (this.writes.length >= WRITES_PER_MINUTE)
        return { allow: false, reason: "throttled", message: `At most ${WRITES_PER_MINUTE} write tool calls per minute.` };
    }
    return null;
  }

  private count(toolName: string, input: unknown, toolUseId: string | undefined): void {
    if (toolUseId !== undefined) this.counted.add(toolUseId);
    if (short(toolName) === "run_create") this.runKeys.add(runKey(input));
    if (isWrite(toolName)) this.writes.push(this.now());
  }

  readonly preToolUse: HookCallback = async (input, toolUseId) => {
    if (input.hook_event_name !== "PreToolUse") return {};
    const d = await this.check(input.tool_name, input.tool_input, { toolUseId: toolUseId ?? input.tool_use_id, agentId: input.agent_id });
    if (d.allow) return {};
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

  readonly canUseTool: CanUseTool = async (toolName, input, options) => {
    const d = await this.check(toolName, input, { toolUseId: options.toolUseID, agentId: options.agentID });
    if (d.allow) return { behavior: "allow", updatedInput: input } satisfies PermissionResult;
    this.o.onDenied(toolName, d.reason, d.message);
    return { behavior: "deny", message: `Denied (${d.reason}): ${d.message}` } satisfies PermissionResult;
  };
}

/** The run_create request as its tool sends it (same normalisation, so the same key). */
function runKey(input: unknown): string {
  if (typeof input !== "object" || input === null) return inputKey("run_create", input);
  const i = input as Record<string, unknown>;
  const w = (typeof i["window"] === "object" && i["window"] !== null ? i["window"] : {}) as Record<string, unknown>;
  return inputKey("run_create", {
    definition_key: i["definition_key"],
    client_id: typeof i["client_id"] === "string" ? i["client_id"].toLowerCase() : i["client_id"],
    window: { from: w["from"], to: w["to"] },
    ...(i["note"] ? { note: i["note"] } : {}),
  });
}
