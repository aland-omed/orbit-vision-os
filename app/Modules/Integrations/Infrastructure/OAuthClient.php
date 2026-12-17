<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Infrastructure;

use App\Modules\Integrations\Domain\Platform;
use App\Modules\Shared\Domain\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\RequestException;

/**
 * OAuth 2.0 authorization URLs and code exchange for Meta (Facebook Login), TikTok and Google,
 * written against their documented endpoints. Secrets come from `config('integrations')` (env).
 * Nothing here logs or returns a token to a caller other than the exchange result, which the
 * caller encrypts immediately.
 */
final readonly class OAuthClient
{
    public function __construct(private Http $http) {}

    public function authorizeUrl(Platform $platform, string $state): string
    {
        $app = $platform->appKey();
        $id = (string) config("integrations.apps.{$app}.client_id");
        $redirect = (string) config('integrations.redirect_uri');
        $scopes = $platform->scopes();

        return match ($app) {
            'meta' => 'https://www.facebook.com/'.config('integrations.graph_version').'/dialog/oauth?'.http_build_query([
                'client_id' => $id, 'redirect_uri' => $redirect, 'state' => $state, 'response_type' => 'code', 'scope' => implode(',', $scopes),
            ]),
            'tiktok' => 'https://www.tiktok.com/v2/auth/authorize/?'.http_build_query([
                'client_key' => $id, 'redirect_uri' => $redirect, 'state' => $state, 'response_type' => 'code', 'scope' => implode(',', $scopes),
            ]),
            default => 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
                'client_id' => $id, 'redirect_uri' => $redirect, 'state' => $state, 'response_type' => 'code', 'access_type' => 'offline', 'prompt' => 'consent', 'scope' => implode(' ', $scopes),
            ]),
        };
    }

    /**
     * @return array{access_token: string, refresh_token: string|null, expires_at: CarbonImmutable|null, external_id: string|null, display_name: string|null, scopes: list<string>}
     *
     * @throws Refusal when the platform rejects the exchange
     */
    public function exchange(Platform $platform, string $code): array
    {
        try {
            return match ($platform->appKey()) {
                'meta' => $this->meta($platform, $code),
                'tiktok' => $this->tiktok($platform, $code),
                default => $this->google($platform, $code),
            };
        } catch (RequestException $e) {
            // The exception text can carry the request URL; report only the status.
            throw new Refusal('oauth_exchange_failed', 'The platform rejected the authorization (HTTP '.$e->response->status().').', 502);
        }
    }

    /** @return array{access_token: string, refresh_token: string|null, expires_at: CarbonImmutable|null, external_id: string|null, display_name: string|null, scopes: list<string>} */
    private function meta(Platform $platform, string $code): array
    {
        $base = 'https://graph.facebook.com/'.config('integrations.graph_version');
        $short = $this->http->acceptJson()->get("{$base}/oauth/access_token", [
            'client_id' => config('integrations.apps.meta.client_id'), 'client_secret' => config('integrations.apps.meta.client_secret'),
            'redirect_uri' => config('integrations.redirect_uri'), 'code' => $code,
        ])->throw()->json();
        // Long-lived user token (about 60 days).
        $long = $this->http->acceptJson()->get("{$base}/oauth/access_token", [
            'grant_type' => 'fb_exchange_token', 'client_id' => config('integrations.apps.meta.client_id'),
            'client_secret' => config('integrations.apps.meta.client_secret'), 'fb_exchange_token' => $short['access_token'] ?? '',
        ])->throw()->json();
        $token = (string) ($long['access_token'] ?? '');
        $expires = isset($long['expires_in']) ? CarbonImmutable::now()->addSeconds((int) $long['expires_in']) : null;
        $externalId = null;
        $name = null;
        if ($platform === Platform::MetaAds) {
            $me = $this->http->acceptJson()->get("{$base}/me", ['fields' => 'id,name', 'access_token' => $token])->throw()->json();
            $externalId = isset($me['id']) ? (string) $me['id'] : null;
            $name = isset($me['name']) ? (string) $me['name'] : null;
        } else {
            // Pages the person manages; the first page (and its linked Instagram business account) is connected.
            $pages = $this->http->acceptJson()->get("{$base}/me/accounts", ['fields' => 'id,name,access_token,instagram_business_account{id,username}', 'access_token' => $token])->throw()->json('data') ?? [];
            foreach ($pages as $page) {
                if ($platform === Platform::Instagram && ! isset($page['instagram_business_account']['id'])) {
                    continue;
                }
                $externalId = (string) ($platform === Platform::Instagram ? $page['instagram_business_account']['id'] : $page['id']);
                $name = (string) ($platform === Platform::Instagram ? ($page['instagram_business_account']['username'] ?? $page['name']) : $page['name']);
                // Publishing uses the Page access token, which does not expire when derived from a long-lived user token.
                $token = (string) ($page['access_token'] ?? $token);
                $expires = null;
                break;
            }
            if ($externalId === null) {
                throw new Refusal('no_account_found', $platform === Platform::Instagram ? 'No Instagram business account is linked to a Page this login manages.' : 'This login manages no Facebook Page.', 422);
            }
        }

        return ['access_token' => $token, 'refresh_token' => null, 'expires_at' => $expires, 'external_id' => $externalId, 'display_name' => $name, 'scopes' => $platform->scopes()];
    }

    /** @return array{access_token: string, refresh_token: string|null, expires_at: CarbonImmutable|null, external_id: string|null, display_name: string|null, scopes: list<string>} */
    private function tiktok(Platform $platform, string $code): array
    {
        $r = $this->http->asForm()->acceptJson()->post('https://open.tiktokapis.com/v2/oauth/token/', [
            'client_key' => config('integrations.apps.tiktok.client_id'), 'client_secret' => config('integrations.apps.tiktok.client_secret'),
            'code' => $code, 'grant_type' => 'authorization_code', 'redirect_uri' => config('integrations.redirect_uri'),
        ])->throw()->json();
        $token = (string) ($r['access_token'] ?? '');
        if ($token === '') {
            throw new Refusal('oauth_exchange_failed', 'TikTok returned no access token.', 502);
        }

        return [
            'access_token' => $token, 'refresh_token' => isset($r['refresh_token']) ? (string) $r['refresh_token'] : null,
            'expires_at' => isset($r['expires_in']) ? CarbonImmutable::now()->addSeconds((int) $r['expires_in']) : null,
            'external_id' => isset($r['open_id']) ? (string) $r['open_id'] : null, 'display_name' => 'TikTok account',
            'scopes' => isset($r['scope']) ? array_values(array_filter(explode(',', (string) $r['scope']))) : $platform->scopes(),
        ];
    }

    /** @return array{access_token: string, refresh_token: string|null, expires_at: CarbonImmutable|null, external_id: string|null, display_name: string|null, scopes: list<string>} */
    private function google(Platform $platform, string $code): array
    {
        $app = $platform->appKey();
        $r = $this->http->asForm()->acceptJson()->post('https://oauth2.googleapis.com/token', [
            'client_id' => config("integrations.apps.{$app}.client_id"), 'client_secret' => config("integrations.apps.{$app}.client_secret"),
            'code' => $code, 'grant_type' => 'authorization_code', 'redirect_uri' => config('integrations.redirect_uri'),
        ])->throw()->json();
        $token = (string) ($r['access_token'] ?? '');
        if ($token === '') {
            throw new Refusal('oauth_exchange_failed', 'Google returned no access token.', 502);
        }
        $externalId = null;
        $name = $platform->label().' account';
        if ($platform === Platform::YouTube) {
            $channel = $this->http->acceptJson()->withToken($token)->get('https://www.googleapis.com/youtube/v3/channels', ['part' => 'id,snippet', 'mine' => 'true'])->throw()->json('items.0');
            if (is_array($channel)) {
                $externalId = (string) ($channel['id'] ?? '');
                $name = (string) ($channel['snippet']['title'] ?? $name);
            }
        }

        return [
            'access_token' => $token, 'refresh_token' => isset($r['refresh_token']) ? (string) $r['refresh_token'] : null,
            'expires_at' => isset($r['expires_in']) ? CarbonImmutable::now()->addSeconds((int) $r['expires_in']) : null,
            'external_id' => $externalId === '' ? null : $externalId, 'display_name' => $name,
            'scopes' => isset($r['scope']) ? array_values(array_filter(explode(' ', (string) $r['scope']))) : $platform->scopes(),
        ];
    }
}
