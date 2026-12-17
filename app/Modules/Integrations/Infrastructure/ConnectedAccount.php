<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Infrastructure;

use App\Modules\Integrations\Domain\Platform;
use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * A client's connected platform account. Tokens are stored encrypted and are hidden from every
 * serialization; only `accessToken()` (used by adapters) decrypts them.
 *
 * @property string $id
 * @property string $client_id
 * @property string $platform
 * @property string|null $external_id
 * @property string $display_name
 * @property string|null $token_ciphertext
 * @property string|null $refresh_token_ciphertext
 * @property list<string> $scopes
 * @property CarbonImmutable|null $token_expires_at
 * @property bool $test_mode
 * @property string $status
 */
final class ConnectedAccount extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'connected_accounts';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['token_ciphertext', 'refresh_token_ciphertext'];

    public function platformEnum(): Platform
    {
        return Platform::from($this->platform);
    }

    public function accessToken(): ?string
    {
        return $this->token_ciphertext === null ? null : Crypt::decryptString($this->token_ciphertext);
    }

    public function refreshToken(): ?string
    {
        return $this->refresh_token_ciphertext === null ? null : Crypt::decryptString($this->refresh_token_ciphertext);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['scopes' => 'array', 'test_mode' => 'boolean', 'token_expires_at' => 'immutable_datetime'];
    }
}
