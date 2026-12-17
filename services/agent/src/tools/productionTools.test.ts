import { randomUUID } from "node:crypto";
import { afterEach, describe, expect, it } from "vitest";
import { failReply, reply, type FakeLaravelOptions } from "../testing/fakeLaravel.js";
import { fakeQuery, type FakeStep } from "../testing/fakeSdk.js";
import { harness } from "../testing/harness.js";

// p4.producer tools against a fake Laravel: the model never names a client, and capacity refusals reach it intact.

type H = Awaited<ReturnType<typeof harness>>;
let h: H | null = null;
afterEach(async () => {
  await h?.close();
  h = null;
});
const tool = (name: string, input: Record<string, unknown>): FakeStep => ({ kind: "tool", name: `mcp__orbit__${name}`, input });
const ITEM = randomUUID();
const PERSON = randomUUID();

async function run(steps: FakeStep[], laravel: FakeLaravelOptions, scopes = ["context:read", "production:write"]) {
  const q = fakeQuery({ steps });
  h = await harness({ queryFn: q, laravel: { policy: { ai_paused: false, client_paused: false, web_domains: [] }, ...laravel } });
  const step = randomUUID();
  const res = await h.start(step, 1, h.startBody(step, { scopes }));
  expect(res.status).toBe(200);
  await h.runner.settle();
  return q.calls[0]!.seen;
}
const reqs = (path: string) => h!.laravel.requests.filter((r) => r.path.startsWith(`/internal/v1${path}`));

describe("production tools", () => {
  it("production_assign sends a keyed booking and returns the assignment", async () => {
    const seen = await run(
      [tool("production_assign", { work_item_id: ITEM, assignee_user_id: PERSON, shoot_days: 1, scheduled_on: "2026-11-10" })],
      { respond: (r) => (r.path === "/production/assignments" ? reply({ assignment: { id: "a1", status: "assigned" } }) : null) },
    );
    const calls = reqs("/production/assignments");
    expect(calls).toHaveLength(1);
    expect(calls[0]?.idempotencyKey).toMatch(/^production-assign:/);
    expect(calls[0]?.body).toEqual({ work_item_id: ITEM, assignee_user_id: PERSON, shoot_days: 1, scheduled_on: "2026-11-10" });
    expect(JSON.parse(seen[0]!.text)).toMatchObject({ assignment: { status: "assigned" } });
  });

  it("refuses a client id, a bad date or a malformed id before anything reaches Laravel", async () => {
    const seen = await run(
      [
        tool("production_assign", { work_item_id: ITEM, assignee_user_id: PERSON, shoot_days: 1, scheduled_on: "10/11/2026" }),
        tool("production_assign", { work_item_id: "nope", assignee_user_id: PERSON, edit_hours: 2, scheduled_on: "2026-11-10" }),
        tool("production_assign", {
          work_item_id: ITEM,
          assignee_user_id: PERSON,
          edit_hours: 2,
          scheduled_on: "2026-11-10",
          client_id: randomUUID(),
        }),
      ],
      {},
    );
    expect(seen.map((s) => s.isError)).toEqual([true, true, true]);
    expect(reqs("/production/assignments")).toHaveLength(0);
  });

  it("passes Laravel's capacity refusal through with its code, and does not retry it", async () => {
    const seen = await run(
      [tool("production_assign", { work_item_id: ITEM, assignee_user_id: PERSON, edit_hours: 8, scheduled_on: "2026-11-10" })],
      {
        respond: (r) => (r.path === "/production/assignments" ? failReply(409, "capacity_refused", "Not enough capacity.") : null),
      },
    );
    expect(seen[0]?.isError).toBe(true);
    expect((JSON.parse(seen[0]!.text) as { error: { code: string } }).error.code).toBe("capacity_refused");
    expect(reqs("/production/assignments")).toHaveLength(1);
  });

  it("capacity_read asks for the week and, when given, one assignment's footage", async () => {
    const asg = randomUUID();
    const seen = await run(
      [tool("capacity_read", { week_of: "2026-11-12" }), tool("capacity_read", { week_of: "2026-11-12", assignment_id: asg })],
      { respond: (r) => (r.path.startsWith("/production/capacity") ? reply({ week_start: "2026-11-09", people: [] }) : null) },
    );
    const calls = reqs("/production/capacity");
    expect(calls.map((c) => c.path)).toEqual([
      "/internal/v1/production/capacity?week_of=2026-11-12",
      `/internal/v1/production/capacity?week_of=2026-11-12&assignment_id=${asg}`,
    ]);
    expect(seen.map((s) => s.isError)).toEqual([false, false]);
  });

  it("does not register the tools for a step without production:write", async () => {
    const seen = await run([tool("capacity_read", { week_of: "2026-11-12" })], {}, ["context:read"]);
    expect(seen[0]?.isError).toBe(true);
    expect(reqs("/production/capacity")).toHaveLength(0);
  });
});
