<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Http;

use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Integrations\Infrastructure\ConnectedAccount;
use App\Modules\Knowledge\Application\MemoryWrites;
use App\Modules\Publishing\Application\PublicationPresenter;
use App\Modules\Publishing\Application\SchedulePublication;
use App\Modules\Shared\Domain\Refusal;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\ClientWrites;
use App\Modules\Workflows\Http\RunningRoleStep;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * `publish_schedule` (scope `publish:schedule`, the Producer's running step). It only creates the
 * publication and puts it behind the publish gate in code: a standing policy with room for it, or a
 * pending approval row for the owner. It never calls a platform and never approves anything, so the
 * answer is `scheduled` (policy) or `requires_approval`, and `mode` says whether the account is live
 * or in labelled test mode (docs/TOOL-PERMISSIONS.md rule 5).
 */
final readonly class InternalPublishController
{
    private const RULES = [
        'artifact_id' => ['required', 'uuid'], 'account_id' => ['required', 'uuid'],
        'format' => ['required', 'string', 'in:image,carousel,reel,story,photo,text,video'],
        'caption' => ['required', 'string', 'max:2200'],
        'media' => ['present', 'array', 'max:10'], 'media.*.url' => ['required', 'url:https', 'max:2000'], 'media.*.kind' => ['required', 'in:image,video'],
        'scheduled_for' => ['required', 'date'], 'work_item_id' => ['sometimes', 'nullable', 'uuid'],
    ];

    public function __construct(private RunningRoleStep $guard, private MemoryWrites $writes, private SchedulePublication $schedule, private PublicationPresenter $presenter) {}

    public function schedule(Request $request): JsonResponse
    {
        $resolved = $this->guard->resolve($request, 'producer', true);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }
        $key = RunningRoleStep::idempotencyKey($request);
        $data = $request->validate(self::RULES);
        if (array_diff(array_keys($request->all()), array_keys(self::RULES)) !== []) {
            throw ValidationException::withMessages(['body' => ['Unknown keys.']]);
        }
        $client = $resolved['client'];
        $step = $resolved['step'];

        try {
            $result = $this->writes->run($client, 'role:producer', 'publish:schedule:'.$step->id, $key, $data, function () use ($client, $data, $step): array {
                $p = $this->schedule->handle(
                    $client, null, strtolower($data['artifact_id']), strtolower($data['account_id']), $data['format'], $data['caption'],
                    array_values(array_map(fn (array $m): array => ['url' => $m['url'], 'kind' => $m['kind']], $data['media'])),
                    CarbonImmutable::parse($data['scheduled_for']), isset($data['work_item_id']) ? strtolower($data['work_item_id']) : null,
                    'role:producer', $step->run_id, $step->id,
                );
                $view = $this->presenter->present($p, ConnectedAccount::query()->find($p->account_id));
                $needsApproval = $p->status === 'pending_approval';

                return [
                    'status' => $needsApproval ? 'requires_approval' : 'scheduled',
                    'publication' => $view,
                    'note' => ($needsApproval ? 'The owner must approve this publication before it can go out. ' : 'A standing policy covers this publication. ')
                        .($view['mode'] === 'test' ? 'The account is in labelled test mode: nothing will be posted to the platform; the result is recorded as test_recorded.' : 'The account is live.'),
                ];
            });
        } catch (IdempotencyConflict $e) {
            return ApiResponse::error('idempotency_conflict', $e->getMessage(), 409);
        } catch (Refusal $e) {
            return ClientWrites::refusal($e);
        }

        return ApiResponse::ok($result['data'], $result['created'] ? 201 : 200);
    }
}
