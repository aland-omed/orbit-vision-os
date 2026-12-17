<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A session Laravel learned for a step row, with the start it belongs to (re-review M1).
 *
 * @property string $id
 * @property string $step_id
 * @property string $run_id
 * @property string|null $client_id
 * @property int $start_count
 * @property string $session_id
 */
final class StepSession extends Model
{
    use BelongsToClient, HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    /** Idempotent: a session is recorded once per step row. Caller holds owner scope. */
    public static function remember(RunStep $step, string $sessionId): void
    {
        self::query()->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'step_id' => $step->id,
            'run_id' => $step->run_id,
            'client_id' => $step->client_id,
            'start_count' => $step->start_count,
            'session_id' => $sessionId,
        ]);
    }

    /** The start a known session of this step belongs to, or null when the session is unknown. */
    public static function startOf(RunStep $step, string $sessionId): ?int
    {
        $start = self::query()->where('step_id', $step->id)->where('session_id', $sessionId)->value('start_count');

        return is_int($start) ? $start : null;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['start_count' => 'integer'];
    }
}
