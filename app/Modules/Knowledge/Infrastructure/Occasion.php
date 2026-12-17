<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * An occasion registry row (docs/SCHEMA.md "Intelligence", ADR 0008). Agency-wide rows (null client)
 * are shared with every client scope; `client`-tier rows belong to one client. A row exists only
 * with its source, check time and verifier.
 *
 * @property string $id
 * @property string|null $client_id
 * @property string $tier
 * @property string $name
 * @property array<string, mixed> $date_rule
 * @property bool $requires_announcement
 * @property string $source_url
 * @property CarbonImmutable $checked_at
 * @property string $verified_by
 * @property string|null $notes
 */
#[Fillable(['client_id', 'tier', 'name', 'date_rule', 'requires_announcement', 'source_url', 'checked_at', 'verified_by', 'notes'])]
final class Occasion extends Model
{
    use BelongsToClient, HasUuids;

    /** A check older than this is stale: the registry needs yearly human verification. */
    public const STALE_AFTER_DAYS = 365;

    public static function sharesAgencyRows(): bool
    {
        return true;
    }

    public function isStale(?CarbonImmutable $now = null): bool
    {
        return $this->checked_at->lessThan(($now ?? CarbonImmutable::now())->subDays(self::STALE_AFTER_DAYS));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'date_rule' => 'array',
            'requires_announcement' => 'boolean',
            'checked_at' => 'immutable_datetime',
        ];
    }
}
