# ADR 0013: Director capability model, a per-turn user-bound token

Status: accepted
Date: 2026-11-02

## Context

The Director is one long-lived session per user (docs/AGENTS.md) that reads across every client and can start and stop runs and surface approvals (docs/AGENTS.md, docs/TOOL-PERMISSIONS.md). Until now only one Director token existed: client `*`, read scopes only, running under `app.scope = all`, which Row-Level Security lets read every client and write none (p0.laravel). The write tools `run_create`, `run_stop` and `approval_request` cannot run on it, and docs/LIMITATIONS.md required this ADR before p1.director.

Constraints:

- Rule 3: permissions are enforced in Laravel code; a prompt is never the enforcement point.
- Rule 4: approvals, publishing, ad spend, client messages and contract changes need a human approval row or a standing policy.
- Rule 5: no tool may read another client's data beyond what its token allows; the Director's reach must never exceed the signed-in user's.
- Every external action is idempotent and attributed.

## Decision

1. **One capability token per Director turn, bound to the user and the turn.** When `POST /api/v1/director/turns` starts a live turn, Laravel issues (`IssueCapabilityToken::forDirectorTurn`) one JWT with:
   - `role_key: director`, `client_id: *`;
   - scopes `context:read`, `graph:read`, `knowledge:read`, `artifact:read`, plus `run:create`, `run:stop`, `approval:request`, `ops:read` (alerts; `ops:control` is reserved for pause, security review L3);
   - two extra claims, stored on its `capability_tokens` row and checked at validation like every other claim: `user_id` (the signed-in user) and `turn_id` (the `director_turns` row); a composite foreign key ties `(director_turn_id, user_id)` to the turn's own user (L5);
   - a TTL equal to the turn deadline (600 s).
   
   It is revoked when the turn ends (done, error, interrupt, deadline). A `*` token with any write scope and no user and turn binding is refused at issuance (`RoleScopes::assertGrantable` is unchanged) and at validation (`ValidateCapabilityToken`), so a write-capable `*` token exists only through the per-turn path.
2. **Not granted:** `approval:record` (the Director never decides an approval; the owner decides with `POST /api/v1/approvals`, rule 4) and `ops:control` (`policy_pause`: pause stays the owner's button).
3. **Reads stay read-only, and need a live turn.** Every Director request still runs under `app.scope = all`. A read never writes, and RLS refuses a write even if code tried. The capability middleware resolves the turn on every request: it must be `running` and its user must still hold `view-office` (L6).
4. **Writes act as the user, never as the token.** A write tool endpoint (`POST /internal/v1/runs`, `POST /internal/v1/runs/{id}/stop`, `POST /internal/v1/approvals/request`) and `alert_list`:
   - require a Director turn token (role `director`, `user_id` and `turn_id` set) and a turn that is still `running`;
   - load the bound user and re-check that user's own RBAC with the same Gate abilities the browser uses: `control-ai` for `run_create` and `run_stop`, `view-office` for `approval_request` and `alert_list`;
   - run the action inside that user's own database scope (`UserDatabaseScope`, the scope `ScopeDatabaseForUser` gives the user's browser requests), and first check that the client (run_create), run (run_stop) or approval (approval_request) is visible there, so RLS and the user's client visibility decide what exists before any engine action runs (L7);
   - refuse `run_create` and `approval_request` while all AI is paused (`run_stop` stays allowed); pausing all AI interrupts every open turn and revokes its token (M1);
   - reuse the engine's own actions (`StartWorkflowRun`, `StopRun`), so pause, budget, test mode and the state machine apply unchanged;
   - record the actor as `user:<id>` with `via: "director"` and the `turn_id` in the run trigger or event payload, so the ledger reads "user:<id> via director".
5. **Bounded actions.** `run_create` accepts only the definitions in `config('orbit.director.run_definitions')` (Phase 1: `occasion_brief`), at most 3 per turn, needs `Idempotency-Key` (namespaced `director:<turn_id>:sha256(key)`; `run_stop` keys `director:<turn_id>:<key>`), the write routes are throttled per token (L4, L8), and the run's trigger, including the model-written note, reaches steps only in the context pack's `untrusted` section.
6. **Cards are Laravel's.** Tool results carry the cards (status, run, approval, sources, alerts) that Laravel built from rows; each card is stored on the turn row with a `card_id`. A `card` delta on the Director stream names a `card_id`; Laravel broadcasts its stored card, never the stream's copy, so the model cannot invent a card.

## Alternatives considered

- **Per-client write tokens minted per action.** The Director spans clients, so it would need a token-exchange endpoint and the model would choose which client to ask for; the user's RBAC would still have to be re-checked. More moving parts, no extra safety.
- **Laravel-side actions only, through the chat UI.** The Director would propose and the owner would click every run start. Safest, but it turns "Start an occasion brief for X" (the Phase 1 acceptance test) into two steps. Kept for approvals, where rule 4 demands it; rejected for run start and stop, which the owner may do anyway and which keep every engine gate.
- **Widening `app.scope = all` to allow writes.** Rejected: one compromised or confused session could then write any client's rows under no user's identity.

## Consequences

- `capability_tokens` gains nullable `user_id` and `director_turn_id`; claims gain `user_id` and `turn_id` (null on step tokens), checked against the row.
- `DatabaseScope` gains a third setting, `app.user_id`, set for every signed-in request and by `UserDatabaseScope`; `director_sessions` and `director_turns` use RLS on `user_id` alone, so not even the owner scope reads another user's Director history.
- A producer's turn can read (the producer has `view-office`) but every write tool answers 403 `forbidden` (no `control-ai`).
- The agent service must send the turn token on every tool call and must not reuse it across turns.
- Open: a Director turn can still start paid AI work the owner did not intend if the model is misled by data; the definition allowlist, the run budget gate and the per-turn budget bound it, and every run is attributed and stoppable.

## Code references

- app/Modules/Policy/Application/IssueCapabilityToken.php
- app/Modules/Policy/Application/ValidateCapabilityToken.php
- app/Modules/Director/Application/DirectorToolContext.php
- app/Modules/Identity/Application/UserDatabaseScope.php
- tests/Feature/Director/DirectorToolsTest.php
