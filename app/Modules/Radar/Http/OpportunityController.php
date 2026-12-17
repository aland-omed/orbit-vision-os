<?php

declare(strict_types=1);

namespace App\Modules\Radar\Http;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Radar\Application\RadarCoverage;
use App\Modules\Radar\Domain\IsoWeek;
use App\Modules\Radar\Infrastructure\Opportunity;
use App\Modules\Radar\Infrastructure\RadarDigest;
use App\Modules\Shared\Domain\RequestRefused;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\IntelWrites;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Opportunities and the Monday digest of a client (docs/API-CONTRACTS.md "Radar"). */
final readonly class OpportunityController
{
    public function __construct(private RadarCoverage $coverage, private IntelWrites $writes) {}

    public function index(Request $request, string $client): JsonResponse
    {
        $this->authorize($client);
        $data = $request->validate(['week' => ['nullable', 'string'], 'status' => ['nullable', Rule::in(['new', 'accepted', 'dismissed', 'expired'])], 'locale' => ['nullable', 'string']]);
        $week = $data['week'] ?? IsoWeek::of(CarbonImmutable::now());
        if (! IsoWeek::valid($week)) {
            return ApiResponse::error('invalid_week', 'The week must look like 2026-W45.', 422);
        }
        $client = strtolower($client);
        // Open opportunities carry over: an occasion found weeks ago is still on the board until it passes.
        $query = Opportunity::query()->where('client_id', $client)->orderByDesc('total_score')->orderBy('id');
        isset($data['status']) ? $query->where('status', $data['status']) : $query->where('status', '!=', 'expired');
        $query->where('iso_week', '<=', $week);

        return ApiResponse::ok([
            'week' => $week,
            'opportunities' => array_values($query->limit(200)->get()->map(fn (Opportunity $o): array => $o->present())->all()),
            'coverage' => $this->coverage->for($client, $week, IntelWrites::locale($request)),
        ]);
    }

    public function decide(Request $request, string $client, string $id): JsonResponse
    {
        $this->authorize($client, true);
        IntelWrites::known($request, ['decision', 'note']);
        $data = $request->validate(['decision' => ['required', Rule::in(['accept', 'dismiss'])], 'note' => ['nullable', 'string', 'max:2000']]);
        [$client, $id] = [strtolower($client), strtolower($id)];
        $userId = (string) $request->user()?->getAuthIdentifier();

        return $this->writes->write($request, $client, 'opportunity:decide:'.$id, $data, function () use ($client, $id, $data, $userId): array {
            $o = Opportunity::query()->where('client_id', $client)->lockForUpdate()->findOrFail($id);
            if ($o->status !== 'new') {
                throw new RequestRefused('already_decided', "This opportunity is already {$o->status}.");
            }
            $o->fill(['status' => $data['decision'] === 'accept' ? 'accepted' : 'dismissed', 'decision_note' => $data['note'] ?? null, 'decided_by' => $userId, 'decided_at' => CarbonImmutable::now()])->save();

            return ['opportunity' => $o->present()];
        }, 200);
    }

    public function digest(Request $request, string $client): JsonResponse
    {
        $this->authorize($client);
        $week = $request->query('week');
        $week = is_string($week) ? $week : IsoWeek::of(CarbonImmutable::now());
        if (! IsoWeek::valid($week)) {
            return ApiResponse::error('invalid_week', 'The week must look like 2026-W45.', 422);
        }
        $digest = RadarDigest::query()->where('client_id', strtolower($client))->where('iso_week', $week)->first();
        if ($digest === null) {
            return ApiResponse::error('no_digest', 'No digest has been stored for this week yet.', 404);
        }

        return ApiResponse::ok(['week' => $week, 'items' => $digest->items, 'generated_at' => $digest->created_at->utc()->toIso8601ZuluString()]);
    }

    private function authorize(string $client, bool $write = false): void
    {
        Gate::authorize('view', Client::query()->findOrFail($client));
        Gate::authorize('control-ai');
        if ($write) {
            Gate::authorize('manage-clients');
        }
    }
}
