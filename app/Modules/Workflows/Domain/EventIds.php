<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain;

use Ramsey\Uuid\Uuid;

/**
 * Deterministic event ids for lifecycle facts that happen once per subject (a step starting, a run
 * being created), so an action that runs twice records the event once (RecordEvent ignores a
 * repeated id).
 */
final class EventIds
{
    /** Fixed namespace for Orbit lifecycle events (random, generated once). */
    private const NAMESPACE = '6f1d2a0e-55b4-4c1a-9a3e-0b7c4d8e2f61';

    public static function for(string $subject, string $fact): string
    {
        return Uuid::uuid5(self::NAMESPACE, "{$subject}:{$fact}")->toString();
    }
}
