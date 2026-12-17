<?php

declare(strict_types=1);

namespace App\Modules\Policy\Application;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;

/**
 * The emergency stop as an external action sees it: the agency pause (`system_flags.ai_paused`) or
 * the client's pause (`clients.ai_paused_at`). Checked before every platform call (publish, ad write).
 */
final readonly class EmergencyStop
{
    public function __construct(private DatabaseScope $scope) {}

    /** @return 'system'|'client'|null which pause is active */
    public function activeFor(?string $clientId): ?string
    {
        return $this->scope->runAsOwner(function () use ($clientId): ?string {
            $flag = SystemFlag::query()->find('ai_paused');
            if ($flag instanceof SystemFlag && ($flag->value['paused'] ?? false) === true) {
                return 'system';
            }

            if ($clientId === null) {
                return null;
            }

            return Client::query()->whereKey($clientId)->whereNotNull('ai_paused_at')->exists() ? 'client' : null;
        });
    }
}
