<?php

declare(strict_types=1);

namespace App\Modules\Costs\Domain;

use Carbon\CarbonImmutable;

/**
 * A provider's own usage report for a period (the Anthropic usage report, OpenAI usage data). The
 * reconciliation compares it with the ledger estimate. An adapter that cannot read a report says
 * `not_configured` with the reason; it never returns a number it did not read.
 */
interface UsageReportSource
{
    /** @return array{state: 'ok', usd: string}|array{state: 'not_configured', reason: string} */
    public function report(string $provider, CarbonImmutable $from, CarbonImmutable $to): array;
}
