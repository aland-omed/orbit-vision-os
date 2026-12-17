<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Infrastructure;

use App\Modules\Workflows\Application\PauseRunningSteps;
use App\Modules\Workflows\Application\ResumePausedSteps;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Dispatched by SetAiPaused after commit: pausing blocks and interrupts running steps, resuming
 * re-queues the steps the pause blocked. Both read the current flag, so a stale copy is a no-op.
 */
final class ApplyAiPause implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [1, 5, 15];

    /** @param string|null $clientId one client's pause (security review M2); null for all AI */
    public function __construct(public readonly bool $paused, public readonly ?string $clientId = null) {}

    public function handle(PauseRunningSteps $pause, ResumePausedSteps $resume): void
    {
        $this->paused ? $pause->handle($this->clientId) : $resume->handle($this->clientId);
    }

    public function failed(Throwable $e): void
    {
        Log::error('applying the AI pause failed', ['paused' => $this->paused, 'error_class' => $e::class]);
    }
}
