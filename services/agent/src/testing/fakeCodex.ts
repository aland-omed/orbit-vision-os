import type { CodexRunner, CodexStatus, PreparedInput, RunOutcome } from "../codex/codexRunner.js";

/** A scripted Codex for tests. It records the inputs it saw and may edit files like the real thing would. */
export class FakeCodexRunner implements CodexRunner {
  readonly status: CodexStatus = { configured: true };
  readonly model = "fake-codex";
  readonly calls: PreparedInput[] = [];
  constructor(private readonly script: (input: PreparedInput, signal: AbortSignal) => Promise<RunOutcome> | RunOutcome) {}
  run(input: PreparedInput, signal: AbortSignal): Promise<RunOutcome> {
    this.calls.push(input);
    return Promise.resolve(this.script(input, signal));
  }
}

export const goodOutput = {
  files_changed: ["templates/demo_feed_v1/template.css"],
  template_version_notes: "Added dir support.",
  fixture_results: [{ size: "1080x1080", locale: "ckb", status: "pass", detail: "prediction" }],
  risks: [],
};
export const goodUsage = {
  input_tokens: 1200,
  cached_input_tokens: 200,
  cache_write_input_tokens: 0,
  output_tokens: 300,
  reasoning_output_tokens: 50,
};
