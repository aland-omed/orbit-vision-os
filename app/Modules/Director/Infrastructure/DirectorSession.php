<?php

declare(strict_types=1);

namespace App\Modules\Director\Infrastructure;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One Director session per user (docs/PRINCIPLES.md section 7). RLS on `user_id` against `app.user_id`.
 * `session_id` is the SDK's session id: stored here only, never in an event, delta or API answer.
 *
 * @property string $id
 * @property string $user_id
 * @property string|null $session_id
 * @property string $status
 * @property CarbonImmutable|null $last_turn_at
 */
#[Fillable(['user_id', 'session_id', 'status', 'last_turn_at'])]
#[Hidden(['session_id'])]
final class DirectorSession extends Model
{
    use HasUuids;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['last_turn_at' => 'immutable_datetime'];
    }
}
