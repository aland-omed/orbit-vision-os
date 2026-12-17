# Orbit render templates

This directory seeds `services/templates-repo`, the separate git repository that the Codex
Template Studio edits and the render service reads at a pinned commit. Create it with
`make templates-repo`. After that, changes happen in `services/templates-repo` through
template tasks and human merges, not here.

Each template is a folder `<template_key>/` with:

- `template.html`: static markup. Text slots are elements with `data-param="<name>"`. The
  renderer sets their `textContent`, `lang` and `dir`; templates never interpolate strings.
- `template.css`: styles. Use logical properties (`margin-inline-start`, `padding-block`),
  `unicode-bidi: plaintext` on text slots, and the font families Inter, Vazirmatn,
  Noto Naskh Arabic, Noto Sans Arabic. The renderer supplies the `@font-face` rules.
- `params.schema.json`: JSON Schema for the slots and optional brand colors.
- `fixture.json`: one valid parameter set (the Kurdish one) used by template tasks.
- `template.json`: `{key, title, kind, sizes, scale, locales, safe_zones?}` read by the fixture runner.
- `fixtures/{ckb,ar,en}.json`: `{locale, dir, params}` for each language. The Kurdish fixture must use
  the letters ڤ ۆ ێ ڕ ڵ ە. `params.layout` sets `logo_position` (`start`, `end`, `center`) and
  `product_slot`; the logo and product regions are reserved placeholders, no image is bound yet.
- `goldens/<locale>-<w>x<h>.png`: the inspected render of each fixture at each size. Never write a
  golden without looking at the image: `npx tsx scripts/run-fixtures.ts <out> --write-goldens ../templates-seed`
  in `services/render`, view the PNGs, then `make templates-repo SYNC=1`.

Starter templates: `feed_post_v1`, `carousel_cover_v1`, `carousel_slide_v1`, `story_v1`
(safe zones 250 px top and 345 px bottom at 1920 px) and `reel_cover_v1` (content inside the
centered 4:5 crop of the profile grid). `make templates-repo SYNC=1` adds changes here to an
existing repository as one new commit.

Templates may not load anything from the network; the renderer blocks it.
