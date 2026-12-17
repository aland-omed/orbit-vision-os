<?php

declare(strict_types=1);

namespace App\Modules\Creative\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One Codex template task (docs/API-CONTRACTS.md E.2). The work lives on branch `task/<id>` of the templates
 * repository until a human merges it; a task never changes `main`.
 *
 * @property string $id
 * @property string|null $client_id
 * @property string|null $template_id
 * @property string $template_key
 * @property string $template_kind
 * @property string $kind build|repair|variant|lint
 * @property string $status awaiting_owner|queued|running|succeeded|failed|needs_review|merged|rejected
 * @property string $origin owner|agent
 * @property string|null $run_id the run of the agent step that asked for it
 * @property bool $screenshot_allowed whether Codex may be given the screenshot
 * @property string|null $decided_by
 * @property string $idempotency_key
 * @property string $request_hash
 * @property array<string, mixed> $spec
 * @property string|null $screenshot_path
 * @property string $base_commit
 * @property string $branch
 * @property string|null $head_commit
 * @property string|null $requested_by
 * @property string|null $failure_code
 * @property string|null $failure_detail
 * @property string|null $review_reason
 * @property bool $test_mode
 * @property string|null $model
 * @property string|null $thread_id
 * @property array<string, mixed>|null $output
 * @property list<string>|null $files_changed
 * @property string|null $diff
 * @property bool $diff_truncated
 * @property array<string, mixed>|null $before_report
 * @property array<string, mixed>|null $after_report
 * @property array<string, int>|null $usage
 * @property string|null $usd_estimate
 * @property string $accounting_status
 * @property string|null $merged_version_id
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable $created_at
 */
final class TemplateTask extends Model
{
    use BelongsToClient;
    use HasUuids;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public static function sharesAgencyRows(): bool
    {
        return true;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'spec' => 'array', 'output' => 'array', 'files_changed' => 'array', 'before_report' => 'array', 'after_report' => 'array', 'usage' => 'array',
            'test_mode' => 'boolean', 'screenshot_allowed' => 'boolean', 'diff_truncated' => 'boolean',
            'started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime', 'decided_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Template, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(Template::class);
    }

    public function isOpenForDecision(): bool
    {
        return in_array($this->status, ['succeeded', 'needs_review'], true);
    }

    /** Relative path (local disk) of the stored screenshot of a repair task. */
    public static function screenshotPath(string $id): string
    {
        return (string) config('orbit.templates.task_inputs_dir')."/{$id}/screenshot.png";
    }
}
