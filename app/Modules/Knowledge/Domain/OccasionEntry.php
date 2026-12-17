<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Domain;

use App\Modules\Policy\Domain\WebDomainPolicy;
use Carbon\CarbonImmutable;

/**
 * One entry of database/occasions/registry.php, validated (p1.roles_v0). Every entry must name a
 * source on the web domain policy, the date it was checked and who verified it (docs/PRINCIPLES.md rule 6,
 * ADR 0008); nothing undated or unsourced enters the registry.
 *
 * Date rules (`date_rule.kind`):
 * - `fixed` `{month, day}`: the same Gregorian date every year;
 * - `dated` `{dates: [YYYY-MM-DD, ...]}`: dates a source states for specific years;
 * - `hijri` `{month, day}`: a Hijri calendar date; the Gregorian date depends on the moon sighting,
 *   so `requires_announcement` must be true.
 */
final readonly class OccasionEntry
{
    /** Tiers a registry file may hold: `client` occasions belong to one client and are not seeded. */
    public const TIERS = ['international', 'iraq', 'krg', 'religious', 'commercial', 'city'];

    /** @param array<string, mixed> $dateRule */
    public function __construct(
        public string $tier,
        public string $name,
        public array $dateRule,
        public bool $requiresAnnouncement,
        public string $sourceUrl,
        public CarbonImmutable $checkedAt,
        public string $verifiedBy,
        public ?string $notes,
    ) {}

    /**
     * @param  array<mixed>  $data
     *
     * @throws InvalidOccasion
     */
    public static function fromArray(array $data, CarbonImmutable $now, bool $allowClientTier = false): self
    {
        $name = $data['name'] ?? null;
        if (! is_string($name) || trim($name) === '' || mb_strlen($name) > 200) {
            throw InvalidOccasion::because('?', 'name must be 1 to 200 characters');
        }
        $fail = fn (string $reason): InvalidOccasion => InvalidOccasion::because($name, $reason);
        $extra = array_diff(array_keys($data), ['tier', 'name', 'date_rule', 'requires_announcement', 'source_url', 'checked_at', 'verified_by', 'notes']);
        if ($extra !== []) {
            throw $fail('unknown keys: '.implode(', ', $extra));
        }
        $tier = $data['tier'] ?? null;
        $tiers = $allowClientTier ? [...self::TIERS, 'client'] : self::TIERS;
        if (! is_string($tier) || ! in_array($tier, $tiers, true)) {
            throw $fail('tier must be one of '.implode(', ', $tiers));
        }
        $announcement = $data['requires_announcement'] ?? null;
        if (! is_bool($announcement)) {
            throw $fail('requires_announcement must be a boolean');
        }
        $rule = self::dateRule($data['date_rule'] ?? null, $fail);
        if ($rule['kind'] === 'hijri' && ! $announcement) {
            throw $fail('a Hijri date depends on the moon sighting: requires_announcement must be true');
        }
        $url = $data['source_url'] ?? null;
        if (! is_string($url) || ! str_starts_with($url, 'https://') || ! WebDomainPolicy::allows($url)) {
            throw $fail('source_url must be an https URL on the web domain policy');
        }
        $checked = $data['checked_at'] ?? null;
        $checkedAt = is_string($checked) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $checked) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', $checked, 'UTC') : null;
        if (! $checkedAt instanceof CarbonImmutable || $checkedAt->format('Y-m-d') !== $checked || $checkedAt->greaterThan($now)) {
            throw $fail('checked_at must be a past YYYY-MM-DD date');
        }
        $verifiedBy = $data['verified_by'] ?? null;
        if (! is_string($verifiedBy) || trim($verifiedBy) === '' || mb_strlen($verifiedBy) > 200) {
            throw $fail('verified_by must name the person who checked the source');
        }
        $notes = $data['notes'] ?? null;
        if ($notes !== null && (! is_string($notes) || mb_strlen($notes) > 2000)) {
            throw $fail('notes must be at most 2000 characters');
        }

        // Keys sorted as jsonb stores them, so an unchanged entry compares equal to its row.
        ksort($rule);

        return new self($tier, $name, $rule, $announcement, $url, $checkedAt, $verifiedBy, $notes);
    }

    /**
     * @param  callable(string): InvalidOccasion  $fail
     * @return array<string, mixed>
     */
    private static function dateRule(mixed $rule, callable $fail): array
    {
        if (! is_array($rule)) {
            throw $fail('date_rule must be an object');
        }
        $kind = $rule['kind'] ?? null;
        $keys = array_keys($rule);
        sort($keys);
        switch ($kind) {
            case 'fixed':
            case 'hijri':
                $maxDay = $kind === 'hijri' ? 30 : 31;
                $month = $rule['month'] ?? null;
                $day = $rule['day'] ?? null;
                if ($keys !== ['day', 'kind', 'month'] || ! is_int($month) || $month < 1 || $month > 12 || ! is_int($day) || $day < 1 || $day > $maxDay) {
                    throw $fail("a {$kind} date_rule is {kind, month (1-12), day (1-{$maxDay})}");
                }
                if ($kind === 'fixed' && ! checkdate($month, $day, 2024)) {
                    throw $fail('the fixed date does not exist');
                }

                return ['kind' => $kind, 'month' => $month, 'day' => $day];
            case 'dated':
                $dates = $rule['dates'] ?? null;
                if ($keys !== ['dates', 'kind'] || ! is_array($dates) || $dates === [] || ! array_is_list($dates) || count($dates) > 20) {
                    throw $fail('a dated date_rule is {kind, dates: 1 to 20 YYYY-MM-DD dates}');
                }
                foreach ($dates as $date) {
                    $parsed = is_string($date) ? CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC') : null;
                    if (! $parsed instanceof CarbonImmutable || $parsed->format('Y-m-d') !== $date) {
                        throw $fail('dates must be real YYYY-MM-DD dates');
                    }
                }

                return ['kind' => 'dated', 'dates' => array_values(array_unique($dates))];
            default:
                throw $fail('date_rule.kind must be fixed, dated or hijri');
        }
    }
}
