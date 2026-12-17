<?php

declare(strict_types=1);

namespace App\Modules\Creative\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The Reviewer's verdict and findings on a graphic, stored next to the deterministic checks (append-only).
 *
 * @property string $id
 * @property string $client_id
 * @property string $run_id
 * @property string $step_id
 * @property string $artifact_version_id
 * @property string $verdict
 * @property list<array{severity: string, area: string, location: string, issue: string, suggestion: string}> $findings
 * @property list<string> $checks_run
 * @property bool $needs_native_review
 * @property bool $pixels_seen
 * @property string $request_hash
 * @property CarbonImmutable $created_at
 */
final class QaReview extends Model
{
    use BelongsToClient, HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'qa_reviews';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['findings' => 'array', 'checks_run' => 'array', 'needs_native_review' => 'boolean', 'pixels_seen' => 'boolean', 'created_at' => 'immutable_datetime'];
    }
}
