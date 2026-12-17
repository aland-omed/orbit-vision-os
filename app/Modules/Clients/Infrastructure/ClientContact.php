<?php

declare(strict_types=1);

namespace App\Modules\Clients\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Row of `client_contacts` (docs/SCHEMA.md, p2.clients). Client scoped; written only by the Clients actions.
 *
 * @property string $id
 * @property string $name
 * @property string|null $role
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $preferred_language
 * @property CarbonInterface|null $updated_at
 */
final class ClientContact extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'client_contacts';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public $timestamps = true;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_primary' => 'boolean'];
    }
}
