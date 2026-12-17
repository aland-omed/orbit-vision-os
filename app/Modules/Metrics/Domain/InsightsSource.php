<?php

declare(strict_types=1);

namespace App\Modules\Metrics\Domain;

use App\Modules\Publishing\Domain\PlatformRejected;
use App\Modules\Publishing\Domain\TransportFailure;
use App\Modules\Publishing\Infrastructure\Publication;

/** Where a window's numbers come from. `label()` is stored with every row. */
interface InsightsSource
{
    /** @return 'live'|'recorded_fixture' */
    public function label(): string;

    /**
     * @return array<string, float>
     *
     * @throws TransportFailure
     * @throws PlatformRejected
     */
    public function fetch(Publication $publication, InsightWindow $window): array;
}
