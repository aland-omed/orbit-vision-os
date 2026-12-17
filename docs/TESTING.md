# Testing

## Layers

| Layer | Tooling | Scope | Runs on |
|---|---|---|---|
| PHP unit | Pest | Domain rules, state machine, policy engine, context pack builder, schedulers | every change |
| PHP feature | Pest with database | API endpoints, RLS, approvals, budgets, idempotency | every change |
| TS unit | Vitest | Tool handlers with a fake Laravel, event normalizer, policy gate hook, Codex spec mapping, image tool budget | every change |
| Contract | Vitest plus Pest sharing JSON fixtures in `contracts/fixtures/` | Every boundary payload validates on both sides | every change |
| Integration, live providers | Pest and Vitest tagged `@live` | One real Agent SDK session, one subagent, one Codex thread, one image generation, one render | phase gates, with an explicit budget cap of 2 USD per run |
| E2E | Playwright against the running app | Vertical slice flows, office events, approvals, recovery | phase gates |
| Security | Pest | Cross-client access attempts, token scope abuse, prompt-injection fixtures, destructive command guards | phase gates |
| Performance | k6 or Artillery plus browser profiling | Office at 60 fps with 11 roles and 50 events per minute; API p95 under 200 ms locally | Phase 5 and 8 |

## Fakes

- `FakeAgentService` (`tests/Support/FakeAgentService.php`, bound with `fakeAgent()`): implements the `AgentService` port, records start and interrupt calls with their idempotency keys, answers the same session for the same key, and can be unreachable, in test mode or refusing. Used by the workflow engine tests (`tests/Feature/Workflows`); never used in `@live`. Completions are posted to the real endpoint with the service token.
- `FakeImageProvider`, `FakeRenderService`, `FakePlatformAdapter` with recorded responses.
- Test mode flags in `connected_accounts.test_mode` make adapters write to a `publications` row with `status: test_mode` and never call a platform.

## Evidence rules

- A change that claims a behavior includes the test that proves it; pull requests paste the test output summary.
- UI changes include a screenshot (Playwright or manual) in the pull request.
- Live-provider results include the cost ledger rows they produced.
- No test may assert on model prose. Live tests assert on structured output schema validity, event sequences, rows written, and cost ledger entries.

## Live-provider proofs, required once per phase that touches them

1. Agent SDK executes: a `@live` test starts a `researcher` step with two `source_reader` subagents against the local allowlist; asserts `step.started`, two `subagent.started`, two `subagent.completed`, `step.completed` events, a valid structured output, a cost ledger row.
2. Subagent isolation: the subagent's tool call outside the token's client is denied and recorded.
3. Codex: a `@live` test asks Codex to repair a deliberately broken template fixture; asserts a schema-valid result, a changed file, and a passing fixture render.
4. Images: a `@live` test generates one image and one edit with a reference; asserts assets exist with dimensions and a cost row.
5. Render: a fixture with ckb, ar and en renders; the accessibility text equals the input strings; a pixel comparison against a golden image stays under tolerance.
6. Recovery: start a step, kill the agent service process, restart, assert the step is re-queued and completes, and the Director session resumes with the same session id.
7. Approval enforcement: `publish_schedule` without an approval returns `requires_approval` and no adapter is called.

## Render goldens (p0.render_proof)

`services/render/fixtures/golden/*.png` were produced on macOS (Apple Silicon) with the pinned Chromium headless shell and the committed fonts. Re-renders are pixel-identical; the test tolerance is 0.01% of pixels differing by more than 24 per channel, and a sensitivity test proves that swapping Kurdish letters for Arabic look-alikes exceeds it. Goldens are macOS-specific; a Linux CI needs its own set. Refresh only with `npx tsx scripts/render-proof.ts <dir> --update-golden` from a fully passing run after looking at the PNGs.

## Shared local database exclusion

PHPUnit bootstrap holds a nonblocking OS file lock for the entire suite, before
Laravel or RefreshDatabase starts. Competing runs fail with an actionable message;
second connections within the admitted suite remain available for concurrency tests.
The lock is shared across all checkouts on the same machine. Parallel Pest processes using
the same orbit_testing database are intentionally refused, not silently isolated less.
Only disposable orbit_testing may be rebuilt by the test harness. Never run its
RefreshDatabase harness against the application database.

Cost totals by_provider/by_client are JSON object maps; tests must compare exact
keys and six-decimal string amounts without relying on database group order.
Sort mapping keys before strict array comparison.

The growing full Pest process has a test-only 512 MB memory allowance in
phpunit.xml. PHP's 128 MB CLI default exhausted late in the suite's deliberately
large malformed-payload regression after adding workflow fixtures. This does not
change production web/worker memory limits or any AI execution budget.

Codex worker concurrency fixtures wait for the fake runner to enter before
releasing its blocked turn. A fixed 20 ms sleep could call a no-op release before
asynchronous repository validation reached the fake, causing a false timeout.
Use the explicit start barrier; retain the real duplicate/concurrency assertions.
