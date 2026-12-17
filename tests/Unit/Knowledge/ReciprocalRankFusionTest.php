<?php

declare(strict_types=1);

use App\Modules\Knowledge\Domain\ReciprocalRankFusion;

it('fuses rankings by 1/(60+rank) and orders deterministically', function (): void {
    $fused = ReciprocalRankFusion::fuse(['full_text' => ['a', 'b', 'c'], 'semantic' => ['c', 'a', 'd']]);

    expect(array_column($fused, 'id'))->toBe(['a', 'c', 'b', 'd']);
    expect($fused[0]['score'])->toBe(round(1 / 61 + 1 / 62, 8))
        ->and($fused[0]['ranks'])->toBe(['full_text' => 1, 'semantic' => 2])
        ->and($fused[3]['ranks'])->toBe(['full_text' => null, 'semantic' => 3]);
});

it('ranks an item present in both lists above one that tops a single list', function (): void {
    $fused = ReciprocalRankFusion::fuse(['full_text' => ['x', 'both'], 'semantic' => ['y', 'both']]);

    expect($fused[0]['id'])->toBe('both');
});

it('breaks equal scores by id and handles one ranking or none', function (): void {
    expect(array_column(ReciprocalRankFusion::fuse(['full_text' => ['b'], 'semantic' => ['a']]), 'id'))->toBe(['a', 'b'])
        ->and(array_column(ReciprocalRankFusion::fuse(['full_text' => ['q', 'p']]), 'id'))->toBe(['q', 'p'])
        ->and(ReciprocalRankFusion::fuse(['full_text' => []]))->toBe([]);
});
