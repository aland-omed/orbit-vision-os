# Principles

The rules Orbit Vision OS is built on. Code comments cite them as "docs/PRINCIPLES.md rule N"
(the product rules in section 1) or "section N". They are the bar every change is reviewed
against; read them before your first pull request.

## 1. Product rules

1. A visible agent in the office represents a real role, and its status reflects persisted events
   only. Never animate activity that did not happen. Never show an idle agent as working.
   Decorative atmosphere (idle gestures, environmental movement, the office cat) is allowed when it
   is visually distinct from work, never changes persisted or reducer state, and respects the motion
   control, reduced motion and hidden tabs.
2. Agent communication is recorded handoffs, consultations and reviews, never free chat between
   models and never invented dialogue. Model reasoning is never shown as activity.
3. Business rules, permissions, budgets, approvals and external actions are enforced in Laravel
   code. A prompt is never the enforcement point.
4. Publishing, advertising spend, client messages and contract changes require an approval row or
   an explicit standing policy with a ceiling.
5. Client data is isolated by `client_id` scopes, capability tokens and row-level checks. No agent
   tool can read another client's data.
6. Research claims carry sources with fetch timestamps. Facts have status approved, learned or
   suspected, and validity windows.
7. Expensive AI calls have budgets per step, per run, per client per month. Exceeding a budget
   blocks, never silently continues.
8. No fake integrations. A missing credential or platform approval puts the integration in a
   labeled test mode that never reports success.
9. Quality over volume. Two revision rounds, then a human.
10. Long-running work survives browser refresh, service restart and machine sleep.

## 2. Technology

- Laravel 13 on PHP 8.5, modular monolith under `app/Modules/*`. Horizon, Reverb, Scheduler. Pest.
- PostgreSQL 17 with pgvector and Redis 7 in Docker Compose.
- React 19 + TypeScript + Vite SPA under `frontend/`, consuming `/api/v1` and Reverb. Tailwind 4
  with the design tokens in `docs/UI-UX.md`. PixiJS v8 for the office.
- `services/agent`: Node 24 TypeScript, Claude Agent SDK sessions, in-process MCP tools, Codex SDK
  worker, OpenAI Images client, event normalizer, Postgres session store.
- `services/render`: Node 24 TypeScript, Playwright Chromium and Sharp.
- `services/templates-repo`: a separate git repository of render templates, created from
  `services/templates-seed`.
- Pinned versions are recorded in `docs/DECISIONS.md`. Major upgrades need an ADR.

## 3. Repository layout

```
app/Modules/<Module>/      Laravel modules: Domain, Application, Infrastructure, Http
database/                  migrations, roles and prompts, occasions registry, seeders
frontend/                  React SPA and the Living Office
services/agent/            agent runtime
services/render/           render service
services/templates-seed/   seed for the template repository
contracts/                 shared service-boundary fixtures (PHP and Zod read the same files)
docs/                      knowledge documents and ADRs
docker/compose.yml         Postgres and Redis
```

## 4. How changes are made

1. Read the documents for the area you touch (table in section 6). Extend working modules rather
   than rewriting them.
2. Change the contract document before changing a service boundary.
3. Run the tests for what you touched, then the module's full suite. Fix root causes.
4. For UI work, check the change in a browser in English, Kurdish Sorani and Arabic.
5. Update the documents your change affects and `CHANGELOG.md`.

## 5. Engineering standards

- PHP: strict types, `final` classes by default, value objects for identifiers and money, actions
  in `Application/`, Eloquent models in `Infrastructure/`, policies in `Http/`. Pint formatting.
  PHPStan level 8.
- TypeScript: `strict`, Zod schemas for every service boundary and tool input, no `any`. ESLint
  and Prettier. Vitest for unit tests.
- Service contracts are typed on both sides and described in `docs/API-CONTRACTS.md`.
- Every external action is idempotent with an idempotency key. Every queued job is safe to run
  twice.
- Every table that holds client data has `client_id`, a global scope, and a Postgres row-level
  security policy.
- Secrets are read from environment only, never logged, never passed into prompts or tool results.
- Logs are structured JSON with `run_id`, `step_id`, `client_id` where applicable.
- Migrations are additive. Destructive migrations need an ADR.
- Localization: English, Kurdish Sorani and Arabic strings, logical CSS properties, `dir` set per
  locale, Vazirmatn for Arabic-script text.
- Accessibility: keyboard navigation for every control, visible focus, `prefers-reduced-motion`
  honored, canvas content mirrored by a DOM list for screen readers.

## 6. Knowledge documents

| File | What it holds |
|---|---|
| `docs/ARCHITECTURE.md` | Services, channels, data flow, deployment |
| `docs/DECISIONS.md`, `docs/adr/` | Decision log with pinned versions |
| `docs/AGENTS.md` | Runtime roles, prompt structure, models, subagents, budgets |
| `docs/PROTOCOLS.md` | Event types, handoff and consultation envelopes, output schemas |
| `docs/TOOL-PERMISSIONS.md` | Tool matrix, capability token scopes, policy rules |
| `docs/SCHEMA.md` | Conceptual and physical schema |
| `docs/API-CONTRACTS.md` | Laravel API, internal API, agent service API, render API |
| `docs/UI-UX.md` | Design language, tokens, components, office art rules |
| `docs/WORKFLOWS.md` | Workflow definitions and gates |
| `docs/TESTING.md` | Test layers, fixtures |
| `docs/OPERATIONS.md` | Running, backups, recovery |
| `docs/LIMITATIONS.md` | Known limitations, test modes, pending platform approvals |
| `docs/ROADMAP.md` | Phases and future work |

## 7. Agent SDK usage

- Every role step is one `query()` with `tools: []`, `mcpServers: { orbit: inProcessServer }`, the
  role's `systemPrompt`, `model` and `effort`, the workflow step's `maxTurns` and `maxBudgetUsd`,
  the step's JSON-schema `outputFormat`, `hooks` for policy and events, `sessionStore` to Postgres,
  `settingSources: []`, and `CLAUDE_CODE_DISABLE_AUTO_MEMORY=1` in its environment.
- Subagents are declared in the `agents` option from the role definition with `tools`, `model`,
  `maxTurns`. Nesting depth is 1 except for the Researcher.
- The Director is a long-lived session per user using streaming input, resumed by stored session
  id, never forked.
- Use only documented SDK options. Anything undocumented is recorded in `docs/LIMITATIONS.md`
  with the proof it needs first.
- `total_cost_usd` and `modelUsage` are recorded in the cost ledger as estimates and labeled so.
- Execution mode is explicit (`ORBIT_EXECUTION_MODE`): `subscription_only` uses the operator's own
  local sign-in, `api` uses API keys and must be enabled with `ORBIT_BILLABLE_*_ENABLED`. There is
  never an automatic fallback from one to the other.

## 8. Codex usage

- Codex runs only in `services/templates-repo` with `sandboxMode: "workspace-write"`,
  `approvalPolicy: "never"`, `networkAccessEnabled: false`, and an `outputSchema` on every turn.
- Codex tasks are created by Laravel as `template_tasks` rows; results become `template_versions`
  pending a human merge. Codex never sees client facts beyond the brand kit and the design spec.

## 9. Image generation

- Imagery comes from the OpenAI Images API through the `image.generate` and `image.edit` tools.
  Text, logos and layout are composed by the render service, never by the image model.
- Every generation records model, prompt reference, reference assets, size, quality, cost and
  moderation result.

## 10. Definition of done

Tests pass, the affected documents are updated, no TODO placeholder is presented as a feature, and
no control is disabled without a visible "not available" state that explains why.
