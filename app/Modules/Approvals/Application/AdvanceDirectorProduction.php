<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Application;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Application\StartWorkflowRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Recoverable sweep; work is bounded by the approved plan and normal per-run budgets. */
final readonly class AdvanceDirectorProduction
{
    public function __construct(private DatabaseScope $scope, private DirectorApprovalPolicy $policy, private StartWorkflowRun $start) {}

    /** Starts at most ten committed continuations; approval QA runs in separate jobs. */
    public function handle(): int
    {
        return $this->scope->runAsOwner(function (): int {
            $startedCount = 0;
            if (! $this->policy->active() || (SystemFlag::query()->find('ai_paused')?->value['paused'] ?? false) === true) {
                return $startedCount;
            }
            $ids = DB::table('workflow_continuations')->where('status', 'pending')
                ->whereIn('client_id', Client::query()->where('status', 'active')->whereNull('ai_paused_at')->select('id'))
                ->where(fn ($q) => $q->whereNull('last_attempt_at')->orWhere('last_attempt_at', '<', now()->subMinute()))
                ->orderByRaw('last_attempt_at asc nulls first')->orderBy('created_at')->orderBy('id')->limit(10)->pluck('id');
            foreach ($ids as $id) {
                try {
                    $started = DB::transaction(function () use ($id): bool {
                        $row = DB::table('workflow_continuations')->where('id', $id)->lockForUpdate()->first();
                        if ($row === null || $row->status !== 'pending' || ! $this->policy->active()) {
                            return false;
                        }
                        if (! is_string($row->client_id)) {
                            throw new \UnexpectedValueException('Continuation has no client ID.');
                        }
                        $client = Client::query()->findOrFail($row->client_id);
                        if (! $this->policy->unpaused($client)) {
                            return false;
                        }
                        $trigger = json_decode($row->trigger, true, 512, JSON_THROW_ON_ERROR);
                        $run = $this->start->handle($row->definition_key, $client, $trigger, $row->idempotency_key, 'role:director');
                        DB::table('workflow_continuations')->where('id', $id)->update([
                            'status' => 'started', 'target_run_id' => $run->id, 'attempts' => $row->attempts + 1,
                            'last_error' => null, 'last_attempt_at' => now(), 'updated_at' => now(),
                        ]);

                        return true;
                    });
                    $startedCount += (int) $started;
                } catch (Throwable $e) {
                    // No prompts, client facts or provider secrets in error storage/logging.
                    DB::table('workflow_continuations')->where('id', $id)->where('status', 'pending')->update([
                        'attempts' => DB::raw('attempts + 1'), 'last_attempt_at' => now(),
                        'last_error' => class_basename($e), 'updated_at' => now(),
                    ]);
                    Log::warning('production continuation deferred', ['continuation_id' => $id, 'error_class' => $e::class]);
                }
            }

            return $startedCount;
        });
    }
}
