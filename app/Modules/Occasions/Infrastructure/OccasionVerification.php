<?php

declare(strict_types=1);

namespace App\Modules\Occasions\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The yearly verification task of an occasion (p7.occasions). One per occasion and year.
 *
 * @property string $id
 * @property string $occasion_id
 * @property string|null $client_id
 * @property int $due_year
 * @property string $status
 * @property CarbonImmutable $opened_at
 * @property CarbonImmutable|null $completed_at
 * @property string|null $completed_by
 */
final class OccasionVerification extends Model
{
    use BelongsToClient, HasUuids;

    public $timestamps = false;

    protected $table = 'occasion_verifications';

    protected $guarded = [];

    public static function sharesAgencyRows(): bool
    {
        return true;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['opened_at' => 'immutable_datetime', 'completed_at' => 'immutable_datetime'];
    }
}
