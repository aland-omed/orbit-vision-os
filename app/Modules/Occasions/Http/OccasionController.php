<?php

declare(strict_types=1);

namespace App\Modules\Occasions\Http;

use App\Modules\Occasions\Application\OccasionRegistry;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\IntelWrites;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Owner occasion registry: list with resolved dates, human-verified writes (docs/API-CONTRACTS.md "Occasions"). */
final readonly class OccasionController
{
    public function __construct(private OccasionRegistry $registry, private IntelWrites $writes) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('control-ai');
        $data = $request->validate(['year' => ['nullable', 'integer', 'min:2020', 'max:2100'], 'tier' => ['nullable', Rule::in(['international', 'iraq', 'krg', 'religious', 'commercial', 'city', 'client'])], 'locale' => ['nullable', 'string']]);
        $out = $this->registry->list((int) ($data['year'] ?? CarbonImmutable::now()->format('Y')), $data['tier'] ?? null);
        $locale = IntelWrites::locale($request);
        foreach ($out['occasions'] as &$o) {
            $o['date']['label'] = (string) __('intel.occasion_date.'.$o['date']['status'], [], $locale);
            $o['date']['basis_label'] = (string) __('intel.occasion_date.basis.'.$o['date']['basis'], [], $locale);
        }

        return ApiResponse::ok($out);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('manage-clients');
        IntelWrites::known($request, ['tier', 'name', 'date_rule', 'requires_announcement', 'source_url', 'checked_at', 'notes', 'client_id']);
        $input = $request->all();
        $verifier = (string) $request->user()?->name;

        return $this->writes->write($request, null, 'occasion:create', $input, fn (): array => ['occasion' => $this->registry->create($input, $verifier)]);
    }

    public function verify(Request $request, string $id): JsonResponse
    {
        Gate::authorize('manage-clients');
        IntelWrites::known($request, ['source_url', 'checked_at', 'notes']);
        $input = $request->all();
        $verifier = (string) $request->user()?->name;
        $id = strtolower($id);

        return $this->writes->write($request, null, 'occasion:verify:'.$id, $input, fn (): array => ['occasion' => $this->registry->verify($id, $input, $verifier)], 200);
    }

    public function announce(Request $request, string $id): JsonResponse
    {
        Gate::authorize('manage-clients');
        IntelWrites::known($request, ['year', 'date', 'source_url', 'announced_on']);
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2020', 'max:2100'], 'date' => ['required', 'date_format:Y-m-d'],
            'source_url' => ['required', 'string', 'max:2048'], 'announced_on' => ['required', 'date_format:Y-m-d'],
        ]);
        $recorder = (string) $request->user()?->name;
        $id = strtolower($id);

        return $this->writes->write($request, null, 'occasion:announce:'.$id, $data, fn (): array => ['announcement' => $this->registry->announce($id, (int) $data['year'], $data['date'], $data['source_url'], $data['announced_on'], $recorder)]);
    }

    public function tasks(): JsonResponse
    {
        Gate::authorize('control-ai');

        return ApiResponse::ok(['tasks' => $this->registry->openTasks()]);
    }
}
