<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Application;

use App\Modules\Integrations\Domain\ModeDecision;
use App\Modules\Integrations\Domain\Platform;
use App\Modules\Integrations\Infrastructure\ConnectedAccount;
use App\Modules\Integrations\Infrastructure\PlatformApp;

/**
 * The single place that decides live versus labelled test mode (docs/PRINCIPLES.md rule 8). An account is
 * live only when it is connected, not a test account, holds a token, its platform app is
 * approved and the app credentials are in the environment. Everything else is test mode with the
 * first missing condition as the reason. Adapters and actions ask here; none decides alone.
 */
final readonly class ResolveMode
{
    public function forAccount(ConnectedAccount $account): ModeDecision
    {
        if ($account->status !== 'connected') {
            return ModeDecision::test('disconnected');
        }
        if ($account->test_mode) {
            return ModeDecision::test('test_account');
        }
        if ($account->token_ciphertext === null) {
            return ModeDecision::test('no_token');
        }

        return $this->forPlatform($account->platformEnum());
    }

    /** The app-level part: review status and credentials. */
    public function forPlatform(Platform $platform): ModeDecision
    {
        $app = PlatformApp::query()->find($platform->appKey());
        if (! $app instanceof PlatformApp || $app->review_status === 'not_created') {
            return ModeDecision::test('no_app');
        }
        if ($app->review_status !== 'approved') {
            return ModeDecision::test('app_not_approved');
        }
        if (! self::hasCredentials($platform->appKey())) {
            return ModeDecision::test('no_credentials');
        }

        return ModeDecision::live();
    }

    public static function hasCredentials(string $appKey): bool
    {
        $id = config("integrations.apps.{$appKey}.client_id");
        $secret = config("integrations.apps.{$appKey}.client_secret");

        return is_string($id) && $id !== '' && is_string($secret) && $secret !== '';
    }
}
