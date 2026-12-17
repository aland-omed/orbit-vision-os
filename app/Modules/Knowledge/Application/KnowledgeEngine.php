<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Application;

use App\Modules\Knowledge\Domain\EmbeddingProvider;
use App\Modules\Knowledge\Infrastructure\ClientDocument;
use App\Modules\Knowledge\Infrastructure\Glossary;
use App\Modules\Knowledge\Infrastructure\Lesson;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Reads for the Knowledge tab and writes for glossary terms and lessons. Callers hold the client scope. */
final readonly class KnowledgeEngine
{
    public function __construct(private EmbeddingProvider $provider, private ClientMemory $memory) {}

    /** @return list<array<string, mixed>> */
    public function documents(string $client): array
    {
        return array_values(ClientDocument::query()->where('client_id', $client)->orderByDesc('created_at')->orderByDesc('id')->limit(100)->get()->map(fn (ClientDocument $d): array => $d->toArray())->all());
    }

    /** @return list<array<string, mixed>> */
    public function glossary(string $client): array
    {
        return array_values(Glossary::query()->where('client_id', $client)->whereNull('archived_at')->orderBy('locale')->orderBy('term')->limit(500)->get()->map(fn (Glossary $g): array => $g->toArray())->all());
    }

    /** @return list<array<string, mixed>> */
    public function lessons(string $client): array
    {
        return array_values(Lesson::query()->where('client_id', $client)->whereNull('archived_at')->orderByDesc('created_at')->orderByDesc('id')->limit(500)->get()->map(fn (Lesson $l): array => $l->toArray())->all());
    }

    /** @return array{embedding_provider: array{status: string, reason: string|null, model: string}, indexed_facts: int, eligible_facts: int} */
    public function status(string $client): array
    {
        $p = $this->provider->status();
        $eligible = $this->memory->currentFacts($client)->pluck('id')->all();
        $indexed = $eligible === [] ? 0 : DB::table('embeddings')->where('client_id', $client)->where('source_type', 'fact')->whereIn('source_id', $eligible)->distinct()->count('source_id');

        return ['embedding_provider' => ['status' => $p['state'], 'reason' => $p['reason'], 'model' => $this->provider->model()], 'indexed_facts' => $indexed, 'eligible_facts' => count($eligible)];
    }

    public function semanticAvailable(string $client): bool
    {
        return $this->provider->status()['state'] === 'ready' && $this->status($client)['indexed_facts'] > 0;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function createGlossary(string $client, string $actor, array $data): array
    {
        $this->assertTermFree($client, (string) $data['locale'], (string) $data['term'], null);
        $now = CarbonImmutable::now();

        return Glossary::query()->create($data + ['id' => (string) Str::uuid7(), 'client_id' => $client, 'created_by' => $actor, 'created_at' => $now, 'updated_at' => $now])->refresh()->toArray();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function updateGlossary(string $client, string $id, array $data): array
    {
        $row = Glossary::query()->where('client_id', $client)->whereNull('archived_at')->lockForUpdate()->findOrFail($id);
        $this->assertTermFree($client, (string) ($data['locale'] ?? $row->getAttribute('locale')), (string) ($data['term'] ?? $row->getAttribute('term')), $id);
        $row->forceFill($data + ['updated_at' => CarbonImmutable::now()])->save();

        return $row->refresh()->toArray();
    }

    private function assertTermFree(string $client, string $locale, string $term, ?string $except): void
    {
        $taken = Glossary::query()->where('client_id', $client)->whereNull('archived_at')->where('locale', $locale)->whereRaw('lower(term) = ?', [mb_strtolower($term)])
            ->when($except !== null, fn ($q) => $q->where('id', '!=', $except))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['term' => 'This term already exists for this language.']);
        }
    }

    /** @return array<string, mixed> */
    public function archive(string $client, string $id, string $kind): array
    {
        $class = $kind === 'glossary' ? Glossary::class : Lesson::class;
        $row = $class::query()->where('client_id', $client)->lockForUpdate()->findOrFail($id);
        if ($row->getAttribute('archived_at') === null) {
            $row->forceFill(['archived_at' => CarbonImmutable::now(), 'updated_at' => CarbonImmutable::now()])->save();
        }

        return $row->refresh()->toArray();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function createLesson(string $client, string $actor, array $data): array
    {
        $now = CarbonImmutable::now();

        return Lesson::query()->create($data + ['id' => (string) Str::uuid7(), 'client_id' => $client, 'created_by' => $actor, 'status' => 'suspected', 'created_at' => $now, 'updated_at' => $now])->refresh()->toArray();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function updateLesson(string $client, string $id, array $data): array
    {
        $row = Lesson::query()->where('client_id', $client)->whereNull('archived_at')->lockForUpdate()->findOrFail($id);
        if ($row->getAttribute('status') === 'approved') {
            throw new ConflictHttpException('An approved lesson cannot be edited; archive it and add a new one.');
        }
        $row->forceFill($data + ['updated_at' => CarbonImmutable::now()])->save();

        return $row->refresh()->toArray();
    }

    /** @return array<string, mixed> */
    public function approveLesson(string $client, string $id, string $actor): array
    {
        $row = Lesson::query()->where('client_id', $client)->whereNull('archived_at')->lockForUpdate()->findOrFail($id);
        if ($row->getAttribute('status') !== 'approved') {
            $row->forceFill(['status' => 'approved', 'approved_by' => $actor, 'approved_at' => CarbonImmutable::now(), 'updated_at' => CarbonImmutable::now()])->save();
        }

        return $row->refresh()->toArray();
    }
}
