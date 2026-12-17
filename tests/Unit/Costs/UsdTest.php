<?php

declare(strict_types=1);

use App\Modules\Costs\Domain\Usd;

it('keeps six decimals exactly, including SDK floats', function (): void {
    expect((string) Usd::of('1.5'))->toBe('1.500000')
        ->and((string) Usd::of(0.0912))->toBe('0.091200')
        ->and((string) Usd::of(0.1)->plus(Usd::of(0.2)))->toBe('0.300000')
        ->and((string) Usd::of(12))->toBe('12.000000');
});

it('rounds half up to the micro-dollar', function (): void {
    expect((string) Usd::of('0.0000005'))->toBe('0.000001')
        ->and((string) Usd::of('0.0000004'))->toBe('0.000000')
        ->and((string) Usd::of('1.2345675'))->toBe('1.234568')
        ->and((string) Usd::of('999999.999999'))->toBe('999999.999999');
});

it('subtracts without going below zero', function (): void {
    expect((string) Usd::of('1')->minusFloorZero(Usd::of('0.25')))->toBe('0.750000')
        ->and(Usd::of('1')->minusFloorZero(Usd::of('2'))->isZero())->toBeTrue();
});

it('compares amounts', function (): void {
    expect(Usd::of('8.000001')->greaterThan(Usd::of('8')))->toBeTrue()
        ->and(Usd::of('8')->greaterThan(Usd::of('8.000000')))->toBeFalse();
});

it('rejects negative, non-numeric and non-finite amounts', function (mixed $value): void {
    expect(fn () => Usd::of($value))->toThrow(InvalidArgumentException::class);
})->with(['-1', 'abc', '1e3', -0.5, INF, '1,5', '1000000', '999999.9999995']);
