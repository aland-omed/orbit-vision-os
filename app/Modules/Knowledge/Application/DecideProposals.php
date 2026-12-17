<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Application;

use Illuminate\Validation\ValidationException;

/**
 * The owner's bulk decision on proposed facts (p2.onboarding): many versions approved or rejected in
 * one atomic request. Each item names the exact version being decided (`expected_version`), so a
 * fact revised since it was shown is refused rather than decided blind. Runs inside MemoryWrites'
 * transaction and idempotency, so a repeated request returns the first answer and a failure leaves
 * nothing half-decided. Approving reuses ClientMemory::approve (lineage rules, embedding job);
 * rejecting needs a reason, kept on the row.
 */
final readonly class DecideProposals
{
    public const MAX_ITEMS = 100;

    public function __construct(private ClientMemory $memory) {}

    /**
     * @param  list<array{id: string, expected_version: int}>  $items
     * @return array{decision: string, results: list<array{id: string, status: string}>}
     */
    public function handle(string $client, string $actor, string $decision, array $items, ?string $reason): array
    {
        if ($decision === 'reject' && ($reason === null || trim($reason) === '')) {
            throw ValidationException::withMessages(['reason' => ['A reason is required to reject.']]);
        }
        $results = [];
        // Lock in id order so two overlapping bulk requests cannot deadlock.
        usort($items, fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
        foreach ($items as $item) {
            $row = $decision === 'approve'
                ? $this->memory->approve($client, $item['id'], $actor, 'fact', $item['expected_version'])
                : $this->memory->reject($client, $item['id'], $actor, 'fact', (string) $reason, $item['expected_version']);
            $results[] = ['id' => $item['id'], 'status' => (string) $row['status']];
        }

        return ['decision' => $decision, 'results' => $results];
    }
}
