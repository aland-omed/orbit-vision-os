<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\EventIds;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Infrastructure\Consultation;
use App\Modules\Workflows\Infrastructure\RunStep;
use Illuminate\Support\Facades\DB;

/**
 * Writes a consultation's outcome from its consulted child step: `answered` when CompleteStep
 * finishes the child (called inside that transaction), `failed` when the child failed or was
 * cancelled (found on read). An answer is stored once; a repeat changes nothing.
 */
final readonly class ConsultationLedger
{
    public function __construct(private DatabaseScope $scope, private RecordEvent $recordEvent) {}

    /** @param array<string, mixed> $envelope the child's structured output (`output.answer`, `output.confidence`) */
    public function answered(RunStep $child, array $envelope): void
    {
        if ($child->consultation_id === null) {
            return;
        }
        $this->scope->runAsOwner(function () use ($child, $envelope): void {
            $row = Consultation::query()->lockForUpdate()->find($child->consultation_id);
            if (! $row instanceof Consultation || $row->status === Consultation::ANSWERED) {
                return;
            }
            $output = is_array($envelope['output'] ?? null) ? $envelope['output'] : [];
            $answer = is_string($output['answer'] ?? null) ? $output['answer'] : '';
            $detail = ['confidence' => $output['confidence'] ?? null, 'sources' => is_array($output['sources'] ?? null) ? $output['sources'] : []];
            $row->update([
                'status' => Consultation::ANSWERED,
                'answer' => $answer,
                'answer_detail' => $detail,
                'consulted_step_id' => $child->id,
                'cost_usd' => (string) $child->cost_usd,
                'answered_at' => now(),
            ]);
            $this->recordEvent->handle(new EventData(
                type: EventType::ConsultationAnswered,
                actor: "role:{$row->to_role}",
                summary: mb_substr("{$row->to_role} answered {$row->from_role}", 0, 200),
                source: EventSource::Laravel,
                payload: ['consultation_id' => $row->id, 'from_role' => $row->from_role, 'to_role' => $row->to_role, 'asking_step_id' => $row->asking_step_id, 'consulted_step_id' => $child->id, 'cost_usd_estimate' => (string) $child->cost_usd, 'confidence' => $detail['confidence']],
                runId: $row->run_id,
                stepId: $child->id,
                roleKey: $row->to_role,
                clientId: ClientId::fromString($row->client_id),
                id: EventIds::for("consultation:{$row->id}", 'answered'),
            ));
        });
    }

    /**
     * The consultation as the asking step should see it now. A child that failed or was cancelled
     * ends the consultation as `failed`; a child that is blocked or waiting leaves it `requested`.
     *
     * @return array{consultation: Consultation, child: RunStep|null, blocker_reason: string|null}
     */
    public function refresh(Consultation $consultation): array
    {
        return $this->scope->runAsOwner(function () use ($consultation): array {
            $child = RunStep::query()->where('consultation_id', $consultation->id)->orderByDesc('attempt')->first();
            if ($consultation->status === Consultation::REQUESTED && $child instanceof RunStep
                && in_array($child->stepStatus(), [StepStatus::Failed, StepStatus::Cancelled], true)) {
                DB::table('consultations')->where('id', $consultation->id)->where('status', Consultation::REQUESTED)
                    ->update(['status' => Consultation::FAILED, 'cost_usd' => (string) $child->cost_usd, 'updated_at' => now()]);
                $consultation = Consultation::query()->findOrFail($consultation->id);
            }
            $blocker = null;
            if ($child instanceof RunStep && $child->stepStatus() === StepStatus::Blocked) {
                $blocker = DB::table('blockers')->where('step_id', $child->id)->whereNull('resolved_at')->orderByDesc('created_at')->value('reason_code');
            }

            return ['consultation' => $consultation, 'child' => $child, 'blocker_reason' => is_string($blocker) ? $blocker : null];
        });
    }
}
