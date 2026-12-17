# Contributing to Orbit Vision OS

Thanks for helping. Translations, templates, bug fixes, tests, documentation and new workflows are
all welcome.

## Before you start

- Read [`docs/PRINCIPLES.md`](docs/PRINCIPLES.md). Every change is reviewed against it, above all
  the product rules: no fake activity, enforcement in code, approvals before anything leaves the
  building, client isolation, budgets that block.
- For anything bigger than a small fix, open an issue first so we can agree on the approach.
- Set up the project with [`docs/GETTING-STARTED.md`](docs/GETTING-STARTED.md). You do not need an
  AI subscription or API key to work on most of the code: tests use fakes and fixtures.

## Making a change

1. Fork, then create a branch from `main` (`fix/…`, `feat/…`, `docs/…`).
2. Read the documents for the area you touch (the table in `docs/PRINCIPLES.md` section 6). If you
   change a service boundary, update `docs/API-CONTRACTS.md` and the shared fixtures in
   `contracts/` first.
3. Keep migrations additive. A destructive migration needs an ADR in `docs/adr/`.
4. Write tests with the change. A bug fix starts with a test that fails on the old code.
5. Run the checks:

   ```bash
   make test                       # Pest, PHPStan level 8, Pint, Vitest (agent, render)
   npm --prefix frontend run typecheck
   npm --prefix frontend test
   npm --prefix frontend run lint
   ```

6. For UI changes, check English, Kurdish Sorani and Arabic, keyboard navigation and reduced
   motion, and add a screenshot to the pull request.
7. Update the affected documents and add a line to `CHANGELOG.md` under "Unreleased".
8. Open a pull request using the template.

## Standards in short

- PHP: `declare(strict_types=1)`, `final` classes, actions in `Application/`, models in
  `Infrastructure/`. Pint and PHPStan level 8.
- TypeScript: `strict`, Zod at every boundary, no `any`. ESLint.
- Every external action is idempotent; every job is safe to run twice.
- Every table with client data has `client_id`, a global scope and a row-level security policy.
- Secrets come from the environment only and never reach logs, prompts or tool results.
- Strings go in all three locales; use logical CSS properties.

## Translations

UI strings live in `frontend/src/i18n/{en,ckb,ar}.ts` and `lang/{en,ckb,ar}/`. Corrections from
native speakers of Kurdish Sorani and Arabic are especially valuable.

## Tests that cost money

Live-provider proofs only run with `ORBIT_LIVE_TESTS=1` and your own credentials. Never commit
keys, `.env` files or generated evidence (`docs/evidence/` is ignored).

## Code of conduct and license

By taking part you agree to the [Code of Conduct](CODE_OF_CONDUCT.md). By contributing you agree
that your contributions are licensed under the [AGPL-3.0](LICENSE).
