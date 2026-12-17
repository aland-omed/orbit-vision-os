<?php

declare(strict_types=1);

use App\Modules\Roles\Application\AgencyIdentity;

it('fills the agency placeholders from configuration', function (): void {
    config(['orbit.agency.name' => 'Zagros Creative', 'orbit.agency.location' => 'Erbil']);

    expect(AgencyIdentity::fill('You are the Writer of {{agency_name}}, a digital marketing agency in {{agency_location}}.'))
        ->toBe('You are the Writer of Zagros Creative, a digital marketing agency in Erbil.');
});

it('falls back to defaults when the configuration is empty', function (): void {
    config(['orbit.agency.name' => '  ', 'orbit.agency.location' => null]);

    expect(AgencyIdentity::fill('{{agency_name}} / {{agency_location}}'))
        ->toBe('Orbit Studio / Kurdistan Region of Iraq');
});

it('keeps every shipped role prompt free of a hardcoded agency', function (): void {
    foreach (glob(database_path('roles/prompts/*/v*.php')) ?: [] as $file) {
        $definition = require $file;
        expect($definition['system_prompt'])->not->toContain('Orbit Vision')->not->toContain('Erbil');
    }
});
