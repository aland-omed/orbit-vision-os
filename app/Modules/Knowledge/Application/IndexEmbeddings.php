<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Application;

use App\Modules\Costs\Application\RecordCost;
use App\Modules\Costs\Domain\CostEntry;
use App\Modules\Costs\Domain\Usd;
use App\Modules\Knowledge\Domain\EmbeddingProvider;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Embeds a client's current approved facts that have no vector yet. Without a ready provider it does
 * nothing and says so; no row is written and no request is made. Each batch's estimated cost goes to
 * the ledger (agency level: embeddings are not part of a workflow run) under a key derived from the batch.
 */
final readonly class IndexEmbeddings
{
    public const BATCH = 50;

    public function __construct(private EmbeddingProvider $provider, private DatabaseScope $scope, private ClientMemory $memory, private RecordCost $cost) {}

    /** @return array{status: 'ready'|'not_configured', reason: string|null, written: int} */
    public function handle(string $clientId): array
    {
        $status = $this->provider->status();
        if ($status['state'] !== 'ready') {
            return ['status' => 'not_configured', 'reason' => $status['reason'], 'written' => 0];
        }
        $written = 0;
        $pending = $this->scope->runAsClient(ClientId::fromString($clientId), fn (): array => $this->pending($clientId));
        foreach (array_chunk($pending, self::BATCH, true) as $batch) {
            $result = $this->provider->embed(array_values(array_map(fn (array $p): string => $p['text'], $batch)));
            $rows = [];
            $i = 0;
            foreach ($batch as $id => $p) {
                $rows[] = ['id' => (string) Str::uuid7(), 'client_id' => $clientId, 'source_type' => 'fact', 'source_id' => $id, 'model' => $this->provider->model(),
                    'content_sha256' => $p['sha'], 'embedding' => '['.implode(',', $result['vectors'][$i++]).']', 'created_at' => CarbonImmutable::now()];
            }
            $this->scope->runAsClient(ClientId::fromString($clientId), function () use ($rows): void {
                DB::table('embeddings')->insertOrIgnore($rows);
            });
            $written += count($rows);
            $this->cost->handle(new CostEntry('openai', $this->provider->model(), 'embedding', Usd::of($this->provider->estimateUsd($result['input_tokens'])),
                'embedding:'.substr(hash('sha256', $clientId.implode(',', array_column($rows, 'content_sha256'))), 0, 48), inputTokens: $result['input_tokens']));
        }

        return ['status' => 'ready', 'reason' => null, 'written' => $written];
    }

    /** @return array<string, array{text: string, sha: string}> */
    private function pending(string $clientId): array
    {
        $out = [];
        foreach ($this->memory->currentFacts($clientId)->get() as $fact) {
            $text = self::factText($fact->getAttribute('subject'), $fact->getAttribute('attribute'), $fact->getAttribute('value'));
            $sha = hash('sha256', $this->provider->model().$text);
            $exists = DB::table('embeddings')->where('source_type', 'fact')->where('source_id', $fact->getKey())->where('model', $this->provider->model())->where('content_sha256', $sha)->exists();
            if (! $exists) {
                $out[(string) $fact->getKey()] = ['text' => $text, 'sha' => $sha];
            }
        }

        return $out;
    }

    public static function factText(mixed $subject, mixed $attribute, mixed $value): string
    {
        return mb_substr(trim((is_string($subject) ? $subject : '').' '.(is_string($attribute) ? $attribute : '').' '.(is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE))), 0, 4000);
    }
}
