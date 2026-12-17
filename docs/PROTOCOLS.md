# Protocols

## 1. Event model

Table `events`: `seq bigserial`, `id uuid`, `type`, `occurred_at`, `run_id`, `step_id`, `role_key`, `client_id`, `actor` (`role:<key>`, `user:<id>`, `system`, `codex`), `summary` (human-readable, max 200 chars), `payload jsonb`, `source` (`laravel`, `agent_sdk_hook`, `agent_sdk_stream`, `codex_sdk`, `render`, `human`).

| Type | Emitted by | Payload essentials | Office effect |
|---|---|---|---|
| `run.created` | Laravel | workflow, trigger, client | Run card appears in ledger |
| `step.queued` | Laravel | role, step | Role gets a queued badge |
| `step.started` | Laravel on agent ack | model, attempt, start (never the session id) | Role status working, screen shows artifact placeholder |
| `tool.invoked` | PostToolUse hook (and PostToolUseFailure, with `ok: false`); never for the SDK's `StructuredOutput` | `{tool, ok, duration_ms, subagent_id?}`; `tool` is the model-facing name (`mcp__orbit__context_read`) | Small tool chip pulses on the role's desk |
| `tool.denied` | PreToolUse policy gate or canUseTool | `{tool, reason, message}`, reason `scope`, `client_isolation`, `budget`, `domain_policy`, `paused` or `policy_unavailable` (the gate could not read Laravel's policy state and failed closed) | Red chip on the role's desk |
| `subagent.started` / `subagent.completed` | SubagentStart/Stop hooks | `{name, agent_id}` (`name` is the subagent type); purpose and cost estimate are not known to the hooks | Marker appears or clears beside the desk |
| `consultation.requested` / `consultation.answered` | Laravel (`POST /internal/v1/consultations`; `CompleteStep` of the consulted child step), actor `system`, source `laravel` | `{consultation_id, from_role, to_role, asking_step_id, consulted_step_id}`; `answered` adds `{cost_usd_estimate, confidence}` (never the question or answer text) | Question line from desk to desk (p2.engine_full) |
| `artifact.created` / `artifact.versioned` | Laravel, from `POST /internal/v1/artifacts` (p1.roles_v0), actor `role:<step role>` | `{artifact_id, kind, version, lineage_id}`; `artifact.versioned` for version 2 and later | Screen thumbnail updates |
| `handoff.created` | Laravel | from step, to step, summary | Dossier slides between desks |
| `review.requested` / `review.completed` | Laravel (`ReviewEvents`): a `reviewer` step that has an upstream step. `requested` is recorded with `step.started`, `completed` in the transaction that accepts the step's result; actor `system`. Ids derive from the step and its start, so a replay records each once. An owner's question to the Reviewer (no upstream step) is not a review and records neither | requested: `{review_id: "<step_id>:<start_count>", maker_role, reviewer_role}`; completed: `{review_id, verdict: pass\|revise\|block, findings_count}` (the findings stay in the step output). The row's `step_id` is the Reviewer's step | Maker and reviewer walk to the review table until completed |
| `assignment.created` / `assignment.completed` | Laravel, production module. `created` with `production.assigned` in the booking (`AssignProduction`, so `production_assign` and the owner/producer route), actor as the booking's (`role:producer` for the tool); `completed` when the assignee submits (`AssignmentActions::submit`), actor `user:<id>`. Id derived from the assignment, so a replay records each once | `{assignment_id, human_role: videographer\|editor}` | A brief goes from the Producer's desk to the human's station; the avatar works until completed, then celebrates |
| `revision.started` | Laravel | `{approval_id, round, previous_step_id, reason_code}` on the new attempt (p1.approval) | Role status revising |
| `approval.requested` | Laravel, in the transaction that completes a gated step (p1.approval) | `{approval_id, kind, subject_type, subject_id, round, artifact_ids}` (`artifact_ids`: the artifacts now `pending_approval` under it, p1.roles_v0; may be empty); `step_id`, `run_id`, `role_key`, `client_id` of the gated step | Owner desk badge, Director card |
| `approval.recorded` | Laravel (`POST /api/v1/approvals`), actor `user:<id>`, source `human` | `{approval_id, kind, decision: approved\|rejected\|revise, reason_code, round, next_step_id}` (the note is not copied into events); same step and run as the request | Badge clears, next step |
| `step.blocked` | Laravel | reason code, proposed resolution | Red marker, Director alert |
| `step.failed` | Laravel | error class | Red marker |
| `step.recovered` | Laravel | retry count; when the agent reported the interruption only `agent_reason`, `spend_known` and `turns`, never the agent's `detail` or `errors` (M4) | Marker clears |
| `step.awaiting_approval` | Laravel | step_id, kind | Approval owed for the step's output; its dependents wait (p1.workflow_engine_v0, D3) |
| `step.completed` | Laravel | cost, turns | Role returns to idle |
| `run.completed` / `run.cancelled` | Laravel | `run.completed`: `{workflow, cost_usd_estimate, outcome: approved\|rejected\|null, approval_id?, reason_code?}` (`outcome` is null for runs without an approval gate) | Ledger line |
| `codex.task.paused` | Laravel, when a queued template task met the emergency stop (agency or client) before it started or before the worker call; the task stays `queued` and runs after the owner resumes (p8.security H1). Recorded once per task. | `{task_id, kind, template_key, reason: ai_paused|client_paused}`. actor `codex`, role `template_studio`, source `laravel` | Template Studio desk shows a held marker |
| `codex.task.started` / `codex.task.completed` / `codex.task.failed` | Laravel from the worker's report (p3.codex_studio; the stream path needs a `template_studio` step, which a template task does not have) | `{task_id, kind, template_key}` plus `base_commit`; `files_changed`, `fixture_status`, `usage` (completed); `code`, `test_mode` (failed). actor `codex`, role `template_studio`, source `codex_sdk` for the worker's own facts (completed, and failed after a worker answer), `laravel` otherwise. Ids are derived from the task id and the event name, so a retried job records each once | Template Studio desk works or shows a red marker |
| `codex.file.changed` | Laravel, from the verified diff (never from Codex's claim) | `{task_id, kind, template_key, path}` | File chip on the Template Studio desk |
| `render.completed` | Render service via Laravel | asset ids | Screen shows render |
| `publish.scheduled` / `publish.completed` / `publish.failed` | Laravel (p6.publishing), actor `system` | `{publication_id, platform, mode}`; plus `external_post_id` (completed), `error_class` (failed). `publish.completed` exists only for a real platform success | Producer desk, calendar |
| `publish.test_recorded` / `publish.blocked` | Laravel (p6.publishing) | `{publication_id, platform, mode: "test"}`; blocked carries `reason` (`paused`, `requires_approval`, `ceiling`) | Marked test mode, never shown as published |
| `ads.change_proposed` / `ads.change_applied` / `ads.change_test_recorded` | Laravel (p6.ads) | `{ad_change_id, campaign_id, kind}` | Ads desk; `applied` only after a real platform write |
| `session.resumed` | Agent service | role (Director); never the session id, which lives only in `run_steps` and `director_sessions` | Director timeline marker |
| `system.ai_paused` / `system.ai_resumed` | Laravel | | Office banner |
| `client.ai_paused` / `client.ai_resumed` | Laravel (`POST /api/v1/clients/{id}/pause\|resume`), actor `user:<id>` | `{client_id, paused}` | The client's run chips show paused |

Consumer fast retry (p1.director-approval-backend): an entry that arrives before Laravel stored its step's session (`StepNotReady`) is remembered in the hash `orbit:events:not_ready` and re-claimed after 1.5 s instead of 60 s, up to 10 times, with `XCLAIM ... RETRYCOUNT` keeping its delivery count, so fast retries never use up the five deliveries; after that the normal 60 s reclaim and dead-letter path takes over. The consumer's blocking read waits at most 1.5 s while such an entry is waiting.

Events are facts. The office never creates events. Idle animation is a local loop with no event behind it, visually distinct and labeled on hover.

### Transport and trust (p0.events)

- **Recording.** Laravel records events with `RecordEvent`, which takes a transaction-scoped advisory lock before inserting, so event-writing transactions commit in `seq` order. A reader that has seen `seq` N never later misses a committed `seq` below N. Rule for callers: record events as the last write of a transaction and keep the transaction short; taking the lock last also avoids lock-order deadlocks with row locks. The wait for the lock is bounded at 5 s.
- **Broadcast.** `RelayEventBroadcasts` sends every committed event after its cursor (`system_flags.events.broadcast_cursor`) in `seq` order on private Reverb channels `office` and `run.{run_id}` as `office.event`, then advances the cursor. It is dispatched after each recording commit and also runs every ten seconds, so a lost dispatch is recovered. The payload equals the backfill row; an event whose Pusher publish request body (event JSON inside request JSON) would exceed 6,000 bytes is sent as a stub with `payload: {}` and `payload_omitted: true` (Reverb's `max_request_size` is 10,000 bytes including headers), and an event whose full broadcast is rejected is retried as a stub; clients backfill stubs. Only an unreachable broadcaster stops the relay, keeping the cursor at the last success. Clients apply events in `seq` order and ignore a `seq` they already applied. Channels are authorized for the `view-office` permission.
- **Stream.** The agent service writes to Redis Stream `orbit:events` (no key prefix) one entry per event with a single field `event` holding the JSON object `{id, type, occurred_at, run_id, step_id, session_id, actor, summary, payload, source}` and no other keys (an entry with any other key, for example a claimed `client_id` or `role_key`, is dead-lettered `unexpected field`; shared fixtures `contracts/fixtures/agent_event*.json` and `contracts/fixtures/invalid/agent_event/`). `id` is a producer-chosen UUID and makes delivery idempotent; `occurred_at` is RFC 3339 and may not be more than five minutes ahead of Laravel's clock; `payload` is a JSON object.
- **Consumer.** Laravel's consumer group `laravel` (consumer name: host name, plus `-once` for one-shot runs) reads the stream, reclaims entries idle for more than 60 s, and acknowledges an entry only after it is persisted or dead-lettered to `orbit:events:dead` with a reason. A batch first checks the database, so an outage claims nothing and uses up no deliveries. Other failures, and entries for a step whose session is not recorded yet, are retried; an entry delivered five times is dead-lettered. `php artisan orbit:events:replay-dead` re-queues dead letters after the cause is fixed. Acknowledged history is trimmed.
- **Producer rule.** The agent service emits step events only after Laravel has accepted the step start and stored the SDK session id; early events are retried for up to five deliveries. Implementation (p0.agent_service): each session holds its events until its `/steps/start` answer has been sent (Laravel stores the session id from that answer), then writes them to the stream in emission order, one at a time; a stream write is retried three times and then logged as lost (`event lost: stream write failed`), never failing the step. Before a session sends its report (`/complete` or `/fail`), every one of its events has been written to the stream or given up on. What this guarantees is the order of writes into Redis per session. It does not guarantee that Laravel persists them before the completion: the consumer reads asynchronously and retries early entries, so a `tool.invoked` row can get a `seq` after the step's `step.completed`. Clients order by `seq`; tool chips are detail, never state. The SDK's own `StructuredOutput` tool call produces no event. Events carry ids, the tool name, the outcome and the denial reason, never tool inputs, tool results or tokens. `source` is `agent_sdk_hook`, `actor` is `role:<role_key of the start request>`, `summary` is cut to 200 characters on a code point boundary. The producer's schema is `AgentEventSchema` in `services/agent/src/events/agentEvent.ts`; `services/agent/src/testing/consumerRules.ts` is a port of the consumer's checks that the agent's tests run every emitted entry through.
- **Trust.** Nothing in an entry is believed. Client, run and role come from the `run_steps` row. An entry for a step must carry that step's `session_id` (set by Laravel when it accepts the agent's start), and its `actor` must be `role:<step role>`, or `codex` for `codex.*` events on a `template_studio` step. Without a step, only `session.resumed` from `role:director` is accepted. Agents may emit only `tool.invoked`, `tool.denied`, `subagent.*`, `codex.*` and `session.resumed`; step lifecycle (`step.started`, `step.completed`, `step.failed`, and the rest) is recorded by Laravel's lifecycle endpoints.
- **Office state.** A role's state in `/api/v1/office/snapshot` comes from its `run_steps` in non-terminal runs (running → working, blocked, queued, and failed when the failed attempt is the latest one; `pending` steps, still waiting on inputs, show nothing); events supply only the detail.

## 2. Normalization from the Agent SDK

| SDK signal | Event |
|---|---|
| `SystemMessage init` | agent acks to Laravel with session id and model (the `/steps/start` answer); Laravel records `step.started`; the heartbeat and the deadline timer start |
| `SystemMessage mirror_error` | not an event; logged as a warning (a session store batch was dropped) |
| `PreToolUse` hook | policy decision; a denial emits `tool.denied` |
| `canUseTool` | scope and client isolation again (rules 1 and 2); a denial emits `tool.denied` |
| `PostToolUse` hook | `tool.invoked` (`ok` is false when the tool result has `isError`) |
| `PostToolUseFailure` hook | `tool.invoked` with `ok: false` |
| `SubagentStart` / `SubagentStop` | `subagent.started` / `subagent.completed` |
| `Stop` hook | not an event; logged |
| `AssistantMessage` text blocks | not emitted as events; the Director's text streams to the chat only |
| `ResultMessage` | agent calls `/internal/v1/steps/{id}/complete` (success with a structured output object) or `/fail` (every other end, docs/API-CONTRACTS.md section C); Laravel records `step.completed` or `step.failed` and the cost ledger row |
| stream ends or throws without a `ResultMessage` | `/fail` with `spend_known: false` |

## 3. Normalization from Codex

| Codex event | Event |
|---|---|
| `thread.started` / `turn.started` | `codex.task.started` |
| `item.completed` with file change | `codex.file.changed` summary |
| `turn.completed` with usage | `codex.task.completed`, cost ledger row |
| `turn.failed` / `error` | `codex.task.failed` |

## 4. Structured output envelope, every step

```
{
  "summary_for_next_role": "string, human readable",
  "output": { ...step-specific schema... },
  "evidence": [{"kind": "fact|source|artifact|event", "id": "..."}],
  "confidence": "high|medium|low",
  "open_questions": ["..."],
  "requests": [{"kind": "consult|approval|human_task", "to": "...", "payload": {...}}]
}
```

Laravel validates with the step schema. Invalid output is re-asked once by the SDK's structured output retry; a second failure fails the step.

The workflow definition holds only the step-specific `output` schema; `StructuredOutputSchema` wraps it in this envelope (all six keys required, no extra keys, `summary_for_next_role` 1 to 4,000 characters, at most 50 evidence items, 20 open questions and 10 requests). The agent service receives the composed schema as `output_schema` and passes it to `outputFormat`; Laravel validates the completion against the same composed schema (opis/json-schema, draft 2020-12).

## 5. Handoff record

`handoffs`: `from_step_id`, `to_step_id`, `run_id`, `client_id`, `summary`, `artifact_ids[]`, `created_at`; unique per (`from_step_id`, `to_step_id`). Laravel writes one when a step completes, for every step that depends on it, with the output's `summary_for_next_role` and the ids of its `evidence` items of kind `artifact`, and records `handoff.created`. The receiving step's context pack includes the summary and artifact references of every handoff addressed to any attempt of that step key in the run, so a retried receiver keeps them; they sit in the pack's `untrusted` section.

## 6. Consultation record

`consultations`: `run_id`, `from_role`, `to_role`, `question`, `context_refs`, `answer`, `cost_usd`, `status`. Depth 1. Max 3 per step. The consulted role runs as a step session with `maxTurns` 3 and the same client scope.

As built (p2.engine_full): table `consultations` (RLS on `client_id`; a consultation needs a client). `POST /internal/v1/consultations` (scope `consult:ask`, asking step token, idempotent on the `Idempotency-Key`) creates the row (`requested`) and a child `run_steps` row in the same run: key `consult_<8 hex of the consultation id>`, role `to_role`, `consultation_id` set, no dependencies, queued. Its definition is the `answer` step of `ask_<to_role>` (read-only scopes, `ask` output schema) with `max_turns` 3 and the budget `ORBIT_CONSULT_BUDGET_USD` (default 0.50), so the child passes the same pause, budget and test-mode gates as any step; its context pack carries the question under `untrusted.trigger`. The child does not take a concurrency slot (the asking step holds one and waits for it; the bound is max 3 per step, depth 1) and is started first. When the child completes, `CompleteStep` stores `answer`, `answer_detail` (`confidence`, `sources`) and `cost_usd` on the row, sets `answered` and records `consultation.answered`; a child that fails, is cancelled or stays blocked is reported as `failed` / `blocked` by `GET /internal/v1/consultations/{id}` (the owner sees the blocker). Refusals: asking step not running (409 `step_not_running`), the asker is itself a consultation (409 `consult_depth`), a fourth consultation (409 `consult_limit`), a role with no ask definition or the asker's own role (422 `invalid_role`), a run without a client (409 `client_required`). Consultation children are not workflow steps: run completion and the approve rule ignore them.

## 7. Approval record

`approvals`: `subject_type`, `subject_id`, `kind` (`concept`, `script`, `graphic`, `plan`, `publish`, `ad_change`, `facts`, plus `brief`, `brand_kit`, `report` from the workflow gates), `decision` (`approved`, `rejected`, `revise`), `user_id`, `note`, `created_at`. Immutable. A rejection or revise carries a structured reason code plus free text.

As built (p1.approval): one row per owed approval, created `pending` by `CompleteStep` in the transaction that completes a step with an `approval:<kind>` gate, beside the `awaiting_approval_kind` marker (`subject_type: "step_output"`, `subject_id` = the step id, `round` = earlier revise requests for that step key in the run). At most one `pending` row per (step, kind). The decision is written once: `status` moves from `pending` to `approved`, `rejected` or `revise_requested` with `decided_by`, `decided_at`, `decision_note`, `reason_code`, or to `cancelled` when its run is cancelled; a database trigger refuses any later change and `orbit_app` cannot delete rows. Reason codes (reject and revise): `off_brief`, `wrong_angle`, `factually_wrong`, `weak_evidence`, `off_brand`, `wrong_timing`, `cultural_fit`, `not_needed`, `other`.

Revision rounds (rule 9): a gated output gets at most `revision_rounds` rounds of model work from its step definition (default 2: the original and one revision; p2.engine_full generalises the p1 revise-once rule). The round-limit applies per step key: the `revision_rounds`-th `revise` creates the attempt already blocked. Below, the default (2) is described. The first `revise` queues attempt n+1 of the gated step with the owner's note in its context pack under `untrusted.revision_requests` (`[{approval_id, round, reason_code, note, previous_step_id, previous_output}]`, owner-written text, data only); the second `revise` creates attempt n+1 already `blocked` with reason `human` (detail `{approval_id, revision_limit: 1}`) so a person decides. The run records the outcome (`workflow_runs.outcome`).

Artifact status (p1.roles_v0): an artifact is written `draft` by its step. When a gated step completes, its subject artifacts become `pending_approval` with the new approval's id: the drafts it submitted with `approval_request`, or every draft it wrote when it submitted none. The decision sets them: `approve` → `approved`, `reject` → `rejected`, `revise` → `rejected` (the decided version is not accepted; the revise attempt writes the next version with `parent_id`). A withdrawn approval (its run cancelled, or another approval of the run rejected) returns its artifacts to `draft`. `approved` and `rejected` artifacts never change again (database trigger), and no artifact's content ever changes.

## 8. Frontend state recovery

`GET /api/v1/office/snapshot` returns role states, active runs, pending approvals and `last_seq`. `GET /api/v1/office/events?after=<seq>` backfills. The client subscribes to Reverb channel `office` and applies events in `seq` order, buffering out-of-order arrivals. On reconnect it backfills from its last applied `seq` before resuming. Replay mode calls `events?from=&to=` and feeds the same reducer with a clock.

## 9. Run and step state machine (ADR 0009, p1.workflow_engine_v0)

Transitions are enforced by the `RunStatus` and `StepStatus` enums in `app/Modules/Workflows/Domain`: the `WorkflowRun` and `RunStep` models refuse to save a status change the table below does not allow (`IllegalTransition`). Rows are created in `pending` or `queued` (steps) and `queued` (runs); recovery creates a new attempt in `queued`.

### Step

| From | To | Who and when | Event |
|---|---|---|---|
| (new) | `pending` | `StartWorkflowRun`, a step with unfinished `input_from` steps | none |
| (new) | `queued` | `StartWorkflowRun`, a step with no inputs; `RecoverInterruptedRuns`, a new attempt | `step.queued`; `step.recovered` |
| `pending` | `queued` | dispatcher, when every step it depends on is `completed`, none of them owes an approval (`awaiting_approval_kind` set), and the run is `queued`, `running` or `blocked` | `step.queued` |
| `queued` | `running` | dispatcher through `EnforceStepBudget::startIfWithinBudget` (budget fits, AI not paused, agent service live); in that same update `start_count` + 1, `start_attempts` = 0 and `session_id` cleared, so nothing between the gate and the agent call can match an earlier start's session. Until the agent's session id is stored the step is **starting** (running, null session, `start_count` > 0): the office shows it as queued and recovery leaves it to the dispatcher | `step.started` once the agent service returns the session id |
| `running` (starting) | `queued` | the agent said the start did not happen (503 `busy`, 429, 408, connection refused on the first attempt) or the AI was paused before the call: reservation released, token revoked | none |
| `queued`, `running` | `blocked` | `BlockStep`: budget, policy (including test mode: no Anthropic key in the agent service), recovery cap, `paused` | `step.blocked` |
| `running` | `completed` | completion endpoint, structured output valid against the step schema; a step with an `approval:<kind>` gate also gets `awaiting_approval_kind` | `step.completed`, `step.awaiting_approval` for a gated step, then `handoff.created` per dependent step |
| `running` | `failed` | completion endpoint with output that fails the step schema (`invalid_output`), the agent service refusing the start (`agent_rejected`), or an ambiguous start still unconfirmed after 5 attempts (`start_unconfirmed`); the step also gets an open blocker so the run waits for the owner | `step.failed` |
| `running` | `interrupted` | `RecoverInterruptedRuns`, heartbeat older than 120 s; or `/steps/{id}/fail` with reason `interrupted` or `shutdown` (the same recovery path) | `step.recovered` on the new attempt |
| `running` | `failed` | `/steps/{id}/fail` with any other reason: blocker `budget` (`max_budget`) or `policy`, with a readable message | `step.failed` |
| `pending`, `queued`, `running`, `blocked` | `cancelled` | `CancelRun` | `run.cancelled` lists the cancelled steps |
| `blocked` | `queued` | `ResumePausedSteps` for `paused` blocks; owner resolution for the rest (no API yet) | `step.queued` |
| (new) | `queued` | `DecideApproval`, first `revise` of a gated step: attempt n+1, dependency edges moved to it as in recovery; the decided attempt's marker is cleared | `revision.started`, `step.queued` |
| (new) | `queued` → `blocked` | `DecideApproval`, the `revise` that would exceed the definition's `revision_rounds` (default 2, so the second `revise`): attempt n+1 blocked with reason `human`, detail `revision_limit` | `step.queued`, `step.blocked` |
| (new) | `queued` | `StartWorkflowRun` for a consultation: `RequestConsultation` creates the consulted child step (`consultation_id` set) | `consultation.requested`, `step.queued` |
| `completed` (marker) | `completed` (no marker) | `DecideApproval`: any decision clears `awaiting_approval_kind`; `approve` lets dependents queue | `approval.recorded` |
| `pending`, `queued`, `blocked` | `cancelled` | `DecideApproval`, `reject`: the run's open steps (running ones are also interrupted) | `run.completed` lists them |

`completed`, `failed`, `interrupted` and `cancelled` are terminal for the row; a retry is a new attempt row (`attempt + 1`).

### Run

| From | To | When | Event |
|---|---|---|---|
| (new) | `queued` | `StartWorkflowRun` (idempotent on `idempotency_key`) | `run.created` |
| `queued` | `running` | its first step starts | none (the step's `step.started`) |
| `queued`, `running` | `blocked` | one of its steps is blocked or failed; other ready steps of the run still start | the step's event |
| `blocked` | `running`, `awaiting_approval` | `ResumePausedSteps` when no blocker is left open (`awaiting_approval` when a latest attempt owes an approval); owner resolution for other blocks (not built yet) | |
| `running` | `awaiting_approval` | a step whose `gate` is `approval:<kind>` completes while the run is `running` (in any other run status the run stays as it is; the step's own marker holds its dependents); dependents stay `pending` | `step.awaiting_approval`, `approval.requested` |
| `awaiting_approval` | `running` | `approve` with steps still to run, or `revise` | `approval.recorded` |
| `awaiting_approval`, `running`, `blocked` | `completed` | `approve` when every step's latest attempt is completed and no gate waits (`outcome: approved`), or `reject` (`outcome: rejected`); `blocked` → `completed` is allowed only for these | `approval.recorded`, `run.completed` |
| `running` | `completed` | every step's latest attempt is `completed` and no gate waits | `run.completed` |
| `queued`, `running`, `blocked`, `awaiting_approval` | `cancelled` | `CancelRun`; its `pending` approvals become `cancelled` | `run.cancelled` |

### Dispatcher

`DispatchReadySteps` is a queued job, run every 5 s by the scheduler and dispatched after every step completion. One dispatcher works at a time (a session advisory lock; a second copy returns at once), so it is safe to run twice. Steps of runs whose definition key starts with `testing_` are never started or start-retried by the dispatcher (their pending steps are still promoted), and `StartWorkflowRun::handle` refuses those keys; the local-only office test endpoint drives them (docs/API-CONTRACTS.md A.1). Each tick:

1. If `system_flags.ai_paused` is set, nothing starts. The flag is read again under a share lock in the transaction that starts each step, again before the agent call, and again when the session id is accepted (a step paused by then is blocked with reason `paused` and interrupted). Pausing blocks and interrupts every running step; resuming re-queues them.
2. Promotes `pending` steps whose dependencies are all `completed` to `queued`.
3. Asks the agent service for readiness (`GET /health`). Unreachable: nothing starts, steps stay `queued`. Reachable without an Anthropic key: test mode, each ready step is blocked with reason `policy` and `test_mode: true` in the detail, so a run never reports success without a real session (docs/PRINCIPLES.md rule 8).
4. Retries starting steps (ambiguous earlier answer) with the same `Idempotency-Key`, a fresh token and the same context pack; after 5 attempts it interrupts the agent and fails the step, releasing the reservation only if the interrupt answers 404 (no start recorded). Tokens issued for an ambiguous start stay live until the step completes, fails or is cancelled.
5. Starts queued steps oldest first, up to the global concurrency cap (`ORBIT_MAX_CONCURRENT_STEPS`, default 3 running steps): the budget gate, then (if the step is still running and its run still dispatchable) a step-bound capability token with the step's scopes (the role's row, narrowed by the definition's `scopes`, docs/TOOL-PERMISSIONS.md) and the context pack, then `POST /steps/start` with `Idempotency-Key: step:{step_id}:start:{start_count}`. 503 `busy`, 429, 408 or a refused connection: back to `queued`. Timeout, other 5xx, unreadable answer: starting, retried. 409 `test_mode` blocks it (reservation released); any other 4xx fails it (`agent_rejected`, reservation released). A session id that arrives for a step cancelled or paused meanwhile is still stored, the token revoked and the session interrupted. Steps that share a `parallel_group` (same run) are started adjacently in one tick, as many as the cap allows, the rest as slots free; their dependents are promoted only when every sibling is `completed` (the dependency edges), and consultation children are started first and do not count against the cap (p2.engine_full).

### Completion

`POST /internal/v1/steps/{id}/complete` (service token plus the step's capability JWT, payload `step_complete`): the reported session id is adopted when none is stored yet (a completion can arrive before Laravel accepts the start), otherwise it must equal the stored one. Every session Laravel learns for a step row (accept, adoption) is kept in `step_sessions` with its `start_count`; a completion from an earlier start's session records its costs and answers 409 `step_not_running` without touching the step or the current reservation. A step's reservation counts its ceiling minus the spend of its current start only: ledger rows keyed by an earlier start's session are not subtracted. In one transaction Laravel records the cost ledger rows, releases the step's reservation, validates `structured_output` against the step's envelope schema, transitions the step, writes the handoffs and advances the run. A late completion for a `cancelled` or `interrupted` attempt still records its costs and releases its reservation, and answers 409 `step_not_running`. Replays with the same session return the first answer.

## 10. Director turns, deltas and cards (p1.director)

A Director turn is one user message and the session's reply. Laravel owns the turn (`director_turns`, RLS on `user_id`), the per-turn token (ADR 0013) and every card; the agent service owns the SDK session and writes deltas. The SDK session id is stored only in `director_sessions.session_id`; it is never put in an event, a delta, a broadcast or an API answer.

### Stream entry, agent service → Redis Stream `orbit:director:{user_id}`

One entry per delta with a single field `delta` holding JSON (PHP DTO `App\Modules\Shared\Contracts\DirectorDeltaPayload`; Zod twin in `services/agent`):

```
{ "id": "uuid (producer-chosen, idempotent)", "turn_id": "uuid", "seq": 1,
  "type": "text" | "card" | "done" | "error",
  "text": "1..4000 chars"                                   // type text: a chunk of the Director's narration
  "card_id": "uuid"                                         // type card: a card a tool result returned this turn
  "result": { "num_turns": 0, "total_cost_usd_estimate": 0.0, "model": "claude-opus-5-5",
              "stop_reason": "end_turn|max_turns|max_budget|interrupted|deadline" }   // type done
  "error": { "code": "snake_case", "message": "≤ 500 chars" }                         // type error
  "result"?: { ...as for done }                                                         // type error, optional: spend so far (M3)
}
```

`seq` is a positive integer per turn and must be exactly one more than the last applied `seq` (L10). No other keys are allowed. The `delta` field may be at most 32 KB (L9). Model reasoning (thinking blocks) is never sent; only assistant text and card references are (rule 2).

### Consumer

`php artisan orbit:director:consume` (consumer group `laravel` on every `orbit:director:{user_id}` stream of a user with a Director session): it trusts nothing in the entry. The user comes from the stream key; the turn must be that user's (else dead-letter `turn not found`); entries for a turn that is no longer `running` are acknowledged and dropped; a `seq` at or below the turn's `last_delta_seq` is a repeat and is dropped; a `seq` beyond `last_delta_seq + 1` is out of order and is left pending (entries of a batch are applied in `seq` order per turn; a gap that never fills is dead-lettered `seq gap` after five deliveries); a `delta` field over 32 KB is dead-lettered unread; a `card` delta must name a card stored on that turn (else dead-letter `unknown card`), and Laravel broadcasts **its stored copy**. `done` completes the turn (result stored, the estimate recorded in the cost ledger as agency spend, provider `anthropic`, operation `director_turn`, key `director:<turn_id>`, labelled as an estimate), `error` fails it (its optional `result` recorded the same way); both revoke the turn token. A `done` or `error` with a `result` for a turn that already ended (interrupted, paused, deadline) still records its cost under the same key, with no status change and no broadcast (M3). The turn's error and the broadcast carry a Laravel-owned message chosen by the agent's error code (`max_turns`, `max_budget`, `deadline`, `interrupted`, `execution_error`, `tools_unavailable`, `session_busy`; anything else becomes `turn_failed`); agent free text is never stored or broadcast (L11). Malformed entries go to `orbit:director:dead` with a reason; an entry that fails to persist is retried and dead-lettered after five deliveries. A delta for a turn still `starting` (the agent writes deltas right after its start answer, which can overtake Laravel's commit of `running`) is left pending like a seq gap and applied once the turn is running when it is re-read; a turn that never leaves `starting` dead-letters its entries (`turn still starting`) at the delivery limit.

### Broadcast, Laravel → browser

Private channel `director.{user_id}` (authorized for that user only, and only with `view-office`), event `director.delta`:

```
{ "turn_id": "uuid", "seq": 3 | null, "type": "text" | "card" | "status",
  "text"?: "...", "card"?: { card }, "status"?: "running|completed|interrupted|failed|test_mode|unavailable",
  "error"?: { "code", "message" } | null }
```

`seq` is null on deltas Laravel originates (status changes, test-mode and failure system cards). A text delta whose publish body (event JSON inside request JSON, measured like `RelayEventBroadcasts`) exceeds 6,000 bytes is split into several `text` deltas with the same `seq` and a `part` index (0, 1, ...); Sorani and Arabic escape to about six bytes per character, so the split is by encoded size (L9). Clients rebuild a turn from `GET /api/v1/director/turns` and apply deltas with a higher `seq`.

### Cards

Cards come only from Laravel: a tool endpoint builds the card from rows, validates it against the card schema (`App\Modules\Director\Domain\DirectorCardSchema`, JSON Schema 2020-12) and appends it to `director_turns.cards`, and returns it in the tool result. Laravel also writes `system` cards itself (test mode, unreachable, failures). Every card has `card_id` (uuid), `type`, `turn_id`, `created_at` and `source: {tool}`; no extra keys.

| `type` | Built by | Body |
|---|---|---|
| `status` | `GET /internal/v1/roles` | `roles: [{key, name, department, state: idle\|queued\|working\|blocked\|failed, active_steps}]`, `runs_active`, `approvals_waiting`, `ai_paused`, `last_seq` |
| `run` | `GET /internal/v1/runs/{id}`, `POST /internal/v1/runs`, `POST /internal/v1/runs/{id}/stop` | `action: read\|created\|stopped`, `run: {id, client_id, client_name, definition_key, status, outcome, created_at, steps: [{id, key, role_key, status, attempt, awaiting_approval_kind}]}` |
| `approval` | `POST /internal/v1/approvals/request` | `approval: {id, kind, status, run_id, step_id, step_key, role_key, client_id, client_name, round, summary, created_at}`, `actions: [approve, reject, revise]` (empty when the user may not decide), `reason_codes` (section 7), `concepts` (null unless `kind` is `concept`: `{artifact_id, version, items: [{id, title, hook\|null, similarity\|null, flagged}], originality: {status: scored\|not_available, reason\|null, window_days, compared_against}}`, built from the stored artifact and the platform's `originality_checks`, p2.creative_roles), `design` (null unless `kind` is `graphic`: `{artifact_id, kind: graphic\|carousel, version, title, caption\|null, slides: [{artifact_id, title, version, template_key, locales, qa: {status: pass\|fail\|not_run, failed: [check_key]}, sizes: [{locale, size, asset_id, width_px, height_px}]}]}` built by Laravel from the stored artifact, succeeded compose `render_jobs` and `qa_checks`, p3.studio_ui) |
| `sources` | `POST /internal/v1/knowledge/search` | `refs: [{kind: client_profile\|fact\|source\|run\|step\|approval\|event\|url, ref, label, fetched_at\|null}]`, `stub: bool`, `note\|null` |
| `alerts` | `GET /internal/v1/alerts` | `alerts: [{kind: blocker, id, reason_code, run_id, step_id, role_key, client_id, summary, created_at}]`, `note\|null` |
| `system` | Laravel only | `code: director_not_connected\|agent_unreachable\|agent_busy\|turn_failed\|interrupted\|deadline_passed`, `message`, `test_mode: bool` |

Strings are bounded (names 200, summaries 500 characters); lists are bounded (roles 20, steps 50, refs 20, alerts 50); a turn holds at most 50 cards (409 `card_limit` from the tool, L9). `system` codes also include `ai_paused`.

### Execution reservation policy

A restart, pause, cancellation or recovery does not prove zero spend. Keep the execution reservation until a known-cost report or a definitive no-start answer. A late report settles its own start only. Workflow and Director starts serialize on `budget:agency`; persisted ledger plus outstanding reservations enforce the monthly agency ceiling alongside run and client ceilings. The reservation's accounting state never rewrites execution success.

### Phase 4 production events

Recorded by Laravel only, source `laravel`: `production.assigned` `{assignment_id, kind, assignee_user_id, scheduled_on}`, `production.capacity_refused` `{reason, person, week_start, available_hours, booked_hours, requested_hours}`, `production.updated` `{assignment_id, action: accepted|date_proposed|date_confirmed|blocked|shot_marked|submitted|message|workspace}`, `production.footage_ingested` `{assignment_id, footage_id, status}`, `revision.requested` `{revision_request_id, run_id, subject_artifact_id, scene_ref}`. The office reads them as persisted facts; the agent service emits none of them.

`client_review.decided` (p4.client_approvals, Laravel only): `{pack_id, item_id, artifact_id, artifact_version, decision: approved|rejected|revise_requested, reason_code|null, pack_status}`. The actor is the client viewer (`user:<id>`); the note is not in the payload.
