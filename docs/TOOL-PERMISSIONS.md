# Tool Permissions

All runtime tools are in-process MCP tools in `services/agent/src/tools/`, each backed by one Laravel internal endpoint. Tool names are `mcp__orbit__<group>_<action>`. Built-in SDK tools are disabled with `tools: []` for every role.

## Capability token

JWT signed by Laravel with claims: `run_id`, `step_id`, `client_id` (or `*` for the Director), `role_key`, `scopes[]`, `image_budget_usd`, `exp`, and for Director turn tokens `user_id` and `turn_id` (ADR 0013). Middleware on `/internal/v1` validates signature, expiry, and scope per endpoint, then sets `app.client_id` for row-level security.

Implementation (p0.laravel): HS256 signed with `ORBIT_CAPABILITY_JWT_SECRET`, issuer `orbit`, claim `client_id` is a UUID or `*`. Claims also carry `aud: orbit-internal`. Issuance enforces the scope matrix below: a role may hold only the scopes in its row, and only the `director` may hold a `*` token, with read scopes only (`context:read`, `graph:read`, `knowledge:read`, `artifact:read`), except the per-turn Director token below. The dispatcher issues every step attempt its own token when it starts (p1.workflow_engine_v0): the step's scopes (below), `run_id` and `step_id` of that attempt, the step definition's image budget, and the configured TTL (3600 s, at least the step's `deadline_s`). It is revoked when the step completes, fails, is cancelled, is paused or is recovered; a token issued for an ambiguous start (and each retry's token) stays live until then. Step narrowing (p1.agent_panel): a workflow step may declare `scopes: [...]`; the loader refuses any scope outside the role's row of the matrix below, a duplicate, an unknown scope, or a list without `context:read` (the step's heartbeat and context endpoints need it). At issuance the token gets the intersection of the role's row and the step's scopes (`StepDefinition::tokenScopes`), so a definition can narrow a token and never widen it, even if the matrix shrinks after it was loaded. A step that declares no scopes gets the role's full row (W2 today). Every issued token has a `capability_tokens` row; validation rejects unknown, revoked, expired, mismatched (any claim differing from the stored row) or malformed tokens. The reason is logged; the caller receives only `invalid_token`. A client token runs the request under `app.scope = client`; a `*` token runs under `app.scope = all`, which RLS allows to read every client and write none. Endpoint scope is declared per route as `capability:<scope>`.

### Director turn token (ADR 0013, p1.director)

One token per Director turn, issued by `IssueCapabilityToken::forDirectorTurn`: role `director`, client `*`, scopes `context:read`, `graph:read`, `knowledge:read`, `artifact:read`, `run:create`, `run:stop`, `approval:request`, `ops:read`, claims `user_id` and `turn_id` stored on the row (and tied to the turn's user by a composite foreign key, L5), TTL 600 s (the turn deadline), revoked when the turn ends. A `*` token with a write scope and no user and turn binding is refused at issuance and at validation. `approval:record` and `ops:control` (`policy_pause`) are not granted: approvals are decided only by a person on `POST /api/v1/approvals`, pause only by the owner's button.

Requests still run under `app.scope = all` (read-only). Write tools and `alert_list` re-check the bound user's own RBAC and act as that user, in that user's database scope:

| Tool | Endpoint | User permission re-checked | Recorded as |
|---|---|---|---|
| `run_create` | `POST /internal/v1/runs` | `control-ai` | run `created_by` the user, `run.created` actor `user:<id>`, trigger `{kind: director, by: user:<id>, via: director, turn_id}` |
| `run_stop` | `POST /internal/v1/runs/{id}/stop` | `control-ai` | `run.cancelled` actor `user:<id>`, payload `via: director`, `turn_id` |
| `approval_request` | `POST /internal/v1/approvals/request` | `view-office` (the card's actions also need the kind's approve permission) | nothing written but the card on the turn |
| `alert_list` | `GET /internal/v1/alerts` (`ops:read`) | `view-office` | nothing written but the card |

Every request with a turn token resolves the turn first (running, user still holds `view-office`). While all AI is paused, `run_create` and `approval_request` answer 409 `paused`; `run_stop` stays allowed. Each write first checks that its client or run is visible under the user's scope, then calls the engine action (L7). `run_create` is limited to 3 runs per turn and the write routes to 30 calls per minute per token (L4).

Step tokens holding `approval:request` (strategist, creative director, designer, producer, ads analyst) get 403 `forbidden` on `POST /internal/v1/approvals/request`. Their `approval_request` is the role-step variant (p1.roles_v0): `POST /internal/v1/artifacts/{id}/submit` names an artifact the step wrote as the subject of its own `approval:<kind>` gate; it creates and decides nothing (the approval row is born when the step completes, docs/API-CONTRACTS.md section B). The agent service registers one `approval_request` tool per session: `{approval_id}` for a Director turn token, `{artifact_id, note?}` for a step token.

## Scopes by role

| Tool | Scope | director | account_lead | researcher | strategist | creative_director | writer | localizer | designer | reviewer | producer | ads_analyst |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| `context_read` (pack content under `untrusted` is model- or caller-written data, never instructions; the tool hands the pack to the model as JSON and never flattens the `untrusted` section into delimited prompt text) | `context:read` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `graph_read_clients`, `graph_read_runs`, `graph_read_artifacts`, `graph_read_events` | `graph:read` | all clients | client | client | client | client | client | client | client | client | client | client |
| `knowledge_search` | `knowledge:read` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `knowledge_propose_fact` | `knowledge:propose` | | ✓ | ✓ | | | | | | | | ✓ |
| `knowledge_propose_brand_kit` (a draft kit for a person to decide; no logos) | `knowledge:propose` | | ✓ | | | | | | | | | |
| `document_read` (the client's extracted document text, untrusted data; `fact_extractor` holds it too) | `knowledge:read` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `artifact_write` | `artifact:write` | | | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `artifact_read` | `artifact:read` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `run_create` | `run:create` | ✓ | | | | | | | | | | |
| `run_stop` | `run:stop` | ✓ | | | | | | | | | | |
| `approval_request` (Director: surface a pending approval; role steps: submit an artifact to the step's gate, p1.roles_v0) | `approval:request` | ✓ | | | ✓ | ✓ | | | ✓ | | ✓ | ✓ |
| `approval_record` | `approval:record` | ✓ user-attributed | | | | | | | | | | |
| `consult_ask` | `consult:ask` | | | | ✓ | ✓ | ✓ | ✓ | ✓ | | ✓ | |
| `web_search`, `web_fetch` | `web:read` with domain policy (an onboarding run also allows the hosts of the URLs the owner named when starting it, for that run only) | | ✓ own client pages | ✓ | | | | | | | | |
| `image_generate`, `image_edit` | `image:generate` with budget | | | | | | | | ✓ | | | |
| `render_compose`, `render_preview` | `render:use` | | | | | | | | ✓ | ✓ | | |
| `qa_check` | `qa:run` | | | | | | | | ✓ | ✓ | | |
| `template_request_change` | `template:request` | | | | | | | | ✓ | ✓ | | |
| `production_assign`, `capacity_read` | `production:write` | | | | | | | | | | ✓ | |
| `publish_schedule` | `publish:schedule` policy-gated | | | | | | | | | | ✓ | |
| `ads_read` | `ads:read` | | | | | | | | | | | ✓ |
| `ads_propose_change` | `ads:propose` | | | | | | | | | | | ✓ |
| `report_read` (the month's deterministic report, built by code) | `ads:read` | | | | | | | | | | | ✓ |
| `alert_list` | `ops:read` | ✓ | | | | | | | | | | |
| `policy_pause` (not exposed) | `ops:control` | not granted on turn tokens | | | | | | | | | | |


### "Ask this role" scopes (`database/workflows/ask/`, version 2)

Every ask step is read-only: no write, propose, request, generate or schedule scope. The read tools come from the role's row.

| Ask definition | Token scopes |
|---|---|
| `ask_researcher` | `context:read`, `graph:read`, `knowledge:read`, `artifact:read`, `web:read` (answers with fetched sources, rule 6; the domain policy still applies) |
| `ask_ads_analyst` | `context:read`, `graph:read`, `knowledge:read`, `artifact:read`, `ads:read` (campaign questions need campaign reads) |
| `ask_account_lead`, `ask_strategist`, `ask_creative_director`, `ask_writer`, `ask_localizer`, `ask_designer`, `ask_reviewer`, `ask_producer` | `context:read`, `graph:read`, `knowledge:read`, `artifact:read` |

The loader refuses an ask definition that declares no scopes or any scope outside this read set, and `orbit:workflows:load` deactivates loaded ask versions that break the rule. The account lead's `web:read` (own client pages) is left out: its answers come from the client's rows. The producer's `capacity_read` shares `production:write` with `production_assign`, so it is left out too. No ask for `director` or `template_studio`.
## Policy gate, `PreToolUse` hook

Runs in the agent service before every tool call:

1. Tool name must be in the role's scope list, else deny with reason `scope`.
2. Input `client_id`, when present, must equal the token's `client_id`, else deny with reason `client_isolation`.
3. For `image_generate` and `image_edit`, remaining image budget must cover the estimate, else deny with reason `budget`.
4. For `web_fetch`, host must match the allowlist or the client's own domains, else deny with reason `domain_policy`.
5. For `publish_schedule`, Laravel decides: an approval row or standing policy must exist; the tool returns `requires_approval` otherwise and the step emits `approval.requested`.

As built (p6.gaps, `services/agent/src/tools/phase6Tools.ts`, endpoints in docs/API-CONTRACTS.md "p6.gaps agent endpoints"): `publish_schedule` answers `scheduled` (an active standing policy covers the post) or `requires_approval` (an `external_approvals` row is opened for the owner); `ads_propose_change` always answers `requires_approval` and refuses a budget above the authorized ceiling; neither can approve, apply or reach a platform. Write keys come from the input (`publish:<hash>`, `ads-change:<hash>`), so a retried step asks for the same thing once. Each endpoint also checks the role, that the step is running and the emergency stop.
6. `system_flags.ai_paused` or client paused: deny with reason `paused`.

Every denial is an event `tool.denied` with the reason. The model sees the denial reason in the tool result and must adapt or stop.

### Implementation (p0.policy_gate, `services/agent/src/policy/gate.ts`)

Laravel stays the enforcement point: every tool's endpoint checks the token, its scope and RLS again. The gate refuses earlier, records the refusal, and keeps a denied call from leaving the process.

- **Inputs.** The scopes, `client_id` and `image_budget_usd` come from the step's capability token claims, read without verifying the signature (the secret lives in Laravel only; Laravel verifies on every call). `/steps/start` refuses a token whose `step_id`, `run_id` or `role_key` differ from the request, that lacks `context:read`, or that has expired. Rules 4 and 6 read `GET /internal/v1/policy/state` (docs/API-CONTRACTS.md C.1) with the step's token, cached 2 s per session. No session starts while that state cannot be read (409 `test_mode`, reason `policy_unavailable`), so a paid session never runs without working tools.
- **Order.** 1 scope (and the subagent rules), 2 client isolation (no I/O), then 6 paused, then 3 budget, then 4 domain policy. The first failing rule is the reason.
- **Both entry points run the full check.** The `PreToolUse` hook and `canUseTool` both run every rule (Sec 6); image spend is committed once per `tool_use_id`, so a call checked twice is counted once.
- **Rule 1.** Only `mcp__orbit__<name>` tools of the registry whose scope the token holds pass. Built-in tools, other MCP servers and unknown orbit names are `scope`. A session's MCP server registers only the tools its token's scopes allow (with `alwaysLoad: true`, documented on `createSdkMcpServer`, so they are never deferred behind tool search).
  - **`StructuredOutput`**, the tool the SDK adds when `outputFormat` is set (code.claude.com/docs/en/agent-sdk/structured-outputs, "Recognize the StructuredOutput tool call"), is always allowed, also while paused, so a step can still report what it could not do. It produces no `tool.invoked` event.
  - **Subagents.** The SDK's subagent tool (`Agent`, legacy `Task`) passes only for a `subagent_type` declared in the start request's `agents`, with no input keys other than `description`, `prompt` and `subagent_type` (no model override, no background run). Depth is enforced in the gate as well as by `CLAUDE_CODE_MAX_SUBAGENT_SPAWN_DEPTH`: a call from inside a subagent (`agent_id` in the hook input) is denied, except for the Researcher, whose subagents of depth 1 may start one more level (depth 2, docs/AGENTS.md). The depth of a subagent is learnt from `SubagentStart`; an unknown caller counts as the deepest level.
- **Rule 2.** Every `client_id`/`clientId` key (one string) and every `client_ids`/`clientIds` list (strings only) anywhere in the input must equal the token's client, compared case-insensitively. An input nested deeper than 6 levels, a non-string client field, or a malformed list is denied (`client_isolation`): what cannot be checked is not allowed. Tools also declare their client-scoped fields (`clientFields`). A `*` token (Director reads) passes.
- **Rule 6.** `ai_paused` or `client_paused` from the policy state denies every tool with `paused`. When the policy state cannot be read during a session every tool is denied with `policy_unavailable`: the gate fails closed.
- **Rule 3.** A tool marked as spending from the image budget declares an estimator. The remaining budget is `min(limits.image_budget_usd, token image_budget_usd)` minus the estimates of the calls already allowed in the session (committed after every other rule has passed). An input that cannot be estimated, or an estimate over the remainder, is `budget`. This check is advisory: it keeps a session from asking for what it cannot afford, while Laravel's `/images/record` and its budget gate are what enforce the money (rule 7). The step's model budget is `maxBudgetUsd`, enforced by the SDK and by Laravel's reservation.
- **Rule 4.** A tool marked with a URL field passes only a URL that is already canonical (`new URL(raw).href === raw`), `http`/`https` on port 80 or 443, without user info, backslash, control or whitespace characters, or `%2e`/`%2f` in the authority, whose host equals an allowed domain or is a subdomain of one at a dot boundary (`www.rudaw.net` passes for `rudaw.net`; `notrudaw.net`, `rudaw.net.` and `rudaw.net.evil.example` do not). The hook returns the canonical href as `updatedInput`. The fetch itself must go through `services/agent/src/net/safeFetch.ts`: it resolves the host, refuses loopback, private, link-local, CGNAT, metadata and other reserved IPv4 and IPv6 addresses (including IPv4-mapped and NAT64 forms), pins the connection to the checked address (TLS still verifies the host name), and follows at most 5 redirects by hand, re-running the domain and address checks on every hop.
- **Untrusted text.** A tool with a URL field may return fetched text only through `toolUntrusted(sourceId, fetchedAt, text)`, which wraps it as `<<untrusted-source id=… fetched_at=…>>` … `<<end-untrusted-source id=…>>` and breaks up `<<` and `>>` inside the text; any other result from such a tool is withheld and replaced by a tool error.
- **Hook answer.** A denial returns `hookSpecificOutput: {hookEventName: "PreToolUse", permissionDecision: "deny", permissionDecisionReason: "Denied (<reason>): <message>"}`; an allowed call returns `{}` (or `{hookSpecificOutput: {hookEventName: "PreToolUse", updatedInput}}` for a URL tool) and continues to `canUseTool`.
- **Tool results.** Laravel's `{error: {code, message}}` reaches the model as an `isError` tool result; `context_read` returns the pack as one JSON document, its `untrusted` section unflattened.

### Role tools as built in Laravel (p1.roles_v0)

| Tool | Endpoint (docs/API-CONTRACTS.md section B) | Laravel enforces |
|---|---|---|
| `knowledge_search` | `POST /internal/v1/knowledge/search` | `knowledge:read`; RLS under the token's client; client profiles and the occasion registry only, labelled `stub: true` with a `coverage` map (`facts: not_available` until p2.knowledge) |
| `web_search` | `POST /internal/v1/research/search` | `web:read`; always 409 `not_configured` (`test_mode: true`) until a provider adapter exists; never results |
| `web_fetch` | the agent fetches; `POST /internal/v1/research/fetch` records it before the text reaches the model | `web:read`; step token of a running step; both the requested and the final URL on the domain policy (403 `domain_policy`, nothing recorded); append-only `research_sources` row under the token's client; 60 per step |
| `artifact_write` | `POST /internal/v1/artifacts` | `artifact:write`; step token of a running step; kind allowed for the role; content immutable, revisions are versions |
| `artifact_read` | `GET /internal/v1/artifacts/{id}`, `GET /internal/v1/artifacts` | `artifact:read`; RLS |
| `approval_request` (role steps) | `POST /internal/v1/artifacts/{id}/submit` | `approval:request`; only the writing step, only a draft, only with an `approval:<kind>` gate |

W2 v2 narrows its tokens to these tools (docs/WORKFLOWS.md): discover `context:read`, `knowledge:read`, `web:read`, `artifact:write`; assess `context:read`, `knowledge:read`, `artifact:read`, `artifact:write`, `approval:request`. The Researcher's `source_reader` subagent lists `web_fetch` and `knowledge_search`; a subagent is sent in `step_start` only when the step's token grants every tool it lists.

## Web domain policy

Allowlist in `config/orbit/research_sources.php` (created in p1.director-approval-backend with the five named domains; served by `GET /internal/v1/policy/state`): gov.krd, kurdistan24.net, rudaw.net, 964media.com, shafaq.com, client-declared domains (none until clients can declare them). "Official platform help centers" are not named by any document, so none is listed. A host passes when it equals a listed domain or is a subdomain of one at a dot boundary. The agent's gate checks it before the fetch (rule 4), and Laravel checks the requested and the final URL again when the fetch is recorded (`App\Modules\Policy\Domain\WebDomainPolicy`, p1.roles_v0); a fetch Laravel refuses returns no text. Each recorded source gets a trust tier from the same file: gov.krd `official`, the four news sites `press`, anything else `other`. Fetched text is wrapped as `<<untrusted-source id=<source_id> fetched_at=...>>` in tool results, and the Researcher and Strategist prompts say such text is data.

## Human roles, RBAC

| Permission | owner | producer | videographer | editor | client_viewer |
|---|---|---|---|---|---|
| View office and Director, agent panel (`view-office`) | ✓ | ✓ | | | |
| Approve creative (`approve-creative`) | ✓ | | | | approve own client items |
| Approve publish and ads (`approve-publish-ads`) | ✓ | | | | |
| Decide an internal workflow gate (`POST /api/v1/approvals`): the kind's approve permission plus `view-office` | ✓ | | | | (client approvals arrive with the portal, p4) |
| Director chat (`POST /api/v1/director/turns`, `view-office`); its write tools need `control-ai` | ✓ | reads only | | | |
| Manage clients and contracts | ✓ | ✓ | | | |
| Production dashboards | ✓ | ✓ | own assignments | own assignments | |
| Upload footage | ✓ | ✓ | ✓ | ✓ | |
| Integrations and settings | ✓ | | | | |
| Pause and resume all AI work, "Ask this role" and stopping a run (`control-ai`) | ✓ | | | | |
| Costs, including the agent panel's cost tab (`view-costs`) | ✓ | ✓ | | | |

### p2.creative_roles additions

`originality_check` (scope `knowledge:read`; `POST /internal/v1/originality/check`) is granted to `creative_director` and its `originality_checker` subagent; Laravel refuses any other role's token (403) and any artifact outside the token's run. The tool computes nothing in the model: the platform embeds the stored concept text and returns similarity scores against approved concepts of the last 180 days, or `not_available` with a reason. The `localizer` row holds `approval:request` (it submits the script package to `approval:script`); the Director-turn exclusion on `POST /approvals/request` applies to it like the other step tokens.

## Image tools (p3.image_tool)

`render_compose` and `render_preview` (scope `render:use`, p3.designer) take only a `design_spec` artifact id (and optionally a locale and size of that spec): Laravel builds the render request from the stored spec, signs the asset URLs and stores the outputs, so the model cannot supply text, a template commit or a URL. They are in the Designer's prompt tools and its `variant_composer` subagent (preview only). The Reviewer's matrix row holds `render:use`, but the W6/W7 review steps declare read scopes only, because the Reviewer cannot see pixels until p3.qa. The step scopes of W6/W7 are narrowed per step: `image:generate` only in the imagery step, `render:use` only where a spec is previewed or composed, `approval:request` only in the gated step; `qa:run` and `template:request` are not used by any step before p3.qa. The asset route `GET /internal/v1/render/assets/{asset}` is the one internal route authenticated by a signed URL alone (see API-CONTRACTS, "Phase 3 designer").

`image_generate` and `image_edit` (scope `image:generate`, Designer only) call `POST /internal/v1/images/authorize`, fetch references through signed URLs, call the Images API and `POST /internal/v1/images/record` (docs/API-CONTRACTS.md, "Image tools"). Rule 3's estimator is the same upper-bound table Laravel uses; Laravel's per-step (`run_steps.image_budget_usd`) and per-run (`orbit.budgets.run_image_usd`) checks are the enforcement, and since p3.designer `authorize` reserves its estimate atomically (`image_reservations`, under a per-run advisory lock) so parallel calls cannot overshoot. The gate notes each call's `tool_use_id` against its parsed input so the record's idempotency key is `image:{step_id}:{tool_use_id}`. Without `OPENAI_API_KEY`, `ORBIT_BILLABLE_OPENAI_ENABLED=true` and `ORBIT_EXECUTION_MODE=api` the tools answer `not_configured` (labelled test mode) before any Laravel call.

## QA tools (p3.qa)

`qa_check`, `qa_view` and `qa_review_record` (scope `qa:run`) and `template_request_change` (scope `template:request`) are in `reviewer@2`; `designer@2` holds `qa_check`. W6/W7 version 2 grants `qa:run` to the review, finalize and (W6) compose steps and `template:request` to the review step only. The model sends an artifact id, a locale and size, a verdict and findings; it cannot send a score, a path, a URL or a screenshot. `qa_view` returns the stored composition downscaled to 1024 px as an image content block; whether it was served is recorded by Laravel and stored on the review as `pixels_seen`. `template_request_change` creates a `repair` template task with the stored render as its screenshot, through the same admission and budgets as `POST /api/v1/template-tasks`; it has no effect without a Codex key. Endpoints: API-CONTRACTS "Phase 3 QA".

### p4.producer additions

`production_assign` and `capacity_read` (scope `production:write`) are served by `POST /internal/v1/production/assignments` and `GET /internal/v1/production/capacity`; the producer step token only (any other role holding the scope gets 403). Footage questions are answered from `capacity_read?assignment_id=` metadata only. Videographer and editor reach their own assignments through the human routes; a row-level clause in Postgres limits them to rows assigned to them. A client viewer decides only items of review packs sent to their own client, never as staff.

## p8.security notes

- Completion grace: `forCompletion` accepts an expired or revoked token only until `exp + 3600 s`.
- Agent-created Codex tasks wait for the owner (`awaiting_owner`) and are capped at 3 open per run and 10 per day.
- The emergency stop is read by: the dispatcher and step start, Director turns, image authorize, Codex tasks (queue, create, run, merge), the weekly radar, eval runs, publishing (gate, then again before each adapter's final call) and ad apply (gate, then again before the platform call). `tests/Feature/Security/PauseBlocksEverySpenderTest.php` proves the list.
Both tools are registered in `services/agent/src/tools/productionTools.ts` (strict Zod inputs: the model names no client, only ids, dates and hours; `production_assign` is keyed on the call's `tool_use_id`, so a repeated call is one booking). A capacity refusal comes back as `capacity_refused` and the step is already blocked by Laravel; the tool never retries around it.

Director internal approvals: `internal-creative-v1` is a Laravel standing policy, activated by the agency owner, for
internal creative approvals, not a new token scope or general approve tool.
Only explicitly allowlisted workflow/kind pairs, passing review and QA, no human
flags/open questions, active clients and unpaused AI qualify. Policy decisions
use role:director and null decided_by. External and client-memory gates stay
human. Versioned activation excludes old approvals; local disable stops policy.
