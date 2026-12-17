import { randomUUID } from "node:crypto";
import { z } from "zod";
import { Uuid } from "../contracts/stepStart.js";

// One entry of Redis Stream `orbit:events` (docs/PROTOCOLS.md section 1, "Transport and trust"):
// a single field `event` holding this JSON object. Laravel's ConsumeAgentEvents believes none of
// it; client, run and role come from `run_steps`. The schema here is the producer half of the
// consumer's rules and of EventData.php, so a malformed entry fails in the agent's tests rather
// than in the dead letters. Shared fixtures: contracts/fixtures/agent_event*.json.

export const STREAM_KEY = "orbit:events";

/** EventData::MAX_PAYLOAD_BYTES: the JSON-encoded payload may not exceed 64 KB. */
export const MAX_PAYLOAD_BYTES = 65_536;

/** The only types an agent may emit (EventType::isAgentEmittable). */
export const AGENT_EVENT_TYPES = [
  "tool.invoked",
  "tool.denied",
  "subagent.started",
  "subagent.completed",
  "codex.task.started",
  "codex.task.completed",
  "codex.task.failed",
  "codex.file.changed",
  "session.resumed",
] as const;

export type AgentEventType = (typeof AGENT_EVENT_TYPES)[number];

/** tool.denied reasons (docs/PROTOCOLS.md section 1, docs/TOOL-PERMISSIONS.md policy gate). */
export const DENIAL_REASONS = ["scope", "client_isolation", "budget", "domain_policy", "paused", "policy_unavailable"] as const;
export type DenialReason = (typeof DENIAL_REASONS)[number];

/** EventData.php: role keys are `^[a-z_]{1,64}$` and actors `role:[a-z_]+` or `codex` (no digits). */
export const ROLE_KEY = /^[a-z_]{1,64}$/;
const ACTOR = /^(role:[a-z_]{1,64}|codex)$/;

const byteLength = (v: unknown): number => Buffer.byteLength(JSON.stringify(v), "utf8");

export const AgentEventSchema = z.strictObject({
  id: Uuid,
  type: z.enum(AGENT_EVENT_TYPES),
  occurred_at: z.string().regex(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/),
  run_id: Uuid.nullable(),
  step_id: Uuid.nullable(),
  session_id: z.string().min(1).nullable(),
  actor: z.string().regex(ACTOR),
  summary: z
    .string()
    .min(1)
    .refine((s) => Array.from(s).length <= 200, "summary is over 200 characters"),
  // A JSON object, never an array (the consumer refuses a list), at most 64 KB encoded.
  payload: z.record(z.string(), z.unknown()).refine((p) => byteLength(p) <= MAX_PAYLOAD_BYTES, "payload exceeds 64 KB"),
  source: z.enum(["agent_sdk_hook", "agent_sdk_stream", "codex_sdk"]),
});

export type AgentEvent = z.infer<typeof AgentEventSchema>;

export type StepEventContext = { run_id: string; step_id: string; session_id: string; role_key: string };

/** Summaries are capped at 200 characters (EventData); cut on a code point boundary. */
export function clampSummary(text: string): string {
  const chars = Array.from(text.trim() === "" ? "event" : text);
  return chars.length <= 200 ? chars.join("") : `${chars.slice(0, 199).join("")}…`;
}

export function stepEvent(
  ctx: StepEventContext,
  type: AgentEventType,
  summary: string,
  payload: Record<string, unknown>,
  now: Date = new Date(),
  id: string = randomUUID(),
): AgentEvent {
  return AgentEventSchema.parse({
    id,
    type,
    occurred_at: now.toISOString(),
    run_id: ctx.run_id,
    step_id: ctx.step_id,
    session_id: ctx.session_id,
    actor: `role:${ctx.role_key}`,
    summary: clampSummary(summary),
    payload,
    source: "agent_sdk_hook",
  });
}
