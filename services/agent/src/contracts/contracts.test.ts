import { readdirSync, readFileSync } from "node:fs";
import { describe, expect, it } from "vitest";
import { AgentEventSchema } from "../events/agentEvent.js";
import { consume } from "../testing/consumerRules.js";
import { ImageRecordSchema } from "./imageRecord.js";
import { PolicyStateSchema } from "./policyState.js";
import { StepCompleteSchema } from "./stepComplete.js";
import { StepFailSchema } from "./stepFail.js";
import { parseInterruptKey, parseStartKey, StepStartSchema } from "./stepStart.js";

const root = new URL("../../../../contracts/fixtures/", import.meta.url);
const read = (path: string): unknown => JSON.parse(readFileSync(new URL(path, root), "utf8"));
const schemas = {
  step_complete: StepCompleteSchema,
  image_record: ImageRecordSchema,
  step_start: StepStartSchema,
  step_fail: StepFailSchema,
  policy_state: PolicyStateSchema,
  agent_event: AgentEventSchema,
} as const;

describe("shared contract fixtures (the PHP DTO tests read the same files)", () => {
  it("step_complete.json is valid", () => {
    const parsed = StepCompleteSchema.parse(read("step_complete.json"));
    expect(Object.keys(parsed.model_usage)).toEqual(["claude-sonnet-5-5", "claude-haiku-5-5"]);
  });

  it("image_record.json is valid", () => {
    expect(ImageRecordSchema.parse(read("image_record.json")).usd_estimate).toBe("0.125060");
  });

  it("step_start.json (built by Laravel's StepStartPayload) is valid", () => {
    const parsed = StepStartSchema.parse(read("step_start.json"));
    expect(parsed.limits).toEqual({
      max_turns: 30,
      max_budget_usd: 4,
      image_budget_usd: 0,
      deadline_s: 900,
    });
    expect(parsed.agents).toEqual({});
    expect(parsed.prompt_version).toBeNull();
  });

  it("step_fail.json is valid", () => {
    expect(StepFailSchema.parse(read("step_fail.json"))).toMatchObject({
      reason: "max_budget",
      spend_known: true,
    });
  });

  it.each(["agent_event.json", "agent_event_denied.json", "agent_event_subagent.json"])(
    "%s (written by stepEvent) passes the producer schema and the consumer rules",
    (file) => {
      const e = AgentEventSchema.parse(read(file));
      const row = { id: e.step_id as string, run_id: e.run_id as string, role_key: "researcher", session_id: e.session_id };
      expect(consume({ event: JSON.stringify(e) }, new Map([[row.id, row]]), new Date("2026-11-02T10:01:00Z"))).toEqual({ ok: true });
    },
  );

  it.each(readdirSync(new URL("invalid/agent_event/", root)).filter((f) => f.endsWith(".json")))(
    "invalid/agent_event/%s is refused by the consumer rules too",
    (file) => {
      const e = read(`invalid/agent_event/${file}`) as { step_id: string; run_id: string; session_id: string };
      const row = { id: e.step_id, run_id: e.run_id, role_key: "researcher", session_id: e.session_id };
      const v = consume({ event: JSON.stringify(e) }, new Map([[row.id, row]]), new Date("2026-11-02T10:01:00Z"));
      // extra_field is a producer-only rule (the consumer ignores unknown keys).
      if (file !== "extra_field.json") expect(v.ok).toBe(false);
    },
  );

  it("policy_state.json is valid", () => {
    expect(PolicyStateSchema.parse(read("policy_state.json")).web_domains).toContain("rudaw.net");
  });

  for (const [contract, schema] of Object.entries(schemas)) {
    const files = readdirSync(new URL(`invalid/${contract}/`, root)).filter((f) => f.endsWith(".json"));
    it(`has invalid fixtures for ${contract}`, () => expect(files.length).toBeGreaterThanOrEqual(4));
    it.each(files)(`rejects invalid/${contract}/%s`, (file) => {
      expect(schema.safeParse(read(`invalid/${contract}/${file}`)).success).toBe(false);
    });
  }
});

describe("idempotency keys", () => {
  const id = "019a4b2c-7d11-7b4f-8e01-2d3e4f5a6b71";
  it("parses step:{id}:start:{n} and step:{id}:interrupt:{n}", () => {
    expect(parseStartKey(`step:${id}:start:3`)).toEqual({
      stepId: id,
      startCount: 3,
    });
    expect(parseStartKey(`step:${id.toUpperCase()}:start:1`)).toEqual({
      stepId: id,
      startCount: 1,
    });
    expect(parseInterruptKey(`step:${id}:interrupt:2`)).toEqual({
      stepId: id,
      startCount: 2,
    });
  });
  it.each([
    undefined,
    "",
    `step:${id}:start:0`,
    `step:${id}:start:-1`,
    `step:${id}:start:x`,
    `step:nope:start:1`,
    `step:${id}:interrupt:1`,
    `${id}:start:1`,
  ])("refuses %s as a start key", (k) => {
    expect(parseStartKey(k)).toBeNull();
  });
});
