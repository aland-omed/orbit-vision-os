
# ADR 0011: Local disk with S3-style keys and signed URLs

Status: accepted
Date: 2026-11-02

## Context

There is no cloud (ADR 0001). Uploads, generated images, renders, exports, footage and documents still need a layout that can move to object storage later without changing callers. The render and agent services must not reach into Laravel's filesystem.

## Decision

- **Files go on Laravel's `local` disk** under `storage/app/orbit/`.
- **Keys follow an S3-compatible layout:** `{client_id}/{kind}/{yyyy}/{mm}/{uuid}.{ext}`, with `kind` in uploads, generated, renders, exports, footage, documents (docs/ARCHITECTURE.md, Files).
- **Other services get signed URLs, never shared paths.** The render and agent services access files only through signed Laravel URLs with a 15-minute expiry.
- **Object storage is a disk swap.** Later, an S3-compatible disk takes the same keys.

## Alternatives considered

- **Object storage from day one**. Rejected: no cloud; the migration path is preserved instead (docs/ARCHITECTURE.md section 3).
- **Shared filesystem paths between services.** Excluded by the decision; no separate reason recorded.

## Consequences

- **The `assets` table records each file:** `client_id`, `path`, `kind`, `mime`, dimensions, `sha256` and `license` (docs/SCHEMA.md).
- **Signed asset URLs are refused for now.** The render API rejects non-empty `assets` until templates can bind them (p3.templates). When enabled, `signed_url` must be `https` (docs/API-CONTRACTS.md; docs/LIMITATIONS.md, render assets).
- **Backups cover the files.** `make backup` archives `storage/app/orbit` along with the Postgres dump (docs/GETTING-STARTED.md).
- **Not built yet:**
  - `config/filesystems.php` has no `orbit` disk; its `local` root is `storage/app/private`.
  - `storage/app/orbit/` does not exist.
  - No signed-URL code exists under `app/` or `routes/`.
  - The decision is unimplemented until the first file-writing step (p0.images_proof or p3).

## Code references

- config/filesystems.php
- docs/ARCHITECTURE.md
- services/render/src/contracts.ts
