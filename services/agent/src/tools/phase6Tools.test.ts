import { randomUUID } from "node:crypto";
import { afterEach, describe, expect, it } from "vitest";
import { failReply, reply, type FakeLaravelOptions } from "../testing/fakeLaravel.js";
import { fakeQuery, type FakeStep } from "../testing/fakeSdk.js";
import { harness } from "../testing/harness.js";
import { defaultRegistry } from "./orbitTools.js";

// Phase 6 tools against a fake Laravel: the model supplies the request, Laravel decides the gate. The tools
// never carry a decision, a mode or a status of their own.

type H = Awaited<ReturnType<typeof harness>>;
let h: H | null = null;
afterEach(async () => {
  await h?.close();
  h = null;
});
const tool = (name: string, input: Record<string, unknown>): FakeStep => ({ kind: "tool", name: `mcp__orbit__${name}`, input });
const ART = randomUUID();
const ACC = randomUUID();
const CAMP = randomUUID();

async function run(steps: FakeStep[], laravel: FakeLaravelOptions, scopes: string[]) {
  const q = fakeQuery({ steps });
  h = await harness({ queryFn: q, laravel: { policy: { ai_paused: false, client_paused: false, web_domains: [] }, ...laravel } });
  const step = randomUUID();
  const res = await h.start(step, 1, h.startBody(step, { scopes: ["context:read", ...scopes] }));
  expect(res.status).toBe(200);
  await h.runner.settle();
  return q.calls[0]!.seen;
}
const reqs = (path: string) => h!.laravel.requests.filter((r) => r.path.startsWith(`/internal/v1${path}`));
const publish = {
  artifact_id: ART,
  account_id: ACC,
  format: "image",
  caption: "Fresh bread every morning",
  media: [{ url: "https://cdn.example/a.jpg", kind: "image" }],
  scheduled_for: "2026-11-10T09:00:00+03:00",
};

describe("registry", () => {
  it("registers the four tools under the scopes of docs/TOOL-PERMISSIONS.md and nothing for a role without them", () => {
    const registry = defaultRegistry();
    const names = (scopes: string[]) => registry.forScopes(scopes).map((s) => s.name);
    expect(names(["publish:schedule"])).toEqual(["publish_schedule"]);
    expect(names(["ads:read"]).sort()).toEqual(["ads_read", "report_read"]);
    expect(names(["ads:propose"])).toEqual(["ads_propose_change"]);
    expect(names(["context:read", "graph:read", "knowledge:read", "artifact:read"])).not.toContain("publish_schedule");
  });
});

describe("publish_schedule", () => {
  it("forwards the request with a key derived from the input and returns Laravel's gate answer unchanged", async () => {
    const answer = { status: "requires_approval", publication: { id: "p1", status: "pending_approval", mode: "test" }, note: "test mode" };
    const seen = await run(
      [tool("publish_schedule", publish), tool("publish_schedule", publish)],
      { respond: (r) => (r.path === "/publications/schedule" ? reply(answer, 201) : null) },
      ["publish:schedule"],
    );
    const calls = reqs("/publications/schedule");
    expect(calls).toHaveLength(2);
    expect(calls[0]?.body).toEqual(publish);
    expect(calls[0]?.idempotencyKey).toMatch(/^publish:[0-9a-f]{48}$/);
    // The same input is the same key: a repeated or retried call asks for the same publication once.
    expect(calls[1]?.idempotencyKey).toBe(calls[0]?.idempotencyKey);
    expect(JSON.parse(seen[0]!.text)).toMatchObject({ status: "requires_approval", publication: { mode: "test" } });
  });

  it("refuses malformed input before it leaves the process: http media, bad format, no offset", async () => {
    const seen = await run(
      [
        tool("publish_schedule", { ...publish, media: [{ url: "http://cdn.example/a.jpg", kind: "image" }] }),
        tool("publish_schedule", { ...publish, format: "hologram" }),
        tool("publish_schedule", { ...publish, scheduled_for: "tomorrow" }),
      ],
      {},
      ["publish:schedule"],
    );
    expect(seen.map((s) => s.isError)).toEqual([true, true, true]);
    expect(reqs("/publications/schedule")).toHaveLength(0);
  });

  it("passes a Laravel refusal to the model as an error with its code", async () => {
    const seen = await run(
      [tool("publish_schedule", publish)],
      {
        respond: (r) =>
          r.path === "/publications/schedule"
            ? failReply(422, "artifact_not_approved", "Only an approved artifact can be scheduled for publishing.")
            : null,
      },
      ["publish:schedule"],
    );
    expect(seen[0]?.isError).toBe(true);
    expect(JSON.parse(seen[0]!.text)).toMatchObject({ error: { code: "artifact_not_approved" } });
  });

  it("is denied by the policy gate for a token without publish:schedule, so no call reaches Laravel", async () => {
    const seen = await run([tool("publish_schedule", publish)], {}, ["ads:read"]);
    expect(seen[0]?.isError).toBe(true);
    expect(reqs("/publications/schedule")).toHaveLength(0);
  });

  it("is denied when the input names another client", async () => {
    const seen = await run([tool("publish_schedule", { ...publish, client_id: randomUUID() })], {}, ["publish:schedule"]);
    expect(seen[0]?.isError).toBe(true);
    expect(reqs("/publications/schedule")).toHaveLength(0);
  });
});

describe("ads and report tools", () => {
  it("ads_read and report_read call Laravel read endpoints; report_read refuses a malformed month", async () => {
    const seen = await run(
      [
        tool("ads_read", {}),
        tool("report_read", { month: "2026-10" }),
        tool("report_read", { month: "2026-13" }),
        tool("report_read", { month: "../x" }),
      ],
      {
        respond: (r) => {
          if (r.path === "/ads")
            return reply({
              campaigns: [{ id: CAMP, source: "recorded_fixture" }],
              notice: "Some campaigns are recorded sample data, not a live read.",
            });
          if (r.path === "/reports/2026-10") return reply({ report: { month: "2026-10", status: "draft" } });
          return null;
        },
      },
      ["ads:read"],
    );
    expect(seen.map((s) => s.isError)).toEqual([false, false, true, true]);
    expect(JSON.parse(seen[0]!.text)).toMatchObject({ campaigns: [{ source: "recorded_fixture" }] });
    expect(reqs("/ads").every((r) => r.method === "GET" && r.body === undefined)).toBe(true);
  });

  it("ads_propose_change sends a keyed proposal and reports requires_approval; a budget change without an amount never leaves", async () => {
    const proposal = { campaign_id: CAMP, kind: "budget_change", to_daily_budget: "25.00", reason: "Conversion rate doubled this week" };
    const seen = await run(
      [
        tool("ads_propose_change", proposal),
        tool("ads_propose_change", { campaign_id: CAMP, kind: "budget_change", reason: "No amount" }),
        tool("ads_propose_change", { ...proposal, to_daily_budget: "lots" }),
      ],
      {
        respond: (r) =>
          r.path === "/ads/changes" ? reply({ status: "requires_approval", change: { id: "c1", status: "proposed" } }, 201) : null,
      },
      ["ads:propose"],
    );
    const calls = reqs("/ads/changes");
    expect(calls).toHaveLength(1);
    expect(calls[0]?.body).toEqual(proposal);
    expect(calls[0]?.idempotencyKey).toMatch(/^ads-change:[0-9a-f]{48}$/);
    expect(JSON.parse(seen[0]!.text)).toMatchObject({ status: "requires_approval" });
    expect(seen.map((s) => s.isError)).toEqual([false, true, true]);
  });

  it("passes a ceiling refusal through and cannot be used with only read scopes", async () => {
    const proposal = { campaign_id: CAMP, kind: "budget_change", to_daily_budget: "900.00", reason: "Try a large increase" };
    const refused = await run(
      [tool("ads_propose_change", proposal)],
      { respond: (r) => (r.path === "/ads/changes" ? failReply(422, "ceiling_exceeded", "That is above the authorized ceiling.") : null) },
      ["ads:propose"],
    );
    expect(JSON.parse(refused[0]!.text)).toMatchObject({ error: { code: "ceiling_exceeded" } });
    await h?.close();
    h = null;
    const denied = await run([tool("ads_propose_change", proposal)], {}, ["ads:read"]);
    expect(denied[0]?.isError).toBe(true);
    expect(reqs("/ads/changes")).toHaveLength(0);
  });
});
