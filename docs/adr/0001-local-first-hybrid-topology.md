
# ADR 0001: Local-first hybrid topology

Status: accepted
Date: 2026-11-02

## Context

Orbit Vision OS runs on one machine with no cloud infrastructure (docs/ARCHITECTURE.md). It was designed on Apple Silicon macOS and also targets Linux. The Claude Agent SDK sandbox and the Codex sandbox use the host's native sandbox (Seatbelt on macOS, bubblewrap on Linux); inside Linux containers on a Mac they need privileged flags, which the vendors document as weaker. Playwright Chromium runs fast natively. The database must still be reproducible.

## Decision

- Run PHP (Laravel 13 on PHP 8.5), Node 24, Chromium, the agent service and the render service natively on the host (macOS or Linux).
- Use Docker Compose only for the stateful data services: `pgvector/pgvector:pg17` (PostgreSQL 17 with pgvector) and `redis:7`.
- Start every process from `Procfile.dev` with `overmind`: web, horizon, reverb, scheduler, vite, agent, render, events.
- Local concurrency cap, sized to memory: as a guide, 3 concurrent agent sessions and 1 Codex thread on a 16 GB machine, 5 and 2 on 32 GB or more. The basis is about 1 GiB per SDK session (Anthropic's guidance), plus Chromium and an editor.

## Alternatives considered

- **Two VMs, Docker for everything.** Rejected: the vendor sandboxes are native on the host and weaker inside containers.
- **A specific Docker runtime.** Any runtime that provides `docker compose` works (Docker Desktop, OrbStack, Colima or Docker Engine on Linux).
- **Laravel Herd for serving the app.** Not required. `web` runs `php artisan serve` on 127.0.0.1:8000, which works on both platforms without a GUI install (DECISIONS 2026-11-02, p0.repo).
- **Session pinning across hosts.** Not needed on a single host; the Postgres session store covers restart recovery.

## Consequences

- The machine sleeps and shuts down. Long-running work must survive this: see ADR 0012.
- Host refinements (DECISIONS 2026-11-02, p0.repo):
  - Postgres is published on 127.0.0.1:55432, so it does not collide with a locally installed PostgreSQL on 5432.
  - Redis uses predis, so the phpredis extension is not required.
  - `docker compose` falls back to the standalone `docker-compose` binary.
- Both data services bind to 127.0.0.1 only (docker/compose.yml).
- Redis runs without ACLs, so any local process can write `orbit:events`. This is accepted for a single-user machine (docs/LIMITATIONS.md, event stream trust).
- The dispatcher caps running steps globally with `ORBIT_MAX_CONCURRENT_STEPS`, default 3 (DECISIONS 2026-11-02, p1.workflow_engine_v0).
- A second machine or VPS with session pinning is future work (docs/ROADMAP.md).

## Code references

- docker/compose.yml
- Procfile.dev
- Makefile
