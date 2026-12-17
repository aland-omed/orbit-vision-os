<?php

declare(strict_types=1);

namespace App\Modules\Occasions\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * An official announcement of an occasion's Gregorian date for one year (append-only evidence).
 *
 * @property string $id
 * @property string $occasion_id
 * @property int $year
 * @property string $source_url
 * @property string $recorded_by
 */
final class OccasionAnnouncement extends Model
{
    use BelongsToClient, HasUuids;

    public $timestamps = false;

    protected $table = 'occasion_announcements';

    protected $guarded = [];

    public static function sharesAgencyRows(): bool
    {
        return true;
    }

    public function announcedDate(): string
    {
        return substr((string) $this->getRawOriginal('announced_date'), 0, 10);
    }

    public function announcedOn(): string
    {
        return substr((string) $this->getRawOriginal('announced_on'), 0, 10);
    }

    /** @return array{date: string, source_url: string, announced_on: string, recorded_by: string} */
    public function present(): array
    {
        return ['date' => $this->announcedDate(), 'source_url' => $this->source_url, 'announced_on' => $this->announcedOn(), 'recorded_by' => $this->recorded_by];
    }
}
