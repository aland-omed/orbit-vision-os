# Getting started

This guide takes a fresh machine to a running Orbit Vision OS with the office open in your browser.
It works on macOS and Linux. On Windows, use WSL 2.

## 1. Install the prerequisites

| Tool | Version | Notes |
|---|---|---|
| PHP | 8.5 | with `pdo_pgsql`, `pcntl`, `intl` |
| Composer | 2 | |
| Node.js | 24 | npm comes with it |
| Docker | any recent | runs PostgreSQL 17 + pgvector and Redis 7 |
| overmind | any | runs the processes in `Procfile.*` ([install](https://github.com/DarthSim/overmind#installation)) |
| Python | 3.10+ | small helper scripts |
| OpenSSL, git, curl | | usually already installed |

Optional: `ffmpeg` (footage ingest), `poppler` / `pdftotext` and `tesseract` (extracting text from
client documents). Without them those features report "not available" instead of failing.

**macOS (Homebrew):**

```bash
brew install php composer node@24 overmind python ffmpeg poppler tesseract
brew install --cask docker   # or: brew install colima docker && colima start
```

The Makefile puts Homebrew's `php` and `node@24` kegs first on `PATH` when they exist.

**Debian / Ubuntu:** install PHP 8.5 from your distribution or a PHP repository of your choice,
Node 24 from [nodejs.org](https://nodejs.org), Docker Engine with the compose plugin, and
overmind (it needs `tmux`). Then check:

```bash
php -v && node -v && docker compose version && overmind -v
```

## 2. Set up

```bash
make setup
```

This creates the `.env` files with freshly generated local secrets, installs PHP and Node
dependencies, installs Chromium for the render service, downloads the open-licensed fonts, creates
the template repository, starts Postgres and Redis in Docker, migrates and seeds. It never writes
an API key.

Then tell Orbit who you are, in `.env` **and** `services/agent/.env`:

```dotenv
ORBIT_AGENCY_NAME="Your Agency"
ORBIT_AGENCY_LOCATION="Erbil, Kurdistan Region of Iraq"
```

Run `make doctor` at any time: it checks the toolchain, services, fonts and env files and never
prints a secret.

## 3. Connect AI

Orbit never moves to paid billing on its own. Choose one mode.

### Subscription mode (default)

`make dev` runs with `ORBIT_EXECUTION_MODE=subscription_only`: the agent service uses your own
locally signed-in Claude Code CLI, and the Template Studio uses your Codex CLI sign-in.

```bash
# Claude: sign in into Orbit's private config directory
mkdir -p services/agent/var/subscription/claude && chmod 700 services/agent/var services/agent/var/subscription/claude
CLAUDE_CONFIG_DIR="$PWD/services/agent/var/subscription/claude" claude auth login

# Codex (optional, for the Template Studio)
codex login
```

The `claude` and `codex` commands must be on `PATH`, or set `ORBIT_CLAUDE_BIN` / `ORBIT_CODEX_BIN`
in `services/agent/.env`. Without a sign-in the office and the Director show AI as unavailable;
nothing is faked. You are responsible for using your account within your provider's terms.

### API mode (opt-in)

Set in the root `.env` and in `services/agent/.env`:

```dotenv
ORBIT_EXECUTION_MODE=api
```

and in `services/agent/.env`:

```dotenv
ORBIT_BILLABLE_ANTHROPIC_ENABLED=true
ANTHROPIC_API_KEY=...
# Images and the Template Studio (optional)
ORBIT_BILLABLE_OPENAI_ENABLED=true
OPENAI_API_KEY=...
CODEX_API_KEY=...
```

Then start with `make dev PROCFILE=Procfile.dev`, which uses the mode from your `.env` files
instead of forcing subscription mode. Budgets per step, run and client still apply; the default
client budget is 100 USD a month (`clients.monthly_ai_budget_usd`).

### No AI

`ORBIT_EXECUTION_MODE=unavailable` turns AI work off. Clients, knowledge, the calendar,
production and the office still work.

## 4. Run

```bash
make dev
```

Open <http://127.0.0.1:5173> and sign in as `owner@orbit.test`. The password was generated during
setup and written to `storage/app/private/seed-owner-password.txt` (set
`ORBIT_SEED_OWNER_PASSWORD` before `make seed` to choose your own).

| Process | Port |
|---|---|
| Laravel API | 8000 |
| Vite (SPA) | 5173 |
| Reverb (WebSocket) | 8080 |
| Agent service | 4100 |
| Codex worker | 4101 |
| Render service | 4200 |
| Postgres (Docker) | 55432 |
| Redis (Docker) | 6379 |

`make stop` stops everything; `make logs` attaches to the processes.

## 5. First run

1. **Clients.** Add a client with its languages and time zone.
2. **Client memory.** Upload documents or add facts; approve what the Account Lead extracts.
3. **Brand kit.** Colours, fonts and the logo the Designer and the render service use.
4. **Ask the Director** "What can we do for this client this month?", or start a workflow from
   **Work**. Watch the office: each desk lights up only while its role is really working.
5. **Approvals.** Anything that would leave the building waits for you.

## Troubleshooting

| Symptom | Fix |
|---|---|
| `make doctor` says PHP 8.5 required | Put PHP 8.5 first on `PATH`, or `make PHP_BIN=/path/to/php/bin ...` |
| Port 5432 is taken | Orbit's Postgres uses 55432 (`DB_PORT`), so a local Postgres can stay |
| The Director says "not connected" | No AI mode is ready: sign in (subscription) or set keys (API), then restart the agent |
| `policy_unavailable` on start | The Laravel server needs spare workers; `Procfile.*` sets `PHP_CLI_SERVER_WORKERS=8` |
| Render golden tests fail on Linux | Golden images are platform-specific; see `docs/TESTING.md` |

More operations (backups, restore drills, recovery, workspaces) are in
[`OPERATIONS.md`](OPERATIONS.md).
