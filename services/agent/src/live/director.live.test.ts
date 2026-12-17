import { randomUUID } from "node:crypto";
import { mkdtempSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import pg from "pg";
import { describe, expect, it } from "vitest";
import { DirectorDeltaSchema, type DirectorDelta } from "../contracts/directorDelta.js";
import { FileDirectorLedger } from "../director/directorLedger.js";
import { realQuery } from "../runner/sdk.js";
import { PostgresSessionStore } from "../sessionStore/postgresSessionStore.js";
import { harness, until } from "../testing/harness.js";
import { localEnv } from "../testing/localEnv.js";

// @live Director proofs (p1.director; they complete the p0.session_store phase proof): the real
// Agent SDK, a fake Laravel with the Director tool endpoints, the real local Postgres session store
// and an in-memory delta sink. Gated by ORBIT_LIVE_TESTS=1 and ANTHROPIC_API_KEY; the whole file
// spends at most LIVE_CAP_USD (each turn's maxBudgetUsd is a slice of it, and the running total of
// the turns' `done` / `error` results is checked before each turn).
//
//   ORBIT_LIVE_TESTS=1 npm run proofs -- director
//
// Proof 1: a two-turn conversation on one session (turn 2 resumes turn 1 by its session id).
// Proof 2: kill and restart: a new service process (new runner, fresh SDK config dir, the ledger
// reloaded from disk) resumes the same session from Postgres, and a third turn cites the run id and
// status it read with a tool in turn 1, without calling a tool again.
//
// Not yet run: no ANTHROPIC_API_KEY exists (docs/LIMITATIONS.md).

const LIVE_CAP_USD = 2;
const TURN_BUDGET_USD = 0.35;
const MODEL = process.env["ORBIT_LIVE_DIRECTOR_MODEL"] ?? "claude-haiku-5-5";

const env = localEnv();
const live = process.env["ORBIT_LIVE_TESTS"] === "1" && env.anthropicKey !== null && env.sessionStoreUrl !== null;
let spent = 0;

const CLIENT = "1f2e3d4c-5b6a-4978-8a9b-0c1d2e3f4a5b";
const RUN = { id: "7e1d2c3b-4a5f-4e6d-8c7b-9a0b1c2d3e4f", client_id: CLIENT, status: "running" };

function budgetLeft(): void {
  if (spent + TURN_BUDGET_USD > LIVE_CAP_USD) throw new Error(`live cap of ${LIVE_CAP_USD} USD reached (${spent.toFixed(4)} USD spent)`);
}

async function transcriptRows(sessionId: string): Promise<number> {
  const pool = new pg.Pool({ connectionString: env.sessionStoreUrl as string });
  try {
    const r = await pool.query<{ n: number }>("select count(*)::int as n from session_transcripts where session_id = $1", [sessionId]);
    return r.rows[0]?.n ?? 0;
  } finally {
    await pool.end();
  }
}

type H = Awaited<ReturnType<typeof harness>>;

async function turn(h: H, user: string, text: string, sessionId: string | null) {
  budgetLeft();
  const id = randomUUID();
  const body = {
    ...h.turnBody(id, { user, text, sessionId, limits: { max_turns: 6, max_budget_usd: TURN_BUDGET_USD, deadline_s: 150 } }),
    model: MODEL,
    effort: "low",
  };
  const res = await h.startTurn(id, body);
  const answer = (await res.json()) as { ok: boolean; data?: { session_id: string } };
  expect(res.status).toBe(200);
  const deltas = (): DirectorDelta[] =>
    h.deltaSink.entries
      .filter((e) => e.stream === h.streamKey(user))
      .map((e) => DirectorDeltaSchema.parse(JSON.parse(e.delta)))
      .filter((d) => d.turn_id === id);
  await until(() => deltas().some((d) => d.type === "done" || d.type === "error"), 160_000);
  const ds = deltas();
  const end = ds.at(-1);
  const result = end && (end.type === "done" || end.type === "error") ? end.result : undefined;
  spent += result?.total_cost_usd_estimate ?? TURN_BUDGET_USD;
  const reply = ds.map((d) => (d.type === "text" ? d.text : "")).join("");
  console.log(
    JSON.stringify({
      proof: "director_turn",
      turn_id: id,
      seq: ds.map((d) => d.seq),
      types: ds.map((d) => d.type),
      reply,
      result,
      estimate: true,
    }),
  );
  expect(ds.map((d) => d.seq)).toEqual(ds.map((_, i) => i + 1));
  return { id, sessionId: answer.data?.session_id as string, ds, reply, end };
}

describe.skipIf(!live)("@live Director with the real Agent SDK", () => {
  it(
    "@live p1.director: two turns on one session, then a restarted service resumes it from Postgres and a third turn cites a turn-1 tool result",
    { timeout: 600_000 },
    async () => {
      const store = new PostgresSessionStore(env.sessionStoreUrl as string);
      const state = mkdtempSync(join(tmpdir(), "orbit-live-director-"));
      const user = randomUUID();
      const laravel = { clients: [{ id: CLIENT, name: "Rojhalat Kitchen" }], runs: [RUN] };
      const h1 = await harness({
        queryFn: realQuery,
        apiKey: env.anthropicKey,
        sessionStore: store,
        stateDir: state,
        directorLedger: new FileDirectorLedger(join(state, "director.jsonl")),
        laravel,
        startTimeoutMs: 60_000,
        interruptGraceMs: 10_000,
      });
      let sessionId: string;
      try {
        // Turn 1: the office and one run, from tools only.
        const t1 = await turn(h1, user, `What is everyone working on? Also read run ${RUN.id} and tell me its status.`, null);
        sessionId = t1.sessionId;
        expect(t1.end?.type).toBe("done");
        expect(h1.laravel.requests.some((r) => r.path === "/internal/v1/roles")).toBe(true);
        expect(h1.laravel.requests.some((r) => r.path === `/internal/v1/runs/${RUN.id}`)).toBe(true);
        // Cards only from tool results: every card delta names a card Laravel stored on this turn.
        const stored = new Set((h1.laravel.directorCards.get(t1.id) ?? []).map((c) => c["card_id"]));
        const cards = t1.ds.filter((d) => d.type === "card");
        expect(cards.length).toBeGreaterThan(0);
        for (const c of cards) expect(stored.has(c.type === "card" ? c.card_id : "")).toBe(true);

        // Turn 2: the same session, resumed by id (never forked).
        const t2 = await turn(h1, user, "Which role is idle right now? Answer in one sentence.", sessionId);
        expect(t2.sessionId).toBe(sessionId);
        expect(t2.end?.type).toBe("done");
        expect(t2.reply.toLowerCase()).toContain("strategist");
      } finally {
        await h1.close();
      }

      // Kill and restart: a new process with a fresh config dir; the transcript can only come from Postgres.
      const h2 = await harness({
        queryFn: realQuery,
        apiKey: env.anthropicKey,
        sessionStore: store,
        stateDir: state,
        directorLedger: new FileDirectorLedger(join(state, "director.jsonl")),
        laravel,
        startTimeoutMs: 60_000,
        interruptGraceMs: 10_000,
      });
      try {
        const t3 = await turn(
          h2,
          user,
          "Without calling any tool: what was the status of the run you read in my first message? Quote its run id and say which tool result it came from.",
          sessionId,
        );
        expect(t3.sessionId).toBe(sessionId);
        expect(t3.end?.type).toBe("done");
        expect(t3.reply).toContain(RUN.id);
        expect(t3.reply.toLowerCase()).toContain("running");
        expect(h2.laravel.requests.some((r) => r.path.startsWith("/internal/v1/runs"))).toBe(false);
        expect(await transcriptRows(sessionId)).toBeGreaterThan(0);
        console.log(
          JSON.stringify({ proof: "director_resume_after_restart", session_id: sessionId, spent_usd_estimate: spent, estimate: true }),
        );
      } finally {
        await h2.close();
        await store.close();
      }
    },
  );

  it("@live stayed within the cap", () => {
    expect(spent).toBeLessThanOrEqual(LIVE_CAP_USD);
  });
});

describe.skipIf(live)("@live Director proofs", () => {
  it.skip("need ORBIT_LIVE_TESTS=1, ANTHROPIC_API_KEY and SESSION_STORE_DATABASE_URL in services/agent/.env", () => undefined);
});
