<?php

declare(strict_types=1);

use App\Modules\Director\Domain\DirectorCardSchema;
use App\Modules\Shared\Contracts\ContractViolation;
use App\Modules\Shared\Contracts\DirectorDeltaPayload;
use App\Modules\Shared\Contracts\ImageRecordPayload;
use App\Modules\Shared\Contracts\PolicyStatePayload;
use App\Modules\Shared\Contracts\StepCompletePayload;
use App\Modules\Shared\Contracts\StepFailPayload;

/** @return array<string, array{0: string, 1: string}> every shared invalid fixture, also rejected by the Zod tests */
function invalidFixtures(): array
{
    $cases = [];
    foreach (['step_complete', 'image_record', 'step_fail', 'policy_state'] as $contract) {
        foreach (glob(dirname(__DIR__, 3)."/contracts/fixtures/invalid/{$contract}/*.json") ?: [] as $file) {
            $cases["{$contract}/".basename($file)] = [$contract, $file];
        }
    }

    return $cases;
}

it('parses the shared step completion fixture', function (): void {
    $p = StepCompletePayload::fromArray(contractFixture('step_complete'));

    expect(array_map(fn ($u) => [$u->model, (string) $u->costUsd, $u->inputTokens, $u->cacheReadTokens], $p->modelUsage))->toBe([
        ['claude-sonnet-5-5', '0.091200', 15234, 9000],
        ['claude-haiku-5-5', '0.004100', 3000, 0],
    ])->and((string) $p->totalCostUsdEstimate)->toBe('0.095300')
        ->and($p->numTurns)->toBe(7);
});

it('parses the shared image record fixture', function (): void {
    $p = ImageRecordPayload::fromArray(contractFixture('image_record'));

    expect([$p->operation, $p->model, $p->images, (string) $p->usdEstimate])->toBe(['image.generate', 'gpt-image-2.5-flare', 1, '0.125060']);
});

it('rejects every shared invalid fixture', function (string $contract, string $file): void {
    $data = json_decode((string) file_get_contents($file), true);
    $parse = match ($contract) {
        'step_complete' => fn () => StepCompletePayload::fromArray($data),
        'step_fail' => fn () => StepFailPayload::fromArray($data),
        'policy_state' => fn () => PolicyStatePayload::fromArray($data),
        default => fn () => ImageRecordPayload::fromArray($data),
    };

    expect($parse)->toThrow(ContractViolation::class);
})->with(invalidFixtures());

it('parses the shared step failure fixture', function (): void {
    $p = StepFailPayload::fromArray(contractFixture('step_fail'));

    expect([$p->reason, $p->detail, $p->spendKnown, $p->costs->numTurns, (string) $p->costs->totalCostUsdEstimate, $p->sessionId()])
        ->toBe(['max_budget', 'error_max_budget_usd', true, 18, '4.021300', '5a1c0e4e-3c0a-4c5e-9a2a-6c1f3d2b9e10']);
});

it('parses the shared policy state fixture, and Laravel answers in the same shape', function (): void {
    $fixture = contractFixture('policy_state');
    expect(PolicyStatePayload::fromArray($fixture)->toArray())->toBe($fixture);

    $answer = test()->flushHeaders()->withToken((string) config('orbit.service_token'))->getJson('/internal/v1/policy/state')->assertOk()->json('data');
    expect(array_keys($answer))->toBe(array_keys($fixture))
        ->and(PolicyStatePayload::fromArray($answer)->toArray())->toBe($answer);
});

it('has invalid fixtures for every contract', function (): void {
    $byContract = array_count_values(array_map(fn (array $c): string => $c[0], invalidFixtures()));
    expect(count(invalidFixtures()))->toBeGreaterThanOrEqual(24)
        ->and(array_keys($byContract))->toEqualCanonicalizing(['step_complete', 'image_record', 'step_fail', 'policy_state']);
});

/*
 * Director delta and card fixtures (docs/PROTOCOLS.md section 10), written by the agent service's
 * Director runner and arriving with its branch. They are required: a missing set fails here with a
 * clear message instead of skipping, as the agent_event fixtures do.
 */
function directorFixtures(string $pattern): array
{
    return glob(base_path("contracts/fixtures/{$pattern}")) ?: [];
}

it('parses every valid shared Director delta fixture', function (): void {
    $files = directorFixtures('director_delta*.json');
    expect($files)->not->toBeEmpty('contracts/fixtures/director_delta*.json are missing; they come from the agent service Director runner branch');
    foreach ($files as $file) {
        expect(fn () => DirectorDeltaPayload::fromJson((string) file_get_contents($file)))->not->toThrow(ContractViolation::class, basename($file));
    }
});

it('rejects every invalid shared Director delta fixture', function (): void {
    $files = directorFixtures('invalid/director_delta/*.json');
    expect($files)->not->toBeEmpty('contracts/fixtures/invalid/director_delta/*.json are missing; they come from the agent service Director runner branch');
    foreach ($files as $file) {
        expect(fn () => DirectorDeltaPayload::fromJson((string) file_get_contents($file)))->toThrow(ContractViolation::class);
    }
});

it('accepts every valid shared Director card fixture', function (): void {
    $files = directorFixtures('director_card_*.json');
    expect($files)->not->toBeEmpty('contracts/fixtures/director_card_*.json are missing; they come from the agent service Director runner branch');
    foreach ($files as $file) {
        $card = json_decode((string) file_get_contents($file), true);
        expect($card)->toBeArray(basename($file))
            ->and(DirectorCardSchema::validate($card))->toBe([], basename($file));
    }
});

it('rejects every invalid shared Director card fixture', function (): void {
    $files = directorFixtures('invalid/director_card/*.json');
    expect($files)->not->toBeEmpty('contracts/fixtures/invalid/director_card/*.json are missing; they come from the agent service Director runner branch');
    foreach ($files as $file) {
        $card = json_decode((string) file_get_contents($file), true);
        expect(is_array($card) ? DirectorCardSchema::validate($card) : ['/' => ['not an object']])->not->toBe([], basename($file).' should be refused');
    }
});
