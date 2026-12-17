<?php

declare(strict_types=1);

namespace App\Modules\Reports\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A monthly report built from stored data.
 *
 * @property string $id
 * @property string $client_id
 * @property string $status
 * @property array<string, mixed> $snapshot
 * @property array{source: string, sections: list<array{key: string, text: string, confidence: string}>} $narrative
 * @property list<string> $confidence_notes
 * @property array<string, int> $data_sources
 * @property string|null $approval_id
 * @property string|null $pack_path
 * @property string|null $pack_hash
 * @property CarbonImmutable $generated_at
 */
final class Report extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'reports';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function month(): string
    {
        return substr((string) $this->getRawOriginal('period_start'), 0, 7);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['snapshot' => 'array', 'narrative' => 'array', 'confidence_notes' => 'array', 'data_sources' => 'array', 'generated_at' => 'immutable_datetime'];
    }
}
