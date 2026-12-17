# Architecture

Status: accepted. Local-first: everything runs on one macOS or Linux machine, with PostgreSQL and Redis in Docker. This document is the living description of the services, channels and data flow; decisions behind it are in `docs/DECISIONS.md` and `docs/adr/`. For installation see `docs/GETTING-STARTED.md`.

The product rules and engineering standards every part of this architecture enforces are in `docs/PRINCIPLES.md`.

## Services

| Service | Runtime | Responsibility | Must never |
|---|---|---|---|
| Laravel app | PHP 8.5 (`php artisan serve`) | Domain, workflow engine, policy, approvals, budgets, events, broadcasting, public and internal APIs, scheduler | Call AI providers directly, except Haiku-class utility calls through the agent service |
| Horizon workers | PHP | Queued jobs: step dispatch, event consumer, ingestion, rendering requests, publishing | Hold model sessions |
| Reverb | PHP | WebSocket broadcast of events and chat deltas | Persist anything |
| services/agent | Node 24 | Agent SDK sessions, in-process tools, Codex worker, Images client, event normalizer, session store | Touch the database except the session store tables; make policy decisions |
| services/render | Node 24 | HTML/CSS/SVG to PNG, accessibility text dump, Sharp post-processing | Access client data; it receives a fully resolved render spec and signed asset URLs |
| Postgres | Docker | All state, pgvector embeddings, session transcripts, events | |
| Redis | Docker | Horizon queues, pub/sub for Reverb, Stream `orbit:events` | |

## Channels

1. Control: Laravel → agent service, HTTP on `127.0.0.1:4100`, bearer service token. Endpoints in `docs/API-CONTRACTS.md`.
2. Tools: agent service → Laravel, HTTP on `http://127.0.0.1:8000/internal/v1` (`php artisan serve`, DECISIONS p0.repo), capability token per step attempt in `Authorization` (TTL 3600 s, revocable; claims in docs/TOOL-PERMISSIONS.md). Every tool maps to one endpoint.
3. Events: agent service → Redis Stream `orbit:events` → long-lived Laravel consumer `php artisan orbit:events:consume` (`ConsumeAgentEvents`, Procfile `events`) → `events` table → Reverb broadcast on channel `office` and `run.{id}`.

## Data flow for one step

```
workflow engine picks step → builds context pack (row) → issues capability token
→ POST /runs/{run}/steps/{step}/start to agent service
→ agent service: query() with role config; tools call Laravel; hooks emit events
→ ResultMessage: structured_output + usage → POST back to Laravel /internal/v1/steps/{id}/complete
→ Laravel validates schema, writes artifacts, cost ledger, handoff, next step
```

## Workflow engine

Explicit state machine in `app/Modules/Workflows`: `workflow_definitions` (versioned JSON from `database/workflows/`), `workflow_runs`, `run_steps`. Transitions are guarded by the `StepStatus` and `RunStatus` enums: the `RunStep` and `WorkflowRun` models refuse any status change the table in docs/PROTOCOLS.md section 9 does not allow, and check constraints hold the status values. Dependencies are edges in `step_dependencies`, created from the definition's `input_from`. The `DispatchReadySteps` job runs every 5 seconds via the scheduler and after every run creation and step completion; it reaches the agent service through the `AgentService` port (`HttpAgentService`, `FakeAgentService` in tests). Human waits are statuses (`blocked`, `awaiting_approval`), not sleeping jobs.

## Events

Append-only `events` table with a bigserial `seq`. Office state comes from `run_steps` in non-terminal runs plus these persisted events (ADR 0005); nothing the office shows is invented. Frontend loads a snapshot plus events after a cursor, subscribes, and backfills on reconnect.

## Recovery

Heartbeats on `run_steps`. `RecoverInterruptedRuns` on boot and every minute. `CatchUpSchedules` every minute and on boot (ADR 0012). Director session resume from `session_transcripts`.

## Files

`storage/app/orbit/{client_id}/{kind}/{yyyy}/{mm}/{uuid}.{ext}` with `kind` in `uploads, generated, renders, exports, footage, documents`. Access via signed URLs with 15-minute expiry. The `local` disk today, an S3-compatible disk later with the same keys.

## Security boundaries

- Capability token: JWT signed by Laravel, claims `run_id`, `step_id`, `client_id`, `scopes[]`, `exp` 2 hours. Validated by middleware on `/internal/v1`.
- Row-level security on client tables with `SET LOCAL app.client_id` per request.
- Agent service has no database credentials except the session store role, which can only read and write `session_transcripts`.
- Secrets in per-service `.env` files, gitignored. `.env.example` files document every key.
- Emergency stop: `system_flags` table with `ai_paused`, `client_paused[]`, `integration_paused[]`, checked by the dispatcher and by every external adapter.
## AI execution modes

`ORBIT_EXECUTION_MODE` selects how AI work runs, on both Laravel and the agent service:

- `subscription_only` (default): the agent service uses the operator's own locally signed-in Claude Code CLI (`claude` on PATH, or `ORBIT_CLAUDE_BIN`) and Codex CLI (`codex`, or `ORBIT_NATIVE_CODEX_BIN`), enabled with `ORBIT_NATIVE_SUBSCRIPTIONS_ENABLED=true`. There is never an automatic fallback to paid API billing; a missing or expired login shows an honest unavailable state. The Images API and embeddings are unavailable in this mode; imagery uses the assisted brief/export/import path. Operators are responsible for complying with their provider's terms for their account.
- `api` (opt-in): requires `ORBIT_BILLABLE_ANTHROPIC_ENABLED=true` plus `ANTHROPIC_API_KEY`; Codex and OpenAI images additionally require `ORBIT_BILLABLE_OPENAI_ENABLED=true` plus `CODEX_API_KEY` / `OPENAI_API_KEY`. Budgets still apply.
- `unavailable`: AI is disabled; steps block with an explanatory reason.

See ADR 0014 and ADR 0015.

## Workspace selection (optional)

Without a workspace manifest, every command uses the database configured in `.env`. If `storage/app/private/workspace.json` exists, `scripts/with-workspace.py` routes processes (the subscription Procfile and Make targets use it) to an isolated `orbit_clean_*` database, Redis logical database, private disk root, scratch and worker state. An invalid manifest fails closed. Native CLI authentication lives outside workspace state and is never reset or copied by a workspace switch.
