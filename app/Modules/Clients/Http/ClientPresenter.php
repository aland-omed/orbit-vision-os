<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http;

use App\Modules\Clients\Infrastructure\Client;

final class ClientPresenter
{
    /** @return array<string, mixed> */
    public static function present(Client $client): array
    {
        return [
            'id' => $client->id,
            'name' => $client->name,
            'slug' => $client->slug,
            'sector' => $client->sector,
            'city' => $client->city,
            'languages' => $client->languages,
            'status' => $client->status,
            'timezone' => $client->timezone,
            'updated_at' => ($client->getAttribute('profile_updated_at') ?? $client->getAttribute('updated_at'))?->toIso8601ZuluString('microsecond'),
        ];
    }
}
