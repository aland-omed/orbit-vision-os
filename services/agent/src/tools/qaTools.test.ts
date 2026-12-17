import { randomUUID } from "node:crypto";
import { afterEach, describe, expect, it } from "vitest";
import { reply, type FakeLaravelOptions } from "../testing/fakeLaravel.js";
import { fakeQuery, type FakeStep } from "../testing/fakeSdk.js";
import { harness } from "../testing/harness.js";

// p3.qa tools against a fake Laravel: the model sends an artifact id and findings, never a score or a path.

type H = Awaited<ReturnType<typeof harness>>;
let h: H | null = null;
afterEach(async () => {
  await h?.close();
  h = null;
});
const tool = (name: string, input: Record<string, unknown>): FakeStep => ({ kind: "tool", name: `mcp__orbit__${name}`, input });
const SPEC = randomUUID();

async function run(steps: FakeStep[], laravel: FakeLaravelOptions, scopes = ["context:read", "qa:run"]) {
  const q = fakeQuery({ steps });
  h = await harness({ queryFn: q, laravel: { policy: { ai_paused: false, client_paused: false, web_domains: [] }, ...laravel } });
  const step = randomUUID();
  const res = await h.start(step, 1, h.startBody(step, { scopes }));
  expect(res.status).toBe(200);
  await h.runner.settle();
  return q.calls[0]!.seen;
}
const reqs = (path: string) => h!.laravel.requests.filter((r) => r.path.startsWith(`/internal/v1${path}`));

describe("qa tools", () => {
  it("qa_check forwards the artifact id only and returns Laravel's results", async () => {
    const ok = await run([tool("qa_check", { artifact_id: SPEC })], {
      respond: (r) => (r.path === "/qa/checks" ? reply({ status: "fail", passed: false, specs: [] }) : null),
    });
    expect(reqs("/qa/checks")[0]?.body).toEqual({ artifact_id: SPEC });
    expect(JSON.parse(ok[0]!.text)).toMatchObject({ status: "fail" });
  });

  it("qa_review_record sends a keyed review and refuses a malformed finding", async () => {
    const review = {
      artifact_id: SPEC,
      verdict: "revise",
      checks_run: ["brand"],
      needs_native_review: true,
      findings: [{ severity: "low", area: "layout", location: "headline", issue: "Tight.", suggestion: "More space." }],
    };
    const seen = await run(
      [
        tool("qa_review_record", review),
        tool("qa_review_record", { ...review, verdict: "great" }),
        tool("template_request_change", { artifact_id: SPEC, finding: { summary: "Overflows" } }),
      ],
      {
        respond: (r) => (r.path === "/qa/reviews" ? reply({ id: "r1", pixels_seen: false }) : null),
      },
    );
    const calls = reqs("/qa/reviews");
    expect(calls).toHaveLength(1);
    expect(calls[0]?.idempotencyKey).toMatch(/^qa-review:/);
    // template_request_change needs the template:request scope, which this step does not hold: no call reaches Laravel.
    expect(seen.map((s) => s.isError)).toEqual([false, true, true]);
    expect(reqs("/templates/tasks")).toHaveLength(0);
  });
});
