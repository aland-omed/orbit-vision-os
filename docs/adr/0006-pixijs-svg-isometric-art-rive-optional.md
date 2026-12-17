
# ADR 0006: PixiJS with SVG-authored isometric art; Rive optional

Status: accepted
Date: 2026-11-02

## Context

The agency owner manages the agency through a living virtual office. It should look premium without an illustrator, and its art must be versioned with the code (docs/ARCHITECTURE.md). It must honour accessibility rules: a DOM mirror, keyboard access and reduced motion (docs/PRINCIPLES.md section 5).

## Decision

- **The office canvas is PixiJS v8.**
- **The art is SVG authored in code** in `frontend/src/office/art/`, with geometry from `frontend/scripts/office-art.py`. It uses a 2:1 isometric projection and is rasterized to PixiJS textures at 2× for retina (docs/UI-UX.md, Living Office art rules).
- **All text lives in DOM overlays**, positioned over the canvas: name tags, status rings, chips and badges. Nothing is drawn as text inside the canvas.
- **The Rive runtime is kept as an optional upgrade path**, not a dependency.

## Alternatives considered

- **Rive characters.** Kept optional. The roadmap lists "Rive characters with a motion designer" as future work (docs/ROADMAP.md).
- Other renderers: not recorded.

## Consequences

- **The renderer only draws what it is given.** It is created with `autoStart: false`, its ticker runs only while a transition plays, and idle roles hold a static pose (frontend/src/office/stage/OfficeRenderer.ts).
- **The canvas never mirrors; overlays take the page direction.**
- **A hidden DOM list mirrors the office** for screen readers and keyboard focus. Without WebGL, the list is shown visibly with the reason.
- **v0 is partial.** It has three character poses (idle, working, blocked), each a separate SVG. The production corner, walking and celebrating poses, subagent markers, Flow view, zoom, pan and replay are deferred to Phase 5 (docs/LIMITATIONS.md, office floor plan).
- **Built in parallel.** The office was built in an isolated worktree alongside the workflow engine, because they touch different modules (DECISIONS 2026-11-02, p1.office_v0).
- **Colour roles were fixed by review** (docs/UI-UX.md):
  - cyan means live activity only;
  - amber means approvals only;
  - department hues are muted to 45 percent in the office.
- **Pinned:** pixi.js 8.22.0 (DECISIONS). A PixiJS major upgrade needs an ADR (docs/GETTING-STARTED.md).

## Code references

- frontend/src/office/stage/OfficeRenderer.ts
- frontend/src/office/art/index.ts
- frontend/scripts/office-art.py
- frontend/src/office/OfficeStage.tsx
