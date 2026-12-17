// Writes the shared agent event fixtures (contracts/fixtures/agent_event*.json and
// invalid/agent_event/) from stepEvent(), so the producer and Laravel's consumer tests read the
// same entries. Run: node --import tsx scripts/gen-agent-event-fixtures.ts
import { mkdirSync, writeFileSync } from "node:fs";
import { stepEvent } from "../src/events/agentEvent.js";

const root = new URL("../../../contracts/fixtures/", import.meta.url);
const write = (path: string, value: unknown): void => writeFileSync(new URL(path, root), `${JSON.stringify(value, null, 2)}\n`);

const ctx = {
  run_id: "019a4b2c-7d10-7a3e-9f00-1c2d3e4f5a60",
  step_id: "019a4b2c-7d11-7b4f-8e01-2d3e4f5a6b71",
  session_id: "5a1c0e4e-3c0a-4c5e-9a2a-6c1f3d2b9e10",
  role_key: "researcher",
};
const at = new Date("2026-11-02T10:00:00.000Z");

const invoked = stepEvent(
  ctx,
  "tool.invoked",
  "context_read returned",
  { tool: "mcp__orbit__context_read", ok: true, duration_ms: 42 },
  at,
  "0b5c3a52-6e0f-4c1e-9d3e-1f2a3b4c5d01",
);
const denied = stepEvent(
  ctx,
  "tool.denied",
  "graph_read_runs denied: client_isolation",
  { tool: "mcp__orbit__graph_read_runs", reason: "client_isolation", message: "client_id is outside this step's client." },
  at,
  "0b5c3a52-6e0f-4c1e-9d3e-1f2a3b4c5d02",
);
const subagent = stepEvent(
  ctx,
  "subagent.started",
  "Subagent source_reader started",
  { name: "source_reader", agent_id: "agent-1" },
  at,
  "0b5c3a52-6e0f-4c1e-9d3e-1f2a3b4c5d03",
);

write("agent_event.json", invoked);
write("agent_event_denied.json", denied);
write("agent_event_subagent.json", subagent);

mkdirSync(new URL("invalid/agent_event/", root), { recursive: true });
const bad: Record<string, unknown> = {
  actor_with_digits: { ...invoked, actor: "role:writer2" },
  actor_user: { ...invoked, actor: "user:019a4b2c-7d10-7a3e-9f00-1c2d3e4f5a60" },
  lifecycle_type: { ...invoked, type: "step.completed" },
  laravel_source: { ...invoked, source: "laravel" },
  id_not_uuid: { ...invoked, id: "event-1" },
  payload_list: { ...invoked, payload: ["x"] },
  payload_over_64kb: { ...invoked, payload: { tool: "mcp__orbit__context_read", blob: "x".repeat(65_536) } },
  summary_over_200: { ...invoked, summary: "ڕ".repeat(201) },
  summary_empty: { ...invoked, summary: "" },
  occurred_at_not_rfc3339: { ...invoked, occurred_at: "2026-11-02 10:00:00" },
  extra_field: { ...invoked, client_id: "019a4b2c-7d10-7a3e-9f00-1c2d3e4f5a60" },
};
for (const [name, value] of Object.entries(bad)) write(`invalid/agent_event/${name}.json`, value);
console.log(`wrote 3 valid and ${Object.keys(bad).length} invalid agent_event fixtures`);
