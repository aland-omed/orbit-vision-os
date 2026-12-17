# Schema

Conceptual schema, maintained alongside migrations. Every client-scoped table has `client_id uuid not null`, a global Eloquent scope and a Postgres RLS policy keyed on `current_setting('app.client_id', true)`. All ids are UUID v7. All timestamps are `timestamptz`.

## Identity and access

- `users` (name, email, locale, role_rbac, password or passkey)
- `client_members` (client_id, user_id, can_approve)
- `capability_tokens` (jti, run_id, step_id, client_id, scopes jsonb, expires_at, revoked_at)
- `system_flags` (key, value jsonb, updated_by)

## Clients and commercial

- `clients` (name, slug, sector, city, languages jsonb, status, timezone)
- `client_contacts`
- `contracts` (client_id, package_name, starts_at, ends_at, monthly_fee, status)
- `contract_deliverables` (contract_id, type: graphic|carousel|reel|story|ad_campaign|report, quantity_per_month)
- `deliverable_ledger` (client_id, contract_deliverable_id, period, planned, approved, published)

## Knowledge

- `client_facts` (client_id, subject, attribute, value jsonb, status: approved|learned|suspected, source_type, source_ref, valid_from, valid_to, version, supersedes_id, approved_by, approved_at)
- `client_documents` (client_id, path, kind, extraction_status, extracted_text_ref)
- `brand_kits` (client_id, version, logos jsonb with sha256 and allowed variants, colors jsonb, fonts jsonb, do_not jsonb, tone jsonb, approved_at)
- `glossaries` (client_id, term, language, approved_value, notes)
- `lessons` (client_id nullable for agency-wide, statement, evidence jsonb, confidence, status: candidate|accepted|rejected, accepted_by)
- `embeddings` (owner_type, owner_id, client_id nullable, model, vector(1536) or halfvec, text_hash) with HNSW index

## Work graph

- `campaigns` (client_id, name, objective, period, status)
- `work_items` (client_id, campaign_id nullable, type, title, status, due_at, contract_deliverable_id, assigned_role or user)
- `workflow_definitions` (key, version, definition jsonb, active)
- `workflow_runs` (client_id nullable, definition_id, status, trigger jsonb, budget_usd, cost_usd, idempotency_key unique, created_by, started_at, finished_at)
- `run_steps` (run_id, key, role_key, status, attempt, input_hash, context_pack_id, output jsonb, cost_usd, turns, session_id, prompt_version, heartbeat_at, started_at, finished_at, error jsonb)
- `step_dependencies` (step_id, depends_on_step_id)
- `context_packs` (step_id, included_refs jsonb, token_estimate, rendered_ref)
- `handoffs`, `consultations`, `blockers` (step_id, reason_code, detail, resolution, resolved_by)

## Artifacts

- `artifacts` v0, as built in p1.roles_v0: one row per version (client_id, run_id, step_id, role_key, kind: research_memo|strategy|concept|script|storyboard|copy|design_spec|graphic|carousel|report|production_brief, title, status: draft|pending_approval|approved|rejected, content jsonb, content_hash, version, lineage_id, parent_id, submitted_at, approval_id, decided_at). The planned split into `artifacts` (work_item_id, current_version_id, `in_review`, `archived`) and `artifact_versions` (content_ref, author_actor, change_reason) is additive later work (p2/p3)
- `design_specs` (as built in p3.designer, migration 012000: id, client_id, run_id, step_id, artifact_id unique (the `design_spec` artifact version it projects), template_id, template_version_id, template_key, template_commit char(40) (pinned), brief, locales jsonb, sizes jsonb, slots jsonb (locale -> slot -> text), colors jsonb nullable, layout jsonb nullable, assets jsonb ({logo, product}), imagery jsonb ({candidate_asset_ids, chosen_asset_id, notes}), copy_ref nullable, created_at). RLS, append-only (update/delete revoked); written inside the artifact write transaction
- `templates` (as built in p3.templates: id, client_id nullable (null = agency starter), key, name, kind: feed_post|carousel_cover|carousel_slide|story|reel_cover, schema jsonb, meta jsonb (sizes, scale, locales), timestamps; unique key per client, and per agency when client_id is null; RLS with agency rows shared to client scopes)
- `template_versions` (as built in p3.templates: id, template_id, client_id nullable copied from the template, version int per template, commit_sha char(40) unique per template, source: seed|codex, fixture_status: pending|pass|fail|error, fixtures_passed, fixtures_total, fixture_report jsonb (per locale and size result, golden diff, renderer), fixture_ran_at, merged_by nullable, merged_at nullable, created_at; same RLS; no deletes)
- `template_tasks` (as built in p3.codex_studio, migration 011000: id, client_id nullable (null = agency task, RLS shares it like `templates`), template_id nullable, template_key, template_kind, kind: build|repair|variant|lint, status: queued|running|succeeded|failed|needs_review|merged|rejected, idempotency_key unique, request_hash, spec jsonb (the only input Codex sees: brand kit fields and design spec), screenshot_path, base_commit, branch `task/<id>`, head_commit, requested_by, failure_code/failure_detail (a failed row must have a code), review_reason, test_mode, model, thread_id, output jsonb, files_changed jsonb, diff (text, cut at 200 KB), diff_truncated, before_report/after_report jsonb (fixture runs at the base commit and the branch head, with stored PNGs under `orbit/templates/<key>/<commit>/`), usage jsonb (from `turn.completed`), usd_estimate, accounting_status: not_incurred|unknown|estimated, merged_version_id, decided_by/decided_at/decision_note, started_at, finished_at; no deletes; a merged row must name its version, its decider and its head). `template_versions.task_id` (nullable) names the task that produced a `codex` version; a `template_versions` row for a Codex task exists only after the human merge.
- `generated_images` (client_id, run_id, step_id, operation, model, size, quality, background, prompt_sha256, prompt_text, prompt_ref, reference_asset_ids jsonb, mask_asset_id, asset_ids jsonb, images, input_tokens, output_tokens, usd_estimate, moderation jsonb, idempotency_key unique, request_hash, created_at). Physical table from migration 010000 (p3.image_tool): one row per Images API call, RLS, append-only (update/delete revoked); each output is a `client_assets` row with `kind: generated_image`
- `render_jobs` (as built in p3.designer: id, client_id, run_id, step_id, design_spec_id, mode compose|preview, locale, status succeeded|failed, template_commit, outputs jsonb ([{size, asset_id, width_px, height_px, sha256}]), a11y_text jsonb, warnings jsonb, assets_bound jsonb, error_code/error_message (set exactly when failed), duration_ms, idempotency_key unique, request_hash, created_at). RLS, append-only
- `export_sets` (p3.designer: id, client_id, run_id, artifact_id (the approved graphic or carousel), platform_spec, items jsonb, missing jsonb, created_by, created_at; unique (artifact_id, platform_spec)). RLS, append-only
- `image_reservations` (p3.designer: id, client_id, run_id, step_id, idempotency_key unique, estimate_usd, status reserved|settled|released, expires_at, created_at, settled_at). RLS; the estimate of an image authorization held until it is recorded, released or expired
- `qa_checks` (id, client_id, run_id, artifact_version_id (the design spec artifact), check_key in logo/copy/color/safe_zone/dimensions/license/facts, basis_hash (render jobs, brand kit, fact states, licence fields, copy, day), passed, summary, detail jsonb {items with evidence, thresholds}; unique per artifact, key and basis; append-only; RLS) - p3.qa
- `qa_reviews` (id, client_id, run_id, step_id, artifact_version_id, verdict pass/revise/block, findings jsonb, checks_run, needs_native_review, pixels_seen (set by Laravel from `qa_view`, not by the model), idempotency_key; append-only; RLS) - p3.qa
- `client_assets.license_type/license_holder/license_basis/license_expires_at` and `design_specs.fact_ids` - p3.qa
- `qa_reviews` (artifact_version_id, reviewer_role, verdict, findings jsonb, round)
- `assets` (client_id, path, kind, mime, width, height, sha256, license jsonb, created_by_actor)

## Approvals and policy

- `approvals` immutable
- `policies` (client_id nullable, action, mode: per_action|standing, ceiling jsonb, active, created_by)
- `autonomy_settings` (client_id, level 1..4)

## Production

- `production_assignments` (client_id, work_item_id, kind: shoot|edit, assignee_user_id, brief_artifact_id, scheduled_at, due_at, status)
- `availability` (user_id, date, hours, note)
- `footage_assets` (client_id, assignment_id, asset_id, duration_ms, scene_tags jsonb, metadata jsonb)
- `revision_requests` (client_id, from_user_id, target_role, subject_type, subject_id, message, status, response jsonb)

## Publishing and ads

- `connected_accounts` (client_id, platform, external_id, token_ciphertext, scopes, review_status, test_mode bool)
- `publications` (client_id, artifact_version_id, platform, scheduled_for, published_at, external_post_id, status, policy_or_approval_id)
- `publication_metrics` (publication_id, captured_at, metrics jsonb)
- `ad_accounts`, `ad_campaigns`, `ad_budgets` (authorized_ceiling), `ad_changes` (proposed jsonb, status, approval_id, applied_at, rollback jsonb)

## Intelligence

- `occasions` (client_id nullable, tier: international|iraq|krg|religious|commercial|city|client, name, date_rule jsonb, requires_announcement bool, source_url, checked_at, verified_by, notes)
- `research_sources` (client_id, run_id, step_id, url, final_url, host, fetched_at, http_status, content_type, trust_tier, content_hash, byte_length, truncated, content_ref)
- `opportunities` (client_id, kind, occasion_id nullable, evidence jsonb, scores jsonb, total_score, status, lead_time_days)
- `research_tasks` (assignee_user_id, sector, due_at, capture jsonb, status)
- `schedule_runs` (schedule_key, occurrence_at, status, idempotency_key)

## Operations

- `events` append-only
- `director_sessions` (user_id, session_id, status)
- `session_transcripts` (project_key, session_id, subpath, entry_index, entry jsonb) written by the agent service's SessionStore role only
- `tool_executions` (step_id, tool, input_hash, ok, duration_ms, denied_reason)
- `cost_ledger` (provider, model, operation, input_tokens, output_tokens, cache_read_tokens, images, usd_estimate, usd_reconciled nullable, run_id, step_id, client_id, occurred_at)
- `alerts` (severity, kind, subject, cooldown_until, acknowledged_at)
- `audit_log` (actor, action, subject, before jsonb, after jsonb)
- `roles` (key, name, department, kind: claude|codex, default_model, default_effort)
- `role_prompt_versions` (role_key, version, label, system_prompt, agents jsonb, tools jsonb, checksum, status: active|retired); output schemas stay with the workflow step (docs/WORKFLOWS.md), not the prompt

## Indexes that matter

`events(seq)`, `events(run_id, seq)`, `run_steps(status, heartbeat_at)`, `client_facts(client_id, subject, attribute, status, valid_to)`, `embeddings` HNSW on vector with `client_id` filter via iterative scan, `cost_ledger(client_id, occurred_at)`.

## Physical schema, as migrated

### Phase 0, p0.laravel (2026-11-02)

| Table | Migration | Client scoping | Notes |
|---|---|---|---|
| `users` | `0001_01_01_000000` | none (identity) | uuid id, `role_rbac` check constraint over the five roles, `locale` |
| `clients` | `2026_11_02_000100` | RLS on `id` | slug unique, `languages` jsonb |
| `client_members` | `2026_11_02_000100` | RLS on `client_id` | unique (client_id, user_id); read under owner scope by trusted code to resolve a user's scope |
| `system_flags` | `2026_11_02_000200` | none (agency-wide) | `key` primary key |
| `capability_tokens` | `2026_11_02_000200` | RLS; null client = `*`, visible to owner/all scopes only | `jti` primary key; the JWT itself is never stored |
| `events` | `2026_11_02_000300`, `000500` | RLS; null-client rows visible to owner/all only | `seq` bigserial (commit-ordered via `RecordEvent`'s advisory lock); `occurred_at` timestamptz(6) with index (replay); index (step_id, seq) for the snapshot; `id` unique (idempotent recording); source check constraint; append-only twice over: no update/delete policy, and `orbit_app` has only select and insert |
| `cost_ledger` | `2026_11_02_000300` | RLS; null-client rows visible to owner/all only | `idempotency_key` unique (insert-or-ignore, conflict on different content); `usd_estimate` numeric(12,6); `occurred_at` timestamptz(6) (`000900`); client and run copied from the step by `RecordCost`, which locks the step and run rows and then recomputes `run_steps.cost_usd` and `workflow_runs.cost_usd` from the ledger; index (client_id, occurred_at) |
| `workflow_runs` | `2026_11_02_000400` | RLS; null-client (agency-wide) runs visible to owner/all only | `idempotency_key` unique; indexes (client_id, created_at), (created_at) |
| `run_steps` | `2026_11_02_000400` | RLS; same as runs | `client_id` set from the run by trigger `run_steps_inherit_client`, mismatch rejected; index (client_id); unique (run_id, key, attempt); index (status, heartbeat_at) |
| `run_steps.max_budget_usd`, `run_steps.image_budget_usd` | `2026_11_02_000800` | (run_steps RLS) | the step's reserved ceiling, set when it starts; a running step reserves ceiling minus its ledger spend; `cost_usd` and `workflow_runs.cost_usd` are numeric(12,6); partial index on running steps |
| `schedule_runs.attempts`, `run_steps.reservation_released_at` | `2026_11_02_001000` | (run_steps RLS) | occurrence claims retried up to 3 attempts; a step's reservation counts while `max_budget_usd` is set and `reservation_released_at` is null (partial index) |
| `blockers` | `2026_11_02_000700` | RLS on `client_id` | step, run, client, `reason_code` (budget, policy, approval, invalid_output, recovery, human), `detail` jsonb, resolution fields; open blocker = `resolved_at` null |
| `clients.monthly_ai_budget_usd` | `2026_11_02_000700` | (clients RLS) | numeric(10,2) nullable; null means `config('orbit.budgets.client_monthly_usd')` |
| `workflow_definitions` | `2026_11_02_001100` | none (agency configuration) | loaded from `database/workflows/*.json` and `database/workflows/ask/*.json` by `LoadWorkflowDefinitions` (`php artisan orbit:workflows:load`, also in the seeder); unique (key, version); a version is immutable (`checksum` sha256 of the canonical JSON; a changed file with the same version is refused); `orbit:workflows:load` sets `active` false on loaded `ask_*` versions the current rules refuse (p1.agent_panel review L1); runs record `definition_key` + `definition_version` |
| `context_packs` | `2026_11_02_001100` | RLS on `client_id` | one per step (`step_id` unique); `run_id` and `client_id` checked against the step by trigger `orbit_inherit_step_client`; `content` jsonb (client profile, run trigger, step brief, handoffs, upstream outputs), `included_refs` jsonb, `token_estimate` (bytes / 4), `version` 0; `rendered_ref` unused in v0 |
| `handoffs` | `2026_11_02_001100` | RLS on `client_id` | unique (from_step_id, to_step_id); same trigger as `context_packs` (keyed on `from_step_id`); `artifact_ids` jsonb list |
| `run_steps.status`, `workflow_runs.status` check constraints | `2026_11_02_001100` | | steps: pending, queued, running, blocked, completed, failed, interrupted, cancelled; runs: queued, running, blocked, awaiting_approval, completed, cancelled (docs/PROTOCOLS.md section 9); partial index `run_steps_dispatch_index` on pending and queued steps |
| `run_steps.start_count`, `start_attempts`, `awaiting_approval_kind`; `blockers.reason_code` adds `paused`; handoff trigger checks `to_step_id` | `2026_11_02_001300` | (run_steps, blockers RLS) | `start_count` numbers each start (start idempotency key, `step.started` id); `start_attempts` counts start calls of the current start (cap 5); `awaiting_approval_kind` marks a completed gated step whose approval is owed (D3); `001200` fixed the trigger function of `001100` |
| `step_sessions` | `2026_11_02_001400` | RLS on `client_id` (copied from the step by `orbit_inherit_step_client`) | `(step_id, start_count, session_id)`; unique (step_id, session_id); every SDK session Laravel learned for a step row, so a superseded session's late completion still records its costs |
| indexes `run_steps_role_created_index` (role_key, created_at desc, id desc), partial `events_tool_invoked_step_seq_index` (step_id, seq desc) where type = `tool.invoked` | `2026_11_02_001500` | (existing RLS) | agent panel reads (`GET /api/v1/roles/{key}`, p1.agent_panel); additive |
| `approvals`; `workflow_runs.outcome` | `2026_11_02_001600` | RLS on `client_id` (`run_id`, `client_id` checked against the step by `orbit_inherit_step_client`) | one row per owed approval (p1.approval): `subject_type` (`step_output`), `subject_id`, `kind`, `step_id`, `step_key`, `round`, `status` (pending, approved, rejected, revise_requested, cancelled), `decision_note`, `reason_code` (check list), `decided_by`, `decided_at`, `decision_key` (sha256 of `user:<id>:<Idempotency-Key>`, unique), `decision_hash`, `decision_result` jsonb; partial unique index one pending row per (step_id, kind); trigger `orbit_approvals_decide_once` refuses any change once decided and any change of identifying columns; `orbit_app` has no delete or truncate. `workflow_runs.outcome` (approved, rejected, null) |
| `director_sessions`, `director_turns`; `capability_tokens.user_id`, `director_turn_id` | `2026_11_02_001700` | RLS on `user_id` = `app.user_id` for every command, whatever `app.scope` (not even the owner scope reads another user's rows) | one session per user (`session_id`, the SDK session id, stored only here; `status` new, active, closed); turns: hashed `idempotency_key` unique per user, `request_hash`, `text`, `attachments`, `status` (check list), `cards` jsonb (Laravel-built cards), `reply_text`, `result`, `error`, `last_delta_seq`; capability token check: a `user_id` binding needs a `director_turn_id`, and only on a client-less `director` token (ADR 0013) |
| `clients.ai_paused_at`, `ai_paused_by`; index `session_transcripts_entry_uuid_index` | `2026_11_02_001800` | (clients RLS; transcripts by grants) | per-client AI pause; the session store's lookup by (project_key, session_id, subpath, entry->>'uuid'), created by the schema owner, grants unchanged |
| `director_turns` unique (id, user_id); `capability_tokens` foreign key (director_turn_id, user_id) → `director_turns` (id, user_id) | `2026_11_02_001900` | (existing RLS) | a turn token's user is its turn's user (security review L5); additive |
| `roles`, `role_prompt_versions` | `2026_11_02_002000` | none (agency configuration, like `workflow_definitions`) | p1.roles_v0. `roles`: `key` primary key, `name`, `department`, `kind` (claude, codex), `default_model`, `default_effort`; loaded from `database/roles/roles.php` (every role of docs/AGENTS.md). `role_prompt_versions`: uuid id, `role_key` → `roles`, `version` (unique per role), `label` `<role_key>@<version>` unique (what `run_steps.prompt_version` stores), `system_prompt` text, `agents` jsonb object, `tools` jsonb list, `checksum` (sha256 of the canonical JSON), `status` (active, retired), `activated_at`, `retired_at`; partial unique index one `active` row per role; trigger `orbit_role_prompt_versions_immutable` refuses any change except `active` → `retired` (with `retired_at`), so an active or retired version never changes; `orbit_app` has no delete or truncate. Loaded from `database/roles/prompts/<role>/v<n>.php` by `LoadRolePrompts` (`php artisan orbit:roles:load`, also the seeder): the highest version of a role is active |
| `occasions` | `2026_11_02_002100` | RLS on `client_id` with `sharesAgencyRows` (agency-wide occasions, null client, are visible to every client scope; a `client`-tier occasion only to its client) | p1.roles_v0. `tier` check list, `name`, `date_rule` jsonb (`kind` fixed, dated or hijri, checked), `requires_announcement`, `source_url` (https, not null), `checked_at` timestamptz (not null), `verified_by` (not null), `notes`; unique (tier, name, client_id) with nulls not distinct. A row exists only with its source and verification; loaded from `database/occasions/registry.php` by `LoadOccasions` (seeder), which refuses entries without them or with a source outside the web domain policy |
| `research_sources` | `2026_11_02_002100` | RLS on `client_id`; `run_id`, `client_id` checked against the step by `orbit_inherit_step_client` | p1.roles_v0. One append-only row per recorded `web_fetch`: `url`, `final_url`, `host`, `fetched_at` timestamptz(6), `http_status`, `content_type`, `content_hash` (sha256 hex), `byte_length`, `truncated`, `trust_tier` (official, press, other), `content_ref` (null until file storage, ADR 0011), `idempotency_key` (sha256, unique), `request_hash`; index (client_id, final_url, content_hash) for `seen_before`, (step_id); `orbit_app` has select and insert only |
| `artifacts` | `2026_11_02_002200` | RLS on `client_id` (not null); `run_id`, `client_id` checked against the step by `orbit_inherit_step_client` | p1.roles_v0, v0 shape above. `kind` and `status` check lists, unique (lineage_id, version), `parent_id` → `artifacts`, `approval_id` → `approvals`, `idempotency_key` (sha256, unique), `request_hash`; trigger `orbit_artifacts_guard` refuses any change to content and identifying columns, allows only the status moves `draft` → `pending_approval` (approval set), `pending_approval` → `approved`, `rejected` or `draft` (the approval was withdrawn with its run), and `submitted_at` while `draft`; `approved` and `rejected` rows never change again; `orbit_app` has no delete or truncate. Indexes (run_id, created_at), (client_id, kind, created_at), (approval_id), (step_id) |
| `step_dependencies` | `2026_11_02_000400` | none (ids only) | composite primary key |
| `session_transcripts` | `2026_11_02_000400` | grants: `orbit_sessions` only, `orbit_app` revoked | primary key (project_key, session_id, subpath, entry_index); no `client_id` (Director sessions span clients), see docs/DECISIONS.md |
| `schedule_runs` | `2026_11_02_000400` | none (agency-wide) | `idempotency_key` unique |

### Database roles

| Role | Owns | Grants | Used by |
|---|---|---|---|
| `orbit_migrator` | databases `orbit`, `orbit_testing`, schema `public`, every table | all | `make migrate` (`--database=pgsql_migrator`) and the test suite's fresh migrations only |
| `orbit_app` | nothing | select/insert/update/delete via default privileges; events select/insert only; no access to `session_transcripts`; no schema create, no truncate | Laravel runtime, tests |
| `orbit_sessions` | nothing | select/insert/update/delete on `session_transcripts` only | agent service SessionStore |

None has superuser or `BYPASSRLS`. Because `orbit_app` owns nothing, it cannot disable RLS, drop policies or truncate.

### Row-level security model

Policies are created by `App\Modules\Shared\Infrastructure\Database\RowLevelSecurity::enable()` with `ENABLE` and `FORCE` (FORCE also binds the owner role). Agency-wide rows (null client) are visible to a client scope only on tables created with `sharesAgencyRows: true`; none exist yet. Two session settings, set only by `DatabaseScope`:

| `app.scope` | Read | Write |
|---|---|---|
| empty (default) | nothing | nothing |
| `client` + `app.client_id` | rows of that client only (plus null-client rows on `sharesAgencyRows` tables) | rows of that client only |
| `all` | every row | nothing (Director tools; writes act as the user, ADR 0013) |
| `owner` | every row | every row (owner actions, seeders, system jobs) |

A third setting, `app.user_id`, names the signed-in user (set by `ScopeDatabaseForUser`/`UserDatabaseScope` and `DatabaseScope::runAsUser`); only the per-user Director tables read it. `DatabaseScope` keeps the PHP state authoritative: it restores the previous scope in `finally`, re-applies after every transaction or savepoint rollback (Postgres reverts `set_config` on rollback), refuses a callback that leaves transaction nesting unbalanced, and is reset by global middleware and around each non-sync queued job.

## Execution reservations (additive accounting migration)

`execution_reservations`: UUID id; unique `execution_key`; nullable client/run/step references; `director_turn_id` (identifier only, no prompt); `start_count`; ceiling USD; accounting status; reserved/released timestamps. Client global scope and forced client RLS; agency rows are owner-only. Reservation identities and ceilings survive same-row restarts. Legacy starts are conservatively backfilled at the row's recorded ceiling, preserving unknown liabilities. `run_steps.accounting_status` and `director_turns.accounting_status` are additive independent accounting states. No application migration is run without the documented backup procedure.

## Assisted Codex creative handoff manifests

No schema migration. Operator-assisted Codex handoffs live under the private local disk prefix `creative_handoffs/{client_uuid}/{handoff_uuid}/`: `manifest.json`, normalized approved reference PNGs and immutable version PNGs. Client identity comes from an authorized database row; paths are never supplied by a caller. The manifest links existing workflow run/step IDs, owner approval of references, hashes and self-declared Codex provenance. Imported assets stay `review_pending`; neither a role output nor an approval row is fabricated. Per-client file locks serialize mutation and manifests are replaced atomically; the local disk is the supported scope for this interim integration.

## Phase 2 client-memory slice, additive design

Existing clients gain nullable creation idempotency/request hashes; updates use
updated_at optimistic concurrency. No client deletion or contract/budget editing.
client_facts: immutable version content/provenance, lineage/version, client_id,
subject/attribute/value/locale, checked_at, valid_from/to, supersedes_id, status and
owner approval stamps. client_assets: immutable private normalized raster metadata,
hashes, provenance and review/approval stamps. brand_kits: immutable versioned kit
JSON, same-client approved asset references and owner decision stamps. All new client
tables use global model scopes, forced RLS, indexes and constrained same-client
references. Decisions change once; content never changes. Structured retrieval first;
embeddings/extraction/commercial contracts are not part of this initial slice.

## Phase 2 client-memory slice

Additive migration003100 introduces client_facts and brand_kits immutable content
versions, client_assets private normalized image metadata, and client_memory_requests
for per-user/operation idempotent snapshots. All four tables carry client_id, client
indexes, Eloquent scope and forced PostgreSQL RLS. Each asset/fact/kit holds author,
creation and once-only approval stamps. Facts hold checked_at/validity/provenance;
parent FKs are composite(client_id,parent_id) to prevent cross-client revisions.
Content is immutable; approval fields may transition once to approved. Delete and
truncate are revoked. Requests are insert-only, with response snapshots for replays.
No existing records are removed. Nullable clients.profile_updated_at adds a
microsecond optimistic-edit stamp without rewriting old timestamps or profile data.

### p2.clients tables (migration `2026_11_02_004000_create_client_contracts`)

All four have `client_id` (not null, FK `clients`), forced RLS (`RowLevelSecurity::enable`, no agency rows) and the
`BelongsToClient` scope. Composite FKs `(client_id, id)` keep children in their parent's client. Additive only.

| Table | Notes |
|---|---|
| `client_contacts` | name, role, email, phone, `preferred_language` (en, ckb, ar), `is_primary` (partial unique index: one primary per client), created_by, timestamps. `orbit_app` has no delete |
| `contracts` | title, `starts_on` date, `ends_on` date null (inclusive), `period_unit` (`month`), `value_minor` bigint (>= 0) + `currency` char(3) (USD, EUR, IQD) = fee per period (Money value object), `status` (draft, active, ended, cancelled), notes, created_by. Check `ends_on >= starts_on`. No delete |
| `contract_deliverables` | `contract_id`, `kind`, `quantity_per_period` (1..10000), unique (contract_id, kind). No delete |
| `deliverable_ledger` | append-only (`orbit_app` has select and insert only): contract_id, deliverable_id, `period_start` date, `occurred_on` date, `entry_type` (planned, delivered, approved, carried_over, adjusted), `quantity` int (non-zero; positive except `adjusted`), `reason` text not null, `idempotency_key` (sha256 of actor, operation, key; unique), `request_hash`, created_by, created_at. Index (contract_id, period_start) |

### p2.knowledge tables (migration `2026_11_02_005000_create_knowledge_engine`)

Additive. `create extension if not exists vector`. All new tables have `client_id` (not null, FK `clients`), the `BelongsToClient` scope and forced RLS (`RowLevelSecurity::enable`, no agency rows); `orbit_app` has no delete or truncate on them.

| Table | Notes |
|---|---|
| `client_assets.kind` | New column, `image` (default) or `extracted_text`. Text assets have width/height 0, mime `text/plain`, a `.txt` private key, status `review_pending` until approved. Image-only features (logos, file download as PNG) require `kind = image` |
| `client_documents` | title, original_name, `kind` (pdf, image), mime, `locale` (en, ckb, ar; the language proposed facts get), private `storage_key`, sha256, byte_length, `status` (`uploaded`, `extracting`, `extracted`, `extractor_unavailable`, `needs_manual_text`, `failed`), `extractor` (tool and version, or `manual`), `status_note`, `text_asset_id` (composite FK `(client_id, id)`; check: set exactly when `extracted`), `proposed_fact_count`, `extraction_attempts`, created_by, timestamps |
| `glossaries` | term, locale, `rule` (use, avoid, translate), preferred, note, `archived_at`; unique active `(client_id, locale, lower(term))` |
| `lessons` | title, body, `kind` (do, avoid, observation), source_ref, `status` (`suspected` default, `approved` with approver stamps, same check as facts), `archived_at` |
| `embeddings` | `source_type` (`fact`), source_id, model, `content_sha256`, `embedding vector(1536)`; HNSW index `vector_cosine_ops`; unique `(source_type, source_id, model, content_sha256)`; insert-only (no update, delete). A superseded or expired fact's vectors are never returned because search joins them to the filtered candidate set |

### p2.engine_full tables (migration `2026_11_02_006000_create_consultations`)

Additive. Forced RLS on `client_id` through `RowLevelSecurity::enable`; `orbit_app` cannot delete.

| Table | Notes |
|---|---|
| `consultations` | `client_id` (not null), `run_id`, `asking_step_id`, `consulted_step_id` (the child step, unique), `from_role`, `to_role`, `question` text, `context_refs` jsonb, `answer` text null, `answer_detail` jsonb null (`confidence`, `sources`), `cost_usd` numeric(12,6), `status` (`requested`, `answered`, `failed`), `idempotency_key` char(64) unique (hash of the asking step id and the key), `request_hash`, `answered_at` |
| `run_steps.consultation_id` | New nullable column: set on the consulted child step of a consultation (not a workflow definition step; ignored by run completion) |
| `run_steps.parallel_group` | New nullable column copied from the definition step at run creation; the dispatcher starts siblings adjacently |

## p2.onboarding (migration `2026_11_03_007000_onboarding_proposals_and_rejection`)

Additive. `client_facts` and `brand_kits` gain `proposed_run_id` and `proposed_step_id` (uuid, null for people's
own entries; partial index on `(client_id, proposed_run_id)`), and a rejection decision: `rejected_at`,
`rejected_by` (FK `users`), `rejection_reason` (at most 500). The `*_decision` check now allows exactly three
shapes: the initial status (`suspected` / `draft`) with no stamps, `approved` with approval stamps only, `rejected`
with rejection stamps only. `orbit_memory_immutable()` allows the one transition initial to approved or rejected and
nothing else; approved and rejected rows are immutable. RLS, grants and revocations of 003100 are unchanged.
Versions of a lineage stay append-only: a rejected proposal is replaced by a new version, never edited.

## p2.creative_roles (migration `2026_11_03_008000_creative_roles`)

Additive. `artifacts.kind` check gains `script_package`; `embeddings.source_type` check gains `concept` (vectors of approved concept artifacts, the originality archive). New table `originality_checks` (RLS on `client_id`, forced; `orbit_app` may insert and select, not update or delete): `id`, `client_id`, `run_id`, `step_id`, `artifact_id` (one row per check of one artifact version), `status` (`scored`, `not_available`), `reason_code` and `reason` (required exactly when `not_available`), `model`, `window_days`, `compared_against`, `flag_threshold`, `results` jsonb (per concept: `concept_id`, `title`, `max_similarity`, `flagged`, `nearest`), `idempotency_key` (unique), `request_hash`, `created_at`. The measurement lives apart from the artifact so a model cannot write a score.

## p3.image_tool (migration `2026_11_03_010000_create_generated_images`)

Additive. New table `generated_images` (above; RLS, update and delete revoked from the application role). `client_assets.kind` gains the value `generated_image` (`review_pending`, `created_by` null, private key `orbit/{client_id}/generated_image/{id}.png`). `client_assets.created_by` becomes nullable; the check `client_assets_creator` lets only `generated_image` rows omit it.


## p3.designer additions

Migration `2026_11_03_012000_create_designer_tables.php` (additive): `design_specs`, `render_jobs`, `export_sets`, `image_reservations` (above) with row-level security; `client_assets.kind` gains `rendered_graphic` and `render_preview` (no human creator: the `client_assets_creator` check now allows a null `created_by` for `generated_image`, `rendered_graphic` and `render_preview`). The artifact kinds `design_spec`, `graphic` and `carousel` already existed; `design_spec`, `graphic` and `carousel` writes are validated by Laravel (docs/API-CONTRACTS.md, "Phase 3 designer").

## p4.calendar (migration `2026_11_03_014000_create_work_items`)

Additive. Two tables, both with `client_id`, forced RLS through `RowLevelSecurity::enable`, no deletes for `orbit_app`.

| Table | Notes |
|---|---|
| `work_items` | `id`, `client_id`, `kind` (the format: graphic, carousel, reel, story, ... `^[a-z][a-z0-9_]{0,39}$`), `stage` (`shoot`, `edit`, `publish`), `title` (<= 200), `contract_id` and `deliverable_id` (nullable; set for a scheduled `publish` item from the contract that covers its date), `period_start` (date, the contract period of the scheduled date), `scheduled_on` (date in the client's calendar, no clock time), `status` (`unscheduled`, `scheduled`, `in_progress`, `done`, `cancelled`), `notes`, `source_artifact_id` and `source_index` (the approved plan and item position that created it), `created_by`, timestamps. Checks: `scheduled` has a date, `unscheduled` has none. Unique (`source_artifact_id`, `source_index`, `stage`) so a plan creates its items once. Index (`client_id`, `scheduled_on`) |
| `work_item_dependencies` | `id`, `client_id`, `item_id`, `depends_on_id` (both `work_items`, same client), unique pair, `item_id <> depends_on_id`. The edge means `item_id` may not be dated before `depends_on_id` |

Counting rule: only `publish` items count against a contract (a reel is one shoot, one edit and one publish item but one delivered unit). A period allows `owed - carried_out` units (the ledger rollup); every non-cancelled `publish` item of that deliverable and period counts as one. No ledger rows are written by scheduling (the ledger is append-only and a reschedule must be reversible).

## p6 (migrations `2026_11_03_030000` to `034000`)

Additive. Client tables have `client_id` and forced RLS. `platform_apps` is agency-wide (no client data).

| Migration | Tables |
|---|---|
| `030000_create_integrations` | `platform_apps` (`app_key` pk: meta, tiktok, youtube, google_ads; `app_id`, `review_status`, `audit_passed`), `connected_accounts` (platform, `external_id`, `token_ciphertext`, `refresh_token_ciphertext`, `scopes`, `test_mode`, `status`), `oauth_states` (hashed state, single use) |
| `031000_create_publishing` | `policies` (agency or client rows; standing policies carry a ceiling), `external_approvals` (publish, ad_change and report decisions; decided once), `publications` (unique `artifact_id`+`platform`; `idempotency_key`, `approval_id` or `policy_id`, `would_send`) |
| `032000_create_metrics` | `publication_metrics` (unique publication+window+metric group; `source` live or recorded_fixture), `metric_baselines`, `metric_anomalies` |
| `033000_create_ads` | `ad_accounts`, `ad_campaigns`, `ad_budgets` (authorized ceiling), `ad_changes` (proposed, `approval_id`, `applied_at`, `rollback`, `apply_plan`) |
| `060000_phase6_agent_links` | additive: nullable `run_id`, `step_id` on `publications` and `ad_changes`, set when an agent step proposed the row (owner writes leave them null) |
| `034000_create_reports` | `reports` (unique client+month; snapshot, narrative, confidence notes, pack path and hash) |

Deviation from the conceptual schema: publish, ad change and report decisions live in `external_approvals`, not `approvals`, because `approvals` rows belong to a workflow run step (`run_id`, `step_id` not null) and these actions have no run. The rule (an approval row or a standing policy with a ceiling) is unchanged.
## Phase 7 (migrations `2026_11_03_040000` to `044000`)

| Table | Client scoping | Notes |
|---|---|---|
| `intel_requests` | RLS on `client_id` (nullable) | Idempotency log of Phase 7 owner writes: `key_hash` unique, `request_hash`, stored `response`. Insert only |
| `occasion_verifications` | RLS with agency rows shared | One yearly task per occasion (`unique (occasion_id, due_year)`); `open` or `completed` with `completed_by` |
| `occasion_announcements` | RLS with agency rows shared | Append-only official announcement of the Gregorian date for a year, source https, `unique (occasion_id, year)` |
| `research_tasks` | none (sector level, no client data) | Human capture: `sector`, `due_at`, `iso_week`, `status` open, captured or closed, `capture` jsonb |
| `opportunities` | RLS on `client_id` | `kind` occasion, news, human_capture, trend; `evidence` jsonb with at least one entry (check), `scores`, `classification`, `total_score` 0 to 100, `status` new, accepted, dismissed, expired; `unique (client_id, dedupe_key)` |
| `radar_digests` | RLS on `client_id` | One per client and ISO week, insert only |
| `research_cache` | none (public pages only) | URL hash unique, `content_hash`, `content_ref`, original `fetched_at`, `expires_at` |
| `lesson_candidates` | RLS on `client_id` | `origin` rejections or model, `evidence` (at least one), `confidence` 0 to 1, `status` candidate, accepted, rejected with decision check, `lesson_id` on accept |
| `eval_cases` | RLS on `client_id` | Snapshot of a decided approval's step output; `held_out`; unique per source step; insert only |
| `eval_runs` | none (aggregates) | Per role and prompt version; `executor` fake or agent; `idempotency_key` unique |
| `eval_results` | RLS on `client_id` | Per case: `schema_valid`, `checks`, deterministic and judgment scores, total; insert only |
| `cost_reconciliations` | none (agency level) | Per provider and week; `status` reconciled, drift, not_configured, failed; reported amount only when read |

## Phase 4 production and client approvals (p4.producer, p4.dashboards, p4.client_approvals)

Migrations `2026_11_03_020000_production_capacity`, `2026_11_03_021000_production_dashboards`, `2026_11_03_022000_client_approvals`. All additive; every client table has `client_id` and forced RLS. `production_assignments`, `assignment_messages`, `footage_assets` and `revision_requests` add one read clause to the standard policy: a row is also visible to the person it belongs to (`app.user_id`), so a videographer or editor, who has no client scope, sees only their own assignments, the messages and footage of those assignments (an editor also the footage of the shoot their edit follows) and their own revision requests. Writes by those people go through Laravel actions that first check ownership.

- `availability` (id, user_id, date, hours 0..24, note; unique user_id+date). Not client data, no RLS; written by owner, producer or the person.
- `production_assignments` (id, client_id, work_item_id, kind shoot|edit, assignee_user_id, source_assignment_id nullable (an edit follows a shoot), brief_artifact_id nullable, title, effort_hours (a shoot-day is 8 hours), scheduled_on, due_on, status assigned|accepted|date_proposed|blocked|in_progress|submitted|done|cancelled, proposed_on, blocker_note, shot_progress jsonb {shot_id: bool}, workspace jsonb (editor: outline, sequence, subtitles, music_direction), submitted_at, created_by). One live assignment per work item (partial unique index). The spec's `scheduled_at`/`due_at` are dates here because work items are dated, not timed.
- `assignment_messages` (id, client_id, assignment_id, author_user_id nullable, author_role, kind ask|answer|blocker|date_proposal|note, body, grounded_on jsonb (footage ids an answer used), created_at). Immutable.
- `footage_assets` (id, client_id, assignment_id, storage_key, original_name, mime, byte_length, sha256, status ingested|ingest_failed|ingest_unavailable, duration_ms, metadata jsonb (ffprobe), scene_tags jsonb ([{label, start_ms, end_ms, source: person|model}]), thumbnail_key, ingest_error, uploaded_by). Files live under `storage/app/orbit/footage/{client}/{sha256}`; unique (assignment_id, sha256) makes an upload idempotent. The spec's `asset_id` is not used: footage is video, `assets` holds images.
- `revision_requests` as in the spec plus `scene_ref`, `run_id`, `idempotency_key`; status open|routed|answered|closed.
- `blockers.reason_code` gains `capacity`.
- `review_packs` (id, client_id, title, status draft|sent|decided|withdrawn, built_by, sent_at) and `review_pack_items` (id, client_id, pack_id, artifact_id, artifact_version, status pending|approved|rejected|revise_requested, reason_code, note, decided_by, decided_at; a decided item never changes, trigger). A rejected or revised item also writes a `suspected` `lessons` row (kind `avoid`) as a candidate for the owner.

## p8.security additions

- `template_tasks.status` gains `awaiting_owner` (column widened to 20); new columns `origin` (`owner`|`agent`, default `owner`), `run_id` (uuid, the run of the agent step that asked) and `screenshot_allowed` (boolean, default true for existing rows, false for agent-created tasks until the owner confirms with `send_screenshot`).
- `ad_changes.status` gains `applying`, set under the row lock before the platform call so a second apply sees it and sends nothing.
- Provenance tables `research_sources`, `generated_images`, `events`, `eval_results`, `originality_checks`, `cost_ledger` and `qa_reviews` have update and delete policies that admit the owner scope only: a client scope can insert and select, never rewrite or remove.

### Tables outside row-level security

Not client data: `availability`, `cache`, `cache_locks`, `failed_jobs`, `job_batches`, `jobs`, `migrations`, `password_reset_tokens`, `platform_apps`, `role_prompt_versions`, `roles`, `schedule_runs`, `sessions`, `system_flags`, `users`, `workflow_definitions`, `cost_reconciliations`. Documented exceptions, each with a reason:

- `eval_runs`: no `client_id`; `report` holds aggregates over held-out cases (means, counts per label), never case input or output. Results with a client are in `eval_results`, which has RLS.
- `research_tasks`: sector-level radar capture tasks, no client. Evidence screenshots are public pages.
- `step_dependencies`: edges between step ids of one run; it carries no data of its own and is reached only through `run_steps`, which has RLS.
- `research_cache`: public pages only (https, allowlisted domain, no query), shared across clients by design; written only from a running step's own recorded fetch.
- `session_transcripts`: no access for the runtime role.

`tests/Feature/Security/RlsAllowlistTest.php` fails for any table with a `client_id` column that lacks forced RLS and a read policy, and for any table outside RLS that is not in this list.

## workflow_continuations (2026-11-04)

Durable internal production outbox: UUID id, client_id (RLS), source approval_id
and run_id, target definition_key, item_key, JSON trigger, unique idempotency_key,
nullable target_run_id, status pending/started, attempts, last_error (bounded code),
last_attempt_at and timestamps. Unique approval/item/definition. Rows are created
in the approval transaction and claimed with row locks; starting a target run and
marking started share one transaction. No existing table is destructively changed.
Standing policy is versioned in system_flags.director_autonomy with enabled and
effective_from; approvals reuse existing decision_result for honest actor metadata.
