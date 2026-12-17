<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class ClientFact extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'client_facts';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public $timestamps = false;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['value' => 'json', 'checked_at' => 'immutable_datetime', 'valid_from' => 'immutable_datetime', 'valid_to' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'approved_at' => 'immutable_datetime', 'rejected_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
