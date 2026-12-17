<?php

declare(strict_types=1);

namespace App\Modules\Production\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Row of `revision_requests`: a production person asks for a change, routed to the Producer.
 *
 * @property string $id
 * @property string $client_id
 * @property string $from_user_id
 * @property string $target_role
 * @property string $subject_type
 * @property string $subject_id
 * @property string|null $scene_ref
 * @property string $message
 * @property string $status
 * @property array<string, mixed> $response
 * @property string|null $run_id
 */
final class RevisionRequest extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'revision_requests';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['response' => 'array'];
    }

    /** @return array<string, mixed> */
    public function toView(): array
    {
        return ['id' => $this->id, 'target_role' => $this->target_role, 'subject_type' => $this->subject_type, 'subject_id' => $this->subject_id,
            'scene_ref' => $this->scene_ref, 'message' => $this->message, 'status' => $this->status, 'run_id' => $this->run_id, 'response' => (object) $this->response];
    }
}
