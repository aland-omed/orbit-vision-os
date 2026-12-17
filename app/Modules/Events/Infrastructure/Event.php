<?php

declare(strict_types=1);

namespace App\Modules\Events\Infrastructure;

use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Append-only: the runtime role has no update or delete grant on this table.
 *
 * @property int $seq
 * @property string $id
 * @property EventType $type
 * @property CarbonImmutable $occurred_at
 * @property string|null $run_id
 * @property string|null $step_id
 * @property string|null $role_key
 * @property string|null $client_id
 * @property string $actor
 * @property string $summary
 * @property array<string, mixed> $payload
 * @property EventSource $source
 */
final class Event extends Model
{
    use BelongsToClient;

    public $timestamps = false;

    protected $table = 'events';

    protected $primaryKey = 'seq';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'seq' => 'integer',
            'type' => EventType::class,
            'source' => EventSource::class,
            'payload' => 'array',
            'occurred_at' => 'immutable_datetime',
        ];
    }

    /**
     * The row shape used by backfill, replay and broadcast alike.
     *
     * @return array<string, mixed>
     */
    public function present(): array
    {
        return [
            'seq' => $this->seq,
            'id' => $this->id,
            'type' => $this->type->value,
            'occurred_at' => $this->occurred_at->toIso8601ZuluString('microsecond'),
            'run_id' => $this->run_id,
            'step_id' => $this->step_id,
            'role_key' => $this->role_key,
            'client_id' => $this->client_id,
            'actor' => $this->actor,
            'summary' => $this->summary,
            // Decoded as objects at every depth, so {} stays {} (a PHP array would encode as []).
            'payload' => json_decode((string) $this->getRawOriginal('payload'), false) ?? new \stdClass,
            'source' => $this->source->value,
        ];
    }
}
