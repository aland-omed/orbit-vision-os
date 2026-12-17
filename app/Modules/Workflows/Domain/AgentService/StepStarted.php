<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain\AgentService;

/** The agent service accepted a step and opened an SDK session. */
final readonly class StepStarted
{
    public const SESSION_PATTERN = '/^[A-Za-z0-9._:-]{1,128}$/';

    public function __construct(public string $sessionId, public ?string $model) {}
}
