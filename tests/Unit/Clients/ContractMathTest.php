<?php

declare(strict_types=1);

use App\Modules\Clients\Domain\LedgerRollup;
use App\Modules\Clients\Domain\PeriodCalendar;
use App\Modules\Shared\Domain\Money;

it('keeps money as exact integer minor units', function (): void {
    expect(Money::fromDecimal('1500.5', 'USD')->minor)->toBe(150050)
        ->and(Money::fromDecimal('0.07', 'USD')->amount())->toBe('0.07')
        ->and(Money::fromDecimal('1500', 'IQD')->toArray())->toBe(['amount' => '1500.000', 'currency' => 'IQD', 'minor' => 1500000])
        ->and(Money::fromDecimal('19.99', 'EUR')->minor)->toBe(1999);
    foreach ([['1.234', 'USD'], ['-1', 'USD'], ['1e3', 'USD'], ['', 'USD'], ['1', 'GBP']] as [$amount, $currency]) {
        expect(fn () => Money::fromDecimal($amount, $currency))->toThrow(InvalidArgumentException::class);
    }
});

it('computes period boundaries from the original start without month-end drift', function (): void {
    $calendar = new PeriodCalendar('2026-01-31', '2026-04-15');
    expect([$calendar->start(0), $calendar->start(1), $calendar->start(2), $calendar->start(3)])->toBe(['2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30'])
        ->and($calendar->indexFor('2026-02-27'))->toBe(0)
        ->and($calendar->indexFor('2026-02-28'))->toBe(1)
        ->and($calendar->indexFor('2026-03-30'))->toBe(1)
        ->and($calendar->indexFor('2026-03-31'))->toBe(2)
        ->and($calendar->indexFor('2026-04-15'))->toBe(2)
        ->and($calendar->indexFor('2026-04-16'))->toBeNull()
        ->and($calendar->indexFor('2026-01-30'))->toBeNull()
        ->and($calendar->endExclusive(2))->toBe('2026-04-16')
        ->and($calendar->endExclusive(0))->toBe('2026-02-28')
        ->and($calendar->indexOfStart('2026-02-28'))->toBe(1)
        ->and($calendar->indexOfStart('2026-03-01'))->toBeNull()
        ->and($calendar->currentIndex('2026-01-30'))->toBeNull()
        ->and($calendar->currentIndex('2026-03-30'))->toBe(1)
        ->and($calendar->currentIndex('2027-01-01'))->toBe(2);
});

it('rolls up owed delivered remaining and overdelivered with integer math', function (): void {
    $calendar = new PeriodCalendar('2026-01-01', null);
    $d = ['d1' => ['kind' => 'reel', 'quantity_per_period' => 4]];
    $e = fn (string $period, string $type, int $q): array => ['deliverable_id' => 'd1', 'period_start' => $period, 'entry_type' => $type, 'quantity' => $q];
    $periods = LedgerRollup::compute($calendar, $d, [
        $e('2026-01-01', 'delivered', 3), $e('2026-01-01', 'approved', 2), $e('2026-02-01', 'carried_over', 1),
        $e('2026-02-01', 'delivered', 6), $e('2026-02-01', 'adjusted', -1), $e('2026-02-01', 'planned', 5),
    ], 1);
    expect($periods[0]['deliverables'][0])->toMatchArray(['owed' => 4, 'delivered' => 3, 'carried_out' => 1, 'remaining' => 0, 'overdelivered' => 0, 'approved' => 2])
        ->and($periods[1]['deliverables'][0])->toMatchArray(['carried_in' => 1, 'adjusted' => -1, 'owed' => 4, 'delivered' => 6, 'remaining' => 0, 'overdelivered' => 2, 'planned' => 5]);
});
