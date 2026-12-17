<?php

declare(strict_types=1);

namespace App\Modules\Ads\Http;

use App\Modules\Ads\Application\AdsView;
use App\Modules\Ads\Application\ProposeAdChange;
use App\Modules\Ads\Infrastructure\AdChange;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Knowledge\Application\MemoryWrites;
use App\Modules\Shared\Domain\Refusal;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\ClientWrites;
use App\Modules\Workflows\Http\RunningRoleStep;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * `ads_read` (scope `ads:read`) and `ads_propose_change` (scope `ads:propose`), the Ads analyst's
 * running step only. A proposal checks the authorized ceiling and the standing policy in code and
 * opens an `ad_change` approval row; it never applies anything. Applying is the owner's action
 * (`POST /api/v1/clients/{client}/ads/changes/{change}/apply`) and re-checks everything.
 */
final readonly class InternalAdsController
{
    private const RULES = [
        'campaign_id' => ['required', 'uuid'], 'kind' => ['required', 'in:budget_change,pause,resume'],
        'to_daily_budget' => ['required_if:kind,budget_change', 'nullable', 'string', 'max:14'], 'reason' => ['required', 'string', 'min:3', 'max:2000'],
    ];

    public function __construct(private RunningRoleStep $guard, private AdsView $view, private ProposeAdChange $propose, private MemoryWrites $writes) {}

    public function read(Request $request): JsonResponse
    {
        $resolved = $this->guard->resolve($request, 'ads_analyst', false);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }
        $view = $this->view->handle($resolved['client']);
        // Agents get the figures and flags, never an account's connection details.
        $view['accounts'] = array_map(fn (array $a): array => ['id' => $a['id'], 'platform' => $a['platform'], 'name' => $a['name'], 'currency' => $a['currency'], 'writes_enabled' => $a['writes_enabled']], $view['accounts']);

        return ApiResponse::ok($view);
    }

    public function propose(Request $request): JsonResponse
    {
        $resolved = $this->guard->resolve($request, 'ads_analyst', true);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }
        $key = RunningRoleStep::idempotencyKey($request);
        $rules = self::RULES;
        $rules['kind'] = ['required', Rule::in(['budget_change', 'pause', 'resume'])];
        $data = $request->validate($rules);
        if (array_diff(array_keys($request->all()), array_keys(self::RULES)) !== []) {
            throw ValidationException::withMessages(['body' => ['Unknown keys.']]);
        }
        $client = $resolved['client'];
        $step = $resolved['step'];

        try {
            $result = $this->writes->run($client, 'role:ads_analyst', 'ads:propose:'.$step->id, $key, $data, function () use ($client, $data, $step, $key): array {
                $change = $this->propose->handle($client, 'role:ads_analyst', strtolower($data['campaign_id']), $data['kind'], $data['to_daily_budget'] ?? null, $data['reason'], 'agent:'.$step->run_id.':'.$key, null, $step->run_id, $step->id);

                return ['status' => 'requires_approval', 'change' => $this->present($change),
                    'note' => 'Proposed only. The owner must approve it and apply it; nothing was sent to an ad platform.'];
            });
        } catch (IdempotencyConflict $e) {
            return ApiResponse::error('idempotency_conflict', $e->getMessage(), 409);
        } catch (Refusal $e) {
            return ClientWrites::refusal($e);
        }

        return ApiResponse::ok($result['data'], $result['created'] ? 201 : 200);
    }

    /** @return array<string, mixed> */
    private function present(AdChange $c): array
    {
        return ['id' => $c->id, 'campaign_id' => $c->campaign_id, 'kind' => $c->kind, 'proposed' => $c->proposed, 'status' => $c->status, 'approval_id' => $c->approval_id];
    }
}
