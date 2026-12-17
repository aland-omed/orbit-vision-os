<?php

declare(strict_types=1);

namespace App\Modules\Policy\Domain;

use App\Modules\Costs\Domain\Usd;
use RuntimeException;

/** Raised before a step would push spend over a ceiling. Exceeding a budget blocks; it never continues. */
final class BudgetExceeded extends RuntimeException
{
    public function __construct(
        public readonly string $scope,
        public readonly Usd $limit,
        public readonly Usd $spent,
        public readonly Usd $requested,
    ) {
        parent::__construct("{$scope} budget {$limit} USD would be exceeded: spent {$spent}, step requests up to {$requested}.");
    }

    /** @return array<string, string> */
    public function detail(): array
    {
        return ['scope' => $this->scope, 'limit_usd' => (string) $this->limit, 'spent_usd' => (string) $this->spent, 'requested_usd' => (string) $this->requested];
    }
}
