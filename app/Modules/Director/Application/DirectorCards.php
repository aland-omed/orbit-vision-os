<?php

declare(strict_types=1);

namespace App\Modules\Director\Application;

use App\Modules\Approvals\Domain\ApprovalDecision;
use App\Modules\Approvals\Domain\ApprovalPermissions;
use App\Modules\Approvals\Domain\ApprovalStatus;
use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Creative\Application\ConceptViews;
use App\Modules\Creative\Application\GraphicViews;
use App\Modules\Director\Domain\DirectorCardSchema;
use App\Modules\Director\Domain\TurnRefused;
use App\Modules\Events\Application\GetDashboardCounters;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Builds Director cards from rows (docs/PROTOCOLS.md section 10) and stores each on its turn.
 * Cards come only from here: tool endpoints call these builders with what they read, and the
 * stream consumer broadcasts the stored copy when the agent references a `card_id`. Every card is
 * validated against DirectorCardSchema before it is stored.
 *
 * The body builders read under whatever database scope the caller set (RLS applies).
 */
final readonly class DirectorCards
{
    /** At most this many cards per turn (security review L9). */
    public const MAX_CARDS = 50;

    public function __construct(private DatabaseScope $scope) {}

    /**
     * Validates and appends a card to its turn; returns the stored card.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function issue(string $userId, string $turnId, string $tool, string $type, array $body): array
    {
        $card = [
            'card_id' => (string) Str::uuid7(),
            'type' => $type,
            'turn_id' => $turnId,
            'created_at' => CarbonImmutable::now()->toIso8601ZuluString('microsecond'),
            'source' => ['tool' => $tool],
        ] + $body;
        DirectorCardSchema::assertValid($card);
        $updated = $this->scope->runAsUser($userId, fn (): int => DB::update(
            'update director_turns set cards = cards || ?::jsonb, updated_at = now() where id = ? and jsonb_array_length(cards) < ?',
            [json_encode([$card], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $turnId, self::MAX_CARDS],
        ));
        if ($updated !== 1) {
            $exists = $this->scope->runAsUser($userId, fn (): bool => DB::table('director_turns')->where('id', $turnId)->exists());
            if ($exists) {
                throw new TurnRefused('card_limit', 409, 'This Director turn already holds '.self::MAX_CARDS.' cards.');
            }
            throw new RuntimeException('The Director turn for this card was not found.');
        }

        return $card;
    }

    /**
     * @param  array<string, mixed>  $snapshot  GetOfficeSnapshot::handle
     * @return array<string, mixed>
     */
    public static function statusBody(array $snapshot): array
    {
        /** @var list<array<string, mixed>> $roles */
        $roles = $snapshot['roles'];

        return [
            'roles' => array_slice(array_map(fn (array $r): array => [
                'key' => (string) $r['key'],
                'name' => (string) $r['name'],
                'department' => (string) $r['department'],
                'state' => (string) $r['state'],
                'active_steps' => (int) $r['active_steps'],
            ], $roles), 0, 20),
            'runs_active' => DB::table('workflow_runs')->whereIn('status', ['queued', 'running', 'blocked', 'awaiting_approval'])->count(),
            'approvals_waiting' => DB::table('approvals')->where('status', ApprovalStatus::Pending->value)->count(),
            'ai_paused' => GetDashboardCounters::aiPaused(),
            'last_seq' => (int) $snapshot['last_seq'],
        ];
    }

    /** @return array<string, mixed> */
    public static function runBody(WorkflowRun $run, string $action): array
    {
        $client = $run->client_id === null ? null : Client::query()->find($run->client_id);
        $steps = RunStep::query()->where('run_id', $run->id)->orderBy('created_at')->orderBy('id')->limit(50)->get();

        return [
            'action' => $action,
            'run' => [
                'id' => $run->id,
                'client_id' => $run->client_id,
                'client_name' => $client?->name === null ? null : mb_substr($client->name, 0, 200),
                'definition_key' => $run->definition_key,
                'status' => $run->status,
                'outcome' => $run->outcome,
                'created_at' => self::iso($run->created_at),
                'steps' => array_values($steps->map(fn (RunStep $s): array => [
                    'id' => $s->id,
                    'key' => $s->key,
                    'role_key' => $s->role_key,
                    'status' => $s->status,
                    'attempt' => $s->attempt,
                    'awaiting_approval_kind' => $s->awaiting_approval_kind,
                ])->all()),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function approvalBody(Approval $approval, User $user): array
    {
        $step = RunStep::query()->find($approval->step_id);
        $client = $approval->client_id === null ? null : Client::query()->find($approval->client_id);
        $summary = $step?->output['summary_for_next_role'] ?? null;
        $decidable = $approval->approvalStatus() === ApprovalStatus::Pending && ApprovalPermissions::canDecide($user->role_rbac, $approval->kind);

        return [
            'approval' => [
                'id' => $approval->id,
                'kind' => $approval->kind,
                'status' => $approval->status,
                'run_id' => $approval->run_id,
                'step_id' => $approval->step_id,
                'step_key' => $approval->step_key,
                'role_key' => $step === null ? 'unknown' : $step->role_key,
                'client_id' => $approval->client_id,
                'client_name' => $client?->name === null ? null : mb_substr($client->name, 0, 200),
                'round' => $approval->round,
                'summary' => is_string($summary) && $summary !== '' ? mb_substr($summary, 0, 500) : null,
                'created_at' => self::iso($approval->created_at),
            ],
            'actions' => $decidable ? ['approve', 'reject', 'revise'] : [],
            'reason_codes' => ApprovalDecision::REASON_CODES,
            'concepts' => self::conceptsFor($approval),
            'design' => self::designFor($approval),
        ];
    }

    /**
     * An approval of kind `concept` carries its concepts and the originality the platform measured
     * (or `not_available` with the reason); every other approval carries null (p2.creative_roles).
     *
     * @return array<string, mixed>|null
     */
    public static function conceptsFor(Approval $approval): ?array
    {
        if ($approval->kind !== 'concept') {
            return null;
        }
        $artifact = Artifact::query()->where('approval_id', $approval->id)->where('kind', 'concept')->orderByDesc('version')->first();
        if (! $artifact instanceof Artifact) {
            return null;
        }
        $view = ConceptViews::forArtifact($artifact);
        $originality = $view['originality'];

        return [
            'artifact_id' => $view['artifact_id'],
            'version' => $view['version'],
            'items' => array_map(fn (array $i): array => [
                'id' => $i['id'], 'title' => $i['title'], 'hook' => $i['hook'], 'similarity' => $i['similarity'], 'flagged' => $i['flagged'],
            ], $view['items']),
            'originality' => [
                'status' => $originality['status'],
                'reason' => $originality['reason'] === null ? null : mb_substr($originality['reason'], 0, 300),
                'window_days' => $originality['window_days'],
                'compared_against' => $originality['compared_against'],
            ],
        ];
    }

    /**
     * A graphic approval carries the design preview (sizes, thumbnails by asset id, QA status) of the newest graphic or
     * carousel version the approval gates; every other approval carries null (p3.studio_ui).
     *
     * @return array<string, mixed>|null
     */
    public static function designFor(Approval $approval): ?array
    {
        if ($approval->kind !== 'graphic') {
            return null;
        }
        $artifact = Artifact::query()->where('approval_id', $approval->id)->whereIn('kind', ['graphic', 'carousel'])->orderByDesc('version')->first();

        return $artifact instanceof Artifact ? GraphicViews::design($artifact) : null;
    }

    /** @return array<string, mixed> */
    public static function systemBody(string $code, string $message, bool $testMode): array
    {
        return ['code' => $code, 'message' => mb_substr($message, 0, 500), 'test_mode' => $testMode];
    }

    public static function iso(?CarbonInterface $at): ?string
    {
        return $at === null ? null : CarbonImmutable::instance($at)->utc()->toIso8601ZuluString('microsecond');
    }
}
