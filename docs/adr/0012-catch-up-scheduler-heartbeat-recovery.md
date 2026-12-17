
# ADR 0012: Catch-up scheduler and heartbeat recovery for a machine that sleeps

Status: accepted
Date: 2026-11-02

## Context

The host machine sleeps and shuts down, so agents stop and schedules are missed (docs/LIMITATIONS.md). Long-running work must survive service restart and machine sleep (docs/PRINCIPLES.md rule 10). Expensive work must never run twice silently or be treated as free (rule 7).

## Decision

- **Running steps send heartbeats.** Every running step writes one every 15 s to `/internal/v1/steps/{id}/heartbeat`.
- **`RecoverInterruptedRuns` recovers lost steps.** It marks steps whose last sign of life is older than 2 minutes as `interrupted`, re-queues them with the same inputs, and emits `step.recovered`. Approved artifacts are never touched.
- **Schedules are recorded in `schedule_runs`.** `CatchUpSchedules` computes the occurrences missed since the scheduler heartbeat and collapses them to the latest occurrence per schedule. It runs them with idempotency keys.
- **The Director resumes from the Postgres session store.** The "resumed after restart" marker it shows is a real event (docs/ARCHITECTURE.md section 4).

## Alternatives considered

- **Scheduled research assumed always-on**. Rejected: a local machine sleeps and shuts down.
- **Catch-up on boot only.** Rejected: it loses schedules missed during sleep while the scheduler process stays alive (DECISIONS 2026-11-02, p0.recovery).
- **Laravel's default 24-hour overlap lock.** Rejected: it can silence a task after a crash (same row).
- **At-most-once occurrences.** Rejected: they lose failed occurrences (same row).

## Consequences

**Recovery** (DECISIONS 2026-11-02, p0.recovery):
- The stale window is 120 s, measured from the newer of heartbeat and start.
- Tokens of the interrupted attempt are revoked.
- The new attempt is a new row (`unique(run_id, key, attempt)`) that inherits the dependency edges.
- After 3 attempts (or a lower `retry.max_attempts`), the step is blocked with reason `recovery`.
- The interrupted attempt's budget reservation stays open, because its spend is unknown.

**Catch-up** (DECISIONS 2026-11-02, p0.recovery):
- `CatchUpSchedules` is the single runner. It runs every minute, and once on boot via `orbit:recover`.
- Cron is evaluated in the scheduler timezone; keys are UTC.
- Occurrences are at-least-once:
  - a failed claim retries with a backoff of 5 min × attempts;
  - an abandoned claim retries after a 15-minute lease;
  - each occurrence gets up to 3 attempts;
  - an older failed occurrence is skipped once a newer one ran.
- Jobs must be idempotent and dispatch their work within seconds.
- Overlap locks expire after 2 minutes.

**Boundaries:**
- Starting steps (ambiguous start) are left to the dispatcher, not recovery (DECISIONS 2026-11-02, p1.workflow_engine_v0 review H1).
- A heartbeat answers 409 `paused` while AI is paused (review M1).

**Known limits** (docs/LIMITATIONS.md):
- A crashed agent can show as working for about three minutes.
- Failed scheduled jobs and dead letters raise no alert.
- The live proof that kills the real agent service mid-step is pending p0.agent_service, so p0.recovery is `implemented`, not `verified`.

## Code references

- app/Modules/Workflows/Application/RecoverInterruptedRuns.php
- app/Modules/Workflows/Application/CatchUpSchedules.php
- app/Modules/Workflows/Application/RunSchedule.php
- app/Modules/Workflows/Infrastructure/ScheduleRun.php
- app/Modules/Workflows/Console/RecoverCommand.php
- routes/console.php
- Procfile.dev
- services/agent/src/lifecycle/heartbeat.ts
