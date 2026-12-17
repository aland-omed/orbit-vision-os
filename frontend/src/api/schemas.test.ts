import { describe, expect, it } from "vitest";
import { costsSchema, eventRowSchema } from "./schemas";

describe("schemas", () => {
  it("reads an empty PHP map ([]) in cost totals as an empty object", () => {
    const parsed = costsSchema.parse({ estimate: true, note: "n", has_more: false, totals: { usd_estimate: "0.000000", by_provider: [], by_client: [] }, entries: [] });
    expect(parsed.totals.by_provider).toEqual({});
  });

  it("accepts a broadcast stub row", () => {
    const row = eventRowSchema.parse({
      seq: 7, id: "x", type: "tool.invoked", occurred_at: "2026-11-02T09:00:00.000000Z", run_id: null, step_id: null,
      role_key: "researcher", client_id: null, actor: "role:researcher", summary: "s", payload: {}, source: "agent_sdk_hook", payload_omitted: true,
    });
    expect(row.payload_omitted).toBe(true);
  });
});
