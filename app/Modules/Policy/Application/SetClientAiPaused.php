<?php

declare(strict_types=1);

namespace App\Modules\Policy\Application;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Infrastructure\ApplyAiPause;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Pauses or resumes one client's AI work (`clients.ai_paused_at`) and records `client.ai_paused` or
 * `client.ai_resumed` in the same transaction, event last. Setting the state it already has changes
 * nothing and records nothing. Enforcement reads the flag: the agent's policy gate denies tool
 * calls with `paused` (through `GET /internal/v1/policy/state`), the dispatcher starts no queued
 * step of a paused client, heartbeats answer 409 `paused`, and after commit ApplyAiPause blocks
 * and interrupts the client's running steps (reason `paused`), or re-queues them on resume.
 */
final readonly class SetClientAiPaused
{
    public function __construct(private DatabaseScope $scope, private RecordEvent $recordEvent) {}

    /** @return bool true when this call changed the state */
    public function handle(string $clientId, bool $paused, User $by): bool
    {
        return DB::transaction(fn (): bool => $this->scope->runAsOwner(function () use ($clientId, $paused, $by): bool {
            $client = Client::query()->lockForUpdate()->findOrFail($clientId);
            if (($client->ai_paused_at !== null) === $paused) {
                return false;
            }
            $client->update(['ai_paused_at' => $paused ? CarbonImmutable::now() : null, 'ai_paused_by' => $paused ? $by->id : null]);
            $this->recordEvent->handle(new EventData(
                type: $paused ? EventType::ClientAiPaused : EventType::ClientAiResumed,
                actor: "user:{$by->id}",
                summary: mb_substr(($paused ? 'AI paused for ' : 'AI resumed for ').$client->name, 0, 200),
                source: EventSource::Human,
                payload: ['client_id' => $client->id, 'paused' => $paused],
                clientId: ClientId::fromString($client->id),
            ));

            // After commit: block and interrupt the client's running steps, or re-queue them (M2).
            DB::afterCommit(fn () => ApplyAiPause::dispatch($paused, $client->id));

            return true;
        }));
    }
}
