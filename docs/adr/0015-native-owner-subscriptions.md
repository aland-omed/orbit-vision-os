# ADR 0015 — Native CLI subscription execution (opt-in)

Status: accepted
Date: 2026-11-03

## Context

ADR 0014 made `subscription_only` the default but left native execution unavailable.
Operators who are signed in to the official Claude Code and Codex CLIs on their own
machine want Orbit to use those sessions without API keys.

## Decision

Add an explicit `ORBIT_NATIVE_SUBSCRIPTIONS_ENABLED=true` opt-in, valid only with
`ORBIT_EXECUTION_MODE=subscription_only`. The agent service runs the official Claude
CLI (`claude` on PATH, or `ORBIT_CLAUDE_BIN`) with a dedicated persistent
`CLAUDE_CONFIG_DIR` (`ORBIT_NATIVE_CLAUDE_CONFIG_DIR`); it never extracts or copies
login tokens. Codex uses the official Codex CLI's own account sign-in (enforced with
`forced_login_method`), never an API key. Credentials are read only by the respective
official clients. Native subprocess environments are allowlists, without API keys,
OAuth-token overrides, database credentials or service secrets.

Readiness is an actual CLI login-status check, refreshed periodically; it is not
model or workflow verification. A missing or expired login fails closed. A model or
quota error ends the current operation without an API fallback. Deadlines,
concurrency limits, emergency stops, tool gates and budget reservations still apply.
Director subscription execution is limited to the `owner` role. Native account
configuration is persistent and is never removed by per-session transcript cleanup.

SDK USD estimates remain conservative budget proxies, not subscription charges or
quota measurements. Subscription limits are unknown (`null`); no zero bill or
remaining quota is invented. Codex token usage is stored without an API cost row in
subscription mode. The Images API and embeddings remain blocked in subscription mode;
the assisted image workflow remains available.

`Procfile.subscription` sets the mode and the opt-in on each process command, so
inherited or API `.env` settings cannot change the mode. No migrations or token
copying are required.

## Consequences

- This is local, single-operator use of the operator's own accounts, not a shared or
  hosted subscription credential proxy. Operators are responsible for complying with
  their provider's terms for their account.
- Account readiness checks do not prove full workflows; those are tracked in
  docs/LIMITATIONS.md.
- Supersedes ADR 0014's blanket native-unavailable state only for this opt-in path.

## Sources (checked 2026-11-03)

- https://code.claude.com/docs/en/authentication
- https://code.claude.com/docs/en/cli-reference
- https://support.claude.com/en/articles/15036540-use-the-claude-agent-sdk-with-your-claude-plan
- https://learn.chatgpt.com/docs/auth?surface=cli
- https://learn.chatgpt.com/docs/codex-sdk
