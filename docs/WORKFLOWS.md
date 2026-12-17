# Workflows

Workflow definitions are versioned JSON in `database/workflows/*.json`, loaded into `workflow_definitions`. Each step has `key`, `role`, `input_from[]`, `output_schema`, `limits`, `gate` (none | review | approval:<kind>), `parallel_group`, `retry`.

Definition file format (p1.workflow_engine_v0, validated by `WorkflowDefinition::fromArray` when loaded):

```
{ "key": "occasion_brief", "version": 1, "name": "...", "budget_usd": "8.00", "requires_client": true,
  "steps": [ { "key": "discover", "role": "researcher", "model": "claude-sonnet-5-5", "effort": "medium",
               "input_from": [], "scopes": ["context:read", "..."], "brief": "what the step must produce",
               "output_schema": { JSON Schema of the envelope's `output` only },
               "limits": { "max_turns": 30, "max_budget_usd": "4.00", "image_budget_usd": "0.00", "deadline_s": 900 },
               "gate": "none", "parallel_group": null, "revision_rounds": 2, "retry": { "max_attempts": 3 } } ] }
```

Rules: keys are snake case; `role` must be in the capability matrix; `input_from` names earlier steps only (no cycles); amounts are decimal strings; the sum of all step ceilings (`max_budget_usd` + `image_budget_usd`) must fit `budget_usd`; `deadline_s` is at most the capability token TTL; `gate` is `none`, `review` or `approval:<kind>` with a kind from docs/PROTOCOLS.md section 7 plus `brief`; `output_schema` must compile as JSON Schema 2020-12 and may not use a keyword that draft-07 reads differently (`prefixItems`, `$defs`, `definitions`, `dependentRequired`, `dependentSchemas`, `dependencies`, `unevaluatedProperties`, `unevaluatedItems`, `minContains`, `maxContains`, `additionalItems`, `contentSchema`, `$anchor`, `$dynamicRef`, `$dynamicAnchor`, `$recursiveRef`, `$recursiveAnchor`, `$vocabulary`, or `items` as a list), because the Agent SDK validates `outputFormat` with draft-07 after the agent service drops `$schema` (p1.roles_v0; `StructuredOutputSchema::assertDraft07Compatible`). A definition version never changes once loaded; edit by adding a version. `retry.max_attempts` is capped by recovery's 3 attempts. `scopes` is optional: a non-empty list of distinct capability scopes, each in the role's row of docs/TOOL-PERMISSIONS.md, including `context:read`; the step's token gets the intersection with the role's row; without it the token gets the role's full row. A definition whose key starts with `ask_` must declare `scopes` on every step, read scopes only (`context:read`, `graph:read`, `knowledge:read`, `artifact:read`, `web:read`, `ads:read`); `orbit:workflows:load` deactivates any loaded ask version that breaks this. `parallel_group` is recorded; steps with no unfinished inputs start together anyway, subject to the concurrency cap.

## Shared gates

- `review`: a Reviewer step runs deterministic checks then the LLM review; verdict `pass` continues, `revise` loops back at most twice, then `blocked`.
- `approval:<kind>`: run pauses in `awaiting_approval`; an approval row continues or ends the branch (p1.approval): `approve` lets dependents queue or completes the run (`outcome: approved`), `reject` cancels the open steps and completes the run (`outcome: rejected`), `revise` queues a new attempt of the gated step with the owner's note in its context pack. Revision limit (rule 9): the gated output gets two rounds of model work, the original and one revision; a second `revise` creates the attempt blocked with reason `human`. Cancelling the run withdraws its pending approvals.
- Budget check before every step: the step's ceiling is its `maxBudgetUsd` plus its image budget, and it must fit the run budget and the client's monthly budget after counting the ledger and the unspent reservations of running steps (`EnforceStepBudget`, p0.cost_ledger). Cancellation at any step aborts the session and marks remaining steps cancelled.

## W1 `client_onboarding`

intake(account_lead) → facts_proposed(account_lead, fact_extractor subagents) → approval:facts → brand_kit_draft(account_lead) → approval:brand_kit → templates_build(template_studio) → human merge → done. Budget 12 USD.

As built (p2.onboarding, `database/workflows/client_onboarding.json`, version 1; `requires_client`; budget 12 USD, 6.00 USD of step ceilings): `intake` (account_lead, 1.00 USD, 8 turns; scopes `context:read`, `knowledge:read`, `artifact:read`; inventories the client's documents and the owner's addresses, fetches and proposes nothing), `facts_proposed` (3.00 USD, 20 turns; adds `web:read` and `knowledge:propose`; reads documents with `document_read`, delegates long ones to `fact_extractor`, fetches the owner's URLs with `web_fetch`, proposes every fact as `suspected` with a document or fetched-source reference; gate `approval:facts`), `brand_kit_draft` (2.00 USD, 12 turns; `knowledge:propose`, no web; proposes one `draft` brand kit from approved facts and documents; gate `approval:brand_kit`). `templates_build` and the human merge arrive with the template phases, so the run completes with `outcome: approved` after the second gate. The run trigger is `{kind: "onboarding", urls, document_ids, note}`; the URLs' hosts are allowed for this run's fetches only. Gates are code, not prompts: `approval:facts` cannot be approved while a fact the run proposed is still `suspected`, `approval:brand_kit` needs the proposed kit approved; reject or revise is never blocked. The owner decides proposals in bulk (`POST /clients/{id}/facts/decisions`) and rejects with a reason. Started from the Client detail Knowledge tab or by the Director's `run_create`. Output schemas use only the draft-07 keywords listed for W2.

## W2 `occasion_brief` (Phase 1 vertical slice)

discover(researcher, up to 2 source_reader subagents at a time, registry plus allowlisted fetches; web search is in test mode) → assess(strategist) → approval:brief → done, artifact `strategy` approved. The Director starts it with `run_create` (ADR 0013). Budget 8 USD. Handoff discover → assess is the Phase 1 demonstration handoff (it carries the research memo's artifact id). Definition: `database/workflows/occasion_brief.json`, **version 2** (p1.roles_v0; version 1 stays loaded for runs that used it): discover 4.00 USD and 30 turns, assess 3.00 USD and 16 turns, 7.00 USD of ceilings within the 8 USD run budget. A lost discover attempt keeps its 4.00 USD reservation (unknown spend): its retry fits, and assess fits after the retry only if the retry spent at most 1.00 USD; otherwise assess is blocked for budget until the lost attempt's costs arrive (a late completion releases its reservation) or the owner decides (docs/LIMITATIONS.md, releasing reservations).

Version 2 (p1.roles_v0):
- **Scopes**, narrowed to the phase plan's tools: discover `context:read`, `knowledge:read`, `web:read`, `artifact:write`; assess `context:read`, `knowledge:read`, `artifact:read`, `artifact:write`, `approval:request`.
- **discover output**: `window {from, to}`; `occasions[]` (at most 30) of `{name, occasion_id|null, date, tier, status: approved|learned|suspected, requires_announcement, relevance, sources[1..10] of {url, fetched_at, source_id|null}}`; `memo_artifact_id|null` (the `research_memo` it wrote); `coverage {registry: used|empty|denied, web_search: used|not_configured|denied|not_used, web_fetch: used|denied|not_used}`. Every key is required, so the output always says what was available.
- **assess output**: `recommendations[]` (0 to 10: recommending nothing is allowed rather than inventing content) of `{occasion, occasion_id|null, date, angle, rationale, formats[1..5], lead_time_days 0..120, risks[], source_ids[]}`; `not_recommended[]` of `{occasion, reason}`; `strategy_artifact_id|null`.
- **Artifacts**: the Strategist writes a `strategy` artifact and submits it with `approval_request`; when assess completes it becomes `pending_approval` under the brief approval, and the decision sets it `approved` or `rejected` (docs/PROTOCOLS.md section 7).
- **Keywords**: the schemas use only `type`, `enum`, `properties`, `required`, `additionalProperties: false`, `items` (one schema), `minItems`, `maxItems`, `minLength`, `maxLength`, `minimum`, `maximum` and `pattern` (dates and times as patterns), which JSON Schema draft-07 and 2020-12 read the same way; no `format`, because a draft-07 validator in strict mode may refuse an unknown format.

## W3 `monthly_plan`

research_refresh(researcher) ∥ audience(researcher) → plan(strategist, capacity and contract checks in code) → review → approval:plan → work_items created by code. Budget 15 USD.

## W4 `concepts`

brief(strategist) → concepts(creative_director, 3 concept_writer in parallel, originality_checker) → review → approval:concept → done. Budget 10 USD.

## W5 `script_package`

script(writer) → localize(localizer, 3 language_variant in parallel) → review → approval:script → production_brief(producer) → assignments created. Budget 10 USD.

## W6 `graphic`

design_spec(designer) → imagery(designer, image budget) → compose(render) → qa_checks(code) → review(reviewer) → revise loop ≤2 → approval:graphic → client approval when portal enabled → export set. Budget 4 USD plus image budget 1.50 USD.

## W7 `carousel`

As W6 with per-slide specs and a cover; parallel_group for slides.

## W6 and W7 as built (p3.designer)

`database/workflows/graphic.json` and `carousel.json`, version 1, `requires_client`, loadable under the draft-07 rules (output schemas use only `type`, `enum`, `properties`, `required`, `additionalProperties: false`, `items`, `minItems`/`maxItems`, `minLength`/`maxLength`, `minimum`/`maximum`, `pattern`). The engine's only gate is a step's `approval:<kind>`, so the review is a read-only Reviewer step before a final Designer step that carries `approval:graphic` and `revision_rounds: 2` (original plus one revision, then the next attempt is blocked for a human, rule 9). `qa_checks(code)` arrived with p3.qa as version 2 (version 1 stays loaded). It is not a step: it is Laravel code run by `CompleteStep` before the `approval:graphic` approval opens (`GraphicQaGate`), on every design spec the graphic names. A failed check sends the work back to the Designer with readable findings and uses one of the two revision rounds (the original and one revision); the third attempt is blocked for a person (reason `human`); a check that could not run blocks the step (reason `policy`) without using a round. The Reviewer step (version 2) holds `qa:run` and `template:request`: it calls `qa_check`, looks at the pixels with `qa_view`, stores its findings with `qa_review_record` and may request a template repair. Budgets: W6 5.80 USD (review step 1.00), W7 7.00 USD.

| Definition | Steps | Gate | Budget |
|---|---|---|---|
| `graphic` v1 (W6) | `design_spec`(designer, `variant_composer` previews, 0.90 USD) -> `imagery`(designer, 0.80 USD plus image budget 1.50 USD, the only step with `image:generate`) -> `compose`(designer, `render_compose`, 0.80 USD) -> `review`(reviewer, read-only, 0.70 USD) -> `finalize`(designer, 0.80 USD) | `approval:graphic` on `finalize` | 4.00 USD of steps plus 1.50 USD image = 5.50 USD; run image cap 3.00 USD |
| `carousel` v1 (W7) | `plan`(designer, no artifact) -> `imagery`(designer, image budget 1.50 USD) -> parallel group `slides`: `cover`, `slide_1`, `slide_2`, `slide_3` (designer, each writes its design spec and composes it, 0.60 USD) -> `review`(reviewer) -> `finalize`(designer) | `approval:graphic` on `finalize` | 5.00 USD of steps plus 1.50 USD image = 6.50 USD of 7.00 USD |

The finalize step writes a `graphic` (or `carousel`) artifact naming the composed design specs (refused if any has no successful composition), submits it with `approval_request`, and the owner's approval makes it `approved`; export sets are then made from it (`POST /api/v1/export-sets`). The "client approval when portal enabled" step does not exist (there is no client portal). A carousel has a cover and three slides in v1. The Director starts both with `run_create` (`graphic`, `carousel`; the note says which approved script package or copy to place).

## W8 `template_task`

task(template_studio via Codex) → fixture render → human merge → template_version. Budget 3 USD.

## W9 `publish`

schedule(producer) → gate policy or approval:publish → adapter call with idempotency → metrics capture job at +7 days. No LLM in the adapter.

## W10 `weekly_radar`

per sector: scan(researcher) → opportunities scored by code plus one Haiku classification per opportunity per client → Director digest. Idempotent per ISO week. Budget 4 USD per sector per week.

## W11 `ads_review`

read(ads_analyst, campaign_reader subagents) → anomalies by code → recommendations(ads_analyst) → ad_changes proposed → approval:ad_change → apply with rollback record. Budget 6 USD.

## W12 `monthly_report`

metrics snapshot by code → narrative(ads_analyst) → review → approval:report → client pack. Budget 4 USD.

## W13 `lessons`

after metrics: candidates(ads_analyst or strategist) → owner accepts → lessons rows. Budget 2 USD.

## Ask definitions `ask_{role}` (p1.agent_panel)

"Ask this role" in the agent panel (`POST /api/v1/roles/{key}/ask`) starts a one-step run through `StartWorkflowRun`. One file per Claude role in `database/workflows/ask/ask_{role}.json` (account_lead, researcher, strategist, creative_director, writer, localizer, designer, reviewer, producer, ads_analyst), version 2 (version 1, without `scopes`, was only ever loaded into a development database), loaded with the root definitions by `orbit:workflows:load` and the seeder (`LoadWorkflowDefinitions::handleAll`). Each: `requires_client` true, `budget_usd` 0.50, one step `answer` of that role with its default model and effort, no inputs, read-only `scopes` (docs/TOOL-PERMISSIONS.md, "Ask this role" scopes), `limits` max_turns 3, max_budget_usd 0.50, image 0, deadline 300 s, gate `none`, retry 1 attempt, output `{answer (1–8,000 chars), sources (≤20 of {kind: fact|source|artifact|event|step|url, ref, fetched_at?}), confidence}`. The run trigger `{kind: "ask", by, role, question}` puts the owner's question in the context pack's `untrusted` section. No special path in the dispatcher: pause, budget gate, concurrency cap and test mode apply as to any step. No definition for `director` or `template_studio`.

## W9, W11, W12 as built (p6.gaps)

`database/workflows/publish.json`, `ads_review.json`, `monthly_report.json`, version 1, `requires_client`, loadable under the draft-07 rules. Prompts: `producer@1` and `ads_analyst@1` (`database/roles/prompts/`). The engine's only gate is a step's `approval:<kind>`; the gates of external actions live in Laravel code (`external_approvals`, standing policy ceilings) and are enforced by the agent endpoints, never by a prompt.

| Definition | Steps | Gate | Budget |
|---|---|---|---|
| `publish` v1 (W9) | `schedule`(producer, haiku, `publish:schedule`) | none in the engine: `publish_schedule` returns `scheduled` (standing policy with room) or `requires_approval` (the owner decides on the Publishing queue). The metrics capture at +7 days is `orbit:metrics:ingest`, not an LLM step. | 1.00 USD |
| `ads_review` v1 (W11) | `read`(ads_analyst, `ads:read`) -> `recommend`(ads_analyst opus, writes one `report` artifact) -> `propose`(ads_analyst, `ads:propose`, `approval:request`) | `approval:ad_change` on `propose` (revision rounds 2): approves the run's change set. Each proposed change also opens its own `ad_change` approval, and applying it (owner only) re-checks approval, policy and ceiling and keeps a rollback record. | 6.00 USD (1.50 + 2.50 + 2.00) |
| `monthly_report` v1 (W12) | `snapshot`(ads_analyst, `report_read`) -> `narrative`(ads_analyst) -> `review`(reviewer, read-only) -> `finalize`(ads_analyst) | `approval:report` on `finalize` (revision rounds 2): approves the narrative artifact. The client pack still needs the report's own approval on the Reports page and is written to disk only; nothing is sent to the client. | 4.00 USD (1.00 + 1.50 + 0.60 + 0.90) |

Anomalies in W11 and the snapshot in W12 are computed by code (`AdAnomalies`, `BuildMonthlyReport`); the agent explains them and adds no figures. Sample (`recorded_fixture`) data and test-mode publications must be labelled as such in every output.

## Parallelism rules

Steps in the same `parallel_group` start together subject to the global concurrency cap (3 sessions by default locally): the dispatcher starts the siblings in the same tick, as many as the cap allows. Group members must have identical `input_from` (so they become ready together), may not depend on each other, and a step with an approval gate can have no siblings. Dependents list every member in `input_from` and so wait for the whole group. `revision_rounds` (optional, 1 to 5, default 2, meaningful with an `approval:<kind>` gate) is the number of rounds of model work for a gated output; the round after the limit is created blocked with reason `human` (rule 9). Consultations (`consult_ask`) are not part of a definition: they start a bounded child step from the `ask_<role>` definition (docs/PROTOCOLS.md section 6). When a client's monthly budget cannot fit a step, the step is blocked with reason `budget` and an owner-visible blocker, which the Director's `alert_list` returns. Subagent fan-out counts against the role's own cap, not the global one, but the agent service enforces `CLAUDE_CODE_MAX_CONCURRENT_SUBAGENTS` per worker.

## W3, W4, W5 as built (p2.creative_roles)

The engine's only gate is a step's `approval:<kind>` (a step's artifacts are the subject, and a revise reruns that step). `gate: review` is not an engine feature, so each workflow runs the Reviewer as a plain read-only step before a final producing step that carries the approval gate and the revision rounds. The Reviewer verdict (`pass`, `revise`, `block`) and findings are inputs to that final step, which applies the findings that are right as the next artifact version (`parent_id`), re-runs the originality check where it applies and submits the version with `approval_request`. A `block` verdict means it submits nothing and explains; a person decides. The owner's `revise` gives two rounds of model work (`revision_rounds: 2`), then the next attempt is blocked for a human (rule 9). Output schemas use only the draft-07 keywords of W2.

| Definition | Steps | Gate | Budget |
|---|---|---|---|
| `monthly_plan` v1 (W3) | `research_refresh`(researcher) ∥ `audience`(researcher) (`parallel_group` research) → `plan`(strategist, `strategy` artifact `type: monthly_plan`) → `review`(reviewer) → `finalize`(strategist) | `approval:plan` on `finalize` | 12.50 of 15.00 USD |
| `concepts` v1 (W4) | `brief`(strategist) → `concepts`(creative_director: 3 `concept_writer`, `originality_checker`) → `review`(reviewer: 3 checkers) → `finalize`(creative_director) | `approval:concept` on `finalize` | 9.00 of 10.00 USD |
| `script_package` v1 (W5) | `script`(writer) → `localize`(localizer: 3 `language_variant`) → `review`(reviewer) → `finalize`(localizer) | `approval:script` on `finalize` | 8.50 of 10.00 USD |

Not built (later steps, labelled not available): W3's capacity and contract checks in code and the creation of work items (the plan's `checks` can only say `not_available`), W5's `production_brief` and assignments (the producer has no production tools until p4), and a Reviewer loop-back without the owner. Definitions: `database/workflows/{monthly_plan,concepts,script_package}.json`. The Director starts them with `run_create` (note says which approved strategy or concept to use).

Concept artifact content: `{concepts: [{id c1..c3, title, big_idea, hook, rationale, formats, channels, risks}], recommended, notes}`; script package content: `{script_ref, base_locale, format, duration_s, storyboard: [frames], variants: [{locale, voiceover, on_screen_text, caption, call_to_action, notes}]}`. One approval covers the concept set (the owner approves, rejects or revises it); choosing a single concept for production is the owner's note until a per-concept pick exists.

## W3 `monthly_plan` version 2 (p4.calendar)

Version 2 (`database/workflows/monthly_plan.json` replaces the version 1 file; version 1 stays loaded in the database) tells the Strategist that the contract and capacity checks are run by code: the model writes `pending_code_check` in both fields. When the `plan` or `finalize` step completes, `PlanChecks` replaces `checks` in the stored output with `{contract: {status: checked, items: [{index, status: fits|refused|unchecked, reason}]}, capacity: {status: checked|not_available, weeks, assumptions}}` from the client's active contract and the ledger rollups. Capacity is filled from the capacity model (per-week shoot and edit hours of the plan's filmed items against free availability; assumptions stated in the output; `not_available` only when no videographer or editor exists, see API-CONTRACTS "Phase 4 plan capacity"). The approved plan creates work items (see API-CONTRACTS "Phase 4 calendar").

## W3 `monthly_plan` version 3

The first real monthly plan run exposed two gaps. The Strategist never saw the contract, so it named formats the contract does not list ("single graphic", "carousel", "talking-head reel"), the contract check refused them, and the finalized plan swapped everything to reels; and the model wrote the plan without `type: monthly_plan`, so approving it created no work items.

Version 3 changes only the `plan` and `finalize` briefs: every item's `format` must be one of the deliverable kinds in the context pack's `contract` section, within each period's `available` count, and the plan aims to deliver the package in the window with all client languages unless an item says why not. In code (all versions): the context pack has a `contract` section (`notice`, `window` from the run trigger or the next 31 days, at most 93 days, and per active contract its `deliverables` and, per period overlapping the window, `kinds: [{kind, limit, scheduled, available}]`, from `ContractLimits::terms`), and `CreateWorkItemsFromPlan` treats a strategy artifact as a monthly plan when its run is `monthly_plan` and it was written by the `plan` or `finalize` step, as well as when it says `type: monthly_plan`.

## W10 and W13 as built (Phase 7)

| Definition | Steps | Gate | Budget |
|---|---|---|---|
| `weekly_radar` v1 (W10) | `scan`(researcher, sonnet, `web:read`, signals each with fetched sources) → `classify`(researcher, haiku, one fit entry per signal) | none | 1.30 USD per client run |
| `lessons` v1 (W13) | `candidates`(strategist: up to 5 candidates with evidence refs and confidence) | none (the owner decides candidates in the UI) | 2.00 USD |

W10 deviates from "per sector": one run per active client, key `radar:{client}:{iso-week}`, because fetches are recorded per client (see DECISIONS). `StartWeeklyRadar` reserves each run's budget against `orbit.radar.sector_cap_usd` (4.00) per sector. Scoring, ingestion and the digest are code (`IngestRadar`), not model steps. W13 runs only on demand (no metrics trigger exists until Phase 8); `IngestLessonRuns` verifies each evidence ref against the client's own approvals and steps.

## Director autonomy (standing policy `internal-creative-v1`)

Internal creative reviews may be approved by standing policy internal-creative-v1
after the agency owner activates the policy (recorded with an activation timestamp). Reviewer pass, no native review/open questions,
matching artifacts and deterministic checks are mandatory. Human-sensitive gates
remain human. Approved plan items continue via durable workflow_continuations:
plan → concepts → script package → graphic/carousel or human production brief.
Only known formats route automatically, with exact source references and bounded
fan-out. Existing approvals are not replayed. Pauses and budgets still stop work.

Optional imagery v2 repair: a disabled image provider is an unavailable result,
not a reason to prevent the real Designer session from taking the existing
not_configured branch. Such sessions receive zero image budget and cannot call
a paid provider. Copy/layout can proceed using valid existing assets or no image;
required missing assets still fail rendering/QA. Targeted operator recovery only
requeues never-started imagery blocked by that exact admission error.
