<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Application;

use App\Modules\Policy\Infrastructure\StandingPolicy;
use App\Modules\Publishing\Infrastructure\Publication;
use Carbon\CarbonImmutable;

/**
 * Finds the active standing `publish` policy that covers a platform for a client and checks its
 * `max_per_day` ceiling (docs/PRINCIPLES.md rule 4: a standing policy needs a ceiling).
 */
final readonly class StandingPolicies
{
    /** Statuses that count against a day's ceiling when the post is about to go out. */
    private const SPENT = ['publishing', 'published', 'test_recorded'];

    /** Statuses that count when deciding at scheduling time whether a policy still has room. */
    private const RESERVED = ['scheduled', 'publishing', 'published', 'test_recorded'];

    /**
     * @return array{policy: StandingPolicy|null, reason: 'none'|'ceiling'|null}
     */
    public function covering(string $clientId, string $platform, CarbonImmutable $scheduledFor, ?string $exceptPublicationId = null): array
    {
        $full = false;
        $policies = StandingPolicy::query()->where('action', 'publish')->where('mode', 'standing')->where('active', true)
            ->where(fn ($q) => $q->where('client_id', $clientId)->orWhereNull('client_id'))->orderByRaw('client_id is null')->get();
        foreach ($policies as $policy) {
            $platforms = $policy->ceiling['platforms'] ?? null;
            $max = $policy->ceiling['max_per_day'] ?? null;
            if (! is_array($platforms) || ! in_array($platform, $platforms, true) || ! is_int($max) || $max < 1) {
                continue;
            }
            if ($this->used($policy, $scheduledFor, self::RESERVED, $exceptPublicationId) >= $max) {
                $full = true;

                continue;
            }

            return ['policy' => $policy, 'reason' => null];
        }

        return ['policy' => null, 'reason' => $full ? 'ceiling' : 'none'];
    }

    /** Whether the policy a publication holds still allows it to go out now. */
    public function allowsNow(StandingPolicy $policy, Publication $publication): bool
    {
        $platforms = $policy->ceiling['platforms'] ?? null;
        $max = $policy->ceiling['max_per_day'] ?? null;
        if (! $policy->active || $policy->action !== 'publish' || ! is_array($platforms) || ! in_array($publication->platform, $platforms, true) || ! is_int($max) || $max < 1) {
            return false;
        }
        if ($policy->client_id !== null && $policy->client_id !== $publication->client_id) {
            return false;
        }

        return $this->used($policy, $publication->scheduled_for, self::SPENT, $publication->id) < $max;
    }

    /** @param  list<string>  $statuses */
    private function used(StandingPolicy $policy, CarbonImmutable $day, array $statuses, ?string $except): int
    {
        $start = $day->utc()->startOfDay();
        $query = Publication::query()->where('policy_id', $policy->id)->whereIn('status', $statuses)
            ->where('scheduled_for', '>=', $start)->where('scheduled_for', '<', $start->addDay());
        if ($except !== null) {
            $query->where('id', '<>', $except);
        }

        return $query->count();
    }
}
