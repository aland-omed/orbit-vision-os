<?php

declare(strict_types=1);

namespace App\Modules\Calendar\Application;

use App\Modules\Calendar\Domain\SchedulingRefused;
use App\Modules\Production\Application\CapacityPlanner;
use Carbon\CarbonImmutable;

/**
 * The monthly plan's `checks`, computed in code (W3 version 2). Contract: each `publish` unit is tried against the
 * client's active contract and the work already scheduled, plus the plan's own earlier items. Capacity (p4.producer) compares, per
 * week, the shoot and edit hours the plan's filmed items need with the free hours of the videographers and editors
 * (availability minus booked assignments). With nobody in those roles it is `not_available`, and it says so.
 */
final readonly class PlanChecks
{
    /** Planning assumptions, stated in the output: one shoot-day and this many edit hours for each filmed item. */
    public const EDIT_HOURS_PER_ITEM = 6.0;

    public function __construct(private ContractLimits $limits, private CapacityPlanner $capacity) {}

    /**
     * @param  array<mixed>  $content
     * @return array{contract: array{status: string, items: list<array<string, mixed>>}, capacity: array<string, mixed>}
     */
    public function evaluate(string $clientId, array $content): array
    {
        $tally = [];
        $items = [];
        $planned = PlanItems::from($content);
        usort($planned, fn (array $a, array $b): int => [$a['date'], $a['index']] <=> [$b['date'], $b['index']]);
        foreach ($planned as $item) {
            $row = ['index' => $item['index'], 'date' => $item['date'], 'kind' => $item['kind']];
            try {
                $slot = $this->limits->resolve($clientId, $item['kind'], $item['date']);
                $key = $slot['deliverable_id'].'|'.$slot['period_start'];
                $already = $this->limits->scheduled($slot['deliverable_id'], $slot['period_start']) + ($tally[$key] ?? 0);
                if ($already + 1 > $slot['limit']) {
                    throw SchedulingRefused::because('contract_limit', ['kind' => $item['kind'], 'limit' => $slot['limit'], 'scheduled' => $already, 'period_start' => $slot['period_start']]);
                }
                $tally[$key] = ($tally[$key] ?? 0) + 1;
                $items[] = $row + ['status' => 'fits', 'reason' => null];
            } catch (SchedulingRefused $e) {
                $items[] = $row + ['status' => 'refused', 'reason' => $e->getMessage()];
            }
        }
        usort($items, fn (array $a, array $b): int => $a['index'] <=> $b['index']);

        return [
            'contract' => ['status' => 'checked', 'items' => $items, 'checked_at' => CarbonImmutable::now()->toIso8601String()],
            'capacity' => $this->capacity($planned),
        ];
    }

    /**
     * @param  list<array{index: int, date: string, kind: string, title: string}>  $planned
     * @return array<string, mixed>
     */
    private function capacity(array $planned): array
    {
        $filmed = array_values(array_filter($planned, fn (array $i): bool => in_array($i['kind'], PlanItems::FILMED, true)));
        $weeks = [];
        foreach ($filmed as $item) {
            $start = CapacityPlanner::weekStart($item['date'])->format('Y-m-d');
            $weeks[$start] = ($weeks[$start] ?? 0) + 1;
        }
        ksort($weeks);
        $probe = $weeks === [] ? CarbonImmutable::now()->format('Y-m-d') : array_key_first($weeks);
        $people = $this->capacity->people($probe);
        if ($people === []) {
            return ['status' => 'not_available', 'reason' => 'No videographer or editor exists yet, so there is no capacity to check the plan against.'];
        }
        $assumptions = ['shoot_hours_per_item' => CapacityPlanner::SHOOT_DAY_HOURS, 'edit_hours_per_item' => self::EDIT_HOURS_PER_ITEM, 'basis' => 'Each reel or video needs one shoot-day and the edit hours above in the week of its date.'];
        $rows = [];
        foreach ($weeks as $start => $count) {
            $free = ['videographer' => 0.0, 'editor' => 0.0];
            $available = 0.0;
            foreach ($this->capacity->people($start) as $p) {
                $free[$p['role']] = ($free[$p['role']] ?? 0.0) + (float) $p['free_hours'];
                $available += (float) $p['available_hours'];
            }
            $shoot = $count * CapacityPlanner::SHOOT_DAY_HOURS;
            $edit = $count * self::EDIT_HOURS_PER_ITEM;
            $status = $available <= 0.0 ? 'no_availability' : ($shoot <= $free['videographer'] + 0.0001 && $edit <= $free['editor'] + 0.0001 ? 'fits' : 'short');
            $rows[] = ['week_start' => $start, 'filmed_items' => $count, 'shoot_hours_needed' => $shoot, 'shoot_hours_free' => round($free['videographer'], 1),
                'edit_hours_needed' => $edit, 'edit_hours_free' => round($free['editor'], 1), 'status' => $status];
        }

        return ['status' => 'checked', 'weeks' => $rows, 'assumptions' => $assumptions, 'checked_at' => CarbonImmutable::now()->toIso8601String()]
            + ($rows === [] ? ['reason' => 'The plan has no filmed items (reel or video), so nothing needs shoot or edit capacity.'] : []);
    }
}
