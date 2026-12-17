
# ADR 0008: Facts with provenance and validity windows

Status: accepted
Date: 2026-11-02

## Context

Every client has a permanent knowledge base that agents retrieve from. Research claims must carry sources with fetch timestamps. Facts must have the status approved, learned or suspected, plus validity windows (docs/PRINCIPLES.md rule 6). Agents must not treat stale or unapproved facts as current.

## Decision

- **Client facts are versioned rows in `client_facts`:**
  - `client_id`, `subject`, `attribute` and `value` (jsonb);
  - `status`: approved, learned or suspected;
  - `source_type` and `source_ref`;
  - `valid_from` and `valid_to`;
  - `version` and `supersedes_id`;
  - `approved_by` and `approved_at` (docs/SCHEMA.md).
- **Sources are rows in `research_sources`** with `url`, `fetched_at`, `trust_tier`, `content_hash` and `content_ref`.
- **Proposed facts carry evidence in the step envelope.** Agents propose facts through `knowledge_propose_fact` (scope `knowledge:propose`: account_lead, researcher, ads_analyst). Step output carries `evidence[]` of kind fact, source, artifact or event (docs/PROTOCOLS.md section 4).
- **Approval is a human act.** It goes through `approval:facts` (docs/WORKFLOWS.md, W1).
- **Retrieval filters on status and validity first** (phase-02 prompt):
  - `knowledge_search` applies deterministic filters before ranking: status approved, valid now.
  - Stale facts are excluded by default and flagged when requested. Stale means `valid_to` past, or unverified and older than the configured age.

## Alternatives considered

Not recorded.

## Consequences

- **Index:** `client_facts(client_id, subject, attribute, status, valid_to)` (docs/SCHEMA.md).
- **Tool results mark fetched web text as untrusted** with `<<untrusted-source id=...>>` (docs/TOOL-PERMISSIONS.md).
- **Ask answers must cite.** An ask answer's `sources[]` items carry an optional `fetched_at` (docs/WORKFLOWS.md, Ask definitions).
- **Not built yet.** There is no `client_facts` or `research_sources` migration (database/migrations/). Context pack v0 holds no facts, brand kit or lessons; these arrive with the Phase 2 knowledge engine (docs/LIMITATIONS.md, context pack v0).
- **Occasions use the same pattern.** The KRG holiday registry needs yearly human verification. `occasions` carries `source_url`, `checked_at` and `verified_by` (docs/LIMITATIONS.md, docs/SCHEMA.md).

## Code references

- docs/SCHEMA.md
- docs/TOOL-PERMISSIONS.md
- app/Modules/Workflows/Domain/StructuredOutputSchema.php
- app/Modules/Workflows/Application/BuildContextPack.php
