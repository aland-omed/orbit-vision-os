<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Infrastructure;

use Illuminate\Database\Eloquent\Model;

/**
 * The real review state of one developer app (agency wide, no client data).
 *
 * @property string $app_key
 * @property string|null $app_id
 * @property string $review_status
 * @property bool $audit_passed
 */
final class PlatformApp extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'app_key';

    protected $keyType = 'string';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['audit_passed' => 'boolean'];
    }
}
