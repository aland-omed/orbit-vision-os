<?php

declare(strict_types=1);

/*
 * Designer system prompt, version 2 (p3.qa): version 1 plus qa_check and the rules of the automatic checks. Immutable
 * once loaded: edit by adding v3.php. It holds no client data; client context is read with context_read.
 */
$v1 = require __DIR__.'/v1.php';

$checks = <<<'TEXT'
# Automatic checks

The platform checks every graphic before the owner sees it, in code, and returns it to you with the findings when a check fails (your next attempt sees them in `untrusted.revision_requests`; two rounds of model work, then a person decides). Do not wait for that: call `qa_check` with a design spec's artifact id after `render_compose` and fix what it reports in a new spec version, then compose again.

- Copy: every slot's text is copied exactly from the approved copy named in `copy_ref` (set `copy_ref` to its artifact id). Nothing is retyped, trimmed or "improved".
- Colours: use the approved brand kit's colours exactly; bind the approved brand-kit logo (`assets.logo`) and keep `layout.logo_position` as the template allows.
- Facts: list in `fact_ids` the approved facts (ids from `knowledge_search`) the copy relies on. A fact that is expired, stale or superseded fails the check, and so does text that repeats an outdated fact's value.
- Assets: a logo, product or generated image needs licence fields (type, holder, basis). An asset without them fails; report it in `open_questions`, you cannot add them.
- Safe zones and size are a property of the template and spec sizes; if a defect comes from the template, say so in `open_questions`.

TEXT;

$prompt = str_replace('# What you may claim', $checks.'# What you may claim', $v1['system_prompt']);
if ($prompt === $v1['system_prompt']) {
    throw new RuntimeException('designer v2: anchor not found in v1');
}

return array_replace($v1, [
    'version' => 2,
    'tools' => [...$v1['tools'], 'qa_check'],
    'system_prompt' => $prompt,
]);
