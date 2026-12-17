<?php

declare(strict_types=1);

namespace App\Modules\Production\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Row of `assignment_messages`: one recorded question, answer, blocker, date proposal or note. Immutable.
 *
 * @property string $id
 * @property string $assignment_id
 * @property string|null $author_user_id
 * @property string $author_role
 * @property string $kind
 * @property string $body
 * @property list<string> $grounded_on
 */
final class AssignmentMessage extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'assignment_messages';

    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['grounded_on' => 'array'];
    }

    /** @return array<string, mixed> */
    public function toView(): array
    {
        return ['id' => $this->id, 'author_user_id' => $this->author_user_id, 'author_role' => $this->author_role, 'kind' => $this->kind, 'body' => $this->body,
            'grounded_on' => $this->grounded_on, 'created_at' => $this->created_at?->utc()->toIso8601ZuluString('microsecond')];
    }
}
