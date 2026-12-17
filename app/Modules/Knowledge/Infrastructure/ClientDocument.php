<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class ClientDocument extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'client_documents';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public $timestamps = false;

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['storage_key'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime', 'approved_at' => 'immutable_datetime', 'archived_at' => 'immutable_datetime'];
    }
}
