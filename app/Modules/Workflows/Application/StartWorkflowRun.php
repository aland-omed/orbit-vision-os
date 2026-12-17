<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\EventIds;
use App\Modules\Workflows\Domain\RunStatus;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Domain\WorkflowDefinition;
use App\Modules\Workflows\Infrastructure\DispatchReadySteps;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Creates a run of the latest active version of a definition: the run (`queued`), one step row per
 * definition step (`queued` when it has no inputs, else `pending`), the dependency edges, and the
 * `run.created` and `step.queued` events. Idempotent on the idempotency key: a repeat returns the
 * existing run and records nothing. The dispatcher is woken after commit.
 */
final readonly class StartWorkflowRun
{
    public function __construct(private DatabaseScope $scope, private RecordEvent $recordEvent, private WorkflowDefinitions $definitions) {}

    /**
     * @param  array<string, mixed>  $trigger  what asked for the run (kind, by, parameters such as the window)
     * @param  string  $actor  `user:<id>`, `role:director` or `system`
     */
    public function handle(string $definitionKey, ?Client $client, array $trigger, string $idempotencyKey, string $actor = 'system', ?string $createdBy = null): WorkflowRun
    {
        if (str_starts_with($definitionKey, WorkflowDefinition::TESTING_PREFIX)) {
            throw new InvalidArgumentException("Workflow {$definitionKey} is a testing definition; only the local office test endpoint starts it.");
        }

        return $this->create($definitionKey, $client, $trigger, $idempotencyKey, $actor, $createdBy);
    }

    /**
     * Starts a run of a `testing_*` definition: used only by the local office test endpoint
     * (docs/API-CONTRACTS.md A.1). Any other key is refused.
     *
     * @param  array<string, mixed>  $trigger
     */
    public function handleTesting(string $definitionKey, Client $client, array $trigger, string $idempotencyKey, string $actor, ?string $createdBy = null): WorkflowRun
    {
        if (! str_starts_with($definitionKey, WorkflowDefinition::TESTING_PREFIX)) {
            throw new InvalidArgumentException("Workflow {$definitionKey} is not a testing definition.");
        }

        return $this->create($definitionKey, $client, $trigger, $idempotencyKey, $actor, $createdBy);
    }

    /** @param array<string, mixed> $trigger */
    private function create(string $definitionKey, ?Client $client, array $trigger, string $idempotencyKey, string $actor, ?string $createdBy): WorkflowRun
    {
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 255) {
            throw new InvalidArgumentException('An idempotency key of 1 to 255 characters is required.');
        }
        $definition = $this->scope->runAsOwner(fn () => $this->definitions->latestActive($definitionKey));
        if ($definition->requiresClient && $client === null) {
            throw new InvalidArgumentException("Workflow {$definitionKey} needs a client.");
        }

        $run = DB::transaction(fn (): WorkflowRun => $this->scope->runAsOwner(function () use ($definition, $client, $trigger, $idempotencyKey, $actor, $createdBy): WorkflowRun {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ["run:create:{$idempotencyKey}"]);
            $existing = WorkflowRun::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                // Same key, different request: refuse rather than return a run that was not asked for.
                if ($existing->definition_key !== $definition->key || $existing->client_id !== $client?->id || $existing->trigger != $trigger) {
                    throw new IdempotencyConflict('This idempotency key was used for a different run.');
                }

                return $existing;
            }

            $run = WorkflowRun::query()->create([
                'client_id' => $client?->id,
                'definition_key' => $definition->key,
                'definition_version' => $definition->version,
                'status' => RunStatus::Queued->value,
                'trigger' => $trigger,
                'budget_usd' => (string) $definition->budgetUsd,
                'idempotency_key' => $idempotencyKey,
                'created_by' => $createdBy,
            ]);

            $ids = [];
            $queued = [];
            foreach ($definition->steps as $stepDefinition) {
                $step = RunStep::query()->create([
                    'run_id' => $run->id,
                    'client_id' => $run->client_id,
                    'key' => $stepDefinition->key,
                    'role_key' => $stepDefinition->role,
                    'status' => $stepDefinition->inputFrom === [] ? StepStatus::Queued->value : StepStatus::Pending->value,
                    'attempt' => 1,
                    'parallel_group' => $stepDefinition->parallelGroup,
                    'input_hash' => hash('sha256', $run->id.':'.$stepDefinition->key.':'.json_encode($trigger)),
                ]);
                $ids[$stepDefinition->key] = $step->id;
                foreach ($stepDefinition->inputFrom as $input) {
                    DB::table('step_dependencies')->insert(['step_id' => $step->id, 'depends_on_step_id' => $ids[$input]]);
                }
                if ($stepDefinition->inputFrom === []) {
                    $queued[] = $step;
                }
            }

            $clientId = $run->client_id === null ? null : ClientId::fromString($run->client_id);
            $this->recordEvent->handle(new EventData(
                type: EventType::RunCreated,
                actor: $actor,
                summary: mb_substr("{$definition->name} started".($client === null ? '' : " for {$client->name}"), 0, 200),
                source: EventSource::Laravel,
                payload: ['workflow' => $definition->key, 'version' => $definition->version, 'trigger' => $trigger, 'client_id' => $run->client_id],
                runId: $run->id,
                clientId: $clientId,
                id: EventIds::for("run:{$run->id}", 'created'),
            ));
            foreach ($queued as $step) {
                $this->recordEvent->handle(QueueReadySteps::queuedEvent($step));
            }

            return $run;
        }));

        DB::afterCommit(fn () => DispatchReadySteps::dispatch());

        return $run;
    }
}
