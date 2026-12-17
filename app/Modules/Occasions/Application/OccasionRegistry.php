<?php

declare(strict_types=1);

namespace App\Modules\Occasions\Application;

use App\Modules\Knowledge\Domain\InvalidOccasion;
use App\Modules\Knowledge\Domain\OccasionEntry;
use App\Modules\Knowledge\Infrastructure\Occasion;
use App\Modules\Occasions\Domain\OccasionDates;
use App\Modules\Occasions\Infrastructure\OccasionAnnouncement;
use App\Modules\Occasions\Infrastructure\OccasionVerification;
use App\Modules\Policy\Domain\WebDomainPolicy;
use App\Modules\Shared\Domain\RequestRefused;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Reads and human-verified writes of the occasion registry (p7.occasions). Nothing here invents a
 * date or a verifier: a row needs a source on the web domain policy and the signed-in person as
 * `verified_by`. Callers run under the owner scope.
 */
final class OccasionRegistry
{
    /** @return array{year: int, registry_empty: bool, occasions: list<array<string, mixed>>} */
    public function list(int $year, ?string $tier = null, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $query = Occasion::query()->orderBy('tier')->orderBy('name');
        if ($tier !== null) {
            $query->where('tier', $tier);
        }
        $occasions = $query->get();
        $announcements = OccasionAnnouncement::query()->where('year', $year)->whereIn('occasion_id', $occasions->pluck('id'))->get()->keyBy('occasion_id');
        $openTasks = OccasionVerification::query()->where('status', 'open')->whereIn('occasion_id', $occasions->pluck('id'))->pluck('occasion_id')->all();

        return [
            'year' => $year,
            'registry_empty' => Occasion::query()->doesntExist(),
            'occasions' => array_values($occasions->map(function (Occasion $o) use ($year, $announcements, $openTasks, $now): array {
                $announcement = $announcements->get($o->id);

                return $this->present($o, OccasionDates::resolve($o->date_rule, $o->requires_announcement, $year, $announcement?->present())->toArray(), $o->isStale($now) || in_array($o->id, $openTasks, true));
            })->all()),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws InvalidOccasion
     */
    public function create(array $input, string $verifier): array
    {
        $now = CarbonImmutable::now();
        $clientId = $input['client_id'] ?? null;
        $tier = $input['tier'] ?? null;
        if (($tier === 'client') !== is_string($clientId)) {
            throw InvalidOccasion::because((string) ($input['name'] ?? '?'), 'a client-tier occasion needs client_id and no other tier may have one');
        }
        $entry = OccasionEntry::fromArray([
            'tier' => $tier, 'name' => $input['name'] ?? null, 'date_rule' => $input['date_rule'] ?? null,
            'requires_announcement' => $input['requires_announcement'] ?? null, 'source_url' => $input['source_url'] ?? null,
            'checked_at' => $input['checked_at'] ?? $now->format('Y-m-d'), 'verified_by' => $verifier, 'notes' => $input['notes'] ?? null,
        ], $now, allowClientTier: true);

        if (Occasion::query()->where('tier', $entry->tier)->where('name', $entry->name)->where(fn ($q) => is_string($clientId) ? $q->where('client_id', $clientId) : $q->whereNull('client_id'))->exists()) {
            throw new RequestRefused('occasion_exists', 'This occasion is already in the registry.');
        }
        $row = Occasion::query()->create([
            'client_id' => is_string($clientId) ? strtolower($clientId) : null, 'tier' => $entry->tier, 'name' => $entry->name, 'date_rule' => $entry->dateRule,
            'requires_announcement' => $entry->requiresAnnouncement, 'source_url' => $entry->sourceUrl, 'checked_at' => $entry->checkedAt,
            'verified_by' => $entry->verifiedBy, 'notes' => $entry->notes,
        ]);

        return $this->present($row, OccasionDates::resolve($row->date_rule, $row->requires_announcement, (int) $now->format('Y'))->toArray(), false);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws InvalidOccasion
     */
    public function verify(string $id, array $input, string $verifier): array
    {
        $now = CarbonImmutable::now();
        $row = Occasion::query()->lockForUpdate()->findOrFail($id);
        $entry = OccasionEntry::fromArray([
            'tier' => $row->tier, 'name' => $row->name, 'date_rule' => $row->date_rule, 'requires_announcement' => $row->requires_announcement,
            'source_url' => $input['source_url'] ?? $row->source_url, 'checked_at' => $input['checked_at'] ?? $now->format('Y-m-d'),
            'verified_by' => $verifier, 'notes' => array_key_exists('notes', $input) ? $input['notes'] : $row->notes,
        ], $now, allowClientTier: true);
        $row->fill(['source_url' => $entry->sourceUrl, 'checked_at' => $entry->checkedAt, 'verified_by' => $entry->verifiedBy, 'notes' => $entry->notes])->save();

        OccasionVerification::query()->where('occasion_id', $row->id)->where('status', 'open')
            ->update(['status' => 'completed', 'completed_at' => $now, 'completed_by' => $verifier]);

        return $this->present($row, OccasionDates::resolve($row->date_rule, $row->requires_announcement, (int) $now->format('Y'))->toArray(), $row->isStale($now));
    }

    /**
     * @return array{date: string, source_url: string, announced_on: string, recorded_by: string}
     *
     * @throws InvalidOccasion
     */
    public function announce(string $id, int $year, string $date, string $sourceUrl, string $announcedOn, string $recorder): array
    {
        $row = Occasion::query()->findOrFail($id);
        if (! str_starts_with($sourceUrl, 'https://') || ! WebDomainPolicy::allows($sourceUrl)) {
            throw InvalidOccasion::because($row->name, 'the announcement source must be an https URL on the web domain policy');
        }
        $d = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC');
        $on = CarbonImmutable::createFromFormat('!Y-m-d', $announcedOn, 'UTC');
        if (! $d instanceof CarbonImmutable || ! $on instanceof CarbonImmutable || $d->format('Y-m-d') !== $date || $on->format('Y-m-d') !== $announcedOn || $on->greaterThan(CarbonImmutable::now()) || $on->greaterThan($d)) {
            throw InvalidOccasion::because($row->name, 'the announced date and the announcement day must be real dates, announced on or before the day itself and not in the future');
        }
        if (OccasionAnnouncement::query()->where('occasion_id', $id)->where('year', $year)->exists()) {
            throw new RequestRefused('already_announced', 'An announcement for this year is already recorded.');
        }
        $a = OccasionAnnouncement::query()->create(['client_id' => $row->client_id, 'occasion_id' => $id, 'year' => $year, 'announced_date' => $date,
            'source_url' => $sourceUrl, 'announced_on' => $announcedOn, 'recorded_by' => $recorder, 'created_at' => CarbonImmutable::now()->utc()->format('Y-m-d H:i:s.u\Z')]);

        return $a->present();
    }

    /** @return list<array<string, mixed>> */
    public function openTasks(): array
    {
        return array_values(OccasionVerification::query()->where('status', 'open')->orderBy('opened_at')->get()->map(function (OccasionVerification $t): array {
            $name = DB::table('occasions')->where('id', $t->occasion_id)->value('name');

            return ['id' => $t->id, 'occasion_id' => $t->occasion_id, 'name' => $name, 'due_year' => $t->due_year, 'opened_at' => $t->opened_at->utc()->toIso8601ZuluString()];
        })->all());
    }

    /**
     * @param  array<string, mixed>  $date
     * @return array<string, mixed>
     */
    private function present(Occasion $o, array $date, bool $needsReverification): array
    {
        return ['id' => $o->id, 'tier' => $o->tier, 'name' => $o->name, 'client_id' => $o->client_id, 'date_rule' => $o->date_rule,
            'requires_announcement' => $o->requires_announcement, 'source_url' => $o->source_url, 'checked_at' => $o->checked_at->utc()->toIso8601ZuluString(),
            'verified_by' => $o->verified_by, 'notes' => $o->notes, 'needs_reverification' => $needsReverification, 'date' => $date];
    }
}
