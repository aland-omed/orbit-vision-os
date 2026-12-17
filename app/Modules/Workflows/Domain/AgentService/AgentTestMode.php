<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain\AgentService;

use RuntimeException;

/**
 * The agent service started nothing because it cannot run sessions here (docs/PRINCIPLES.md rule 8): no
 * Anthropic key (`test_mode`), or a dependency it needs is missing (`dependency_missing`, for
 * example the session store). Either way the step is blocked in labelled test mode, never retried
 * as if it might have started.
 */
final class AgentTestMode extends RuntimeException
{
    public const NO_KEY = 'no_anthropic_key';

    public const DEPENDENCY_MISSING = 'dependency_missing';

    /** Laravel's `GET /internal/v1/policy/state` did not answer, so the session would have no tools. */
    public const POLICY_UNAVAILABLE = 'policy_unavailable';

    /** Reads `error.reason` of a 409 `test_mode` answer; anything unknown counts as no key. */
    public static function fromAnswer(mixed $reason): self
    {
        $reason = in_array($reason, [self::NO_KEY, self::POLICY_UNAVAILABLE], true) ? $reason : self::NO_KEY;

        return new self('Agent service is in test mode.', $reason);
    }

    public function __construct(string $message = '', public readonly string $reason = self::NO_KEY, public readonly ?string $dependency = null)
    {
        parent::__construct($message);
    }

    /** @return array<string, mixed> the blocker detail */
    public function detail(): array
    {
        return match ($this->reason) {
            self::DEPENDENCY_MISSING => ['test_mode' => true, 'reason' => self::DEPENDENCY_MISSING, 'dependency' => $this->dependency],
            self::POLICY_UNAVAILABLE => ['test_mode' => true, 'reason' => self::POLICY_UNAVAILABLE],
            default => ['test_mode' => true, 'reason' => self::NO_KEY, 'missing_credential' => 'ANTHROPIC_API_KEY'],
        };
    }

    public function summary(): string
    {
        return match ($this->reason) {
            self::DEPENDENCY_MISSING => mb_substr('Test mode: the agent service is missing '.($this->dependency ?? 'a dependency').', so no session can start', 0, 200),
            self::POLICY_UNAVAILABLE => 'Test mode: the agent service cannot read the policy state, so no session can start without working tools',
            default => 'Test mode: the agent service has no Anthropic key, so no session can start',
        };
    }
}
