<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\AgentService\AgentReadiness;
use App\Modules\Workflows\Domain\AgentService\AgentService;
use App\Modules\Workflows\Domain\AskUnavailable;
use App\Modules\Workflows\Domain\AskUnavailableReason;
use App\Modules\Workflows\Domain\InvalidWorkflowDefinition;
use App\Modules\Workflows\Domain\RoleCatalog;
use App\Modules\Workflows\Domain\WorkflowDefinition;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\StoredWorkflowDefinition;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use App\Modules\Workflows\Infrastructure\WorkflowRun;

/**
 * "Ask this role" (p1.agent_panel): a one-step run of the role's `ask_{role}` definition, created
 * through StartWorkflowRun like any other run. The owner's question is part of the run trigger, so
 * the context pack carries it in its `untrusted` section (BuildContextPack) as a person's text,
 * never as instructions. Nothing here starts the step: the dispatcher does, with its pause, budget
 * and test-mode gates. Idempotent on the caller's key, scoped to the asking user.
 */
final readonly class AskRole
{
    public const QUESTION_MAX = 2000;

    public function __construct(
        private DatabaseScope $scope,
        private StartWorkflowRun $start,
        private WorkflowDefinitions $definitions,
        private AgentService $agent,
    ) {}

    /** @return array{run: WorkflowRun, step: RunStep} */
    public function handle(string $roleKey, Client $client, string $question, string $idempotencyKey, User $user): array
    {
        $definition = $this->definition($roleKey);
        $trigger = ['kind' => 'ask', 'by' => "user:{$user->id}", 'role' => $roleKey, 'question' => $question];
        // Namespaced per user and hashed, so it fits the run key column whatever the header holds.
        $runKey = "ask:{$user->id}:".hash('sha256', $idempotencyKey);

        $run = $this->start->handle($definition->key, $client, $trigger, $runKey, "user:{$user->id}", $user->id);
        $step = $this->scope->runAsOwner(fn (): RunStep => RunStep::query()
            ->where('run_id', $run->id)->where('key', $definition->steps[0]->key)->orderBy('attempt')->firstOrFail());

        return ['run' => $run, 'step' => $step];
    }

    /**
     * Whether the panel can offer the ask, and what will happen to it: `agent` is the dispatcher's
     * own readiness check (AgentService::readiness), so `test_mode` says up front that an ask
     * would be blocked in labelled test mode.
     *
     * @return array{available: bool, reason_code: string|null, reason: string|null, test_mode: bool, agent: string}
     */
    public function availability(string $roleKey): array
    {
        try {
            $this->definition($roleKey);
            $state = ['available' => true, 'reason_code' => null, 'reason' => null];
        } catch (AskUnavailable $e) {
            $state = ['available' => false, 'reason_code' => $e->reason->value, 'reason' => $e->getMessage()];
        }
        $readiness = $this->agent->readiness();

        return $state + ['test_mode' => $readiness === AgentReadiness::TestMode, 'agent' => $readiness->value];
    }

    /** The active ask definition, refused unless it is exactly one step of this role. */
    private function definition(string $roleKey): WorkflowDefinition
    {
        $excluded = RoleCatalog::askExcluded($roleKey);
        if ($excluded !== null) {
            throw new AskUnavailable(...$excluded);
        }
        $key = RoleCatalog::askDefinitionKey($roleKey);

        return $this->scope->runAsOwner(function () use ($key, $roleKey): WorkflowDefinition {
            if (! StoredWorkflowDefinition::query()->where('key', $key)->where('active', true)->exists()) {
                throw new AskUnavailable(AskUnavailableReason::DefinitionInactive, "No active {$key} definition; run php artisan orbit:workflows:load.");
            }
            try {
                // The newest active version only; one the current rules refuse (an ask without
                // read-only scopes) does not parse and is never used, whatever else is active.
                $definition = $this->definitions->latestActive($key);
            } catch (InvalidWorkflowDefinition) {
                throw new AskUnavailable(AskUnavailableReason::DefinitionInvalid, "The active {$key} version fails the definition rules; run php artisan orbit:workflows:load.");
            }
            if (count($definition->steps) !== 1 || $definition->steps[0]->role !== $roleKey || $definition->steps[0]->scopes === null) {
                throw new AskUnavailable(AskUnavailableReason::DefinitionInvalid, "The {$key} definition must be one read-only step of the {$roleKey} role.");
            }

            return $definition;
        });
    }
}
