import { execFile } from "node:child_process";
import { chmodSync, existsSync, mkdirSync, readFileSync, realpathSync, renameSync, statSync, writeFileSync } from "node:fs";
import { dirname, join, sep } from "node:path";
import { promisify } from "node:util";
import type { Log } from "../log.js";
import { buildPrompt } from "./prompt.js";
import type { CodexRunner } from "./codexRunner.js";
import { CodexOutputSchema, CodexTaskRequestSchema, type CodexTaskRequest, type CodexTaskResult, type WorkerEvent } from "./contracts.js";

const execFileP = promisify(execFile);

export type WorkerAnswer = { status: number; body: unknown };
const fail = (status: number, code: string, message: string, extra: Record<string, unknown> = {}): WorkerAnswer => ({
  status,
  body: { ok: false, error: { code, message, ...extra } },
});

export type WorkerDeps = {
  runner: CodexRunner;
  log: Log;
  /** services/templates-repo */
  repoRoot: string;
  /** Screenshots may only come from here (Laravel's template-task inputs). */
  inputRoot: string;
  /** var/codex-results */
  resultsDir: string;
  maxThreads: number;
  deadlineMs: number;
};

const MAX_SCREENSHOT_BYTES = 5 * 1024 * 1024;

/** One Codex task: validate, run in the task's worktree, report. It never writes a repository file itself. */
export class CodexWorker {
  private readonly running = new Map<string, true>();

  constructor(private readonly d: WorkerDeps) {
    mkdirSync(d.resultsDir, { recursive: true, mode: 0o700 });
    chmodSync(d.resultsDir, 0o700);
  }

  get active(): number {
    return this.running.size;
  }

  async handle(keyTaskId: string, body: unknown): Promise<WorkerAnswer> {
    const parsed = CodexTaskRequestSchema.safeParse(body);
    if (!parsed.success) {
      return fail(
        422,
        "invalid_input",
        parsed.error.issues
          .map((i) => `${i.path.join(".")}: ${i.message}`)
          .join("; ")
          .slice(0, 600),
      );
    }
    const req = parsed.data;
    if (req.task_id !== keyTaskId) return fail(422, "invalid_input", "Idempotency-Key must be codex:{task_id} for the body's task_id.");

    // A finished task answers from disk: a retry after a Laravel crash never bills twice.
    const saved = this.readSaved(req.task_id);
    if (saved) return { status: 200, body: { ok: true, data: saved } };

    if (!this.d.runner.status.configured) {
      return fail(
        409,
        "not_configured",
        `Codex is in labelled test mode (${this.d.runner.status.reason}). No task ran and no diff was produced.`,
        {
          reason: this.d.runner.status.reason,
          test_mode: true,
        },
      );
    }
    if (this.running.has(req.task_id)) return fail(409, "in_progress", "This task is already running.");
    if (this.running.size >= this.d.maxThreads) return fail(503, "busy", "The Codex worker is at its thread limit.");

    let workdir: string;
    let imagePath: string | undefined;
    try {
      workdir = await this.resolveWorkdir(req);
      imagePath = this.resolveScreenshot(req);
    } catch (e) {
      return fail(422, "invalid_input", (e as Error).message);
    }

    this.running.set(req.task_id, true);
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), this.d.deadlineMs);
    try {
      this.d.log.info({ task_id: req.task_id, kind: req.kind }, "codex task started");
      const outcome = await this.d.runner.run({ prompt: buildPrompt(req), imagePath, workingDirectory: workdir }, controller.signal);
      const result = this.toResult(req, outcome);
      this.save(result);
      this.d.log.info({ task_id: req.task_id, status: result.status, usage: result.usage }, "codex task finished");
      return { status: 200, body: { ok: true, data: result } };
    } catch (e) {
      this.d.log.error({ task_id: req.task_id, error: (e as Error).message }, "codex task crashed");
      return fail(500, "worker_failed", "The Codex worker failed before a result existed.");
    } finally {
      clearTimeout(timer);
      this.running.delete(req.task_id);
    }
  }

  private toResult(req: CodexTaskRequest, o: Awaited<ReturnType<CodexRunner["run"]>>): CodexTaskResult {
    const started: WorkerEvent = {
      type: "codex.task.started",
      summary: `Codex ${req.kind} started for ${req.template_key}`,
      payload: { task_id: req.task_id, kind: req.kind },
    };
    const base = {
      task_id: req.task_id,
      thread_id: o.threadId,
      model: this.d.runner.model,
      usage: o.usage,
      files_touched: [...new Set(o.filesTouched)],
    };
    if (o.error !== null || o.usage === null) {
      const error = o.error ?? "The turn ended without turn.completed.";
      return {
        ...base,
        status: "failed",
        output: null,
        error,
        events: [
          started,
          {
            type: "codex.task.failed",
            summary: `Codex ${req.kind} failed for ${req.template_key}`.slice(0, 200),
            payload: { task_id: req.task_id, error: error.slice(0, 500), usage: o.usage },
          },
        ],
      };
    }
    let output: CodexTaskResult["output"] = null;
    let error: string | null = null;
    try {
      const json: unknown = JSON.parse(o.finalResponse ?? "");
      const checked = CodexOutputSchema.safeParse(json);
      if (checked.success) output = checked.data;
      else
        error =
          `Output does not match the schema: ${checked.error.issues.map((i) => `${i.path.join(".")}: ${i.message}`).join("; ")}`.slice(
            0,
            500,
          );
    } catch {
      error = "The final message was not JSON.";
    }
    const files: WorkerEvent[] = base.files_touched.map((path) => ({
      type: "codex.file.changed",
      summary: `Codex changed ${path}`.slice(0, 200),
      payload: { task_id: req.task_id, path },
    }));
    const last: WorkerEvent =
      output === null
        ? {
            type: "codex.task.failed",
            summary: `Codex ${req.kind} output rejected for ${req.template_key}`,
            payload: { task_id: req.task_id, error, usage: o.usage },
          }
        : {
            type: "codex.task.completed",
            summary: `Codex ${req.kind} finished for ${req.template_key}`,
            payload: { task_id: req.task_id, files_changed: output.files_changed, usage: o.usage },
          };
    return { ...base, status: output === null ? "output_invalid" : "completed", output, error, events: [started, ...files, last] };
  }

  /** The worktree must be a real directory inside <repo>/.worktrees whose HEAD is the base commit. */
  private async resolveWorkdir(req: CodexTaskRequest): Promise<string> {
    const root = realpathSync(this.d.repoRoot);
    const dir = join(root, req.workdir);
    if (!existsSync(dir)) throw new Error("workdir does not exist");
    const real = realpathSync(dir);
    if (!real.startsWith(join(root, ".worktrees") + sep)) throw new Error("workdir is outside services/templates-repo/.worktrees");
    if (!existsSync(join(real, ".git"))) throw new Error("workdir is not a git worktree");
    const { stdout } = await execFileP("git", ["-C", real, "rev-parse", "HEAD"], { timeout: 10_000 });
    if (stdout.trim() !== req.base_commit) throw new Error("the worktree HEAD is not base_commit");
    return real;
  }

  private resolveScreenshot(req: CodexTaskRequest): string | undefined {
    if (req.screenshot_path === undefined) return undefined;
    const root = realpathSync(this.d.inputRoot);
    if (!existsSync(req.screenshot_path)) throw new Error("screenshot does not exist");
    const real = realpathSync(req.screenshot_path);
    if (!real.startsWith(root + sep)) throw new Error("screenshot is outside the task input root");
    const st = statSync(real);
    if (!st.isFile() || st.size === 0 || st.size > MAX_SCREENSHOT_BYTES) throw new Error("screenshot must be a file of 1 byte to 5 MB");
    const head = readFileSync(real).subarray(0, 4);
    const png = head[0] === 0x89 && head[1] === 0x50 && head[2] === 0x4e && head[3] === 0x47;
    const jpg = head[0] === 0xff && head[1] === 0xd8;
    if (!png && !jpg) throw new Error("screenshot must be PNG or JPEG");
    return real;
  }

  private file(taskId: string): string {
    return join(this.d.resultsDir, `${taskId}.json`);
  }

  private readSaved(taskId: string): CodexTaskResult | null {
    try {
      return JSON.parse(readFileSync(this.file(taskId), "utf8")) as CodexTaskResult;
    } catch {
      return null;
    }
  }

  /** fsync-free but atomic: write a temp file then rename; mode 0600. */
  private save(result: CodexTaskResult): void {
    const target = this.file(result.task_id);
    mkdirSync(dirname(target), { recursive: true, mode: 0o700 });
    const tmp = `${target}.tmp`;
    writeFileSync(tmp, JSON.stringify(result), { mode: 0o600 });
    renameSync(tmp, target);
  }
}
