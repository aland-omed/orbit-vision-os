<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/readme/hero-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="docs/readme/hero-light.svg">
    <img alt="Orbit Vision OS — the AI agency you can watch work" src="docs/readme/hero-dark.svg" width="100%">
  </picture>
</p>

<p align="center">
  <img alt="License AGPL-3.0" src="https://img.shields.io/badge/license-AGPL--3.0-3DD6D0?style=flat-square&labelColor=12161D">
  <img alt="Laravel 13" src="https://img.shields.io/badge/Laravel-13-3DD6D0?style=flat-square&labelColor=12161D&logo=laravel&logoColor=F2F4F7">
  <img alt="PHP 8.5" src="https://img.shields.io/badge/PHP-8.5-3DD6D0?style=flat-square&labelColor=12161D&logo=php&logoColor=F2F4F7">
  <img alt="React 19" src="https://img.shields.io/badge/React-19-3DD6D0?style=flat-square&labelColor=12161D&logo=react&logoColor=F2F4F7">
  <img alt="Node 24" src="https://img.shields.io/badge/Node-24-3DD6D0?style=flat-square&labelColor=12161D&logo=nodedotjs&logoColor=F2F4F7">
  <img alt="PostgreSQL 17 + pgvector" src="https://img.shields.io/badge/PostgreSQL-17%20·%20pgvector-3DD6D0?style=flat-square&labelColor=12161D&logo=postgresql&logoColor=F2F4F7">
  <img alt="Languages" src="https://img.shields.io/badge/ckb%20·%20ar%20·%20en-RTL%20first-F5A524?style=flat-square&labelColor=12161D">
  <img alt="Status alpha" src="https://img.shields.io/badge/status-alpha-F5A524?style=flat-square&labelColor=12161D">
</p>

<p align="center">
  <b>A digital marketing agency run by AI agents, in an office you can see.</b><br>
  Twelve roles research, plan, write, design and review real client work as recorded workflow steps.<br>
  Every desk in the office lights up only when its agent is actually working, and nothing<br>
  reaches a client, a platform or an ad budget without a person's approval.
</p>

---

<p align="center">
  <img alt="The Living Office: an isometric studio with the Director's office, research, strategy, creative and production desks, and a review table" src="docs/readme/office.png" width="100%">
</p>

## What's inside

<table>
  <tr>
    <td width="33%" valign="top">
      <h3>🏢 The Living Office</h3>
      An isometric studio in PixiJS where every desk is a real role. Characters move only on recorded events: handoffs slide between desks, blocked work shows as blocked, idle stays idle. Replay any run.
    </td>
    <td width="33%" valign="top">
      <h3>🧭 The Agency Director</h3>
      A long-lived conversation with the whole agency. Ask what everyone is doing, start a run, bring a decision to the owner. It answers from real data and cites the runs and steps it read.
    </td>
    <td width="33%" valign="top">
      <h3>🗂 Client memory</h3>
      A permanent knowledge base per client: facts with sources and validity windows, brand kits, glossaries and lessons, isolated by row-level security.
    </td>
  </tr>
  <tr>
    <td valign="top">
      <h3>✍️ Creative studio</h3>
      Concepts, scripts with storyboards, localized variants, and graphics rendered by Chromium from versioned templates, in Kurdish Sorani, Arabic and English.
    </td>
    <td valign="top">
      <h3>🎬 Production & calendar</h3>
      Shoot and edit assignments for a human videographer and editor, footage ingest, revision requests and a monthly content calendar with regional occasions.
    </td>
    <td valign="top">
      <h3>📈 Publishing, ads & reports</h3>
      Approval-gated publishing, ad reviews with spend ceilings, monthly reports, weekly trend radar, evals and lessons. Platforms without approval run in a clearly labelled test mode.
    </td>
  </tr>
</table>

## The agency

| Department | Roles |
|---|---|
| 🟣 **Management** | Agency Director · Account Lead |
| 🔵 **Research & Strategy** | Researcher · Strategist |
| 🩷 **Creative** | Creative Director · Writer · Localizer · Graphic Designer · Quality Reviewer · Template Studio |
| 🟠 **Production** | Producer, working with your human videographer and editor |
| 🔷 **Advertising & Analytics** | Ads & Analytics analyst |

Fourteen workflows connect them, from client onboarding and occasion briefs to monthly plans, concepts, scripts, graphics, carousels, publishing, ad reviews, reports and lessons. See [`docs/WORKFLOWS.md`](docs/WORKFLOWS.md).

## How it fits together

```mermaid
flowchart LR
  subgraph Browser
    SPA["React SPA<br/>office · Director · studio"]
  end
  subgraph Core["Laravel 13 · the authority"]
    API["/api/v1<br/>RBAC · approvals · budgets"]
    ENG["Workflow engine<br/>Horizon · Scheduler"]
    RV["Reverb<br/>realtime events"]
  end
  subgraph Services
    AG["Agent service<br/>Claude Agent SDK roles<br/>in-process MCP tools"]
    CX["Template Studio<br/>Codex worker"]
    RD["Render service<br/>Playwright Chromium"]
    TR[("templates repo<br/>git")]
  end
  subgraph Data
    PG[("PostgreSQL 17<br/>pgvector · RLS")]
    RS[("Redis 7<br/>queues · event stream")]
  end
  SPA <-- "HTTPS" --> API
  SPA <-- "WebSocket" --> RV
  ENG -- "start step + capability token" --> AG
  AG -- "scoped tools /internal/v1" --> API
  AG -- "events" --> RS --> ENG
  ENG --> CX --> TR
  RD -- "pinned commit" --> TR
  AG --> RD
  API --- PG
  ENG --- PG
```

**Laravel decides, agents propose.** Each role step is one agent session with a narrow, signed capability token. Tools call back into Laravel, which checks the client scope, the budget and the approval rules in code before anything happens. Events stream back through Redis into an append-only ledger, and the office is drawn from that ledger alone.

## Rules the code keeps

| | |
|---|---|
| **No fake work** | An agent's status comes from persisted events only. The office never animates activity that did not happen. |
| **People approve what leaves the building** | Publishing, ad spend, client messages and contract changes need an approval row or a standing policy with a ceiling. |
| **Enforced in code, not in prompts** | Permissions, budgets and approvals live in Laravel. A prompt is never the enforcement point. |
| **One client never sees another** | `client_id` scopes, Postgres row-level security and capability tokens on every tool. |
| **Sources or it didn't happen** | Research claims carry fetched sources with timestamps; facts are approved, learned or suspected, with validity windows. |
| **Budgets block** | Per step, per run and per client per month. Going over stops the work; it never silently continues. |
| **No fake integrations** | A missing credential or platform approval means a labelled test mode that never reports success. |
| **Quality over volume** | Two revision rounds, then a human. |
| **Survives everything** | Runs survive browser refresh, service restarts and a sleeping laptop. |

The full list is in [`docs/PRINCIPLES.md`](docs/PRINCIPLES.md).

## Kurdish, Arabic and English, right to left

<table>
  <tr>
    <td width="33%"><img alt="A rendered post in Kurdish Sorani" src="docs/readme/render-ckb.png"></td>
    <td width="33%"><img alt="A rendered post in Arabic" src="docs/readme/render-ar.png"></td>
    <td width="33%"><img alt="A rendered post in English" src="docs/readme/render-en.png"></td>
  </tr>
</table>

The interface, the Director and every rendered graphic work in Kurdish Sorani, Arabic and English. The render service self-hosts fonts that cover Kurdish letters (ڤ ۆ ێ ڕ ڵ ە) and checks every slot for exact text, overflow and coverage before an image is accepted.

<p align="center">
  <img alt="The command center in Kurdish Sorani, right to left" src="docs/readme/command-center-ckb.png" width="100%">
</p>

## Run it

You need PHP 8.5, Composer, Node 24, Docker, [overmind](https://github.com/DarthSim/overmind) and Python 3, on macOS or Linux. The full guide is [`docs/GETTING-STARTED.md`](docs/GETTING-STARTED.md).

```bash
git clone https://github.com/aland-omed/orbit-vision-os.git
cd orbit-vision-os
make setup      # .env files, dependencies, Postgres + Redis, migrations, fonts, seed
make dev        # starts every process; open http://127.0.0.1:5173
```

Sign in as `owner@orbit.test` with the password written to `storage/app/private/seed-owner-password.txt`.

### Connect AI

Orbit never switches to paid billing on its own. Pick one mode:

| Mode | What it uses |
|---|---|
| `subscription_only` (default) | Your own local Claude Code and Codex CLI sign-in. Without a login, AI work shows as unavailable. |
| `api` | Your Anthropic and OpenAI API keys, enabled explicitly with `ORBIT_BILLABLE_ANTHROPIC_ENABLED` / `ORBIT_BILLABLE_OPENAI_ENABLED`. |
| `unavailable` | AI off. Everything else still works. |

Set your agency's name with `ORBIT_AGENCY_NAME` and `ORBIT_AGENCY_LOCATION`; every role introduces itself as working for it.

## Tests

```bash
make test                          # Pest, PHPStan level 8, Pint, and Vitest for both services
npm --prefix frontend test         # the SPA and the office reducer
npm --prefix frontend run e2e      # Playwright, against a running app
```

No test calls a paid API. Live-provider proofs are opt-in (`ORBIT_LIVE_TESTS=1`).

## Status

Orbit Vision OS is **alpha**. The core loop works end to end: clients, knowledge, workflows, the office, the Director, the creative studio and rendering. Social publishing and ad platforms run in labelled test mode until their platform reviews are granted, and several workflows have not yet been proven against live providers. [`docs/LIMITATIONS.md`](docs/LIMITATIONS.md) lists every known gap honestly, and [`docs/ROADMAP.md`](docs/ROADMAP.md) shows where it is going.

## Where to read next

| Start here | |
|---|---|
| [`docs/GETTING-STARTED.md`](docs/GETTING-STARTED.md) | Install, sign in, first run. |
| [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) | Services, channels and data flow. |
| [`docs/AGENTS.md`](docs/AGENTS.md) | The roles, their prompts, models and budgets. |
| [`docs/WORKFLOWS.md`](docs/WORKFLOWS.md) | Every workflow and its gates. |
| [`docs/TOOL-PERMISSIONS.md`](docs/TOOL-PERMISSIONS.md) | What each role may touch, and how it is enforced. |
| [`docs/UI-UX.md`](docs/UI-UX.md) | Design tokens and the office art rules. |
| [`CONTRIBUTING.md`](CONTRIBUTING.md) | How to propose a change. |

## Contributing

Issues and pull requests are welcome, from translations and templates to new workflows. Read [`CONTRIBUTING.md`](CONTRIBUTING.md) first, and report security problems privately as described in [`SECURITY.md`](SECURITY.md).

## License

[AGPL-3.0](LICENSE). You may use, study, change and self-host Orbit Vision OS. If you run a modified version for others over a network, share your changes under the same license. "Orbit Vision" and the Orbit mark are the project's name and logo; see [`TRADEMARKS.md`](TRADEMARKS.md).

---

<p align="center">
  <sub><b>Orbit Vision OS</b> · <code>#0B0E13</code> · <code>#12161D</code> · <code>#F2F4F7</code> · <code>#3DD6D0</code> · <code>#F5A524</code></sub>
</p>
