<?php

declare(strict_types=1);

namespace App\Modules\Director\Infrastructure;

use App\Modules\Director\Domain\TurnStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One user message to the Director and its reply: the user's text, the narration text from the
 * stream, and the structured results (cards Laravel built from rows). RLS on `user_id`.
 *
 * @property string $id
 * @property string $user_id
 * @property string $director_session_id
 * @property string $idempotency_key
 * @property string $request_hash
 * @property string $text
 * @property list<array{type: string, id: string}> $attachments
 * @property string $accounting_status
 * @property string $status
 * @property list<array<string, mixed>> $cards
 * @property string $reply_text
 * @property array<string, mixed>|null $result
 * @property array{code: string, message: string}|null $error
 * @property int $last_delta_seq
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['user_id', 'director_session_id', 'idempotency_key', 'request_hash', 'text', 'attachments', 'status', 'cards', 'reply_text', 'result', 'error', 'accounting_status', 'last_delta_seq', 'started_at', 'finished_at'])]
final class DirectorTurn extends Model
{
    use HasUuids;

    public function turnStatus(): TurnStatus
    {
        return TurnStatus::from($this->status);
    }

    /** @return array<string, mixed> the turn as the API returns it (no session id, no hashes) */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'accounting_status' => $this->accounting_status ?? 'unknown',
            'text' => $this->text,
            'attachments' => $this->attachments,
            'reply_text' => $this->reply_text,
            'cards' => $this->cards,
            'error' => $this->error,
            'created_at' => $this->created_at?->toIso8601ZuluString('microsecond'),
            'finished_at' => $this->finished_at?->toIso8601ZuluString('microsecond'),
        ];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'attachments' => 'array',
            'cards' => 'array',
            'result' => 'array',
            'error' => 'array',
            'last_delta_seq' => 'integer',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
