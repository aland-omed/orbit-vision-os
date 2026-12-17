<?php

declare(strict_types=1);

namespace App\Modules\Policy\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Issued capability token. The JWT is never stored; this row allows revocation and audit.
 *
 * @property string $jti
 * @property string|null $client_id
 * @property string $role_key
 * @property list<string> $scopes
 * @property string|null $run_id
 * @property string|null $step_id
 * @property string $image_budget_usd
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonInterface|null $created_at
 * @property string|null $user_id the user a per-turn Director token acts for (ADR 0013)
 * @property string|null $director_turn_id
 */
#[Fillable(['jti', 'client_id', 'role_key', 'scopes', 'run_id', 'step_id', 'image_budget_usd', 'expires_at', 'revoked_at', 'user_id', 'director_turn_id'])]
final class CapabilityToken extends Model
{
    use BelongsToClient;

    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $primaryKey = 'jti';

    protected $keyType = 'string';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'image_budget_usd' => 'decimal:4',
            'expires_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }
}
