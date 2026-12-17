<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Application;

use App\Modules\Integrations\Domain\Platform;
use App\Modules\Integrations\Infrastructure\ConnectedAccount;
use App\Modules\Integrations\Infrastructure\OAuthClient;
use App\Modules\Integrations\Infrastructure\OAuthState;
use App\Modules\Integrations\Infrastructure\PlatformApp;
use App\Modules\Shared\Domain\Refusal;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Starting and completing OAuth, test accounts, disconnecting and recording a platform app's real
 * review state (p6.integrations). Tokens are encrypted at the moment they arrive and never logged.
 */
final readonly class Connections
{
    public const STATE_TTL_MINUTES = 10;

    public function __construct(private DatabaseScope $scope, private OAuthClient $oauth) {}

    /** @return array{authorize_url: string, state_expires_at: string} */
    public function start(string $clientId, Platform $platform, string $userId): array
    {
        if (! ResolveMode::hasCredentials($platform->appKey())) {
            throw new Refusal('test_mode', 'No app credentials are configured, so this platform stays in test mode.', 409, ['reason' => 'no_credentials']);
        }
        $state = Str::random(48);
        $expires = CarbonImmutable::now()->addMinutes(self::STATE_TTL_MINUTES);
        $this->scope->runAsOwner(fn () => OAuthState::query()->create([
            'client_id' => $clientId, 'platform' => $platform->value, 'state_hash' => hash('sha256', $state),
            'user_id' => $userId, 'expires_at' => $expires, 'created_at' => CarbonImmutable::now(),
        ]));

        return ['authorize_url' => $this->oauth->authorizeUrl($platform, $state), 'state_expires_at' => $expires->toIso8601String()];
    }

    /** @throws Refusal */
    public function complete(string $state, string $code, string $userId): ConnectedAccount
    {
        $hash = hash('sha256', $state);
        // The single-use mark is taken first, atomically, so a replayed callback cannot exchange twice.
        $row = $this->scope->runAsOwner(// Review L1: only the person who started the sign-in can finish it (a state replayed by another session is refused untouched).
            function () use ($hash, $userId): ?OAuthState {
                $claimed = OAuthState::query()->where('state_hash', $hash)->where('user_id', $userId)->whereNull('used_at')->where('expires_at', '>', CarbonImmutable::now())
                    ->update(['used_at' => CarbonImmutable::now()]);

                return $claimed === 1 ? OAuthState::query()->where('state_hash', $hash)->first() : null;
            });
        if (! $row instanceof OAuthState) {
            throw new Refusal('invalid_state', 'The sign-in link is unknown, expired or already used.', 422);
        }
        $platform = Platform::from($row->platform);
        $tokens = $this->oauth->exchange($platform, $code);

        return $this->scope->runAsOwner(fn (): ConnectedAccount => DB::transaction(function () use ($row, $platform, $tokens): ConnectedAccount {
            $account = ConnectedAccount::query()->where('client_id', $row->client_id)->where('platform', $platform->value)
                ->where('external_id', $tokens['external_id'])->where('status', 'connected')->first() ?? new ConnectedAccount(['client_id' => $row->client_id, 'platform' => $platform->value]);
            $account->fill([
                'external_id' => $tokens['external_id'], 'display_name' => mb_substr($tokens['display_name'] ?? $platform->label(), 0, 200),
                'token_ciphertext' => Crypt::encryptString($tokens['access_token']),
                'refresh_token_ciphertext' => $tokens['refresh_token'] === null ? $account->refresh_token_ciphertext : Crypt::encryptString($tokens['refresh_token']),
                'scopes' => $tokens['scopes'], 'token_expires_at' => $tokens['expires_at'], 'test_mode' => false,
                'status' => 'connected', 'connected_at' => CarbonImmutable::now(), 'disconnected_at' => null,
            ])->save();

            return $account;
        }));
    }

    public function createTestAccount(string $clientId, Platform $platform, string $displayName): ConnectedAccount
    {
        return $this->scope->runAsOwner(fn (): ConnectedAccount => ConnectedAccount::query()->create([
            'client_id' => $clientId, 'platform' => $platform->value, 'display_name' => mb_substr(trim($displayName), 0, 200),
            'scopes' => [], 'test_mode' => true, 'status' => 'connected', 'connected_at' => CarbonImmutable::now(),
        ]));
    }

    public function disconnect(string $clientId, string $accountId): ConnectedAccount
    {
        return $this->scope->runAsOwner(function () use ($clientId, $accountId): ConnectedAccount {
            $account = ConnectedAccount::query()->where('client_id', $clientId)->findOrFail($accountId);
            $account->update([
                'token_ciphertext' => null, 'refresh_token_ciphertext' => null, 'status' => 'disconnected',
                'disconnected_at' => CarbonImmutable::now(),
            ]);

            return $account;
        });
    }

    public function recordAppReview(string $appKey, ?string $appId, string $status, ?bool $auditPassed, string $userId): PlatformApp
    {
        return $this->scope->runAsOwner(function () use ($appKey, $appId, $status, $auditPassed, $userId): PlatformApp {
            $app = PlatformApp::query()->find($appKey) ?? new PlatformApp(['app_key' => $appKey]);
            $app->fill(['app_id' => $appId, 'review_status' => $status, 'updated_by' => $userId]);
            if ($auditPassed !== null) {
                $app->audit_passed = $auditPassed;
            }
            $app->save();

            return $app;
        });
    }
}
