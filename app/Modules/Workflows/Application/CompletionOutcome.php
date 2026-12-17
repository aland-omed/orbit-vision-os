<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

/** What the completion endpoint answers (docs/API-CONTRACTS.md section B, `/steps/{id}/complete`). */
final readonly class CompletionOutcome
{
    /** @param array<string, list<string>> $fields */
    private function __construct(public int $status, public ?string $code, public string $message, public string $stepStatus, public array $fields = []) {}

    public static function completed(): self
    {
        return new self(200, null, 'Step completed.', 'completed');
    }

    /** The agent reported a failure (`/steps/{id}/fail`): the step failed and waits for the owner. */
    public static function failed(): self
    {
        return new self(200, null, 'Step failed.', 'failed');
    }

    /** `/fail` for a reason that reports spend only: recorded, the step left to its owner (C.1). */
    public static function recorded(): self
    {
        return new self(200, null, 'Recorded; the step was not changed.', 'recorded');
    }

    /** @param array<string, list<string>> $fields */
    public static function invalidOutput(array $fields): self
    {
        return new self(422, 'invalid_output', 'Structured output does not match the step schema; the step failed.', 'failed', $fields);
    }

    public static function notRunning(string $status): self
    {
        return new self(409, 'step_not_running', "Step is {$status}; costs were recorded.", $status);
    }

    /** Costs recorded, but the step's definition could not be loaded: blocked for the owner (L6). */
    public static function blocked(): self
    {
        return new self(409, 'step_blocked', 'The step definition could not be loaded; costs were recorded and the step is blocked.', 'blocked');
    }

    /** Costs recorded, but the checks that must pass before an approval could not run: blocked for a person. */
    public static function checksUnavailable(): self
    {
        return new self(409, 'step_blocked', 'The pre-approval checks could not run; costs were recorded and the step is blocked for a person.', 'blocked');
    }

    /** The step has no session yet and is not running: retry later. */
    public static function sessionPending(string $status): self
    {
        return new self(409, 'session_pending', 'The step has no session yet; retry the completion later.', $status);
    }

    public static function sessionMismatch(string $status): self
    {
        return new self(409, 'session_mismatch', 'session_id is not the session Laravel started for this step.', $status);
    }
}
