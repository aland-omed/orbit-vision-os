<?php

declare(strict_types=1);

namespace App\Modules\Production\Domain;

use RuntimeException;

/** The planner said no: the person has no room that week (or no availability that day). Rendered per locale. */
final class CapacityRefused extends RuntimeException
{
    /** @param array<string, string|int|float> $params */
    private function __construct(public readonly string $reason, public readonly array $params, string $english)
    {
        parent::__construct($english);
    }

    /** @param array<string, string|int|float> $params */
    public static function because(string $reason, array $params): self
    {
        $english = (new self($reason, $params, ''))->render('en');

        return new self($reason, $params, $english);
    }

    public function render(string $locale): string
    {
        $locale = in_array($locale, ['en', 'ckb', 'ar'], true) ? $locale : 'en';

        return __("production.{$this->reason}", array_map(strval(...), $this->params), $locale);
    }

    /** @return array<string, string|int|float> */
    public function details(): array
    {
        return ['reason' => $this->reason] + $this->params;
    }
}
