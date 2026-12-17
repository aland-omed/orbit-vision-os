// Smoke check of a running agent service (`npm start`): /health and a /steps/start with the shared
// fixture. Without ANTHROPIC_API_KEY the start must be refused with 409 test_mode. Prints the
// response bodies only; the service token is read from .env and never printed.
// Usage: node --import tsx scripts/smoke-test-mode.ts [base_url]
import { existsSync, readFileSync } from "node:fs";

const envPath = new URL("../.env", import.meta.url);
if (existsSync(envPath)) process.loadEnvFile(envPath);
const base = process.argv[2] ?? `http://127.0.0.1:${process.env["AGENT_PORT"] ?? "4100"}`;
const token = process.env["ORBIT_SERVICE_TOKEN"] ?? "";
const fixture: unknown = JSON.parse(readFileSync(new URL("../../../contracts/fixtures/step_start.json", import.meta.url), "utf8"));
const headers = {
  authorization: `Bearer ${token}`,
  "content-type": "application/json",
};

const unauth = await fetch(`${base}/health`);
console.log(`GET /health without token -> ${unauth.status} ${await unauth.text()}`);
const health = await fetch(`${base}/health`, { headers });
console.log(`GET /health -> ${health.status} ${await health.text()}`);
const step = (fixture as { step_id: string }).step_id;
const start = await fetch(`${base}/steps/start`, {
  method: "POST",
  headers: { ...headers, "idempotency-key": `step:${step}:start:1` },
  body: JSON.stringify(fixture),
});
console.log(`POST /steps/start -> ${start.status} ${await start.text()}`);

// The Director (p1.director): without ANTHROPIC_API_KEY a turn is refused with 409 test_mode and
// nothing starts; an interrupt of a turn that never started answers 404 and tombstones it, so a
// later start of that turn is refused with 409 not_started.
const turnFixture = JSON.parse(readFileSync(new URL("../../../contracts/fixtures/director_turn_start.json", import.meta.url), "utf8")) as {
  turn_id: string;
  user_id: string;
};
const turnStart = await fetch(`${base}/director/turns`, {
  method: "POST",
  headers: { ...headers, "idempotency-key": `director:${turnFixture.turn_id}:start` },
  body: JSON.stringify(turnFixture),
});
console.log(`POST /director/turns -> ${turnStart.status} ${await turnStart.text()}`);
const smokeTurn = crypto.randomUUID();
const interrupt = await fetch(`${base}/director/interrupt`, {
  method: "POST",
  headers: { ...headers, "idempotency-key": `director:${smokeTurn}:interrupt` },
  body: JSON.stringify({ user_id: turnFixture.user_id, turn_id: smokeTurn }),
});
console.log(`POST /director/interrupt (never started) -> ${interrupt.status} ${await interrupt.text()}`);
const afterTombstone = await fetch(`${base}/director/turns`, {
  method: "POST",
  headers: { ...headers, "idempotency-key": `director:${smokeTurn}:start` },
  body: JSON.stringify({ ...turnFixture, turn_id: smokeTurn }),
});
console.log(`POST /director/turns (tombstoned turn) -> ${afterTombstone.status} ${await afterTombstone.text()}`);
