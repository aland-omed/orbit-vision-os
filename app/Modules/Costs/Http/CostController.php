<?php

declare(strict_types=1);

namespace App\Modules\Costs\Http;

use App\Modules\Costs\Infrastructure\CostLedgerEntry;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Shared\Http\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * `GET /api/v1/costs?client=&from=&to=&limit=`: ledger rows and totals. Every amount is an
 * estimate until reconciled, and the response says so.
 */
final class CostController
{
    public const MAX_LIMIT = 500;

    public function index(Request $request): JsonResponse
    {
        Gate::authorize(Permission::ViewCosts->value);
        $input = $request->validate([
            'client' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after:from'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
        ]);

        $filter = function ($query) use ($input): void {
            if (isset($input['client'])) {
                $query->where('client_id', strtolower($input['client']));
            }
            // Bound as UTC strings: a Carbon binding would drop the offset of e.g. +03:00.
            if (isset($input['from'])) {
                $query->where('occurred_at', '>=', CarbonImmutable::parse($input['from'])->utc()->format('Y-m-d H:i:s.u\Z'));
            }
            if (isset($input['to'])) {
                $query->where('occurred_at', '<', CarbonImmutable::parse($input['to'])->utc()->format('Y-m-d H:i:s.u\Z'));
            }
        };

        $limit = (int) ($input['limit'] ?? 200);
        $rows = CostLedgerEntry::query()->tap($filter)->latest('occurred_at')->latest('id')->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $totals = DB::table('cost_ledger')->tap($filter)
            ->selectRaw('provider, client_id, coalesce(sum(usd_estimate), 0)::text as usd, count(*) as entries')
            ->groupBy('provider', 'client_id')->get();

        $byProvider = [];
        $byClient = [];
        $all = '0';
        foreach ($totals as $t) {
            $byProvider[$t->provider] = bcadd($byProvider[$t->provider] ?? '0', $t->usd, 6);
            $key = $t->client_id ?? 'agency';
            $byClient[$key] = bcadd($byClient[$key] ?? '0', $t->usd, 6);
            $all = bcadd($all, $t->usd, 6);
        }

        return ApiResponse::ok([
            'estimate' => true,
            'note' => 'Amounts are SDK and provider estimates until reconciled with usage reports. Totals cover every matching row; entries are the newest `limit` rows.',
            'has_more' => $hasMore,
            // Maps stay JSON objects when empty (a PHP empty array would encode as []).
            'totals' => ['usd_estimate' => bcadd($all, '0', 6), 'by_provider' => (object) $byProvider, 'by_client' => (object) $byClient],
            'entries' => $rows->map(fn (CostLedgerEntry $e): array => [
                'id' => $e->id,
                'occurred_at' => $e->occurred_at->toIso8601ZuluString(),
                'provider' => $e->provider,
                'model' => $e->model,
                'operation' => $e->operation,
                'input_tokens' => $e->input_tokens,
                'output_tokens' => $e->output_tokens,
                'cache_read_tokens' => $e->cache_read_tokens,
                'cache_write_tokens' => $e->cache_write_tokens,
                'images' => $e->images,
                'usd_estimate' => $e->usd_estimate,
                'usd_reconciled' => $e->usd_reconciled,
                'run_id' => $e->run_id,
                'step_id' => $e->step_id,
                'client_id' => $e->client_id,
            ])->all(),
        ]);
    }
}
