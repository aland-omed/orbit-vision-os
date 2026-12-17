import { z } from "zod";

// Step heartbeat to Laravel (docs/API-CONTRACTS.md section B): every 15 s while a step session runs.
// A 409 means Laravel no longer considers the step running (interrupted, cancelled, recovered), so
// the session must stop. Network errors are logged and retried on the next beat: a missed beat is
// what recovery is for, not a reason to kill a healthy session.

export const HEARTBEAT_INTERVAL_MS = 15_000;

/** A beat that takes longer than this counts as a network error; the next beat tries again. */
export const HEARTBEAT_TIMEOUT_MS = 10_000;

const OkSchema = z.object({ ok: z.literal(true), data: z.object({ status: z.literal("running"), heartbeat_at: z.string() }) });
const ErrorSchema = z.object({ ok: z.literal(false), error: z.object({ code: z.string(), message: z.string() }) });

export type HeartbeatOptions = {
  internalApiUrl: string;
  stepId: string;
  capabilityToken: string;
  onStop: (reason: string) => void;
  onError?: (error: unknown) => void;
  intervalMs?: number;
  fetchImpl?: typeof fetch;
};

export type HeartbeatResult = { kind: "alive" } | { kind: "stop"; reason: string } | { kind: "error"; error: unknown };

export async function sendHeartbeat(o: HeartbeatOptions): Promise<HeartbeatResult> {
  const fetchImpl = o.fetchImpl ?? fetch;
  try {
    const res = await fetchImpl(`${o.internalApiUrl}/steps/${o.stepId}/heartbeat`, {
      method: "POST",
      headers: { authorization: `Bearer ${o.capabilityToken}`, accept: "application/json" },
      signal: AbortSignal.timeout(HEARTBEAT_TIMEOUT_MS),
    });
    const body: unknown = await res.json().catch(() => null);
    if (res.ok && OkSchema.safeParse(body).success) return { kind: "alive" };
    const err = ErrorSchema.safeParse(body);
    // Fail closed: a revoked, expired or foreign token (401, 403) means this session may no longer
    // act for the step, exactly like a step that is no longer running (409).
    if (res.status === 409 || res.status === 401 || res.status === 403) {
      return { kind: "stop", reason: err.success ? err.data.error.code : `http_${res.status}` };
    }
    return { kind: "error", error: new Error(`heartbeat answered ${res.status}`) };
  } catch (error) {
    return { kind: "error", error };
  }
}

/** Starts beating immediately and every interval; returns a function that stops the loop. */
export function startHeartbeat(o: HeartbeatOptions): () => void {
  let stopped = false;
  let inFlight = false;
  const beat = async (): Promise<void> => {
    // Never more than one beat at a time, even if Laravel is slow.
    if (stopped || inFlight) return;
    inFlight = true;
    const result = await sendHeartbeat(o).finally(() => {
      inFlight = false;
    });
    if (stopped) return;
    if (result.kind === "stop") {
      stopped = true;
      clearInterval(timer);
      o.onStop(result.reason);
    } else if (result.kind === "error") {
      o.onError?.(result.error);
    }
  };
  const timer = setInterval(() => void beat(), o.intervalMs ?? HEARTBEAT_INTERVAL_MS);
  void beat();
  return () => {
    stopped = true;
    clearInterval(timer);
  };
}
