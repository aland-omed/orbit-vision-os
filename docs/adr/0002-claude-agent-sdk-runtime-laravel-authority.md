
# ADR 0002: Claude Agent SDK as agent runtime, Laravel as authority

Status: accepted
Date: 2026-11-02

## Context

The agency's AI employees must be real model sessions, so a visible agent must reflect real work (docs/PRINCIPLES.md rule 1). Business rules, permissions, budgets, approvals and external actions must be enforced in code, never by a prompt (rule 3). Client data must be isolated (rule 5). Both vendor SDKs are TypeScript-first, while the domain lives in a Laravel modular monolith.

## Decision

- The agent runtime is a Node 24 TypeScript service, `services/agent`, built on `@anthropic-ai/claude-agent-sdk`, pinned at install time.
- **Session configuration.** Every role step is one `query()` with:
  - `tools: []` and `mcpServers: { orbit }` holding in-process tools;
  - `systemPrompt`, `model` and `effort` from the role;
  - `maxTurns`, `maxBudgetUsd` and `outputFormat` from the workflow step;
  - `hooks` for policy and events;
  - `sessionStore` backed by Postgres;
  - `settingSources: []` and `CLAUDE_CODE_DISABLE_AUTO_MEMORY=1`.
  
  The source for this list is docs/PRINCIPLES.md section 7 and docs/AGENTS.md.
- **The Director** is one long-lived streaming session per user. It is resumed by stored session id and never forked.
- **Laravel is the authority.** It holds the domain, workflow engine, policy, approvals, budgets and events. The agent service:
  - touches no database except the session store tables;
  - makes no policy decisions;
  - reads and writes data only through Laravel's internal API under a capability token (docs/ARCHITECTURE.md).
- **Laravel never calls AI providers directly.** The one exception is Haiku-class utility calls, which go through the agent service.

## Alternatives considered

Not recorded. The only reason given for the TypeScript service is that both vendor SDKs are TypeScript-first and it has the full feature set (docs/ARCHITECTURE.md).

## Consequences

- **Database roles.** The agent service uses the `orbit_sessions` role, which can touch only `session_transcripts`. `orbit_app` has no access to that table (DECISIONS 2026-11-02, p0.laravel). As a result, Laravel cannot read transcripts (docs/LIMITATIONS.md).
- **Laravel validates step output itself.** It checks every completion against JSON Schema 2020-12 using opis/json-schema, rather than trusting the SDK's structured output (DECISIONS 2026-11-02, p1.workflow_engine_v0).
- **Test mode.** When the agent service's `/health` reports no Anthropic key, Laravel blocks each ready step in labelled test mode and never reports success (DECISIONS 2026-11-02, p1.workflow_engine_v0; rule 8).
- **Narrowed tokens.** Step tokens can be narrowed per step. `ask_*` steps are read-only whatever the model tries (DECISIONS 2026-11-02, p1.agent_panel).
- **Cost figures are estimates.** SDK `total_cost_usd` and `modelUsage` are recorded in the ledger as estimates (DECISIONS 2026-11-02, p0.cost_ledger).
- **Still pending:**
  - The SDK is not yet installed in `services/agent/package.json`, and the step runner and session store are pending. p0.agent_service and p0.session_store are blocked on `ANTHROPIC_API_KEY` (docs/LIMITATIONS.md).
  - Whether `outputFormat` accepts every JSON Schema keyword the W2 schemas use is unproven until a live run (docs/LIMITATIONS.md).
- **Open decision.** Director write tools cannot run on the read-only `*` token. A separate ADR is required before p1.director (docs/LIMITATIONS.md).

## Code references

- services/agent/src/app.ts
- app/Modules/Workflows/Domain/AgentService/AgentService.php
- app/Modules/Workflows/Infrastructure/HttpAgentService.php
- app/Modules/Workflows/Domain/StructuredOutputSchema.php
- contracts/fixtures/step_start.json
- contracts/fixtures/step_complete.json
