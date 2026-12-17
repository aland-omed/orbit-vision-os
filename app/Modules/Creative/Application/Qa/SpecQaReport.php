<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application\Qa;

/** The seven checks of one design spec version. */
final readonly class SpecQaReport
{
    /** @param list<CheckResult> $checks */
    public function __construct(public string $artifactId, public string $title, public array $checks, public bool $cached) {}

    public function passed(): bool
    {
        foreach ($this->checks as $c) {
            if (! $c->passed) {
                return false;
            }
        }

        return $this->checks !== [];
    }

    /** @return list<CheckResult> */
    public function failures(): array
    {
        return array_values(array_filter($this->checks, fn (CheckResult $c): bool => ! $c->passed));
    }
}
