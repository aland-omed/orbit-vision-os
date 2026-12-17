import { describe, expect, it } from "vitest";
import { createLogger, scrub } from "./log.js";
import { LogCapture } from "./testing/harness.js";

describe("log redaction (Sec 9)", () => {
  it("drops any key matching token|key|secret|authorization|url at any depth, in records and bindings", () => {
    const out = new LogCapture();
    const log = createLogger(out).child({ step_id: "s", capabilityToken: "jwt-in-binding" });
    log.info(
      {
        run_id: "r",
        nested: {
          deeper: [{ Authorization: "Bearer x", apiKey: "k", ok: 1 }],
          SESSION_STORE_DATABASE_URL: "postgres://u:p@h/d",
          client_secret: "s",
        },
        idempotency_key: "step:x",
        internalApiUrl: "http://x",
        tool: "mcp__orbit__context_read",
      },
      "m",
    );
    const line = out.lines.join("\n");
    for (const leaked of ["jwt-in-binding", "Bearer x", "postgres://", "client_secret", "apiKey", "http://x", "step:x"])
      expect(line).not.toContain(leaked);
    expect(out.records()[0]).toMatchObject({
      step_id: "s",
      run_id: "r",
      tool: "mcp__orbit__context_read",
      nested: { deeper: [{ ok: 1 }] },
    });
  });

  it("bounds depth and reduces errors to name and message", () => {
    let deep: Record<string, unknown> = { v: 1 };
    for (let i = 0; i < 20; i++) deep = { d: deep };
    expect(JSON.stringify(scrub(deep))).toContain("[depth]");
    expect(scrub(new Error("boom"))).toEqual({ name: "Error", message: "boom" });
  });
});
