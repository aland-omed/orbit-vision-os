<?php

declare(strict_types=1);

namespace App\Modules\Production\Application;

use App\Modules\Identity\Infrastructure\User;
use App\Modules\Production\Domain\CapacityRefused;
use App\Modules\Production\Infrastructure\Availability;
use App\Modules\Production\Infrastructure\ProductionAssignment;
use Carbon\CarbonImmutable;

/**
 * The capacity model (docs/API-CONTRACTS.md "Phase 4 production"): hours of availability per person per
 * Monday-to-Sunday week against the effort of their non-cancelled assignments. A shoot-day is 8 hours.
 * Pure arithmetic over stored rows; it never guesses availability that was not entered.
 */
final readonly class CapacityPlanner
{
    public const SHOOT_DAY_HOURS = 8.0;

    public static function weekStart(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC')?->startOfWeek(CarbonImmutable::MONDAY) ?? throw new \InvalidArgumentException('Dates use the Y-m-d format.');
    }

    /** @return array{week_start: string, available_hours: float, booked_hours: float, days: list<array{date: string, hours: float}>} */
    public function week(string $userId, string $date, ?string $ignoreAssignmentId = null): array
    {
        $start = self::weekStart($date);
        $from = $start->format('Y-m-d');
        $to = $start->addDays(6)->format('Y-m-d');
        $days = [];
        $available = 0.0;
        foreach (Availability::query()->where('user_id', $userId)->whereBetween('date', [$from, $to])->orderBy('date')->get() as $row) {
            $hours = (float) $row->hours;
            $days[] = ['date' => $row->day(), 'hours' => $hours];
            $available += $hours;
        }
        $booked = (float) ProductionAssignment::query()->where('assignee_user_id', $userId)->where('status', '<>', 'cancelled')
            ->whereBetween('scheduled_on', [$from, $to])
            ->when($ignoreAssignmentId !== null, fn ($q) => $q->where('id', '<>', $ignoreAssignmentId))
            ->sum('effort_hours');

        return ['week_start' => $from, 'available_hours' => round($available, 1), 'booked_hours' => round($booked, 1), 'days' => $days];
    }

    /** @throws CapacityRefused */
    public function assertRoom(string $userId, string $person, string $kind, string $date, float $hours, ?string $ignoreAssignmentId = null): void
    {
        $week = $this->week($userId, $date, $ignoreAssignmentId);
        $base = ['person' => $person, 'week_start' => $week['week_start'], 'available_hours' => $week['available_hours'], 'booked_hours' => $week['booked_hours'], 'requested_hours' => $hours];
        if ($kind === 'shoot') {
            $dayHours = collect($week['days'])->firstWhere('date', $date)['hours'] ?? 0.0;
            if ($dayHours <= 0.0) {
                throw CapacityRefused::because('not_available_that_day', $base + ['date' => $date]);
            }
        }
        if ($week['booked_hours'] + $hours > $week['available_hours'] + 0.0001) {
            throw CapacityRefused::because('capacity', $base + ['free_hours' => round(max(0.0, $week['available_hours'] - $week['booked_hours']), 1)]);
        }
    }

    /** @return list<array<string, mixed>> */
    public function people(string $weekOf): array
    {
        $out = [];
        foreach (User::query()->whereIn('role_rbac', ['videographer', 'editor'])->orderBy('name')->get() as $user) {
            $week = $this->week($user->id, $weekOf);
            $free = max(0.0, $week['available_hours'] - $week['booked_hours']);
            $shootBooked = (float) ProductionAssignment::query()->where('assignee_user_id', $user->id)->where('kind', 'shoot')->where('status', '<>', 'cancelled')
                ->whereBetween('scheduled_on', [$week['week_start'], CarbonImmutable::parse($week['week_start'])->addDays(6)->format('Y-m-d')])->sum('effort_hours');
            $out[] = [
                'user_id' => $user->id, 'name' => $user->name, 'role' => $user->role_rbac->value,
                'available_hours' => $week['available_hours'], 'booked_hours' => $week['booked_hours'], 'free_hours' => round($free, 1),
                'shoot_days_available' => round($week['available_hours'] / self::SHOOT_DAY_HOURS, 1), 'shoot_days_booked' => round($shootBooked / self::SHOOT_DAY_HOURS, 1),
                'days' => $week['days'],
            ];
        }

        return $out;
    }
}
