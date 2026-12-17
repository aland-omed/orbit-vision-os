import pino, { type DestinationStream, type Logger } from "pino";

// Structured JSON logs (docs/PRINCIPLES.md section 5): one line per record, `run_id`, `step_id` and
// `client_id` bound per step session. Secrets are never logged: any key that looks like it could
// hold one (token, key, secret, authorization, url; any case, any depth) is dropped from every
// record and every binding, and callers pass ids and codes, never request bodies or headers.

export const SECRET_KEY = /token|key|secret|authorization|url|password|cookie|env/i;
const MAX_DEPTH = 8;

export function scrub(value: unknown, depth = 0): unknown {
  if (depth > MAX_DEPTH) return "[depth]";
  if (Array.isArray(value)) return value.map((v) => scrub(v, depth + 1));
  if (value instanceof Error) return { name: value.name, message: value.message };
  if (typeof value !== "object" || value === null) return value;
  const out: Record<string, unknown> = {};
  for (const [k, v] of Object.entries(value)) {
    if (SECRET_KEY.test(k)) continue;
    out[k] = scrub(v, depth + 1);
  }
  return out;
}

export type Log = Logger;

export function createLogger(destination?: DestinationStream): Log {
  const options: pino.LoggerOptions = {
    base: { service: "agent" },
    formatters: {
      log: (o) => scrub(o) as Record<string, unknown>,
      bindings: (b) => scrub(b) as Record<string, unknown>,
    },
  };
  return scrubChildren(destination ? pino(options, destination) : pino(options));
}

/** pino's `formatters.bindings` does not see child bindings, so every child() scrubs its own. */
function scrubChildren(logger: Logger): Logger {
  const child = logger.child.bind(logger);
  logger.child = ((bindings: pino.Bindings, opts?: pino.ChildLoggerOptions) =>
    scrubChildren(child(scrub(bindings) as pino.Bindings, opts))) as unknown as Logger["child"];
  return logger;
}

/** The bindings every step-session log line carries. */
export function stepLogger(log: Log, ids: { run_id: string; step_id: string; client_id: string | null; start_count: number }): Log {
  return log.child(ids);
}
