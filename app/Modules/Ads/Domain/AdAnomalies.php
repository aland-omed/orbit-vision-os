<?php

declare(strict_types=1);

namespace App\Modules\Ads\Domain;

/**
 * Campaign anomalies found by code (W11: "anomalies by code"), never by a model:
 * `spend_without_conversions` (30-day spend of at least 50 and no conversions on a running campaign)
 * and `cpa_spike` (cost per conversion above twice the median of at least 3 campaigns that convert).
 */
final class AdAnomalies
{
    public const MIN_SPEND_WITHOUT_CONVERSIONS = 50.0;

    public const CPA_FACTOR = 2.0;

    public const MIN_CONVERTING_CAMPAIGNS = 3;

    /**
     * @param  array<int, array{id: string, name: string, status: string, metrics: array<string, mixed>}>  $campaigns
     * @return list<array{campaign_id: string, flag: string, detail: string}>
     */
    public static function flags(array $campaigns): array
    {
        $flags = [];
        $cpas = [];
        foreach ($campaigns as $c) {
            $spend = (float) ($c['metrics']['spend'] ?? 0);
            $conv = (float) ($c['metrics']['conversions'] ?? 0);
            $running = in_array($c['status'], ['enabled', 'active'], true);
            if ($running && $conv <= 0.0 && $spend >= self::MIN_SPEND_WITHOUT_CONVERSIONS) {
                $flags[] = ['campaign_id' => $c['id'], 'flag' => 'spend_without_conversions', 'detail' => sprintf('Spent %.2f in 30 days with no conversions.', $spend)];
            }
            if ($conv > 0.0) {
                $cpas[$c['id']] = $spend / $conv;
            }
        }
        if (count($cpas) >= self::MIN_CONVERTING_CAMPAIGNS) {
            $sorted = array_values($cpas);
            sort($sorted);
            $n = count($sorted);
            $median = $n % 2 === 1 ? $sorted[intdiv($n, 2)] : ($sorted[$n / 2 - 1] + $sorted[$n / 2]) / 2;
            foreach ($cpas as $id => $cpa) {
                if ($cpa > self::CPA_FACTOR * $median) {
                    $flags[] = ['campaign_id' => (string) $id, 'flag' => 'cpa_spike', 'detail' => sprintf('Cost per conversion %.2f is more than %.0fx the median %.2f.', $cpa, self::CPA_FACTOR, $median)];
                }
            }
        }

        return $flags;
    }
}
