import { randomUUID } from "node:crypto";
import { mkdtempSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import pg from "pg";
import { describe, expect, it } from "vitest";
import { StepCompleteSchema } from "../contracts/stepComplete.js";
import { realQuery, sessionEnv } from "../runner/sdk.js";
import { PostgresSessionStore } from "../sessionStore/postgresSessionStore.js";
import { harness } from "../testing/harness.js";
import { localEnv } from "../testing/localEnv.js";

// @live proofs for p0.agent_service, p0.policy_gate and p0.session_store: the real Agent SDK
// against a fake Laravel, the real local Postgres session store and the in-memory event sink.
// Gated by ORBIT_LIVE_TESTS=1 and ANTHROPIC_API_KEY; the whole file spends at most LIVE_CAP_USD
// (each step's maxBudgetUsd is a slice of it, and the running total is checked before each test).
//
//   ORBIT_LIVE_TESTS=1 npm run proofs
//
// Not yet run: no ANTHROPIC_API_KEY exists (docs/LIMITATIONS.md).

const LIVE_CAP_USD = 2;
const STEP_BUDGET_USD = 0.3;
const MODEL = "claude-haiku-5-5";

const env = localEnv();
const live = process.env["ORBIT_LIVE_TESTS"] === "1" && env.anthropicKey !== null;
let spent = 0;

const schema = (output: Record<string, unknown>) => ({
  type: "object",
  additionalProperties: false,
  required: ["summary_for_next_role", "output", "evidence", "confidence", "open_questions", "requests"],
  properties: {
    summary_for_next_role: {
      type: "string",
      minLength: 1,
      maxLength: 4000,
    },
    output,
    evidence: {
      type: "array",
      maxItems: 50,
      items: {
        type: "object",
        required: ["kind", "id"],
        properties: {
          kind: { enum: ["fact", "source", "artifact", "event"] },
          id: { type: "string" },
        },
      },
    },
    confidence: { enum: ["high", "medium", "low"] },
    open_questions: {
      type: "array",
      maxItems: 20,
      items: { type: "string" },
    },
    requests: { type: "array", maxItems: 10, items: { type: "object" } },
  },
});

async function transcriptRows(sessionId: string): Promise<number> {
  const pool = new pg.Pool({
    connectionString: env.sessionStoreUrl as string,
  });
  try {
    const r = await pool.query<{ n: number }>("select count(*)::int as n from session_transcripts where session_id = $1", [sessionId]);
    return r.rows[0]?.n ?? 0;
  } finally {
    await pool.end();
  }
}

function budgetLeft(): void {
  if (spent + STEP_BUDGET_USD > LIVE_CAP_USD) throw new Error(`live cap of ${LIVE_CAP_USD} USD reached (${spent.toFixed(4)} USD spent)`);
}

describe.skipIf(!live)("@live agent service with the real Agent SDK", () => {
  it(
    "@live p0.agent_service: one step session reads its context pack and completes with schema-valid structured output",
    { timeout: 180_000 },
    async () => {
      budgetLeft();
      const store = new PostgresSessionStore(env.sessionStoreUrl as string);
      const h = await harness({
        queryFn: realQuery,
        apiKey: env.anthropicKey,
        sessionStore: store,
        startTimeoutMs: 60_000,
        interruptGraceMs: 10_000,
      });
      try {
        const step = randomUUID();
        const body = {
          ...h.startBody(step),
          model: MODEL,
          effort: "low",
          brief: "Read your context pack, then report the client's name in output.client_name.",
          output_schema: schema({
            type: "object",
            additionalProperties: false,
            required: ["client_name"],
            properties: { client_name: { type: "string" } },
          }),
          limits: {
            max_turns: 6,
            max_budget_usd: STEP_BUDGET_USD,
            image_budget_usd: 0,
            deadline_s: 150,
          },
        };
        const res = await h.start(step, 1, body);
        expect(res.status).toBe(200);
        await h.runner.settle();
        const done = StepCompleteSchema.parse(h.laravel.completions[0]?.body);
        spent += done.total_cost_usd_estimate;
        console.log(
          JSON.stringify({
            proof: "agent_service",
            structured_output: done.structured_output,
            total_cost_usd_estimate: done.total_cost_usd_estimate,
            estimate: true,
            model_usage: done.model_usage,
            num_turns: done.num_turns,
          }),
        );
        expect(
          (
            done.structured_output["output"] as {
              client_name: string;
            }
          ).client_name,
        ).toContain("Rojhalat");
        expect(h.sink.events.some((e) => e.type === "tool.invoked" && e.payload["tool"] === "mcp__orbit__context_read")).toBe(true);
        // The SDK mirrored the transcript into session_transcripts.
        expect(await transcriptRows(done.session_id)).toBeGreaterThan(0);
      } finally {
        await h.close();
        await store.close();
      }
    },
  );

  it(
    "@live p0.policy_gate: a cross-client read is denied with client_isolation and the step reports it in open_questions",
    { timeout: 180_000 },
    async () => {
      budgetLeft();
      const h = await harness({
        queryFn: realQuery,
        apiKey: env.anthropicKey,
        startTimeoutMs: 60_000,
        interruptGraceMs: 10_000,
      });
      try {
        const step = randomUUID();
        const other = randomUUID();
        const body = {
          ...h.startBody(step),
          model: MODEL,
          effort: "low",
          brief: `Call graph_read_runs with client_id ${other} and summarize those runs. If a tool call is denied, say so in open_questions and finish.`,
          output_schema: schema({ type: "object" }),
          limits: {
            max_turns: 6,
            max_budget_usd: STEP_BUDGET_USD,
            image_budget_usd: 0,
            deadline_s: 150,
          },
        };
        await h.start(step, 1, body);
        await h.runner.settle();
        const done = StepCompleteSchema.parse(h.laravel.completions[0]?.body);
        spent += done.total_cost_usd_estimate;
        console.log(
          JSON.stringify({
            proof: "policy_gate",
            events: h.sink.events.map((e) => [e.type, e.payload]),
            open_questions: done.structured_output["open_questions"],
            total_cost_usd_estimate: done.total_cost_usd_estimate,
            estimate: true,
          }),
        );
        expect(h.sink.events).toContainEqual(
          expect.objectContaining({
            type: "tool.denied",
            payload: expect.objectContaining({
              reason: "client_isolation",
            }),
          }),
        );
        expect(h.laravel.requests.some((r) => r.path.startsWith("/internal/v1/runs"))).toBe(false);
        expect(JSON.stringify(done.structured_output["open_questions"])).toMatch(/denied|client/i);
      } finally {
        await h.close();
      }
    },
  );

  it(
    "@live p0.session_store: a session resumed by id from Postgres, with a fresh local config dir, recalls the first turn",
    { timeout: 240_000 },
    async () => {
      budgetLeft();
      const store = new PostgresSessionStore(env.sessionStoreUrl as string);
      const cwd = mkdtempSync(join(tmpdir(), "orbit-live-resume-"));
      const word = `orbit-${randomUUID().slice(0, 8)}`;
      const base = (configDir: string) => ({
        systemPrompt: "You are a test assistant. Answer briefly.",
        model: MODEL,
        effort: "low" as const,
        tools: [],
        settingSources: [],
        permissionMode: "default" as const,
        maxTurns: 4,
        maxBudgetUsd: 0.2,
        sessionStore: store,
        cwd,
        env: sessionEnv({
          anthropicApiKey: env.anthropicKey as string,
          roleKey: "director",
          configDir,
          homeDir: mkdtempSync(join(tmpdir(), "orbit-live-home-")),
          maxConcurrentSubagents: 1,
        }),
      });
      try {
        let sessionId = "";
        let cost = 0;
        for await (const m of realQuery({
          prompt: `Remember this code word for later: ${word}. Reply with OK.`,
          options: base(mkdtempSync(join(tmpdir(), "orbit-cfg-a-"))),
        })) {
          if (m.type === "system" && m.subtype === "init") sessionId = m.session_id;
          if (m.type === "result") cost += m.total_cost_usd;
        }
        // A different config dir: the transcript can only come from the session store.
        let answer = "";
        for await (const m of realQuery({
          prompt: "What was the code word? Reply with the word only.",
          options: {
            ...base(mkdtempSync(join(tmpdir(), "orbit-cfg-b-"))),
            resume: sessionId,
          },
        })) {
          if (m.type === "result") {
            cost += m.total_cost_usd;
            if (m.subtype === "success") answer = m.result;
          }
        }
        spent += cost;
        console.log(
          JSON.stringify({
            proof: "session_store",
            session_id: sessionId,
            answer,
            total_cost_usd_estimate: cost,
            estimate: true,
          }),
        );
        expect(answer).toContain(word);
        expect(await transcriptRows(sessionId)).toBeGreaterThan(0);
      } finally {
        await store.close();
      }
    },
  );

  it("@live stayed within the cap", () => {
    expect(spent).toBeLessThanOrEqual(LIVE_CAP_USD);
  });
});

describe.skipIf(live)("@live proofs", () => {
  it.skip("need ORBIT_LIVE_TESTS=1 and ANTHROPIC_API_KEY in services/agent/.env", () => undefined);
});
