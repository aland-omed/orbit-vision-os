
# ADR 0003: Codex as Template Studio, Images API as generator

Status: accepted
Date: 2026-11-02

## Context

Graphics need render templates that are built and repaired over time, plus imagery. Text, logos and layout must be correct in Kurdish Sorani, Arabic and English. An agency using it may have no illustrator.

## Decision

- **Template Studio is Codex.** It runs through `@openai/codex-sdk`, in a separate worker entry point of the agent service process family. Every thread uses:
  - API-key auth (`CODEX_API_KEY`) in `api` mode; in `subscription_only` mode the operator's signed-in Codex CLI (ADR 0015);
  - `sandboxMode: "workspace-write"` inside `services/templates-repo` only;
  - `approvalPolicy: "never"` and `networkAccessEnabled: false`;
  - `outputSchema` on every turn (docs/PRINCIPLES.md section 8).
- **Template work is Laravel's to create and a human's to merge.** Laravel creates Codex tasks as `template_tasks` rows. Results become `template_versions` pending human merge.
- **Codex sees only design inputs.** It never sees client facts beyond the brand kit and the design spec.
- **Imagery comes from the OpenAI Images API** in `api` mode (subscription mode uses the assisted brief/export/import path, ADR 0014). Calls go through the typed `image.generate` and `image.edit` tools in the agent service. `gpt-image-2.5-sunburst` is the default and `gpt-image-2.5-flare` is for drafts.
- **The render service composes text, logos and layout** (ADR 0007), never the image model.
- **Every generation records** its model, prompt reference, reference assets, size, quality, cost and moderation result (docs/PRINCIPLES.md section 9).

## Alternatives considered

- **Codex app-server.** Rejected: it is experimental, and its auth is not permitted for hosted services.
- **Codex `$imagegen` as the image generator.** Not used: it is documented for interactive surfaces only and unverified under `exec` or the SDK (docs/LIMITATIONS.md).
- **Letting the image model draw text, logos or layout.** Excluded by the docs/PRINCIPLES.md section 5.

## Consequences

- **Reproducible starting point.** `services/templates-repo` is gitignored from the root. `make templates-repo` creates it from the tracked seed `services/templates-seed/`; after that, its history belongs to template tasks and human merges (DECISIONS 2026-11-02, p0.render_proof).
- **The renderer treats Codex-written templates as untrusted** (DECISIONS 2026-11-02, p0.render_proof):
  - it reads them at a pinned commit;
  - it isolates the page;
  - it refuses any render whose slot text differs from the input.
- **Schema regex patterns are allowlisted.** `params.schema.json` may use only allowlisted regex patterns, which rules out catastrophic regexes (docs/LIMITATIONS.md).
- **No ask for Template Studio.** The API answers `ask_unavailable` with `codex_role` (DECISIONS 2026-11-02, p1.agent_panel).
- **Image costs go to the ledger.** Image ledger rows are keyed by the tool's idempotency key (DECISIONS 2026-11-02, p0.cost_ledger).
- **Not built yet:**
  - Per-image cost is still to be measured (docs/LIMITATIONS.md).
  - Updated 2026-11-03 (p0.codex_proof, p3.codex_studio): the Codex worker is built (`services/agent/src/codex/`, `npm run codex`, `@openai/codex-sdk` 0.166.0) with `template_tasks`, the human merge and the Template Studio page; the live proofs (`src/live/codex.live.test.ts`) have not yet been proven against a live provider, and token rates are not yet measured. The Images client and `POST /internal/v1/images/record` were built in p3.image_tool.

## Code references

- services/templates-seed/feed_post_v1/
- services/render/src/templates.ts
- app/Modules/Costs/Application/RecordImageCost.php
- contracts/fixtures/image_record.json
