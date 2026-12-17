<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain;

/**
 * Run states and allowed transitions (docs/PROTOCOLS.md section 9). The WorkflowRun model refuses
 * to save any other status change.
 */
enum RunStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Blocked = 'blocked';
    case AwaitingApproval = 'awaiting_approval';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    /** @return list<self> */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Queued => [self::Running, self::Blocked, self::Cancelled],
            self::Running => [self::Blocked, self::AwaitingApproval, self::Completed, self::Cancelled],
            // Blocked → completed only by an approval decision (reject, or approve with nothing
            // left to run); DecideApproval is the only caller (p1.approval).
            self::Blocked => [self::Running, self::AwaitingApproval, self::Completed, self::Cancelled],
            self::AwaitingApproval => [self::Running, self::Completed, self::Cancelled],
            self::Completed, self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $to): bool
    {
        return in_array($to, $this->allowedNext(), true);
    }

    /** @throws IllegalTransition */
    public function assertCanTransitionTo(self $to): void
    {
        if (! $this->canTransitionTo($to)) {
            throw IllegalTransition::run($this->value, $to->value);
        }
    }

    public function isTerminal(): bool
    {
        return $this->allowedNext() === [];
    }

    /**
     * Runs whose ready steps the dispatcher promotes and starts.
     *
     * @return list<string>
     */
    public static function dispatchable(): array
    {
        return [self::Queued->value, self::Running->value, self::Blocked->value];
    }
}
