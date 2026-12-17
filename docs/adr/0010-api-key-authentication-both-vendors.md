
# ADR 0010: API-key authentication for both vendors

Status: accepted; the default is superseded by ADR 0014 and ADR 0015 (API keys are now the opt-in `api` mode)
Date: 2026-11-02

## Context

The product's AI work is commercial, automated usage. At the time of this decision, the vendors' interactive logins were treated as development-only: the Claude Code or Claude.ai login, and the account login used by the Codex app. Secrets must never reach prompts, logs or the frontend (docs/PRINCIPLES.md section 5).

## Decision

- **Anthropic** uses `ANTHROPIC_API_KEY` from a Claude Console organization.
- **OpenAI** uses `OPENAI_API_KEY` for the Images API and `CODEX_API_KEY` for the Codex SDK.
- **All three keys live only in the agent service's `.env`.** They never pass through Laravel.
- **Every AI operation is billed API usage** recorded in the cost ledger.

## Alternatives considered

- **Claude Code or Claude.ai login.** Rejected at the time (docs/LIMITATIONS.md); later added as the opt-in native path in ADR 0015.
- **Codex account login, or Codex app-server auth.** Rejected: app-server auth is not permitted for hosted or commercial services, and the SDK docs direct automation to API keys.
- **A credential-injecting egress proxy** Deferred: on a single-user machine, per-service `.env` files keep the keys in the agent service only. The design seam is kept for later.

## Consequences

- **Plan credits.** Max, Ultra and Team plans include monthly API credits usable with an API key from the linked Console org, which can offset cost.
- **Image models need OpenAI organization verification.**
- **Missing keys are reported.** `make doctor` reports empty keys as MISSING. The live proofs for p0.agent_service, p0.session_store, p0.policy_gate, p0.codex_proof and p0.images_proof are not yet proven against a live provider (docs/LIMITATIONS.md).
- **Without an Anthropic key, the service runs in labelled test mode.** `/health` reports `credentials.anthropic: false` and Laravel blocks steps in test mode (DECISIONS 2026-11-02, p1.workflow_engine_v0).
- **Reconciliation is not built.** SDK cost fields are estimates, and the weekly reconciliation against vendor usage reports (`usd_reconciled`) does not exist yet (docs/LIMITATIONS.md).
- **Keys stay out of chat.** The seeded owner password is generated into a 0600 gitignored file or read from env, never put in the repository or in chat (DECISIONS 2026-11-02, p0.laravel).

## Code references

- services/agent/.env.example
- services/agent/src/env.ts
- services/agent/src/app.ts
