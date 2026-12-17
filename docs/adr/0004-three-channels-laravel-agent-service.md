
# ADR 0004: Three channels between Laravel and agent service

Status: accepted
Date: 2026-11-02

## Context

Laravel is the authority (ADR 0002), and the agent service runs model sessions. They need a way to start and stop work, a way for tools to reach data under policy, and a way to report what happened, without the agent service touching domain tables.

## Decision

There are three channels, each with one job (docs/ARCHITECTURE.md, docs/ARCHITECTURE.md):

1. **Control.** HTTP from Laravel to the agent service on 127.0.0.1:4100, authenticated with a bearer service token. It starts a step, starts a Director turn, interrupts and stops.
2. **Tools.** HTTP from the agent service to Laravel `/internal/v1`, scoped by a capability token. It carries every data read and write, each policy-checked. Every tool maps to one endpoint.
3. **Events.** Normalized events go from the agent service onto the Redis Stream `orbit:events`. A Laravel consumer persists them and broadcasts them on Reverb.

## Alternatives considered

Not recorded.

## Consequences

- **Tokens are per step attempt.** Each attempt gets its own capability JWT: HS256, issuer `orbit`, `aud: orbit-internal`, TTL 3600 s, with a revocable `capability_tokens` row. The token is revoked on complete, fail, cancel, pause and recover (DECISIONS 2026-11-02, p0.laravel; docs/TOOL-PERMISSIONS.md).
- **Completion needs two tokens.** `POST /internal/v1/steps/{id}/complete` requires the service token *and* the step's own JWT in `X-Capability-Token` (DECISIONS 2026-11-02, p1.workflow_engine_v0 review D1).
  - This superseded a first design that used the service token plus the stored session id.
  - Revocation and expiry are not checked on that route, so a revoked attempt can still report its spend.
- **The event channel is untrusted** (DECISIONS 2026-11-02, p0.events):
  - Client, run and role come from `run_steps`.
  - Each entry must carry the step's `session_id`, with `role:<step role>` as actor.
  - Agents may not emit step lifecycle events; Laravel's lifecycle endpoints record them.
- **The event consumer is a long-lived supervised command.** `orbit:events:consume` (Procfile `events`) uses a consumer group, reclaim after 60 s and dead-letter after 5 deliveries (DECISIONS 2026-11-02, p0.events).
- **Starts follow an idempotency contract** (DECISIONS 2026-11-02, p1.workflow_engine_v0 review H1, M4, M2):
  - The `Idempotency-Key` is `step:{id}:start:{n}`.
  - 503 `busy`, 429, 408 or a refused connection mean "not started".
  - A timeout or another 5xx is ambiguous and is retried with the same key.
  - An interrupt answering 404 leaves a tombstone, so that start is later refused with 409 `not_started`.
- **The control channel also carries readiness.** Laravel calls `GET /health`, which drives test mode.
- **Not built yet:** `services/agent` does not implement `/steps/start`, `/steps/{id}/interrupt` or tombstones. Only `FakeAgentService` does (docs/LIMITATIONS.md).
- **Accepted risk:** Redis has no ACL, so stream forgery by a local process is accepted on a single-user machine (docs/LIMITATIONS.md).

## Code references

- app/Modules/Workflows/Infrastructure/HttpAgentService.php
- app/Modules/Policy/Http/AuthenticateServiceToken.php
- app/Modules/Policy/Http/AuthenticateCapabilityToken.php
- app/Modules/Policy/Application/IssueCapabilityToken.php
- app/Modules/Workflows/Http/InternalStepController.php
- app/Modules/Events/Application/ConsumeAgentEvents.php
- app/Modules/Events/Infrastructure/AgentEventStream.php
- services/agent/src/lifecycle/heartbeat.ts
