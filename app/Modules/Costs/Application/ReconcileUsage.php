<?php

declare(strict_types=1);

namespace App\Modules\Costs\Application;

use App\Modules\Costs\Domain\UsageReportSource;
use App\Modules\Costs\Domain\Usd;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\ScheduledJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Scheduled `costs.reconcile` (weekly, only with ORBIT_RECONCILE_SCHEDULE): compares the ledger
 * estimate of the previous ISO week with each provider's own usage report. Drift (more than 10
 * percent and more than 0.50 USD) is stored as `drift` and logged at warning level. A source that is
 * not configured stores `not_configured` and never `reconciled` (rule 8). One row per provider and
 * week (unique key), so a repeat or a catch-up changes nothing.
 */
final readonly class ReconcileUsage implements ScheduledJob
{
    public const MIN_DRIFT_USD = '0.50';

    public const MIN_DRIFT_RATIO = '0.10';

    public const PROVIDERS = ['anthropic', 'openai'];

    public function __construct(private DatabaseScope $scope, private UsageReportSource $source) {}

    public function handle(CarbonImmutable $occurrence): void
    {
        $this->reconcile($occurrence);
    }

    /** @return list<array{provider: string, status: string}> */
    public function reconcile(CarbonImmutable $occurrence): array
    {
        $to = $occurrence->utc()->startOfWeek();
        $from = $to->subWeek();
        $out = [];
        foreach (self::PROVIDERS as $provider) {
            $out[] = ['provider' => $provider, 'status' => $this->one($provider, $from, $to)];
        }

        return $out;
    }

    private function one(string $provider, CarbonImmutable $from, CarbonImmutable $to): string
    {
        $key = "reconcile:{$provider}:".$from->format('Y-m-d');
        $fmt = fn (CarbonImmutable $t): string => $t->format('Y-m-d H:i:s.u\Z');

        return $this->scope->runAsOwner(function () use ($provider, $from, $to, $key, $fmt): string {
            $existing = DB::table('cost_reconciliations')->where('idempotency_key', $key)->value('status');
            if (is_string($existing)) {
                return $existing;
            }
            $estimate = (string) DB::table('cost_ledger')->where('provider', $provider)->where('occurred_at', '>=', $fmt($from))->where('occurred_at', '<', $fmt($to))->sum('usd_estimate');
            $estimate = Usd::of($estimate)->amount;
            $row = ['id' => (string) Str::uuid7(), 'provider' => $provider, 'period_start' => $fmt($from), 'period_end' => $fmt($to), 'usd_estimate' => $estimate,
                'idempotency_key' => $key, 'created_at' => $fmt(CarbonImmutable::now())];

            try {
                $report = $this->source->report($provider, $from, $to);
            } catch (Throwable $e) {
                Log::warning('usage report could not be read', ['provider' => $provider, 'exception' => $e::class, 'code' => (string) $e->getCode()]);
                DB::table('cost_reconciliations')->insertOrIgnore($row + ['status' => 'failed', 'detail' => json_encode(['error' => mb_substr($e->getMessage(), 0, 300)], JSON_THROW_ON_ERROR)]);

                return 'failed';
            }
            if ($report['state'] !== 'ok') {
                DB::table('cost_reconciliations')->insertOrIgnore($row + ['status' => 'not_configured', 'detail' => json_encode(['reason' => $report['reason']], JSON_THROW_ON_ERROR)]);

                return 'not_configured';
            }

            $reported = Usd::of($report['usd'])->amount;
            $drift = bcsub($reported, $estimate, 6);
            $abs = bccomp($drift, '0', 6) < 0 ? bcsub('0', $drift, 6) : $drift;
            $ratio = bccomp($estimate, '0', 6) === 0 ? null : bcdiv($abs, $estimate, 4);
            $drifted = bccomp($abs, self::MIN_DRIFT_USD, 6) > 0 && ($ratio === null || bccomp($ratio, self::MIN_DRIFT_RATIO, 4) > 0);
            $status = $drifted ? 'drift' : 'reconciled';
            DB::table('cost_reconciliations')->insertOrIgnore($row + ['status' => $status, 'usd_reported' => $reported, 'drift_usd' => $drift, 'drift_ratio' => $ratio === null ? null : (bccomp($drift, '0', 6) < 0 ? '-' : '').$ratio,
                'detail' => json_encode(['estimate_label' => 'ledger estimate', 'min_drift_usd' => self::MIN_DRIFT_USD, 'min_drift_ratio' => self::MIN_DRIFT_RATIO], JSON_THROW_ON_ERROR)]);
            if ($drifted) {
                Log::warning('cost drift against the provider usage report', ['provider' => $provider, 'usd_estimate' => $estimate, 'usd_reported' => $reported, 'drift_usd' => $drift]);
            }

            return $status;
        });
    }
}
