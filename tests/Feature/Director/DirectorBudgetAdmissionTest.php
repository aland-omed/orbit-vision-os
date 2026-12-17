<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/director.php';

use App\Modules\Policy\Infrastructure\ExecutionReservation;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
    fakeAgent();
    [$this->director] = directorFakes();
    $this->owner = directorUser();
});

it('reserves each Director turn against the same agency ceiling across users', function (): void {
    config(['orbit.budgets.agency_monthly_usd' => '2']);
    directorTurn($this->owner)->assertCreated()->assertJsonPath('data.turn.status', 'running');
    directorTurn(directorUser())->assertCreated()->assertJsonPath('data.turn.status', 'unavailable')
        ->assertJsonPath('data.turn.error.code', 'agency_budget');
    expect($this->director->starts)->toHaveCount(1)
        ->and(asOwner(fn () => ExecutionReservation::query()->whereNull('released_at')->count()))->toBe(1);
});

it('does not call a ready Director unless metered execution is explicitly enabled', function (): void {
    config(['orbit.billing.providers.anthropic' => false]);
    directorTurn($this->owner)->assertCreated()->assertJsonPath('data.turn.status', 'unavailable')
        ->assertJsonPath('data.turn.error.code', 'billing_disabled');
    expect($this->director->starts)->toBe([])
        ->and(asOwner(fn () => ExecutionReservation::query()->count()))->toBe(0);
});

it('keeps ambiguous Director starts reserved but releases definitive refusals', function (): void {
    $this->director->onStart = 'unavailable';
    directorTurn($this->owner)->assertCreated()->assertJsonPath('data.turn.status', 'failed');
    expect(asOwner(fn () => ExecutionReservation::query()->whereNull('released_at')->count()))->toBe(1);
    $this->director->onStart = 'busy';
    directorTurn($this->owner, key: 'next-turn')->assertCreated()->assertJsonPath('data.turn.status', 'failed');
    expect(asOwner(fn () => ExecutionReservation::query()->whereNull('released_at')->count()))->toBe(1)
        ->and(asOwner(fn () => ExecutionReservation::query()->where('accounting_status', 'not_incurred')->count()))->toBe(1);
});
