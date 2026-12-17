<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Policy\Domain\CapabilityClaims;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\ConsultationRefused;
use App\Modules\Workflows\Domain\EventIds;
use App\Modules\Workflows\Domain\RoleCatalog;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Infrastructure\Consultation;
use App\Modules\Workflows\Infrastructure\DispatchReadySteps;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * `consult_ask` (docs/PROTOCOLS.md section 6, `POST /internal/v1/consultations`): a running role
 * step asks another role one question. Laravel records the consultation, creates the consulted
 * role's child step in the same run (queued, depth 1, at most MAX_PER_STEP per asking step) and
 * records `consultation.requested`. Nothing is started here: the dispatcher starts the child
 * through the same pause, budget and test-mode gates as any step, bounded by
 * WorkflowDefinitions::consultationStep (3 turns, its own budget). CompleteStep answers it.
 *
 * Idempotent: the key is namespaced by the asking step; the same key and request return the first
 * row, a different request is an IdempotencyConflict.
 */
final readonly class RequestConsultation
{
    public const MAX_PER_STEP = 3;

    public function __construct(private DatabaseScope $scope, private RecordEvent $recordEvent, private WorkflowDefinitions $definitions) {}

    /**
     * @param  list<array<string, mixed>>  $contextRefs
     * @return array{status: int, consultation: Consultation}
     *
     * @throws ConsultationRefused
     * @throws IdempotencyConflict
     */
    public function handle(CapabilityClaims $claims, string $toRole, string $question, array $contextRefs, string $idempotencyKey): array
    {
        if ($claims->stepId === null || $claims->runId === null || $claims->clientId === null) {
            throw new ConsultationRefused('forbidden', 403, 'Consultations are asked by role steps of a client only.');
        }
        $key = hash('sha256', "step:{$claims->stepId}:{$idempotencyKey}");
        $requestHash = hash('sha256', (string) json_encode([$toRole, $question, $contextRefs], JSON_THROW_ON_ERROR));

        $result = DB::transaction(function () use ($claims, $toRole, $question, $contextRefs, $key, $requestHash): array {
            // Found under the token's client scope (RLS), or it does not exist for this token.
            $asking = RunStep::query()->lockForUpdate()->find($claims->stepId);
            $existing = Consultation::query()->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                if (! hash_equals($existing->request_hash, $requestHash)) {
                    throw new IdempotencyConflict('This Idempotency-Key was used for a different consultation.');
                }

                return ['status' => 200, 'consultation' => $existing];
            }
            if (! $asking instanceof RunStep || $asking->stepStatus() !== StepStatus::Running) {
                throw new ConsultationRefused('step_not_running', 409, 'The asking step is not running.');
            }
            if ($asking->consultation_id !== null) {
                throw new ConsultationRefused('consult_depth', 409, 'A consulted role cannot consult another role.');
            }
            if ($asking->client_id === null) {
                throw new ConsultationRefused('client_required', 409, 'A consultation needs a client.');
            }
            if ($toRole === $asking->role_key || RoleCatalog::askExcluded($toRole) !== null) {
                throw new ConsultationRefused('invalid_role', 422, "Role {$toRole} cannot be consulted.");
            }
            try {
                $this->scope->runAsOwner(fn () => $this->definitions->consultationStep($toRole));
            } catch (InvalidArgumentException) {
                throw new ConsultationRefused('consult_unavailable', 409, "Role {$toRole} has no active consultation definition.");
            }
            // Every attempt of the asking step key counts, so a retry cannot reset the cap.
            $asked = Consultation::query()->whereIn('asking_step_id', RunStep::query()->where('run_id', $asking->run_id)->where('key', $asking->key)->select('id'))->count();
            if ($asked >= self::MAX_PER_STEP) {
                throw new ConsultationRefused('consult_limit', 409, 'A step may ask at most '.self::MAX_PER_STEP.' consultations.');
            }

            return $this->scope->runAsOwner(function () use ($asking, $toRole, $question, $contextRefs, $key, $requestHash): array {
                $id = (string) Str::uuid7();
                $child = RunStep::query()->create([
                    'run_id' => $asking->run_id,
                    'client_id' => $asking->client_id,
                    'key' => 'consult_'.substr(str_replace('-', '', $id), -8),
                    'role_key' => $toRole,
                    'status' => StepStatus::Queued->value,
                    'attempt' => 1,
                    'consultation_id' => $id,
                    'input_hash' => hash('sha256', $id.':'.$question),
                ]);
                $consultation = Consultation::query()->create([
                    'id' => $id,
                    'client_id' => $asking->client_id,
                    'run_id' => $asking->run_id,
                    'asking_step_id' => $asking->id,
                    'consulted_step_id' => $child->id,
                    'from_role' => $asking->role_key,
                    'to_role' => $toRole,
                    'question' => $question,
                    'context_refs' => $contextRefs,
                    'status' => Consultation::REQUESTED,
                    'idempotency_key' => $key,
                    'request_hash' => $requestHash,
                ]);
                $clientId = ClientId::fromString($asking->client_id);
                $this->recordEvent->handle(new EventData(
                    type: EventType::ConsultationRequested,
                    actor: "role:{$asking->role_key}",
                    summary: mb_substr("{$asking->role_key} asked {$toRole} a question", 0, 200),
                    source: EventSource::Laravel,
                    // Ids and roles only: the question is the asker's text and stays in the row.
                    payload: ['consultation_id' => $id, 'from_role' => $asking->role_key, 'to_role' => $toRole, 'asking_step_id' => $asking->id, 'consulted_step_id' => $child->id],
                    runId: $asking->run_id,
                    stepId: $asking->id,
                    roleKey: $asking->role_key,
                    clientId: $clientId,
                    id: EventIds::for("consultation:{$id}", 'requested'),
                ));
                $this->recordEvent->handle(QueueReadySteps::queuedEvent($child));

                return ['status' => 202, 'consultation' => $consultation];
            });
        });
        if ($result['status'] === 202) {
            DB::afterCommit(fn () => DispatchReadySteps::dispatch());
        }

        return $result;
    }
}
