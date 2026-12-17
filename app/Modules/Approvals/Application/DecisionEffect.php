<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Application;

use App\Modules\Events\Domain\EventData;
use App\Modules\Workflows\Infrastructure\RunStep;

/** What one decision did to its run: the run event to record, the revise attempt, extra events. */
final readonly class DecisionEffect
{
    /**
     * @param  list<EventData>  $events  recorded after `approval.recorded`, before the run event
     * @param  array<string, int>  $interrupt  running steps to interrupt after commit: id => start count
     */
    public function __construct(public ?EventData $runEvent = null, public ?RunStep $nextStep = null, public array $events = [], public array $interrupt = []) {}
}
