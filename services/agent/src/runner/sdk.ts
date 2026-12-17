import { query as sdkQuery, type Options, type SDKMessage, type SDKUserMessage } from "@anthropic-ai/claude-agent-sdk";
import { nativeEnvironment } from "../nativeAuth.js";

// The seam between the step runner and the Agent SDK. Production uses the SDK's `query()`; tests
// inject a fake with the same shape that replays scripted messages and drives the real hooks,
// canUseTool and the real in-process MCP server (src/testing/fakeSdk.ts). Nothing else in the
// runner depends on the SDK at run time.

export interface SessionQuery extends AsyncIterable<SDKMessage> {
  /** Ends the current turn; the SDK then emits a result message. Streaming input mode only. */
  interrupt(): Promise<unknown>;
}

export type QueryFn = (params: { prompt: string | AsyncIterable<SDKUserMessage>; options: Options }) => SessionQuery;

export const realQuery: QueryFn = (params) => sdkQuery(params);

/**
 * Streaming input with one user message (code.claude.com/docs/en/agent-sdk/typescript: `prompt`
 * accepts an `AsyncIterable<SDKUserMessage>` "for streaming mode", and `interrupt()` is "only
 * available in streaming input mode"). The iterable stays open until close(), which the session
 * calls once the result message has arrived or the session stops, so the CLI then ends.
 */
export class SingleTurnInput implements AsyncIterable<SDKUserMessage> {
  private release: () => void = () => undefined;
  private readonly closed = new Promise<void>((r) => (this.release = r));

  constructor(private readonly text: string) {}

  close(): void {
    this.release();
  }

  async *[Symbol.asyncIterator](): AsyncIterator<SDKUserMessage> {
    yield { type: "user", message: { role: "user", content: this.text }, parent_tool_use_id: null };
    await this.closed;
  }
}

/** The text of the first user message of a prompt (tests and logs). */
export async function firstPromptText(prompt: string | AsyncIterable<SDKUserMessage>): Promise<string> {
  if (typeof prompt === "string") return prompt;
  const it = prompt[Symbol.asyncIterator]();
  const first = await it.next();
  if (first.done) return "";
  const content = first.value.message.content;
  return typeof content === "string" ? content : JSON.stringify(content);
}

/**
 * Environment for the Claude Code subprocess. The SDK's `env` replaces the subprocess environment
 * entirely, so only what it needs is passed: never the service token, the database URL or the
 * OpenAI keys (docs/PRINCIPLES.md section 5: secrets never reach tools or prompts). HOME points into the
 * agent's state directory, so user-level Claude settings and memory of the machine's account are
 * not read.
 */
export function sessionEnv(o: {
  anthropicApiKey: string;
  roleKey: string;
  configDir: string;
  homeDir: string;
  maxConcurrentSubagents: number;
  nativeConfigDir?: string;
  base?: NodeJS.ProcessEnv;
}): Record<string, string> {
  const base = o.base ?? process.env;
  const pass = ["PATH", "TMPDIR", "LANG", "TZ"] as const;
  const env: Record<string, string> = {};
  for (const k of pass) {
    const v = base[k];
    if (v !== undefined) env[k] = v;
  }
  return {
    ...env,
    HOME: o.nativeConfigDir ? nativeEnvironment(base).HOME! : o.homeDir,
    ...(o.nativeConfigDir ? {} : { ANTHROPIC_API_KEY: o.anthropicApiKey }),
    CLAUDE_CODE_DISABLE_AUTO_MEMORY: "1",
    // Documented: role helpers must finish before the parent writes its final artifact.
    CLAUDE_CODE_DISABLE_BACKGROUND_TASKS: "1",
    // Native accounts can have hundreds of unrelated connectors; only Orbit's scoped server may load.
    ENABLE_CLAUDEAI_MCP_SERVERS: "false",
    // The two below are not in the Options reference; see docs/LIMITATIONS.md for their live proof.
    CLAUDE_AGENT_SDK_DISABLE_BUILTIN_AGENTS: "1",
    CLAUDE_CODE_MAX_SUBAGENT_SPAWN_DEPTH: o.roleKey === "researcher" ? "2" : "1",
    CLAUDE_CODE_MAX_CONCURRENT_SUBAGENTS: String(o.maxConcurrentSubagents),
    // The subprocess keeps its local transcript copy here; the session store holds the durable one.
    CLAUDE_CONFIG_DIR: o.nativeConfigDir ?? o.configDir,
    // Owner-approved exception: SDK resume relocates config, but native Keychain selection must stay fixed.
    ...(o.nativeConfigDir ? { CLAUDE_SECURESTORAGE_CONFIG_DIR: o.nativeConfigDir } : {}),
    CLAUDE_AGENT_SDK_CLIENT_APP: "orbit-agent/0.1.0",
  };
}
