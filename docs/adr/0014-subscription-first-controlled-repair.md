# ADR 0014 — Subscription-first execution with no automatic paid fallback

Status: accepted
Date: 2026-11-02

## Context

ADR 0010 made billed API keys the only way to run AI work. Holding an API key is not
consent to spend: an operator who configures a key for one purpose should never find
the application silently billing it for another. Operators also want to run Orbit on
their own locally signed-in tools.

## Decision

Preserve Laravel authority, the Agent SDK, PixiJS, RLS and persisted events.
`subscription_only` is the application and service default. `api` requires the
explicit mode plus a per-provider billing switch on both sides
(`ORBIT_BILLABLE_ANTHROPIC_ENABLED`, `ORBIT_BILLABLE_OPENAI_ENABLED`). `unavailable`
and unauthenticated states fail closed, never return invented outputs and never fall
back to API keys.

The application reads no native authentication files and never intermediates login
tokens. Native execution through locally signed-in CLIs is an explicit opt-in
(ADR 0015) that needs a documented auth path, session isolation, admission control
and quota/re-authentication handling.

Codex interactive image generation is documented; headless invocation is not. The
creative imagery path in subscription mode is therefore assisted: a brief is exported,
the image is produced outside Orbit and imported with source provenance and pending
review. No automated image success, model identity or zero monetary cost is invented.

Accounting liabilities belong to immutable execution identities. Unknown liability
survives cancellation, restart and month boundaries until settled or reconciled. A
common agency lock serializes budget admission. Completed execution and accounting
certainty are distinct; no unknown report manufactures a zero cost ledger entry.
Historical API estimates remain estimates; manual subscription work records execution
provenance, not a fictitious API charge. Existing immutable role prompt versions
remain pinned.

## Consequences

- API adapters are kept and disabled by default.
- This supersedes the API-only execution default in ADR 0010 and the automatic
  imagery assumption in ADR 0003.
- Operators are responsible for complying with their provider's terms for their
  account.

## Sources (checked 2026-11-02)

- https://support.claude.com/en/articles/15036540-use-the-claude-agent-sdk-with-your-claude-plan
- https://code.claude.com/docs/en/legal-and-compliance
- https://developers.openai.com/siwc/token-sharing-open-source/preview-limitations
