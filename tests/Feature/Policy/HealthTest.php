<?php

declare(strict_types=1);

it('requires the service token for internal health', function (): void {
    $this->getJson('/internal/v1/health')->assertUnauthorized();
    $this->withToken('wrong')->getJson('/internal/v1/health')->assertUnauthorized();
});

it('reports database reachability to the agent service', function (): void {
    $this->withToken((string) config('orbit.service_token'))->getJson('/internal/v1/health')
        ->assertJsonPath('ok', true)
        ->assertJsonPath('data.database', true);
});
