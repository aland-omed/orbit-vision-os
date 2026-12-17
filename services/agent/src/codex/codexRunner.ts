import { Codex, type ModelReasoningEffort, type ThreadEvent, type ThreadOptions } from "@openai/codex-sdk";
import { CODEX_OUTPUT_SCHEMA, type CodexUsage } from "./contracts.js";
import { fileURLToPath } from "node:url";
import { nativeEnvironment } from "../nativeAuth.js";

// Codex behind an interface (docs/PRINCIPLES.md section 8, ADR 0003). The thread options are built in one
// place and are not configurable by a request: sandbox, network and approvals cannot be loosened.

export type CodexConfig = {
  /** CODEX_MODEL; omitted means the Codex default is used and recorded as such. */
  model?: string | undefined;
  reasoningEffort: ModelReasoningEffort;
};

export type CodexStatus =
  { configured: true } | { configured: false; reason: "no_codex_key" | "billing_disabled" | "subscription_login_required" };

export type PreparedInput = {
  prompt: string;
  /** Absolute path of a screenshot, passed as `{ type: "local_image", path }`. */
  imagePath?: string | undefined;
  /** Absolute path of the task's git worktree inside services/templates-repo. */
  workingDirectory: string;
};

/** What the worker reads from a finished or failed turn. */
export type RunOutcome = {
  threadId: string | null;
  /** The last agent message (the JSON text constrained by the output schema), or null. */
  finalResponse: string | null;
  /** From `turn.completed`; null when the turn never completed. */
  usage: CodexUsage | null;
  /** Paths of completed file_change items, as Codex reported them. */
  filesTouched: string[];
  /** Set by `turn.failed`, `error` events or an aborted run. */
  error: string | null;
};

export interface CodexRunner {
  readonly status: CodexStatus;
  readonly model: string;
  run(input: PreparedInput, signal: AbortSignal): Promise<RunOutcome>;
}

/** The only thread options the worker ever uses (section 8). Exported so a test can pin them. */
export function threadOptions(config: CodexConfig, workingDirectory: string): ThreadOptions {
  return {
    ...(config.model ? { model: config.model } : {}),
    sandboxMode: "workspace-write",
    workingDirectory,
    skipGitRepoCheck: false,
    modelReasoningEffort: config.reasoningEffort,
    networkAccessEnabled: false,
    approvalPolicy: "never",
  };
}

/** Labelled test mode: no key or billing not enabled. It cannot produce a diff. */
export class NotConfiguredCodexRunner implements CodexRunner {
  readonly status: CodexStatus;
  readonly model = "not_configured";
  constructor(reason: "no_codex_key" | "billing_disabled") {
    this.status = { configured: false, reason };
  }
  run(): Promise<RunOutcome> {
    return Promise.reject(new Error("Codex is not configured (labelled test mode); nothing may run."));
  }
}

export type ThreadLike = {
  runStreamed(
    input: string | ({ type: "text"; text: string } | { type: "local_image"; path: string })[],
    options?: { outputSchema?: unknown; signal?: AbortSignal },
  ): Promise<{ events: AsyncGenerator<ThreadEvent> }>;
};
export type CodexLike = { startThread(options?: ThreadOptions): ThreadLike };

export class SdkCodexRunner implements CodexRunner {
  get status(): CodexStatus {
    return this.nativeAuthenticated && !this.nativeAuthenticated()
      ? { configured: false, reason: "subscription_login_required" }
      : { configured: true };
  }
  readonly model: string;

  constructor(
    private readonly config: CodexConfig,
    private readonly codex: CodexLike,
    private readonly nativeAuthenticated?: () => boolean,
  ) {
    this.model = config.model ?? "codex_default";
  }

  async run(input: PreparedInput, signal: AbortSignal): Promise<RunOutcome> {
    const thread = this.codex.startThread(threadOptions(this.config, input.workingDirectory));
    const turnInput = input.imagePath
      ? [
          { type: "text" as const, text: input.prompt },
          { type: "local_image" as const, path: input.imagePath },
        ]
      : input.prompt;
    const out: RunOutcome = { threadId: null, finalResponse: null, usage: null, filesTouched: [], error: null };
    try {
      const { events } = await thread.runStreamed(turnInput, { outputSchema: CODEX_OUTPUT_SCHEMA, signal });
      for await (const e of events) {
        if (e.type === "thread.started") out.threadId = e.thread_id;
        else if (e.type === "turn.completed") out.usage = { ...e.usage };
        else if (e.type === "turn.failed") out.error = e.error.message;
        else if (e.type === "error") out.error = e.message;
        else if (e.type === "item.completed") {
          if (e.item.type === "agent_message") out.finalResponse = e.item.text;
          else if (e.item.type === "file_change" && e.item.status === "completed")
            for (const c of e.item.changes) out.filesTouched.push(c.path);
        }
      }
    } catch (e) {
      out.error = signal.aborted ? "deadline" : (e as Error).message;
    }
    return out;
  }
}

/** Real SDK client with a minimal environment: no inherited secrets, its own CODEX_HOME. */
export function createSdkCodex(apiKey: string, homeDir: string, pathEnv: string): CodexLike {
  return new Codex({
    apiKey,
    env: { PATH: pathEnv, HOME: homeDir, CODEX_HOME: `${homeDir}/.codex` },
  });
}

export function nativeCodexOptions(executable: string) {
  return {
    codexPathOverride: fileURLToPath(new URL("../../scripts/native-codex.sh", import.meta.url)),
    env: { ...nativeEnvironment(), ORBIT_NATIVE_CODEX_BIN: executable },
    config: { forced_login_method: "chatgpt" },
  };
}

export function createNativeCodex(executable: string): CodexLike {
  return new Codex(nativeCodexOptions(executable));
}
