<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Http;

use App\Modules\Policy\Infrastructure\StandingPolicy;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\ClientWrites;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Standing policies for publish and ad changes: always with a ceiling (docs/PRINCIPLES.md rule 4). */
final readonly class PolicyController
{
    public function __construct(private ClientWrites $http) {}

    public function store(Request $request, string $client): JsonResponse
    {
        $this->http->authorize($client, true, ['approve-publish-ads']);
        $data = $request->validate(['action' => ['required', Rule::in(['publish', 'ad_change'])], 'ceiling' => ['required', 'array']]);
        $ceiling = $data['action'] === 'publish'
            ? $request->validate([
                'ceiling.platforms' => ['required', 'array', 'min:1'], 'ceiling.platforms.*' => ['in:instagram,facebook_page,tiktok,youtube'],
                'ceiling.max_per_day' => ['required', 'integer', 'min:1', 'max:20'],
            ])['ceiling']
            : $request->validate([
                'ceiling.max_daily_budget' => ['required', 'regex:/^\d{1,10}(\.\d{1,2})?$/'], 'ceiling.currency' => ['required', 'regex:/^[A-Z]{3}$/'],
            ])['ceiling'];
        $client = strtolower($client);
        $user = (string) $request->user()?->getAuthIdentifier();

        return $this->http->write($request, $client, 'policy:create', ['action' => $data['action'], 'ceiling' => $ceiling], function () use ($client, $user, $data, $ceiling): array {
            $policy = StandingPolicy::query()->create(['client_id' => $client, 'action' => $data['action'], 'mode' => 'standing', 'ceiling' => $ceiling, 'active' => true, 'created_by' => $user]);

            return ['policy' => $this->present($policy)];
        });
    }

    public function deactivate(string $policy): JsonResponse
    {
        Gate::authorize('approve-publish-ads');
        $row = StandingPolicy::query()->findOrFail(strtolower($policy));
        if ($row->client_id !== null) {
            $this->http->authorize($row->client_id, true);
        }
        $row->update(['active' => false]);

        return ApiResponse::ok(['policy' => $this->present($row)]);
    }

    /** @return array<string, mixed> */
    private function present(StandingPolicy $p): array
    {
        return ['id' => $p->id, 'client_id' => $p->client_id, 'action' => $p->action, 'mode' => $p->mode, 'ceiling' => $p->ceiling, 'active' => $p->active];
    }
}
