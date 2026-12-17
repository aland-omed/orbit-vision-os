<?php

declare(strict_types=1);

/*
 * The agency-wide occasion registry (p1.roles_v0), loaded into `occasions` by LoadOccasions (the
 * seeder). Each entry needs a source on the web domain policy (config/orbit/research_sources.php),
 * the date a person checked it and who that was; LoadOccasions refuses anything else.
 *
 * Shape of an entry:
 *   [
 *       'tier' => 'krg',                       // international, iraq, krg, religious, commercial, city
 *       'name' => '...',
 *       'date_rule' => ['kind' => 'fixed', 'month' => 3, 'day' => 21],
 *                   // or ['kind' => 'dated', 'dates' => ['YYYY-MM-DD']]
 *                   // or ['kind' => 'hijri', 'month' => 10, 'day' => 1] (requires_announcement true)
 *       'requires_announcement' => false,
 *       'source_url' => 'https://gov.krd/...', // the page that states the date
 *       'checked_at' => 'YYYY-MM-DD',          // when the person read that page
 *       'verified_by' => 'Name of the person',
 *       'notes' => null,
 *   ],
 *
 * The list is empty on purpose. The phase plan asks for 15 entries "from docs/LIMITATIONS.md
 * sources", but the repository names only the source domains (gov.krd and four news sites) and the
 * rule that KRG holidays are announced on gov.krd, with Eid dates the evening before; it states no
 * occasion with a date and a page that confirms it. Seeding dates from memory would put unsourced
 * dates in front of the Researcher as verified rows (docs/PRINCIPLES.md rule 6), so no entry is seeded until a
 * person checks each one against its page. The candidate list waiting for that check is in
 * docs/LIMITATIONS.md ("Occasion registry seed").
 */
return [];
