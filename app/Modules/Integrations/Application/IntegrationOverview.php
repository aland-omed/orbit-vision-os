<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Application;

use App\Modules\Integrations\Domain\Platform;
use App\Modules\Integrations\Infrastructure\ConnectedAccount;
use App\Modules\Integrations\Infrastructure\PlatformApp;

/** The Integrations page read: stored app state, accounts and the mode each is really in. */
final readonly class IntegrationOverview
{
    public function __construct(private ResolveMode $mode) {}

    /** @return array{platforms: list<array<string, mixed>>} */
    public function handle(?string $clientId): array
    {
        $apps = PlatformApp::query()->get()->keyBy('app_key');
        $accounts = $clientId === null ? collect() : ConnectedAccount::query()->where('client_id', $clientId)->orderBy('created_at')->get()->groupBy('platform');
        $out = [];
        foreach (Platform::cases() as $platform) {
            $app = $apps->get($platform->appKey());
            $platformMode = $this->mode->forPlatform($platform);
            $out[] = [
                'platform' => $platform->value, 'app_key' => $platform->appKey(), 'label' => $platform->label(),
                'mode' => $platformMode->mode(), 'reason' => $platformMode->reason,
                'review_status' => $app instanceof PlatformApp ? $app->review_status : 'not_created',
                'app_id' => $app instanceof PlatformApp ? $app->app_id : null,
                'audit_passed' => $app instanceof PlatformApp && $app->audit_passed,
                'scopes' => $platform->scopes(), 'quota' => $platform->quota(),
                'accounts' => $accounts->get($platform->value, collect())->map(function (ConnectedAccount $a): array {
                    $m = $this->mode->forAccount($a);

                    return ['id' => $a->id, 'display_name' => $a->display_name, 'external_id' => $a->external_id, 'mode' => $m->mode(),
                        'reason' => $m->reason, 'status' => $a->status, 'scopes' => $a->scopes, 'token_expires_at' => $a->token_expires_at?->toIso8601String()];
                })->values()->all(),
            ];
        }

        return ['platforms' => $out];
    }
}
