<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

/** `pass` opens the approval, `fail` sends the work back for a revision with `note`, `error` blocks the step for a person. */
final readonly class PreApprovalResult
{
    /** @param array<string, mixed> $detail */
    public function __construct(public string $status, public string $note = '', public array $detail = []) {}

    public function passed(): bool
    {
        return $this->status === 'pass';
    }
}
