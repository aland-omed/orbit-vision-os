<?php

declare(strict_types=1);

namespace App\Modules\Policy\Application;

use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use InvalidArgumentException;

/** Existing, versioned unavailable branch; no new provider permission. */
final readonly class OptionalImagery
{
    public const NOTICE = 'Image generation is unavailable under the current subscription-only policy. Take the existing not_configured branch: preserve the prior spec, return candidates=[], chosen_asset_id=null and zero image spend. Report availability in image_status, not as an open creative question. Keep genuine unresolved decisions in open_questions. Never invent an image. Downstream composition must still refuse a required missing asset.';

    public function __construct(private WorkflowDefinitions $definitions) {}

    public function mayOmit(RunStep $step): bool
    {
        if (config('orbit.execution_mode') !== 'subscription_only' || config('orbit.native_subscriptions_enabled') !== true || $step->key !== 'imagery') {
            return false;
        }
        $run = WorkflowRun::query()->findOrFail($step->run_id);
        if (! in_array($run->definition_key, ['graphic', 'carousel'], true) || $run->definition_version !== 2) {
            return false;
        }
        try {
            $definition = $this->definitions->stepFor($step);

            return in_array('not_configured', $definition->outputSchema['properties']['image_status']['enum'] ?? [], true);
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
