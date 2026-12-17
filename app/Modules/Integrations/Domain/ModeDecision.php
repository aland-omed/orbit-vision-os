<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Domain;

/** Whether an account may talk to its platform (`live`) or runs in labelled test mode, and why not. */
final readonly class ModeDecision
{
    private function __construct(public bool $live, public ?string $reason) {}

    public static function live(): self
    {
        return new self(true, null);
    }

    /** @param  'test_account'|'no_token'|'no_app'|'app_not_approved'|'no_credentials'|'disconnected'  $reason */
    public static function test(string $reason): self
    {
        return new self(false, $reason);
    }

    public function mode(): string
    {
        return $this->live ? 'live' : 'test';
    }
}
