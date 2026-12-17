# Changelog

Notable changes to Orbit Vision OS. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.0-alpha] — first public release

### Added

- Living Office: an isometric PixiJS studio driven only by recorded events, with replay, a flow
  view, decorative office life and full keyboard and screen-reader support.
- Agency Director: a long-lived conversation with structured cards for status, runs, approvals,
  sources and alerts.
- Twelve roles across Management, Research & Strategy, Creative, Production and Advertising &
  Analytics, as Claude Agent SDK sessions with scoped capability tokens and in-process tools.
- Workflow engine with explicit step state, budgets per step, run and client month, approvals,
  standing policies, two revision rounds and recovery after restarts.
- Client memory: facts with sources and validity windows, brand kits, glossaries, lessons and
  document extraction, isolated by Postgres row-level security.
- Creative studio: concepts, scripts, localization, graphics and carousels rendered by Chromium
  from a versioned template repository maintained by a Codex worker.
- Production: shoot and edit assignments, footage ingest and revision requests.
- Publishing, ads and reports in labelled test mode until platform approvals exist.
- Kurdish Sorani, Arabic and English across the interface and rendered output.
- Explicit AI execution modes (`subscription_only`, `api`, `unavailable`) with no automatic paid
  fallback, and a configurable agency identity (`ORBIT_AGENCY_NAME`, `ORBIT_AGENCY_LOCATION`).
