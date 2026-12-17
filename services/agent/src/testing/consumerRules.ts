// A line-by-line port of the checks in app/Modules/Events/Application/ConsumeAgentEvents.php
// (`parse`, `timestamp`, `agencyLevel`, `ownedByStep`) and EventData's summary rule, used to prove
// that what the agent service writes to `orbit:events` is accepted by Laravel's consumer. Keep it
// in step with the PHP file: a rule added there must be added here.

export type StepRow = {
  id: string;
  run_id: string;
  role_key: string;
  session_id: string | null;
};

export type Verdict = { ok: true } | { ok: false; reason: string; retry?: boolean };

const AGENT_TYPES = [
  "tool.invoked",
  "tool.denied",
  "subagent.started",
  "subagent.completed",
  "codex.task.started",
  "codex.task.completed",
  "codex.task.failed",
  "codex.file.changed",
  "session.resumed",
];
const AGENT_SOURCES = ["agent_sdk_hook", "agent_sdk_stream", "codex_sdk"];
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const RFC3339 = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/;
const MAX_CLOCK_SKEW_SECONDS = 300;

export function consume(fields: Record<string, string>, steps: Map<string, StepRow>, now: Date = new Date()): Verdict {
  let raw: unknown;
  try {
    raw = JSON.parse(fields["event"] ?? "");
  } catch {
    return { ok: false, reason: "entry has no JSON object in `event`" };
  }
  if (typeof raw !== "object" || raw === null || Array.isArray(raw)) return { ok: false, reason: "entry has no JSON object in `event`" };
  const e = raw as Record<string, unknown>;
  const str = (k: string, required = true): string | null => {
    const v = e[k] ?? null;
    if (v === null && !required) return null;
    if (typeof v !== "string" || v === "") throw new Error(`${k} must be a non-empty string`);
    return v;
  };
  try {
    const type = str("type") as string;
    if (!AGENT_TYPES.includes(type))
      return {
        ok: false,
        reason: "type is not an agent-emittable event type",
      };
    if (!AGENT_SOURCES.includes(str("source") as string)) return { ok: false, reason: "source must be an agent source" };
    const actor = str("actor") as string;
    if (!UUID.test(str("id") as string)) return { ok: false, reason: "id must be a UUID" };
    const at = str("occurred_at") as string;
    if (!RFC3339.test(at))
      return {
        ok: false,
        reason: "occurred_at must be an RFC 3339 timestamp",
      };
    if (new Date(at).getTime() > now.getTime() + MAX_CLOCK_SKEW_SECONDS * 1000)
      return { ok: false, reason: "occurred_at is in the future" };
    const payload = e["payload"] ?? {};
    // PHP: is_array and (empty or not a list). A JSON array decodes to a list.
    if (typeof payload !== "object" || payload === null || (Array.isArray(payload) && payload.length > 0))
      return { ok: false, reason: "payload must be a JSON object" };
    const summary = str("summary") as string;
    if (summary === "" || Array.from(summary).length > 200) return { ok: false, reason: "summary must be 1 to 200 characters" };
    // EventData.php, applied when the consumer records the entry.
    if (!/^(role:[a-z_]+|user:[0-9a-f-]{36}|system|codex)$/.test(actor)) return { ok: false, reason: `Invalid actor ${actor}.` };
    if (Buffer.byteLength(JSON.stringify(payload), "utf8") > 65_536) return { ok: false, reason: "Payload exceeds 64 KB." };

    const stepId = str("step_id", false);
    if (stepId === null) {
      return type === "session.resumed" && actor === "role:director"
        ? { ok: true }
        : {
            ok: false,
            reason: "only role:director session.resumed may be sent without a step",
          };
    }
    const runId = str("run_id", false);
    if (!UUID.test(stepId) || (runId !== null && !UUID.test(runId))) return { ok: false, reason: "step_id and run_id must be UUIDs" };
    if (type === "session.resumed") return { ok: false, reason: "session.resumed is not a step event" };
    const step = steps.get(stepId.toLowerCase());
    if (!step) return { ok: false, reason: "unknown step" };
    if (runId !== null && runId.toLowerCase() !== step.run_id) return { ok: false, reason: "step does not belong to run" };
    if (step.session_id === null)
      return {
        ok: false,
        reason: "step has no session yet",
        retry: true,
      };
    const sessionId = str("session_id", false);
    if (sessionId === null || sessionId !== step.session_id)
      return {
        ok: false,
        reason: "session_id does not match the step session",
      };
    const codex = type.startsWith("codex.");
    const expected = codex ? "codex" : `role:${step.role_key}`;
    if (actor !== expected || (codex && step.role_key !== "template_studio"))
      return {
        ok: false,
        reason: `actor must be ${expected} for this step`,
      };
    return { ok: true };
  } catch (x) {
    return { ok: false, reason: (x as Error).message };
  }
}
