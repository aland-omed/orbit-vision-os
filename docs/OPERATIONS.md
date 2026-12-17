# Operations runbook

For the person operating an Orbit Vision OS installation (macOS or Linux). Commands run from the repository root; prefer `make` targets over bare `php` or `node`, because the `Makefile` sets up the toolchain path. Setup is in `docs/GETTING-STARTED.md`; limitations and test modes are in `docs/LIMITATIONS.md`.

Never paste `.env` contents, API keys or the seed password into chat, tickets, prompts or logs. `make doctor` prints key names and yes/no answers only.

## 1. Start, stop, restart

| Task | Command | Notes |
|---|---|---|
| Start everything | `make dev` | Starts Postgres and Redis (Docker, waits for healthchecks), then every process in the selected Procfile (`Procfile.subscription` by default, see "AI execution modes" below) under overmind: web (8000), horizon, reverb (8080), scheduler, vite, agent (4100), render (4200), events, director, codex |
| Stop everything | `make stop` | `overmind quit` plus `docker compose stop`. Data volumes are kept |
| Restart everything | `make restart` | stop, then dev |
| Restart one process | `overmind restart agent` | names are the Procfile keys. Run from a second terminal |
| Data services only | `make up` / `make down` | |
| Health check | `make doctor` | see section 8 |

Stopping is always safe. Running steps are found again by recovery (section 7) and never silently continue.

## 2. Logs

- Live process output: `make logs` (`overmind connect`; `overmind connect agent`, detach with Ctrl-b d). Data services: `make logs-data`.
- Laravel: `storage/logs/laravel.log`, JSON lines with `run_id`, `step_id`, `client_id`. Horizon queues at `/horizon`.
- Agent and render services: JSON lines on stdout and in each service's `logs/` folder. Full agent transcripts live in the session store, not in logs.
- Business history is the events table and the office timeline, not the logs. When a step looks wrong, read its events first.

## 3. Backup and restore

Backup:

```
make backup                 # keeps the newest 7
BACKUP_KEEP=14 make backup
```

`scripts/backup.sh` writes `storage/app/private/backups/<UTC timestamp>/` (directory mode 700, files 600):

| File | Content |
|---|---|
| `db.dump` | `pg_dump -Fc` of database `orbit` through `docker exec` on `orbit-postgres-1` (`PG_CONTAINER` overrides) |
| `files.tar.gz` | `storage/app/orbit` and `storage/app/private`, excluding `storage/app/private/backups` itself |
| `MANIFEST.txt` | creation time, Postgres version, sha256 of both artifacts and of every file in the archive |

Retention deletes only timestamp-named folders directly inside `storage/app/private/backups`, beyond the newest `BACKUP_KEEP`. A failed backup removes its own partial folder and leaves older backups untouched. The backups are on the same disk as the data: also copy the newest folder to an external drive or another machine regularly (for example `rsync -a storage/app/private/backups/ <external-drive>/orbit-backups/`). The backup contains client data and the seed password file, so keep that copy private. The `.env` files are not backed up on purpose; keep them in your password manager.

Restore drill (non-destructive, run after any change to the backup scripts and at least monthly):

```
make backup && make restore-drill
```

`scripts/restore-drill.sh` takes the latest backup, creates a new database `orbit_restore_drill_<ts>`, runs `pg_restore` into it, extracts the files into a temp directory, and checks: artifact hashes against the manifest; row count and content fingerprint (md5 of all rows) of every table against the live database; row-level security present on the same number of tables; every file hash against the manifest. It never writes to `orbit` or the real storage and drops only the drill database it created (`DRILL_KEEP=1` keeps it for inspection). Tables that changed in the live database after the backup are reported as `DRIFT` and fail the drill; rerun right after `make backup`, or use `DRILL_ALLOW_DRIFT=1` when the app was writing.

Real restore after data loss (manual on purpose; there is no script that overwrites the live database):

1. `make stop`, then `make up`. Choose the backup folder `B` and run the drill against it first: `BACKUP_DIR=storage/app/private/backups/B make restore-drill`.
2. Keep the damaged database for forensics: `docker exec orbit-postgres-1 psql -U postgres -c 'alter database orbit rename to orbit_damaged_<date>'` (fails if sessions are connected; stop the processes first).
3. `docker exec orbit-postgres-1 psql -U postgres -c 'create database orbit'`, then `docker exec orbit-postgres-1 psql -U postgres -d orbit -c 'create extension vector'`.
4. `docker exec -i orbit-postgres-1 pg_restore -U postgres -d orbit --no-owner < storage/app/private/backups/B/db.dump`. Roles `orbit_app`, `orbit_migrator` and `orbit_sessions` already exist in the cluster; if the Docker volume was lost too, `make up` on a fresh volume creates them from `docker/postgres/init`.
5. Files: `tar -C storage/app -xzf storage/app/private/backups/B/files.tar.gz` (check `tar -tzf` first).
6. `make migrate`, `make doctor`, then `make dev`. Recovery re-queues steps that were running at backup time.

## 4. Updating dependencies

Pins live in the table in `docs/DECISIONS.md` (section "Pinned versions") and in the lockfiles. Majors need an ADR (`docs/adr/`) and a branch; minors and patches follow this procedure.

1. `make backup`. Work on a branch `deps/update-<date>`.
2. Look up candidates: `composer outdated --direct`, `npm --prefix frontend outdated`, `npm --prefix services/agent outdated`, `npm --prefix services/render outdated`. Compare each against the pinned row.
3. Update inside the pinned major: `composer update <package> --with-dependencies`, `npm --prefix <dir> update <package>`. Do not run a blanket `composer update` or `npm update`; Agent SDK, Codex SDK, PixiJS, Laravel and PostgreSQL stay put without an ADR.
4. Docker images (`pgvector/pgvector:pg17`, `redis:7`) change only through a minor tag; a PostgreSQL major needs a dump and restore (section 3) and an ADR.
5. Run `make test`, `make doctor`, `make render-proof`, then `npx playwright test` in `frontend/` if the frontend changed. Read failures; do not loosen tests.
6. Update the pin table row (version, today's date, the source command used) and add a `docs/DECISIONS.md` log row. Commit lockfiles with the table.
7. Live provider smoke tests after an SDK change are optional and capped (section 9).
8. Roll back with `git revert` of the update commit plus `composer install` and `npm ci` in each directory.

## 5. Rotating keys

The operator edits these files directly. Nothing in the product or an agent may read or write them.

- Root `.env`: `APP_KEY` (rotating it logs everyone out and invalidates encrypted values; avoid unless leaked), `DB_PASSWORD`, `DB_MIGRATOR_PASSWORD`, `ORBIT_SESSIONS_DB_PASSWORD`, `ORBIT_PG_SUPERUSER_PASSWORD`, `ORBIT_SERVICE_TOKEN`, `ORBIT_CAPABILITY_JWT_SECRET`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`.
- `services/agent/.env`: `ANTHROPIC_API_KEY`, `OPENAI_API_KEY`, `CODEX_API_KEY`, and a copy of `ORBIT_SERVICE_TOKEN`. `services/render/.env` holds a copy of `ORBIT_SERVICE_TOKEN` too.

Procedure: create the new key at the vendor, edit the `.env` file in an editor, delete the old key at the vendor, `make restart`, `make doctor`. Rules:

- `ORBIT_SERVICE_TOKEN` must be identical in all three files; doctor fails when it differs.
- `ORBIT_CAPABILITY_JWT_SECRET`: tokens issued before the change stop validating, which interrupts running steps; pause AI first (section 6) and rotate when nothing runs.
- Database passwords: also change the role in Postgres (`alter role orbit_app password '...'` through `docker exec ... psql -U postgres`), because the init scripts only run on a fresh volume.
- After removing a vendor key, the integration returns to labeled test mode; it never reports success.
- Never commit `.env` files. If a key reached a log, chat or commit, treat it as leaked and rotate it.

## 6. Pausing AI

- Everything: the owner's emergency stop in the app (top bar, backed by `POST /system/pause`; resume with `POST /system/resume`). It stops starting steps, blocks running ones with reason `paused`, revokes their capability tokens, interrupts sessions and open Director turns. It records `system.ai_paused`.
- One client: the client's pause control (`POST /clients/{id}/pause`), which sets `clients.ai_paused_at`.
- Hard stop without the app: remove the vendor keys from `services/agent/.env` and `make restart`; or `overmind stop agent director codex`. Steps then wait or run in labeled test mode.
- Spend limits: budgets per step, run and client per month block rather than continue; raising one is an explicit edit by the owner.

A paused system keeps approvals, calendar, dashboards and the archive working.

## 7. Recovery after sleep or a crash

Nothing is lost; work is in Postgres. After the machine sleeps or restarts:

1. Start your Docker runtime if it is not running, then `make dev` (or `make up` first).
2. The scheduler runs `php artisan orbit:recover` at boot: steps with no heartbeat for 120 seconds are marked `interrupted` and queued again as a new attempt (at most 3, then blocked with reason `recovery`), and each missed schedule runs once.
3. Run it by hand any time: `make recover`.
4. `make doctor` should show the processes up and `/health` 200. The agent `/health` reports its dependencies; while Laravel is unreachable it starts no session.
5. The office loads the last snapshot and backfills events. If something looks stale, reload the browser.

An interrupted attempt's budget reservation stays open, because its spend is unknown. That is intentional.

## 8. `make doctor`

Sections: toolchain, environment files, Docker services, application, render, runtime, credentials. The runtime section checks that Laravel web, Reverb, agent, render, Horizon and the scheduler are running, that `/up` and the agent and render `/health` answer 200, that no migration is pending, that at least 5 GB of disk is free, and that the latest backup is at most 48 hours old. Runtime findings are `WARN` (the machine may be intentionally stopped); `DOCTOR_STRICT_RUNTIME=1` makes them fail, `DOCTOR_STRICT=1` fails on missing vendor keys. Output carries key names and yes/no only, never values.

## 9. When a step is blocked

A blocked step is a decision waiting for a person, not an error to retry blindly. Open the step in the app (run, then step), read the block reason and the last events, then:

| Reason | Meaning | Action |
|---|---|---|
| `budget` | A step, run or client monthly budget would be exceeded | Check the cost ledger, then raise the budget deliberately or end the run |
| `paused` | AI or the client is paused | Resume (section 6) |
| `recovery` | Three attempts were interrupted | Look at the agent log and events for the cause (service crash, network), fix it, then re-run the step from the app |
| `policy` | The policy gate denied a tool call | Read the message; this is a rule working. Change the rule only through the docs and code, not the prompt |
| `test_mode` / `dependency_missing` | A credential or platform approval is missing | Add the key (section 5) or accept the labeled test mode; see `docs/LIMITATIONS.md` |
| `definition_missing` | The workflow definition is not loaded | `php artisan orbit:workflows:load` |
| Revision limit | Two revision rounds are used | A human decides, by design |

Do not edit rows by hand to unblock a step. If the cause is unclear, collect the run id, step id and the events and report it as a bug (GitHub issue), without client data or secrets.

## 10. Live-proof commands

Live tests call vendors and cost money. They run only with `ORBIT_LIVE_TESTS=1`, under a hard cap of 2 USD per run, and every one writes cost ledger rows. Check keys first with `make doctor` (credentials section).

```
ORBIT_LIVE_TESTS=1 npm --prefix services/agent run proofs     # agent service vendor proofs (vitest src/live)
ORBIT_LIVE_TESTS=1 OWNER_PASSWORD_FILE=<file> (cd frontend && npx playwright test slice-live)   # browser slice
make render-proof                                              # no vendor cost
```

Without `ORBIT_LIVE_TESTS=1` these skip. When you report a live result (for example in a pull request or in `docs/LIMITATIONS.md`), include the cost ledger rows (`cost_ledger` table, labeled estimates) and the output summary.

## 11. AI execution modes

`ORBIT_EXECUTION_MODE` is read by Laravel and the agent service (ADR 0014, ADR 0015):

| Mode | Requirements | Behavior |
|---|---|---|
| `subscription_only` (default) | `ORBIT_NATIVE_SUBSCRIPTIONS_ENABLED=true`; the Claude Code CLI (`claude` on PATH, or `ORBIT_CLAUDE_BIN`) and the Codex CLI (`codex`, or `ORBIT_NATIVE_CODEX_BIN`) signed in on this machine | Uses the operator's own CLI sign-ins. Never falls back to paid API billing. Images API and embeddings are unavailable; imagery uses the assisted brief/export/import path |
| `api` (opt-in) | `ORBIT_BILLABLE_ANTHROPIC_ENABLED=true` plus `ANTHROPIC_API_KEY`; for Codex and images also `ORBIT_BILLABLE_OPENAI_ENABLED=true` plus `CODEX_API_KEY` / `OPENAI_API_KEY` | Billed API usage, recorded in the cost ledger. Budgets still apply |
| `unavailable` | none | AI disabled; steps block with an explanatory reason |

Operators are responsible for complying with their provider's terms for their account.

`Procfile.subscription` sets the mode and the opt-in on each process command, so `.env` API-mode settings cannot override them. Use `PROCFILE=Procfile.dev make dev` to run with the mode from `.env` instead.

### Signing in (subscription mode)

Sign Claude in with the official `claude auth login`, using
`CLAUDE_CONFIG_DIR="$PWD/services/agent/var/subscription/claude"` (or the directory
set in `ORBIT_NATIVE_CLAUDE_CONFIG_DIR`); the directory must be private (0700).
Codex uses the Codex CLI's own account sign-in (`codex login`). Never copy or
inspect either provider's cached tokens. `claude auth status` and
`codex login status` are the diagnostic interfaces. The agent service checks them
every 10 seconds and fails closed if a login is missing. Login status is not proof
that a particular model or workflow has quota or succeeds.

Claude's persistent authentication directory is separate from the disposable
per-session directories and is never removed by transcript cleanup. Native
subprocesses receive no API credentials; Claude is forced to its account login, and
Codex to its account login with user hooks/config/rules ignored. Settings managed by
the machine administrator still apply to Claude (see docs/LIMITATIONS.md). Keep this
profile local and single-operator.

The Agent SDK supplies its own bundled Claude Code executable; prefer it over a
system-installed CLI, because an older system CLI can reject newer models. Set
`ORBIT_CLAUDE_BIN` only to a CLI at least as new as the bundled one.

SDK dollar estimates are conservative budget equivalents, not subscription bills.
Subscription quota is unknown. Codex records tokens without inventing an API charge.
After signing in, resume AI work explicitly in Orbit; no model turns are needed to
check health. A quota or re-authentication error never enables an API fallback.

### Web server workers

The local Laravel server must start with `PHP_CLI_SERVER_WORKERS=8` and
`--no-reload`. A Director start holds the incoming browser request while the agent
calls Laravel's policy endpoint; a single PHP worker deadlocks that callback and
returns `policy_unavailable`. Keep spare workers for internal callbacks; do not
bypass or cache the policy check to compensate. `Procfile.subscription` sets this.

## 12. Workspace selection (optional)

Without a workspace manifest, every command uses the database configured in `.env`.
To keep a separate, disposable working set (for example a clean demo next to an
existing installation), create a non-secret `storage/app/private/workspace.json`.
Commands run through `scripts/with-workspace.py` (the subscription Procfile and the
Make targets do this) are then routed to an isolated `orbit_clean_*` database, Redis
logical database and fresh worker/private-storage directories. The agent rewrites
only the database portions of its existing connection URLs, never prints them, and
keeps Claude's authentication directory outside workspace state. An invalid manifest
fails closed. Old databases and files are kept; nothing is deleted. Test suites use
their explicit disposable test database, never the active workspace.

## 13. Full-page office

`http://127.0.0.1:5173/?office=full` opens the office full page (docs/UI-UX.md).
The compact AI-work switch resumes work only when the owner clicks it. A
`definition_missing` block on an old run means its workflow definition is no longer
loaded; review or stop such runs through their history rather than retrying them
with a guessed replacement definition.
