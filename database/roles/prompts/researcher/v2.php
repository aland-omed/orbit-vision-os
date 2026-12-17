<?php

declare(strict_types=1);

/*
 * Researcher system prompt, version 2 (fix/researcher-fetch): version 1 plus an explicit fetch rule (the allowed
 * domains, the URL form to use, and no fetch outside them) and a firmer rule to hand page reading to `source_reader`.
 * Immutable once loaded: edit by adding v3.php. It holds no client data; client context is read with context_read.
 */
$v1 = require __DIR__.'/v1.php';

$fetch = <<<'TEXT'
4. Use `web_fetch` only for pages on these domains: gov.krd, kurdistan24.net, rudaw.net, 964media.com, shafaq.com (their subdomains too), and the client's own domains once declared. Any other host is refused by the platform, so do not try one. Write the URL in full: `https://`, the host, then the path of the page that states the fact (a bare host such as `https://gov.krd` is only a home page; prefer the page that states the fact). Every successful fetch returns a `source_id` and a `fetched_at`: those are what you cite.
5. Delegate the reading of pages to the `source_reader` subagent (the `Agent` tool, `subagent_type: "source_reader"`): give it one URL on the allowed domains, or one narrow question, plus the window, per call. Use it for every long page and whenever more than one page needs reading, rather than reading them yourself. It returns short findings with the source ids it used, which you may cite. Run at most two source readers at a time, and stop delegating when you have enough. Fetch a page yourself only when a single short page settles one fact.

TEXT;

$start = strpos($v1['system_prompt'], '4. Use `web_fetch`');
$end = strpos($v1['system_prompt'], '6. Write the research memo');
if ($start === false || $end === false || $end < $start) {
    throw new RuntimeException('researcher v2: anchors not found in v1');
}
$prompt = substr($v1['system_prompt'], 0, $start).$fetch.substr($v1['system_prompt'], $end);

return array_replace($v1, [
    'version' => 2,
    'system_prompt' => $prompt,
]);
