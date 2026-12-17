<?php

declare(strict_types=1);

namespace App\Modules\Roles\Application;

/**
 * Fills the agency placeholders of a stored role prompt. Prompts are stored with
 * `{{agency_name}}` and `{{agency_location}}` so their checksums do not depend on configuration;
 * the values come from config('orbit.agency') when a step starts.
 */
final class AgencyIdentity
{
    public static function fill(string $prompt): string
    {
        $name = config('orbit.agency.name');
        $location = config('orbit.agency.location');

        return strtr($prompt, [
            '{{agency_name}}' => is_string($name) && trim($name) !== '' ? trim($name) : 'Orbit Studio',
            '{{agency_location}}' => is_string($location) && trim($location) !== '' ? trim($location) : 'Kurdistan Region of Iraq',
        ]);
    }
}
