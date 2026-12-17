<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain;

/**
 * Step states and the transitions allowed between them (docs/PROTOCOLS.md section 9). The
 * RunStep model refuses to save any other status change.
 */
enum StepStatus: string
{
    case Pending = 'pending';
    case Queued = 'queued';
    case Running = 'running';
    case Blocked = 'blocked';
    case Completed = 'completed';
    case Failed = 'failed';
    case Interrupted = 'interrupted';
    case Cancelled = 'cancelled';

    /** @return list<self> */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Pending => [self::Queued, self::Cancelled],
            self::Queued => [self::Running, self::Blocked, self::Cancelled],
            // Running → queued only while starting: the agent said the start did not happen.
            self::Running => [self::Completed, self::Failed, self::Blocked, self::Interrupted, self::Cancelled, self::Queued],
            self::Blocked => [self::Queued, self::Cancelled],
            self::Completed, self::Failed, self::Interrupted, self::Cancelled => [],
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
            throw IllegalTransition::step($this->value, $to->value);
        }
    }

    public function isTerminal(): bool
    {
        return $this->allowedNext() === [];
    }

    /**
     * States a run cancellation ends.
     *
     * @return list<string>
     */
    public static function open(): array
    {
        return [self::Pending->value, self::Queued->value, self::Running->value, self::Blocked->value];
    }
}
