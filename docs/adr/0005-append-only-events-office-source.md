
# ADR 0005: Append-only events as the office's only source

Status: accepted
Date: 2026-11-02

## Context

The office may show only activity that happened (docs/PRINCIPLES.md rules 1 and 2). The UI must survive browser refresh and reconnects (rule 10). Reverb does not replay missed messages (docs/ARCHITECTURE.md).

## Decision

- **Every office-visible fact is a row in an append-only `events` table.** The table has a bigserial `seq` and a producer-chosen unique `id` (docs/PROTOCOLS.md section 1).
- **The office never creates events.** Idle animation is a local loop with no event behind it, visually distinct and labelled on hover.
- **The frontend loads in three moves:**
  - it loads a snapshot with `last_seq`;
  - it backfills with `events?after=<seq>` and applies events in `seq` order;
  - it subscribes to Reverb and backfills again on reconnect.
- **Replay** feeds the same reducer with a clock (docs/PROTOCOLS.md section 8).

## Alternatives considered

- **Insert-time `seq` with commits out of order.** Rejected: backfill could permanently skip events (DECISIONS 2026-11-02, p0.events).
- **xid8 visibility, or a post-commit sequencer.** Weighed and not chosen: the advisory lock is simple and exact on a single host (same row).
- **Fire-and-forget broadcast dispatch.** Rejected: it loses broadcasts (DECISIONS 2026-11-02, p0.events).
- **Role state derived from the latest event.** Rejected: concurrent steps, late hook events and cancelled runs made it wrong (DECISIONS 2026-11-02, p0.events).

## Consequences

Implementation refined the decision as follows. All rows are dated 2026-11-02.

- **Events commit in `seq` order** (p0.events). `RecordEvent` takes a transaction-scoped advisory lock. Event-writing transactions are therefore serialized and must stay short (docs/LIMITATIONS.md, event write serialization).
- **An outbox relay does the broadcasting** (p0.events):
  - `RelayEventBroadcasts` runs after each commit and every ten seconds, with a cursor in `system_flags`.
  - Bodies over 6,000 bytes and rejected broadcasts go out as `payload_omitted` stubs. Without this, a single oversized event could stall the relay under Reverb's 10,000-byte `max_request_size`.
- **The snapshot comes from `run_steps`** (p0.events). A role's state in `/office/snapshot` comes from its `run_steps` in non-terminal runs, and events supply only the detail. So the office's *state* source is the step rows plus events, not events alone.
- **Lifecycle event ids are deterministic** (p1.workflow_engine_v0). They are UUID v5, derived from the subject, so repeats are recorded once.
- **No session ids in events** (review D2). `session_id` appears in no event payload; it lives only in `run_steps.session_id`.
- **The table is append-only twice over.** RLS allows no update or delete, and `orbit_app` holds only select and insert on `events` (docs/SCHEMA.md).
- **Known gap.** The paused and "approval owed" markers come from events only, so after a reload they can be missing beyond the loaded tail (docs/LIMITATIONS.md).

## Code references

- app/Modules/Events/Application/RecordEvent.php
- app/Modules/Events/Infrastructure/RelayEventBroadcasts.php
- app/Modules/Events/Application/GetOfficeSnapshot.php
- app/Modules/Events/Application/GetOfficeEvents.php
- app/Modules/Workflows/Domain/EventIds.php
- frontend/src/office/officeReducer.ts
- database/migrations/2026_11_02_000300_create_events_and_costs_tables.php
