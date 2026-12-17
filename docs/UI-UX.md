# UI and UX

## Design language: "Orbit Dusk"

A dark, architectural interface with warm signal colors. It should feel like a premium operations product, closer to a high-end control room than a SaaS admin template.

### Tokens

| Token | Light not supported in v1 | Dark |
|---|---|---|
| `--bg-0` canvas | | `#0B0E13` |
| `--bg-1` surface | | `#12161D` |
| `--bg-2` raised | | `#1A2029` |
| `--line` | | `rgba(255,255,255,0.08)` |
| `--text-1` | | `#F2F4F7` |
| `--text-2` | | `#A9B1BD` |
| `--text-3` | | `#808999` (raised from `#6B7483` in p1.shell: 4.5:1 on `--bg-2` for small text) |
| `--accent` orbit cyan, live activity | | `#3DD6D0` |
| `--signal` amber, approvals and attention | | `#F5A524` |
| `--danger` | | `#F06A6A` |
| `--ok` | | `#5BD08A` |
| Department hues | Management `#9B8CFF`, Research `#3DD6D0`, Creative `#FF8FAB`, Production `#F5A524`, Advertising `#6EC1FF` | |

Color roles (p1.office_v0 review). Full `--accent` cyan means live activity only: working rings, lit desk screens, tool chips, the live sync dot. Full `--signal` amber means approvals only: the owner-desk badge and the "approval owed" chip. Department hues are identity, so in the office they are drawn muted, about 45 percent of the hue over `--bg-2` (`color-mix(in srgb, hue 45%, var(--bg-2))`, art `muted()`), on furniture, floor zones and the dossier stripe; in DOM chips the department bar uses 70 percent. The owner's zone is neutral (`--line-strong` border, no tint).

Radius 10 px cards, 6 px chips. Shadows are soft and low. Borders over shadows for hierarchy.

### Typography

- Latin: Inter Variable. Numerals tabular in tables and ledgers.
- Arabic script, Kurdish Sorani and Arabic: Vazirmatn Variable, Noto Naskh Arabic fallback. Verify glyphs for ڤ ۆ ێ ڕ ڵ ە in the fixture tests.
- Scale: 12, 13, 14, 16, 20, 24, 32. Body 14. Line height 1.5. Headings tight, 1.2.
- Mixed-direction text uses `unicode-bidi: plaintext` on message bubbles and cards.

### Motion

Durations 160 ms micro, 240 ms standard, 400 ms office transitions, 900 ms office movement. Easing `cubic-bezier(0.2, 0.8, 0.2, 1)`. `prefers-reduced-motion` collapses every transition to instant state change. No motion for its own sake: every animation answers an event or a user action.

## Main dashboard, Command Center

- Top bar, 56 px: logo, client switcher, four live counters (approvals waiting, runs active, today's AI spend against budget, production load), AI pause switch, user menu.
  - Narrow top bar (shell-narrow). The bar never wraps, scrolls or overlaps itself, from 360 px up, in every locale. Its controls keep their order: logo, client focus, counters, AI pause, user menu; Tab follows it and it mirrors in RTL.
    - Below 1024 px the counters strip no longer fits beside the pause switch (it needs about 960 px in Sorani), so the counters become a disclosure button (gauge icon, `aria-expanded`, accessible name "Agency counters").
      - The button carries only marks that come from the counters: approvals waiting when that counter is available and above zero (amber), the pause icon while AI work is paused, and the amber stale dot. It never shows a number for an unavailable counter.
      - It opens a list of the four counters plus an "AI work: Allowed/Paused" row. Explanations are visible text, not tooltips: "Not available yet" in full with its reason and step, spend as "≈ today" with a dashed neutral "Estimate" mark and the month against the budget, an unreadable counter's reason, and a "Not refreshed" row with the last read time and the error.
      - Escape, an outside click or the button closes it; Escape returns focus to the button. It opens and closes without motion.
      - Below 640 px the list spans the bar's width (8 px inset); from 640 px it is 320 px wide under the button.
    - Below 640 px the logo shows its mark only and the client select takes the free space. The pause switch shows its track and thumb (its name and state stay in `aria-checked` and the title), because the paused banner and the counters list say the state in words. The read-only pause keeps the state word and drops "AI work:" visually.
    - A client load error below 640 px is a danger dot and Retry; the sentence stays for screen readers.
- Left pane, 64 percent: the Living Office with a mode toggle Office | Flow, zoom and pan, replay scrubber at the bottom edge.
- Right pane, 36 percent: Director chat. Sticky composer at the bottom with attachments and slash shortcuts for `/client`, `/run`, `/approve`.
- Bottom ledger, collapsible, 160 px: the last 50 events as readable lines with role chips and timestamps.
- Agent panel: a right-side drawer over the Director when a role is clicked, with tabs Now, History, Outputs, Interactions, Cost (p1.agent_panel).
  - Opening: a click on a roster tile or a canvas name tag, or Enter on a focused roster role. The URL carries `?role=<key>&tab=<tab>`, so a reload restores the panel.
  - Keyboard: it is a non-modal dialog (`role="dialog"`, `aria-labelledby` the role name, no `aria-modal`), because the office and the Director stay usable beside it.
    - While focus is inside the panel, Escape closes it and Tab / Shift+Tab wrap around. Keys pressed outside the panel are never captured.
    - F6 (or Shift+F6) moves focus between the panel and the role's entry in the office list.
    - A user's open (or switching to another role) moves focus to the selected tab. A URL restore does not move focus.
    - Closing returns focus to the element that opened the panel, or to the role's list entry.
  - Motion: the drawer slides in from the inline end over `--dur-standard` only when the user opens it from closed. A role switch reuses the open drawer (only the ask form is keyed by role) and a URL restore appears without motion. Under reduced motion it always appears at once.
  - Placement: absolutely positioned at the inline end of the work area, as wide as the Director column (36 percent, at least 360 px), at `z-20` under the top bar's menus. In RTL it is on the left, the Director's side.
    - Below 1100 px it covers the whole work area. The Office/Director switch is hidden while it is open, and returns on close. Its content is capped at 720 px and centered.
  - Header: role glyph, localized name, persisted state, department, model (LTR in `bdi`), and the client scope. Before the panel's first read it is seeded from the office snapshot (name, department, state), so it never flashes empty.
  - Data: every tab is read from `GET /roles/{key}?tab=&client=<focus>`.
    - Persisted events of the role (`step.*`, `tool.invoked`, `handoff.created`, including handoffs to it) trigger a refetch, debounced by 400 ms with a 2 s maximum wait. Event rows are never used as data.
    - A tab switch keeps the previous tab's rows, dimmed with `aria-busy`, until the new read lands. A role or client change starts from a loading line.
    - One live region, a status line beside (not inside) the tablist, says "Updating" or why a refresh failed.
    - Errors: 404 reads "this role, or the client in focus, is not visible". The cost tab without `view-costs` says who can see costs, and the panel does not request it.
  - Colour: cyan only for live work, i.e. a running step's status and its last tool.
    - The selected tab's underline is `--text-1`.
    - Links are `--text-1` and underlined.
    - The submit button is neutral (`bg-raised`, `--line-strong` border).
    - Amber only for an approval owed.
    - Test mode, the AI pause and "not available" are neutral: `--text-2` on a dashed `--line-strong` border, never amber or red.
  - Content: tool names without the `mcp__orbit__` prefix (as on the office chips). Workflow and step names come from `workflow.*` (`ask_<role>` reads as "question to <role>") and `step.*`, never as codes. No ids in content. Times read as the time alone for today, else day and month (and year when not this year), with a Sorani month table when the engine has no `ckb` month names. Empty tabs are a title and one sentence, with no icon.
  - Tabs:
    - Now: step cards with status, workflow, client, step, started (only when started), attempt (only above 1), heartbeat, last tool, blocker in words, and approval owed.
    - History: a list with de-emphasized times, and "Load older steps" (the `before` cursor, one request at a time, pages merged by cursor).
    - Outputs:
      - `summary_for_next_role` is the lead paragraph (14 px, `--text-1`).
      - Fields are `dt`/`dd` with labels from `output.field.<key>` or the key in words, in `<bdi dir="auto">`.
      - Booleans read Yes/No and empty values read "None".
      - The raw JSON is in a collapsed `details`.
      - A cut output (a string, `truncated: true`) is shown as text with a dashed "Trimmed to 20 KB" marker.
    - Interactions: handoffs grouped by run, with the client once per run, each row "From/To <role>" plus "<from step> to <to step>". Arrows mirror in RTL. Consultations are a dashed "not available yet, arrives in a later release" note, not an empty list.
    - Cost: an Estimate chip with a full-sentence note, then month and today tiles, this month by model (a model-less row reads "Model not recorded") and recent rows. Amounts are prefixed with "≈". With no ledger rows the tab is text only, with no zero tiles.
  - Ask this role: a disclosure at the bottom of the drawer, up to 55 percent of its height (the tab body keeps at least 180 px).
    - It stays mounted while collapsed and is open by default while a question is being followed.
    - Without `control-ai` it explains that only the owner can ask.
    - When `role.ask.available` is false it shows a dashed "Not available for this role" note with the reason localized from `reason_code`. The English `reason` is for logs and is never shown.
    - Before submit, test mode ("creates a step that is blocked without running; no answer will be produced") and an unreachable agent service ("waits in the queue") are said in a neutral dashed line, and the button label says the same.
    - The form has a question field (1 to 2,000 characters, with a live count) and a client select (required; with "All clients" in focus it asks for a client first). Errors appear in an alert line, so the button is never disabled.
    - The draft, the unanswered send with its Idempotency-Key (stored before the POST and reused after a remount or reload), and the followed question are kept in sessionStorage as `orbit.ask.{draft,pending,followed}.<user>.<role>`, and cleared on sign-out.
    - After 201 the panel follows the step through `tab=step` (moving to `latest_attempt_step_id`), on each of its events. It shows queued, running with the last tool, blocked with its reason, ended without an answer, not visible (404), or completed.
    - The answer (text, confidence high/medium/low, sources by kind with fetch time, URLs as links) is shown only when a completed output matches `{answer, sources, confidence}`. Any other output is shown as recorded and labelled as not an answer.
    - "Stop this ask" asks for confirmation, then calls `POST /runs/{id}/stop` with one Idempotency-Key per run.

## Living Office art rules

- Projection: 2:1 isometric, authored as SVG in `frontend/src/office/art/` (geometry from `frontend/scripts/office-art.py`), rasterized to PixiJS textures at 2× for retina. The stage is cropped to the floor and its walls (984 × 568 logical px).
- Style: flat geometric with two-tone shading, limited palette per department, no outlines heavier than 1 px, soft ambient occlusion under furniture.
- Floor plan: five departments around a central corridor; Director's office top center; owner's desk bottom center; review table in Creative; production corner with a camera cart and an edit bay for the human team; Template Studio desk beside the Designer. Low back walls run along the two top edges; the Director's office is glazed. Desks in a row stand at least 1.5 grid units apart (Creative: a row of 2 behind a row of 3, offset by half a desk), so characters and tags never share a column. v0 status: the production corner is deferred to Phase 5 (the Producer sits beside the owner's desk until then; see LIMITATIONS).
- Identity props: one static prop per role on its desk, never a status: Director headset, Account Lead phone, Researcher stack of sources, Strategist roadmap card, Ads and Analytics bar chart, Creative Director swatch fan, Writer notebook, Localizer globe, Designer tablet, Template Studio layout cards, Quality Reviewer clipboard, Producer clapperboard. Plants are neutral grey-green.
- Characters: 48 px tall at 1×, geometric bodies, department-colored accents, 6 sprite states: idle, working, reviewing, walking, blocked, celebrating-complete. Avatar portrait in panels is an SVG with the same identity.
- Overlays in DOM, positioned over the canvas: name tags, status rings, tool chips, subagent markers with counts, approval badges, blocked markers. Text never rendered inside the canvas. Overlays appear only once the canvas is ready.
- Name tags: idle roles show a 6 px department tick with no text; roles with an open step, and the hovered or keyboard-focused role, show the short label (`role.<key>.short`) with a 2 × 10 px department bar and a state dot. No width cap. Each role has one vertical tag stack: the tag (with its blocked "!" or paused icon), then the tool chip, then the "approval owed" chip. A collision pass after every render keeps station labels fixed and nudges stacks up until no two overlap.
- Status: a halo around the head (feet y −44), never on furniture. Working: 2 px accent with one pulse at `--dur-office`; queued: dashed; blocked: 2 px danger; paused (blocked only by the AI pause): dashed neutral with an SVG pause icon in a 16 px disc. Dots: idle hollow, queued half filled, working solid accent, blocked solid danger. No overlay text below 12 px.
- Chip arrival: `.chip-arrive`, an accent wash over `--dur-standard` (240 ms) ending on the chip's own background.
- Station labels: `text-ink-2` on a `bg-canvas/70` pill.
- Direction: the canvas never mirrors; every overlay chip takes the page direction (`dir` per locale), only the tool name inside the tool chip stays left-to-right. In Sorani and Arabic the tag's dot sits to the right of the name.
- Quiet state: when no role is active, the pane says "No steps running. The office updates when a run starts." The run list shows three runs and a "+N more" chip instead of a clipped row.
- Movement: only between anchors on a precomputed path graph, triggered by events, 900 ms. Dossier handoff is a sliding card between desks, 400 ms: neutral paper (`#E8E2D4`) with a 2 px stripe in the sender's department hue; it reports done in the frame it hides. Only events that arrived live animate or are announced; backfilled and history rows, and anything at or below the snapshot the page mounted with, change state silently.
- Screens on desks show the current artifact thumbnail from `artifact.created` events.
- Accessibility: a hidden DOM list mirrors the office state for screen readers; keyboard focus cycles roles; Enter opens the panel. The list uses a roving tabindex: arrow keys move through roles in seat order (Home, End), and the focused role is mirrored on its canvas tag with a 2 px accent outline. Enter, or a click on a tile or canvas tag, opens the agent panel for that role.
- No WebGL: the stage is hidden and the list is shown visibly, with the reason.

## Director chat

- Message types: text, run card, concept cards (3-up), approval card with Approve, Reject, Revise, Discuss, design preview with sizes, storyboard strip, source list, timeline, chart (Recharts), production brief, budget request, blocker card.
- Cards are rendered from structured tool results, never parsed from prose.
- Streaming text uses the SDK's partial messages. Tool activity appears as a compact "working" line that links to the event in the ledger.
- Every card with data shows its row references on hover.
- As built (p1.director, p1.approval; `frontend/src/ui/shell/DirectorPane.tsx`, `frontend/src/ui/director/`, state in `frontend/src/state/director.ts` and `DirectorProvider.tsx`):
  - Data: the conversation is rebuilt from `GET /director/turns` (oldest first) and follows `director.delta` on `private-director.{user_id}`. Text chunks are shown in `seq` order, parts of one `seq` in `part` order, each (seq, part) once. A delta received before a history read was sent is inside that read's `reply_text`; one received while the read was in flight counts as included when the reply ends with it (exact once the turn carries `last_delta_seq`). An ended turn shows its stored copy only. A missed `seq`, an omitted or unreadable card, an ended status or a re-subscription re-reads the history. The provider sits above both panes, so the narrow Office/Director switch keeps the stream.
  - Cards render only from their Zod schemas (`frontend/src/api/director.ts`, mirroring `DirectorCardSchema`): status (role states, runs active, approvals waiting, AI paused), run (action, workflow, client, status, outcome, steps with role chip, attempt and approval owed), approval, sources (kind, label, fetch time; only `http(s)` URLs are links; a dashed note when the search is a stub), alerts (blockers in words), system. A card that fails its schema is a dashed "could not be shown" line, never a guess.
  - System cards (test mode, not connected, unreachable, busy, failed, interrupted, deadline, AI paused) are neutral: `--text-2` on a dashed `--line-strong` border, a localized title by code, then Laravel's sentence as written (`lang="en"`, left to right) and "Recorded by Orbit". A test-mode card carries a dashed "Test mode" chip. A failed or interrupted turn without a system card shows Laravel's `error.message`, never agent text; failed is the only red state.
  - Header: a readiness mark from Laravel's own check (`GET /roles/director`, `role.ask.agent`): "Connected" with a small `--ok` dot, or a dashed neutral "Test mode" / "Agent service unreachable". Nothing when it cannot be read.
  - Composer: sticky at the bottom; a text field (1 to 4,000 characters, live count, Enter sends, Shift+Enter is a new line, never while an input method composes), Attach, Send. Before sending, a dashed neutral line says what a message will meet (AI paused, test mode, unreachable) and the Send label says it too ("Send (test mode, no answer)"). While a turn is open a line says the Director is answering and an Interrupt button sits beside Send (one Idempotency-Key per turn). Errors are an alert line; `turn_in_progress` and throttling are worded, others show Laravel's message. The draft (text and attachments) and the unanswered send's Idempotency-Key are kept in sessionStorage per user (`orbit.director.{draft,pending}.<user>`), cleared on sign-out.
  - Attachments: a popover of what this page shows, grouped Clients, Runs in progress (with client and start time), Steps (from run cards and approvals) and Approvals waiting; at most five, as removable chips. An attachment that is no longer listed reads "no longer listed".
  - Approvals waiting: a section at the top of the pane (amber title, count) from the office snapshot's `pending_approvals` and the `approval.*` events after it. One waiting approval opens as its card; several are rows with "Review". The owner-desk badge on the canvas and the "approvals waiting" entry of the office list open it (below 1100 px they switch to the Director tab and close the agent panel) and move focus to its title.
  - Approval card: amber border (an approval owed), title "Approval: <kind>", status, summary (`bdi`), from role, client, step, requested time, revision round. Approve, Reject, Revise as neutral buttons plus "Discuss with the Director" (adds it to the draft as an attachment). Reject and Revise open a form with a localized reason select (the nine reason codes) and a required note (up to 2,000 characters, live count); errors appear in an alert line, buttons are never disabled. Every decision asks for confirmation in words first ("Reject this brief? Its run ends as rejected..."). The Idempotency-Key is stored before the request (`orbit.approval.pending.<user>.<approval>`) and reused after a lost answer or reload; the answer is kept (`orbit.approval.result...`) and shown: decision, run outcome or run status, and "a new attempt is queued" for a revise. Without the permission, or with no `actions` offered, a dashed line says the role can see but not decide. A card in the chat that is no longer pending reads its decision from `approval.recorded` events, else "Decided; no longer waiting".
  - Agent panel: a Now-tab step that owes an approval and has an `approval_id` has a "Decide" disclosure with the same card.
  - Accessibility: the conversation is an ordered list; turn status changes are announced once in a polite status line, not per streamed word. Mixed-direction text uses `bidi-plain` and `dir="auto"`; the pane mirrors in Sorani and Arabic.
  - Not built yet: concept cards, design previews, storyboard, timeline, charts, production brief and budget request cards (no tool returns them yet); the "working" tool line (the delta stream carries no tool activity); slash shortcuts.

## Module pages

Clients, Client Knowledge, Agents, Runs and Workflows, Research, Opportunities, Occasions, Strategy, Calendar, Creative Studio, Template Studio, Production, Videographer, Editor, QA, Approvals, Publishing, Advertising, Analytics, Reports, Archive, Execution History, Feedback and Lessons, Integrations, Costs, Evals, Security, Settings. Navigation groups them into Work, Clients, Studio, Production, Growth, System. Each page has an empty state that explains what will appear and why, never a dummy chart.
Clients, Client Knowledge, Agents, Runs and Workflows, Research, Opportunities, Strategy, Calendar, Creative Studio, Template Studio, Production, Videographer, Editor, QA, Approvals, Publishing, Advertising, Analytics, Reports, Archive, Execution History, Feedback and Lessons, Integrations, Costs, Security, Settings, Client Review (the client viewer's review packs). Navigation groups them into Work, Clients, Studio, Production, Growth, System. Each page has an empty state that explains what will appear and why, never a dummy chart.

## Responsive

Desktop first. Below 1100 px viewport the Director becomes a full-screen tab. The top bar collapses its counters below 1024 px and goes to its narrow layout below 640 px (see "Narrow top bar"). The office pane (`#office-stage`) is a size container: the canvas shows when the pane is at least about 860 px wide, otherwise the office is the card list with the same states. So at 1440 (pane about 865 px) and at 1099 (Director tabbed, pane about 1011 px) the canvas shows, and at 1100 to about 1290 (two panes, pane under 860 px) the list does. Mobile is read and approve only.

## Localization

`lang/en`, `lang/ckb`, `lang/ar`. Layout mirrors with `dir="rtl"` for ckb and ar. Logical CSS properties only. Office canvas does not mirror; its overlays do.
## Full-page office

`/?office=full` opens the office using the page width without the navigation rail,
global top bar, Director pane or event ledger. Keep the pause banner, office/flow/
replay controls, accessible roster and agent panel. Compact controls provide a
return to the command center, a Director toggle and user-initiated browser full
screen where supported. Login must retain the full-page destination. Browser full
screen is optional and requires the person's click; Escape exits it normally.
In full-page mode, a wide-screen agent panel docks beside the office instead of
covering its canvas. Keep the owner's AI-work switch in the compact
controls. A recorded `definition_missing` block must explain that the older run's
workflow is unavailable and link to its run history; do not imply API credentials
are needed, clear the historical block, or automatically retry it.

## Office atmosphere

The office has cosmetic random behavior and expressive employees. Ambient gestures (coffee, stretching, looking around), a
decorative office cat, lighting and room details are presentation only. They never
create events, tool calls, work states, handoffs, completion, or invented speech.
Typing requires a persisted working state. Frustration is a cartoon expression
for an actual blocked/failed role, or a fidget after a working state has remained
visible for two minutes; it never labels a role stuck solely because of elapsed
time. Pause-only blocking stays calm. Ambient figures stay at their true anchors.

Atmosphere is locally toggleable, visibly labelled as decorative, and respects
reduced motion. Stop the animation ticker when the tab is hidden, motion is off
and no real transition is playing, and on teardown. No server/API/DB changes.
Preserve full-page launch, role panels, real statuses and accessible DOM roster.
