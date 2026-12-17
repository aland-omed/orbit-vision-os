<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Application;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Costs\Application\RecordCost;
use App\Modules\Costs\Domain\CostEntry;
use App\Modules\Costs\Domain\Usd;
use App\Modules\Knowledge\Domain\EmbeddingProvider;
use App\Modules\Knowledge\Domain\ReciprocalRankFusion;
use App\Modules\Knowledge\Infrastructure\ClientFact;
use App\Modules\Knowledge\Infrastructure\Occasion;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * `knowledge_search` (docs/API-CONTRACTS.md section B): client profiles and occasions by words, and approved
 * current facts by deterministic filters, then full-text plus (only when vectors exist) semantic search, fused
 * with reciprocal rank fusion. Coverage labels say what actually ran. All under the caller's database scope.
 */
final class SearchKnowledge
{
    public const KINDS = ['client_profile', 'occasion', 'fact'];

    public const NOTE = 'Coverage: client profiles, occasion registry and approved current client facts. Only fact hits represent approved facts. Fact hits are ranked by full-text search, plus semantic search only when coverage.semantic is available; scores are fused ranks, not probabilities. Full campaign archive and lessons are not searched.';

    private const CANDIDATES = 50;

    public function __construct(private EmbeddingProvider $provider, private ClientMemory $memory, private RecordCost $cost) {}

    /**
     * @param  list<string>  $kinds
     * @return array{stub: true, source: string, coverage: array<string, string>, note: string, hits: list<array<string, mixed>>}
     */
    public function handle(string $query, array $kinds, int $k, ?string $clientId, bool $includeStale = false): array
    {
        $words = self::words($query);
        $hits = [];
        $semantic = false;
        if (in_array('fact', $kinds, true)) {
            [$factHits, $semantic] = $this->facts($query, $words, $k, $clientId, $includeStale);
            array_push($hits, ...$factHits);
        }
        if (in_array('client_profile', $kinds, true)) {
            $clients = Client::query()->tap(fn (Builder $q) => self::match($q, $words, ['name', 'sector', 'city']))->orderBy('name')->orderBy('id')->limit($k);
            if ($clientId !== null) {
                $clients->whereKey(strtolower($clientId));
            }
            foreach ($clients->get() as $c) {
                $hits[] = [
                    'kind' => 'client_profile',
                    'id' => $c->id,
                    'client_id' => $c->id,
                    'score' => null,
                    'fields' => ['name' => $c->name, 'sector' => $c->sector, 'city' => $c->city, 'languages' => $c->languages],
                ];
            }
        }
        if (in_array('occasion', $kinds, true)) {
            $now = CarbonImmutable::now();
            $occasions = Occasion::query()->tap(fn (Builder $q) => self::match($q, $words, ['name', 'tier']))->orderBy('name')->orderBy('id')->limit($k);
            if ($clientId !== null) {
                $occasions->where(fn (Builder $q) => $q->whereNull('client_id')->orWhere('client_id', strtolower($clientId)));
            }
            foreach ($occasions->get() as $o) {
                $hits[] = [
                    'kind' => 'occasion',
                    'id' => $o->id,
                    'client_id' => $o->client_id,
                    'score' => null,
                    'fields' => [
                        'name' => $o->name,
                        'tier' => $o->tier,
                        'date_rule' => $o->date_rule,
                        'requires_announcement' => $o->requires_announcement,
                        'source_url' => $o->source_url,
                        'checked_at' => $o->checked_at->utc()->toIso8601ZuluString('microsecond'),
                        'verified_by' => $o->verified_by,
                        'stale' => $o->isStale($now),
                    ],
                ];
            }
        }

        return [
            'stub' => true,
            'source' => 'clients+occasions+facts',
            'coverage' => ['client_profile' => 'stub', 'occasions' => 'registry', 'facts' => $semantic ? 'approved_current_hybrid' : 'approved_current_full_text',
                'semantic' => $semantic ? 'available' : 'not_available', 'semantic_search' => $semantic ? 'available' : 'not_available',
                'stale' => $includeStale ? 'flagged' : 'excluded', 'archive' => 'not_available'],
            'note' => self::NOTE,
            'hits' => $hits,
        ];
    }

    /**
     * Deterministic filters first (ClientMemory::currentFacts), then full-text and, when available, semantic
     * rankings over only those facts, fused by reciprocal rank fusion.
     *
     * @param  list<string>|null  $words
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function facts(string $query, ?array $words, int $k, ?string $clientId, bool $includeStale): array
    {
        $base = $this->memory->currentFacts($clientId, $includeStale);
        if ($words === null) {
            $rows = (clone $base)->orderByDesc('created_at')->orderBy('id')->limit($k)->get();

            return [array_values($rows->map(fn (ClientFact $f): array => $this->hit($f, null, null, $includeStale))->all()), false];
        }
        $tokens = array_values(array_filter(array_map(fn (string $w): string => trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $w)), $words), fn (string $w): bool => mb_strlen($w) >= 2));
        if ($tokens === []) {
            return [[], false];
        }
        $vector = "to_tsvector('simple', coalesce(subject, '') || ' ' || coalesce(attribute, '') || ' ' || value::text)";
        $tsQuery = "websearch_to_tsquery('simple', ?)";
        $tsText = implode(' or ', $tokens);
        $lexical = (clone $base)->whereRaw("{$vector} @@ {$tsQuery}", [$tsText])
            ->orderByRaw("ts_rank_cd({$vector}, {$tsQuery}) desc", [$tsText])->orderBy('id')->limit(self::CANDIDATES)->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();
        $lexical = array_values($lexical);
        $rankings = ['full_text' => $lexical];
        $semantic = $this->semanticRanking($query, $base);
        if ($semantic !== null) {
            $rankings['semantic'] = $semantic;
        }
        $fused = array_slice(ReciprocalRankFusion::fuse($rankings), 0, $k);
        $byId = ClientFact::query()->whereIn('id', array_column($fused, 'id'))->get()->keyBy(fn (ClientFact $f): string => (string) $f->getKey());
        $hits = [];
        foreach ($fused as $row) {
            $fact = $byId->get($row['id']);
            if ($fact instanceof ClientFact) {
                $hits[] = $this->hit($fact, $row['score'], $row['ranks'] + ['full_text' => null, 'semantic' => null], $includeStale);
            }
        }

        return [$hits, $semantic !== null];
    }

    /**
     * Cosine-ordered fact ids among the filtered candidates, or null when semantic search cannot run
     * (provider not configured, no vectors for any candidate, or the provider failed).
     *
     * @param  Builder<ClientFact>  $base
     * @return list<string>|null
     */
    private function semanticRanking(string $query, Builder $base): ?array
    {
        if ($this->provider->status()['state'] !== 'ready') {
            return null;
        }
        $candidates = (clone $base)->select('client_facts.id');
        $has = DB::table('embeddings')->where('source_type', 'fact')->where('model', $this->provider->model())->whereIn('source_id', $candidates)->exists();
        if (! $has) {
            return null;
        }
        try {
            $result = $this->provider->embed([mb_substr($query, 0, 2000)]);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
        $this->cost->handle(new CostEntry('openai', $this->provider->model(), 'embedding', Usd::of($this->provider->estimateUsd($result['input_tokens'])),
            'embedding:query:'.Str::uuid7(), inputTokens: $result['input_tokens']));
        $vector = '['.implode(',', $result['vectors'][0]).']';
        $ids = DB::table('embeddings')->where('source_type', 'fact')->where('model', $this->provider->model())->whereIn('source_id', $candidates)
            ->selectRaw('source_id, min(embedding <=> ?::vector) as distance', [$vector])->groupBy('source_id')->orderBy('distance')->orderBy('source_id')->limit(self::CANDIDATES)->pluck('source_id');

        return array_values($ids->map(fn (mixed $id): string => (string) $id)->all());
    }

    /**
     * @param  array<string, int|null>|null  $ranks
     * @return array<string, mixed>
     */
    private function hit(ClientFact $fact, ?float $score, ?array $ranks, bool $includeStale): array
    {
        $hit = ['kind' => 'fact', 'id' => $fact->getKey(), 'client_id' => $fact->getAttribute('client_id'), 'score' => $score, 'fields' => $fact->toArray()];
        if ($ranks !== null) {
            $hit['ranks'] = $ranks;
        }
        if ($includeStale) {
            $now = CarbonImmutable::now();
            $reason = match (true) {
                $fact->getAttribute('valid_to')?->lessThanOrEqualTo($now) === true => 'expired',
                $fact->getAttribute('checked_at')->lessThan($now->subDays(ClientMemory::STALE_DAYS)) => 'unverified_age',
                default => null,
            };
            $hit['stale'] = $reason !== null;
            $hit['stale_reason'] = $reason;
        }

        return $hit;
    }

    /**
     * Query words of two or more characters; `*` (or no usable word) matches every row only when
     * the query is exactly `*`.
     *
     * @return list<string>|null null for "match all"
     */
    private static function words(string $query): ?array
    {
        $query = trim($query);
        if ($query === '*') {
            return null;
        }
        $words = preg_split('/[\s,;]+/u', mb_strtolower($query)) ?: [];

        return array_values(array_unique(array_filter($words, fn (string $w): bool => mb_strlen($w) >= 2)));
    }

    /**
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     * @param  list<string>|null  $words
     * @param  list<string>  $columns
     */
    private static function match(Builder $query, ?array $words, array $columns): void
    {
        if ($words === null) {
            return;
        }
        if ($words === []) {
            $query->whereRaw('false');

            return;
        }
        $query->where(function (Builder $q) use ($words, $columns): void {
            foreach ($words as $word) {
                $pattern = '%'.addcslashes($word, '\\%_').'%';
                foreach ($columns as $column) {
                    if ($column === 'value') {
                        $q->orWhereRaw('client_facts.value::text ilike ?', [$pattern]);
                    } else {
                        $q->orWhere($column, 'ilike', $pattern);
                    }
                }
            }
        });
    }
}
