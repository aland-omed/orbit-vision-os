<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

/**
 * Body of the agent service's `POST /director/turns` (docs/API-CONTRACTS.md section C). Laravel
 * builds it; the capability token in it is never logged.
 */
final readonly class DirectorTurnStartPayload
{
    /** @param list<array{type: string, id: string}> $attachments */
    public function __construct(
        public string $userId,
        public string $turnId,
        public ?string $sessionId,
        public string $text,
        public array $attachments,
        public string $capabilityToken,
        public string $model,
        public string $effort,
        public int $maxTurns,
        public float $maxBudgetUsd,
        public int $deadlineSeconds,
        public string $streamKey,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'user_id' => $this->userId,
            'turn_id' => $this->turnId,
            'session_id' => $this->sessionId,
            'text' => $this->text,
            'attachments' => $this->attachments,
            'capability_token' => $this->capabilityToken,
            'model' => $this->model,
            'effort' => $this->effort,
            'limits' => [
                'max_turns' => $this->maxTurns,
                'max_budget_usd' => $this->maxBudgetUsd,
                'deadline_s' => $this->deadlineSeconds,
            ],
            'stream_key' => $this->streamKey,
        ];
    }
}
