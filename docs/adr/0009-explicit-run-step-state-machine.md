
# ADR 0009: Explicit run and step state machine over Horizon

Status: accepted
Date: 2026-11-02

## Context

Workflows mix model steps, budget gates, approvals and human waits. They must survive refresh, restart and sleep (docs/PRINCIPLES.md rule 10), and every queued job must be safe to run twice (docs/PRINCIPLES.md section 5). Horizon runs the queues, but a queue alone does not record where a run stands.

## Decision

- **The workflow engine is an explicit state machine in `app/Modules/Workflows`**, built on three tables:
  - `workflow_definitions`: versioned JSON from `database/workflows/`, immutable once loaded;
  - `workflow_runs`;
  - `run_steps`, with dependency edges in `step_dependencies` (docs/ARCHITECTURE.md).
- **Statuses are enforced at the model and at the database:**
  - The `RunStatus` and `StepStatus` enums guard every transition. The `WorkflowRun` and `RunStep` models refuse any change outside docs/PROTOCOLS.md section 9 with `IllegalTransition`.
  - Check constraints hold the status values.
- **Horizon jobs move state; they do not hold it.** Human waits are statuses (`blocked`, `awaiting_approval`), not sleeping jobs.
- **`DispatchReadySteps` is the dispatcher.** It runs every 5 s and after every completion, and reaches the agent service through the `AgentService` port.

## Alternatives considered

Not recorded.

## Consequences

The full transition table is in docs/PROTOCOLS.md section 9. Implementation refined it as follows; all rows are dated 2026-11-02.

- **Statuses added** (p1.workflow_engine_v0):
  - `pending` for steps waiting on inputs, so a `queued` badge never shows on a step that cannot start.
  - Runs have no `failed` status. A failed step blocks its run for a human decision.
- **Approval is a step property** (review D3):
  - A completed gated step gets `awaiting_approval_kind` and a `step.awaiting_approval` event.
  - Dependents are never promoted while it is owed.
  - The run moves to `awaiting_approval` only from `running`.
  - Gated steps may not have parallel siblings.
  - This replaced a run-level-only gate, which a sibling block bypassed.
- **Start identity** (review M4, re-review M3):
  - `start_count` numbers each start of a row, and the start key is `step:{id}:start:{n}`.
  - The queued → running update also resets `start_attempts` and clears `session_id`.
  - A "starting" step (running, null session) shows as queued, and the dispatcher, not recovery, retries it.
- **Every session is recorded** (re-review M1). `step_sessions` keeps every session of a row. A superseded session's late completion records its costs but cannot finish the step.
- **Interrupt tombstones** (re-review M2). An interrupt carries `start_count`. A 404 tombstones that start, and only that 404 releases a reservation.
- **Pause** (review M1). Pause blocks and interrupts running steps with reason `paused`; resume re-queues them.
- **The dispatcher is single and repeat-safe** (p1.workflow_engine_v0):
  - one tick at a time, under a session advisory lock;
  - lifecycle events use UUID v5 ids, so repeats are recorded once.
- **Approvals do not exist yet.** There is no `approvals` table, and nothing clears the owed marker until p1.approval (docs/LIMITATIONS.md).
- **This file closes the gap.** It replaces the "missing ADR 0009 file" note in DECISIONS (p1.workflow_engine_v0).

## Code references

- app/Modules/Workflows/Domain/RunStatus.php
- app/Modules/Workflows/Domain/StepStatus.php
- app/Modules/Workflows/Domain/IllegalTransition.php
- app/Modules/Workflows/Infrastructure/DispatchReadySteps.php
- app/Modules/Workflows/Application/CompleteStep.php
- app/Modules/Workflows/Infrastructure/StepSession.php
- app/Modules/Policy/Application/EnforceStepBudget.php
- database/migrations/2026_11_02_001100_create_workflow_engine_tables.php
- database/migrations/2026_11_02_001300_engine_review_fixes.php
- database/migrations/2026_11_02_001400_create_step_sessions.php
