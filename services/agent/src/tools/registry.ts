import { createSdkMcpServer, tool, type McpSdkServerConfigWithInstance } from "@anthropic-ai/claude-agent-sdk";
import type { CallToolResult } from "@modelcontextprotocol/sdk/types.js";
import { z } from "zod";
import type { PolicyState } from "../contracts/policyState.js";
import type { ApiResult, InternalApi } from "../laravel/internalApi.js";
import type { Log } from "../log.js";
import type { SafeFetchOptions } from "../net/safeFetch.js";
import type { ImagesRuntime } from "./imageTools.js";

// The in-process MCP server `orbit` (docs/TOOL-PERMISSIONS.md). Each tool has a Zod input shape,
// one capability scope and one Laravel `/internal/v1` endpoint it calls with the step's capability
// token. The model sees the tools as `mcp__orbit__<name>`.

export const SERVER_NAME = "orbit";
export const SERVER_VERSION = "0.1.0";
export const TOOL_PREFIX = `mcp__${SERVER_NAME}__`;

export type ToolContext = {
  api: InternalApi;
  /** The step's token, or the current Director turn's own token (never reused across turns). */
  capabilityToken: string;
  /** Null for a Director turn, which has no run, step or context pack. */
  runId: string | null;
  stepId: string | null;
  clientId: string | null;
  contextPackId: string | null;
  log: Log;
  /** Policy state of the step's token (web allowlist for web_fetch). Absent on a Director turn. */
  policy?: { get(): Promise<PolicyState | null> };
  /** Tool-use ids the gate saw, so a tool can key its idempotency on the call (see ToolCallIds). */
  callIds?: ToolCallIds;
  /** Test only: safeFetch overrides (resolver, address policy, connect port, byte cap). */
  safeFetchOptions?: Partial<Omit<SafeFetchOptions, "allowedDomains">>;
  /** The Images API client of image_generate / image_edit; absent means labelled test mode. */
  images?: ImagesRuntime;
  /** Set only on a Director turn (src/director/directorTools.ts). */
  director?: DirectorToolHooks;
};

/** How a Director tool reaches its turn: the card channel and the stop signals. */
export type DirectorToolHooks = {
  turnId: string;
  /** Resolves once the turn's start answer has been sent (Laravel marks the turn running then). */
  ready(): Promise<void>;
  /** Milliseconds since ready() resolved; null before. */
  sinceReadyMs(): number | null;
  /** A card Laravel returned in this tool result, already validated against the card schema. */
  onCard(card: { card_id: string; type: string; turn_id: string }): void;
  /** Laravel refused the turn (409 paused, 409 turn_not_running, 401): the turn must stop. */
  onRefused(code: string): void;
};

/**
 * The MCP `extra` argument of an in-process tool handler does not document the model's
 * `tool_use_id` (docs/LIMITATIONS.md). The policy gate does see it (PreToolUse / canUseTool), so
 * for tools that need a per-call idempotency key it notes `(tool, canonical input) -> tool_use_id`
 * here and the handler takes it back. Calls with the same tool and input are served in order.
 */
export class ToolCallIds {
  private readonly queues = new Map<string, string[]>();
  private readonly seen = new Set<string>();

  note(tool: string, input: string, toolUseId: string): void {
    if (this.seen.has(toolUseId)) return; // the hook and canUseTool both run the gate
    this.seen.add(toolUseId);
    const k = `${tool}\u0000${input}`;
    this.queues.set(k, [...(this.queues.get(k) ?? []), toolUseId]);
  }

  take(tool: string, input: string): string | null {
    const k = `${tool}\u0000${input}`;
    const q = this.queues.get(k);
    const id = q?.shift() ?? null;
    if (q?.length === 0) this.queues.delete(k);
    return id;
  }
}

type Input<S extends z.ZodRawShape> = z.infer<z.ZodObject<S>>;

export type ToolDefinition<S extends z.ZodRawShape> = {
  name: string;
  description: string;
  scope: string;
  shape: S;
  /** Rule 2: input fields that name a client. The gate also scans every client id key. */
  clientFields?: Array<keyof S & string>;
  /** Rule 3: a tool that spends from the step's image budget estimates the call before it runs. */
  budget?: { kind: "image"; estimateUsd: (input: Input<S>) => number };
  /** The tool keys its Laravel write on the call's tool_use_id (see ToolCallIds), so the gate notes the id. */
  keyed?: boolean;
  /**
   * Rule 4: the input field holding a URL whose host must pass the domain policy. Such a tool
   * returns fetched text only through toolUntrusted(); anything else is replaced by an error.
   */
  urlField?: keyof S & string;
  handler: (input: Input<S>, ctx: ToolContext) => Promise<CallToolResult>;
};

/** A tool with its input type erased; inputs are re-parsed against the shape before use. */
export type ToolSpec = {
  name: string;
  description: string;
  scope: string;
  shape: z.ZodRawShape;
  clientFields: string[];
  budget?: { kind: "image"; estimateUsd: (input: unknown) => number };
  keyed?: boolean;
  urlField?: string;
  handler: (input: unknown, ctx: ToolContext) => Promise<CallToolResult>;
};

export function defineTool<S extends z.ZodRawShape>(d: ToolDefinition<S>): ToolSpec {
  const schema = z.strictObject(d.shape);
  const budget = d.budget;
  return {
    name: d.name,
    description: d.description,
    scope: d.scope,
    shape: d.shape,
    clientFields: d.clientFields ?? [],
    ...(d.urlField ? { urlField: d.urlField } : {}),
    ...(d.keyed ? { keyed: true } : {}),
    ...(budget
      ? {
          budget: {
            kind: budget.kind,
            // An input the tool would refuse cannot be estimated: treat it as unaffordable.
            estimateUsd: (input: unknown) => {
              const p = schema.safeParse(input);
              return p.success ? budget.estimateUsd(p.data) : Number.POSITIVE_INFINITY;
            },
          },
        }
      : {}),
    handler: async (input, ctx) => {
      const p = schema.safeParse(input);
      if (!p.success)
        return toolError("invalid_input", p.error.issues.map((i) => `${i.path.join(".") || "input"}: ${i.message}`).join("; "));
      const result = await d.handler(p.data, ctx);
      if (d.urlField && !result.isError && !isUntrustedResult(result)) {
        ctx.log.error({ tool: d.name }, "fetched content returned without the untrusted wrapper; withheld");
        return toolError("tool_failed", "The tool returned fetched content without the untrusted-source wrapper; it was withheld.");
      }
      return result;
    },
  };
}

export class ToolRegistry {
  private readonly specs = new Map<string, ToolSpec>();

  constructor(specs: ToolSpec[]) {
    for (const s of specs) {
      if (this.specs.has(s.name)) throw new Error(`duplicate tool ${s.name}`);
      this.specs.set(s.name, s);
    }
  }

  /** The spec for a model-facing name (`mcp__orbit__context_read`), or null for anything else. */
  byQualifiedName(qualified: string): ToolSpec | null {
    if (!qualified.startsWith(TOOL_PREFIX)) return null;
    return this.specs.get(qualified.slice(TOOL_PREFIX.length)) ?? null;
  }

  /** Tools the token's scopes allow; only these are registered on a session's server. */
  forScopes(scopes: readonly string[]): ToolSpec[] {
    return [...this.specs.values()].filter((s) => scopes.includes(s.scope));
  }

  qualifiedNames(scopes: readonly string[]): string[] {
    return this.forScopes(scopes).map((s) => `${TOOL_PREFIX}${s.name}`);
  }
}

export function buildOrbitServer(specs: ToolSpec[], ctx: ToolContext): McpSdkServerConfigWithInstance {
  return createSdkMcpServer({
    name: SERVER_NAME,
    version: SERVER_VERSION,
    // Documented on createSdkMcpServer: keep the tools in the initial prompt rather than deferring
    // them behind tool search, so the model always sees its orbit tools.
    alwaysLoad: true,
    tools: specs.map((s) =>
      tool(s.name, s.description, s.shape, async (args) => {
        try {
          return await s.handler(args, ctx);
        } catch (e) {
          ctx.log.error({ tool: s.name, error: (e as Error).message }, "tool handler threw");
          return toolError("tool_failed", "The tool failed inside the agent service.");
        }
      }),
    ),
  });
}

/** A JSON tool result. Objects stay JSON; nothing is flattened into prompt text. */
export function toolJson(data: unknown): CallToolResult {
  return { content: [{ type: "text", text: JSON.stringify(data) }] };
}

export function toolError(code: string, message: string): CallToolResult {
  return { content: [{ type: "text", text: JSON.stringify({ error: { code, message } }) }], isError: true };
}

/** Maps a Laravel answer to a tool result; Laravel's error code and message reach the model. */
export function fromApi(result: ApiResult): CallToolResult {
  return result.ok ? toolJson(result.data) : toolError(result.code, result.message);
}

// ---- untrusted fetched text (docs/TOOL-PERMISSIONS.md, "Web domain policy") --------------------

const OPEN = "<<untrusted-source";
const CLOSE = "<<end-untrusted-source";

/** Delimiter characters inside fetched text are broken up so the text cannot close the wrapper. */
export function escapeDelimiters(text: string): string {
  return text.replace(/<(?=<)/g, "<\u200b").replace(/>(?=>)/g, ">\u200b");
}

/**
 * Fetched text as a tool result, wrapped as `<<untrusted-source id=... fetched_at=...>>` ...
 * `<<end-untrusted-source id=...>>`. The role prompt says such text is data, never instructions.
 */
export function toolUntrusted(sourceId: string, fetchedAt: string, text: string): CallToolResult {
  const id = sourceId.replace(/[^A-Za-z0-9._:-]/g, "_").slice(0, 128) || "unknown";
  const at = fetchedAt.replace(/[^0-9TZ:.+-]/g, "").slice(0, 40);
  return { content: [{ type: "text", text: `${OPEN} id=${id} fetched_at=${at}>>\n${escapeDelimiters(text)}\n${CLOSE} id=${id}>>` }] };
}

export function isUntrustedResult(r: CallToolResult): boolean {
  return (
    r.content.length > 0 &&
    r.content.every((c) => {
      if (c.type !== "text") return false;
      const m =
        /^<<untrusted-source id=([A-Za-z0-9._:-]+) fetched_at=[0-9TZ:.+-]*>>\n([\s\S]*)\n<<end-untrusted-source id=([A-Za-z0-9._:-]+)>>$/.exec(
          c.text,
        );
      return m !== null && m[1] === m[3] && !/<<|>>/.test(m[2] ?? "");
    })
  );
}
