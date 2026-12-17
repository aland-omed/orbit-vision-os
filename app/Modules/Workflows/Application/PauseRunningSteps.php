<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Infrastructure\InterruptAgentStep;
use App\Modules\Workflows\Infrastructure\RunStep;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The emergency stop reaches running work (review M1): while `ai_paused` is set, every running step
 * is blocked with reason `paused`, its tokens are revoked, and its session is interrupted. A
 * session's spend stays reserved until its late completion reports it. Safe to run twice.
 */
final readonly class PauseRunningSteps
{
    public function __construct(private DatabaseScope $scope, private BlockStep $block) {}

    /**
     * @param  string|null  $clientId  one paused client's running steps only (security review M2);
     *                                 null for the global pause
     * @return list<string> ids of the steps paused
     */
    public function handle(?string $clientId = null): array
    {
        if ($clientId === null && ! (bool) (SystemFlag::query()->find('ai_paused')?->value['paused'] ?? false)) {
            return [];
        }
        if ($clientId !== null && ! $this->scope->runAsOwner(fn (): bool => Client::query()->whereKey($clientId)->whereNotNull('ai_paused_at')->exists())) {
            return [];
        }
        $running = $this->scope->runAsOwner(fn (): array => RunStep::query()->where('status', StepStatus::Running->value)
            ->when($clientId !== null, fn ($q) => $q->where('client_id', $clientId))->pluck('id')->all());
        $detail = ['reason' => $clientId === null ? 'ai_paused' : 'client_paused'];
        $summary = $clientId === null ? 'paused by the owner' : 'paused by the owner for this client';
        $paused = [];
        foreach ($running as $id) {
            $start = DB::transaction(fn (): ?int => $this->scope->runAsOwner(function () use ($id, $detail, $summary): ?int {
                $step = RunStep::query()->lockForUpdate()->find((string) $id);
                if ($step === null || $step->stepStatus() !== StepStatus::Running) {
                    return null;
                }
                DB::update('update capability_tokens set revoked_at = ? where step_id = ? and revoked_at is null', [CarbonImmutable::now()->utc()->format('Y-m-d H:i:s.u\Z'), $step->id]);
                $this->block->handle($step, 'paused', "Step {$step->key} {$summary}", $detail);

                return $step->start_count;
            }));
            if ($start !== null) {
                $paused[] = (string) $id;
                InterruptAgentStep::dispatch((string) $id, $start);
            }
        }

        return $paused;
    }
}
