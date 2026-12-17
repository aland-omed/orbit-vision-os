<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Domain;

use App\Modules\Integrations\Domain\Platform;
use App\Modules\Shared\Domain\Refusal;
use Carbon\CarbonImmutable;

/**
 * One platform's publishing API. `plan()` is pure: it lists the calls `publish()` would make, with
 * no token, and is what test mode records. `publish()` performs them and is reached only through
 * `PublishPublication`, after the gate and the mode check.
 */
interface PublishAdapter
{
    public function platform(): Platform;

    /** @return list<string> */
    public function formats(): array;

    /** @throws Refusal when the platform cannot take the post at that time */
    public function assertSchedulable(string $format, CarbonImmutable $scheduledFor, CarbonImmutable $now): void;

    /** @return list<array{step: string, method: string, url: string, body: array<string, mixed>}> */
    public function plan(PublishRequest $request): array;

    /**
     * @param  callable(string): void  $onContainer  stores a created container id so a retry resumes
     * @param  (callable(): void)|null  $mayProceed  re-checks the emergency stop; called immediately before the call that makes the post public and throws PublishHeld when stopped
     *
     * @throws TransportFailure
     * @throws PlatformRejected
     */
    public function publish(PublishRequest $request, string $accessToken, ?string $resumeContainerId, callable $onContainer, ?callable $mayProceed = null): PublishOutcome;
}
