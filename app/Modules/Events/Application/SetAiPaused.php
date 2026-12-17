<?php

declare(strict_types=1);

namespace App\Modules\Events\Application;

use App\Modules\Director\Application\PauseDirectorTurns;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Workflows\Infrastructure\ApplyAiPause;
use Illuminate\Support\Facades\DB;

/**
 * The emergency stop. Sets `system_flags.ai_paused` and records `system.ai_paused` or
 * `system.ai_resumed` in the same transaction (event last). Setting the state it already has
 * changes nothing and records nothing. Enforcement reads the flag (policy gate rule 6, dispatcher,
 * heartbeat); after commit ApplyAiPause blocks and interrupts running steps, or re-queues them.
 */
final readonly class SetAiPaused
{
    public function __construct(private RecordEvent $recordEvent) {}

    public function handle(bool $paused, User $by): bool
    {
        return DB::transaction(function () use ($paused, $by): bool {
            // Ensure the row exists before locking it, so two first-ever pauses cannot both pass.
            SystemFlag::query()->insertOrIgnore(['key' => 'ai_paused', 'value' => json_encode(['paused' => false]), 'created_at' => now(), 'updated_at' => now()]);
            $flag = SystemFlag::query()->lockForUpdate()->find('ai_paused');
            if ((bool) ($flag?->value['paused'] ?? false) === $paused) {
                return $paused;
            }
            SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => $paused], 'updated_by' => $by->id]);
            $this->recordEvent->handle(new EventData(
                type: $paused ? EventType::SystemAiPaused : EventType::SystemAiResumed,
                actor: "user:{$by->id}",
                summary: $paused ? "AI paused by {$by->name}" : "AI resumed by {$by->name}",
                source: EventSource::Human,
            ));
            DB::afterCommit(fn () => ApplyAiPause::dispatch($paused));
            if ($paused) {
                // Open Director turns end now and lose their tokens (security review M1).
                DB::afterCommit(fn () => app(PauseDirectorTurns::class)->handle());
            }

            return $paused;
        });
    }
}
