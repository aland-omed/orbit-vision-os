<?php

declare(strict_types=1);

namespace App\Modules\Artifacts\Domain;

/**
 * Artifact kinds (docs/SCHEMA.md) and which role may write which (docs/API-CONTRACTS.md section B,
 * `POST /artifacts`), from each role's responsibility in docs/AGENTS.md.
 */
final class ArtifactKinds
{
    public const ALL = ['research_memo', 'strategy', 'concept', 'script', 'storyboard', 'copy', 'design_spec', 'graphic', 'carousel', 'report', 'production_brief', 'script_package'];

    /** @var array<string, list<string>> */
    private const BY_ROLE = [
        'researcher' => ['research_memo'],
        'strategist' => ['strategy'],
        'creative_director' => ['concept'],
        'writer' => ['script', 'copy', 'storyboard'],
        'localizer' => ['script', 'copy', 'script_package'],
        'designer' => ['design_spec', 'graphic', 'carousel'],
        'reviewer' => ['report'],
        'producer' => ['production_brief'],
        'ads_analyst' => ['report'],
    ];

    public static function allowed(string $roleKey, string $kind): bool
    {
        return in_array($kind, self::BY_ROLE[$roleKey] ?? [], true);
    }
}
