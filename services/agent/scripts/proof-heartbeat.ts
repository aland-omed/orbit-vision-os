// p0.recovery live proof helper: beats for one step with the real heartbeat client until killed.
// Stands in for a step session's heartbeat loop; the full agent runtime arrives with p0.agent_service.
// Env: INTERNAL_API_URL, STEP_ID, TOKEN_FILE.
import { readFileSync } from "node:fs";
import { startHeartbeat } from "../src/lifecycle/heartbeat.js";

const token = readFileSync(process.env.TOKEN_FILE ?? "", "utf8").trim();
startHeartbeat({
  internalApiUrl: process.env.INTERNAL_API_URL ?? "http://127.0.0.1:8000/internal/v1",
  stepId: process.env.STEP_ID ?? "",
  capabilityToken: token,
  intervalMs: 15_000,
  onStop: (reason) => {
    console.log(JSON.stringify({ msg: "heartbeat stop", reason }));
    process.exit(0);
  },
  onError: (error) => console.log(JSON.stringify({ msg: "heartbeat error", error: String(error) })),
});
console.log(JSON.stringify({ msg: "heartbeat loop started", pid: process.pid }));
