<?php

declare(strict_types=1);

namespace App\Modules\Clients\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Database\Factories\ClientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $name
 * @property string $slug
 * @property string|null $sector
 * @property string|null $city
 * @property list<string> $languages
 * @property string $status
 * @property string $timezone
 * @property string|null $monthly_ai_budget_usd
 * @property CarbonImmutable|null $ai_paused_at set while the owner has paused this client's AI work
 * @property string|null $ai_paused_by
 */
#[Fillable(['name', 'slug', 'sector', 'city', 'languages', 'status', 'timezone', 'monthly_ai_budget_usd', 'ai_paused_at', 'ai_paused_by'])]
#[UseFactory(ClientFactory::class)]
final class Client extends Model
{
    use BelongsToClient;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** @use HasFactory<ClientFactory> */
    use HasFactory;

    use HasUuids;

    /** The client row is keyed by its own id under RLS. */
    public static function clientColumn(): string
    {
        return 'id';
    }

    /** @return HasMany<ClientMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(ClientMember::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['languages' => 'array', 'monthly_ai_budget_usd' => 'decimal:2', 'ai_paused_at' => 'immutable_datetime', 'profile_updated_at' => 'immutable_datetime'];
    }
}
