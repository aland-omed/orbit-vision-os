
# ADR 0007: Chromium rendering for RTL typography

Status: accepted
Date: 2026-11-02

## Context

Client graphics carry Kurdish Sorani, Arabic and English text. Arabic-script shaping must be correct, and the fonts must contain the Kurdish letters ڤ ۆ ێ ڕ ڵ ە. Templates are HTML/CSS written by Codex (ADR 0003), so the renderer must treat them as untrusted.

## Decision

- **`services/render` renders.** It is a Node 24 service that uses Playwright Chromium at `deviceScaleFactor` 2, with Sharp for post-processing.
- **Fonts:** Vazirmatn with a Noto Naskh Arabic fallback for Arabic script, and Inter for Latin.
- **The render service never sees client data beyond its input.** It receives a fully resolved render spec and signed asset URLs (docs/ARCHITECTURE.md).

## Alternatives considered

- **Satori, resvg and node-canvas.** Rejected: unsafe for RTL text (docs/ARCHITECTURE.md).
- **A meta-tag CSP.** Rejected: code review proved it could be bypassed, and that route interception misses WebSockets (DECISIONS 2026-11-02, p0.render_proof).
- **A cmap-only font check.** Rejected: it cannot show that Chromium did not fall back to a macOS system font (DECISIONS 2026-11-02, p0.render_proof).
- **A 0.5% golden threshold.** Rejected: it let Kurdish letters swapped for Arabic look-alikes pass (DECISIONS 2026-11-02, p0.render_proof).

## Consequences

Each of the following comes from DECISIONS 2026-11-02, p0.render_proof.

- **Templates are pinned and filled as text.** The renderer reads templates at a pinned full commit id with `git show`. It fills `data-param` slots with `textContent`.
- **The page is isolated:**
  - the route serves the document with a CSP response header;
  - JavaScript is disabled and WebSockets are closed;
  - every hostname is unresolvable;
  - only the first navigation is allowed.
- **Text integrity is enforced.** A render whose slot text differs from its input is refused, at every output size.
- **Fonts are proven at render time.** `CSS.getPlatformFontsForNode` must show self-hosted fonts on every slot, and fontkit checks glyph coverage.
- **Font files are committed** under `services/render/fonts` with their licenses, so renders are reproducible.
- **Goldens:**
  - The threshold is ≤ 0.01% of pixels differing by more than 24 per channel.
  - Goldens depend on the pinned Chromium, the font files and macOS rasterization, so they will not match on Linux CI (docs/LIMITATIONS.md).
- **Coverage verified.** Vazirmatn, Noto Naskh Arabic and Noto Sans Arabic contain all six Kurdish letters; Inter is Latin only (docs/LIMITATIONS.md).
- **Pending later steps:**
  - Asset binding (p3.templates).
  - Visual tampering, logo safe-zone and contrast QA (p3.qa).

## Code references

- services/render/src/renderer.ts
- services/render/src/fonts.ts
- services/render/src/templates.ts
- services/render/scripts/render-proof.ts
- services/render/fixtures/golden/
