<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Http;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Creative\Domain\RasterUpload;
use App\Modules\Knowledge\Application\ExtractDocument;
use App\Modules\Knowledge\Application\KnowledgeEngine;
use App\Modules\Knowledge\Application\MemoryWrites;
use App\Modules\Knowledge\Infrastructure\ClientDocument;
use App\Modules\Knowledge\Infrastructure\ExtractClientDocument;
use App\Modules\Shared\Http\ApiResponse;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Documents, glossary and lessons of a client (docs/API-CONTRACTS.md, Phase 2 knowledge engine). */
final readonly class KnowledgeEngineController
{
    public function __construct(private KnowledgeEngine $engine, private ExtractDocument $extract, private MemoryWrites $writes) {}

    public function document(Request $request, string $client): JsonResponse
    {
        $this->authorize($client, true);
        $this->known($request, ['file', 'title', 'locale']);
        $data = $request->validate(['file' => ['required', 'file', 'max:15360'], 'title' => ['required', 'string', 'max:200'], 'locale' => ['required', Rule::in(['en', 'ckb', 'ar'])]]);
        $upload = $request->file('file');
        if (! $upload instanceof UploadedFile || ! $upload->isValid()) {
            throw ValidationException::withMessages(['file' => 'Upload a PDF or an image.']);
        }
        $bytes = $upload->getContent();
        if (str_starts_with($bytes, '%PDF-')) {
            [$kind, $mime, $ext, $stored] = ['pdf', 'application/pdf', 'pdf', $bytes];
        } else {
            $image = RasterUpload::fromUpload($upload);
            [$kind, $mime, $ext, $stored] = ['image', 'image/png', 'png', $image->png];
        }
        $sha = hash('sha256', $stored);
        $name = mb_substr(preg_replace('/[^\p{L}\p{N} ._-]+/u', '_', $upload->getClientOriginalName()) ?: 'document', 0, 255);
        $clientId = strtolower($client);

        return $this->write($request, $client, 'document:create', ['sha256' => $sha, 'title' => $data['title'], 'locale' => $data['locale']], function () use ($request, $clientId, $kind, $mime, $ext, $stored, $sha, $name, $data): array {
            $id = (string) Str::uuid7();
            $key = "client_documents/{$clientId}/{$id}.{$ext}";
            if (! Storage::disk('local')->put($key, $stored)) {
                throw new RuntimeException('Document storage is unavailable.');
            }
            chmod(Storage::disk('local')->path($key), 0600);
            $now = CarbonImmutable::now();
            $doc = ClientDocument::query()->create(['id' => $id, 'client_id' => $clientId, 'title' => $data['title'], 'original_name' => $name, 'kind' => $kind, 'mime' => $mime,
                'locale' => $data['locale'], 'storage_key' => $key, 'sha256' => $sha, 'byte_length' => strlen($stored), 'created_by' => $this->actor($request), 'created_at' => $now, 'updated_at' => $now]);
            ExtractClientDocument::dispatch($clientId, $id)->afterCommit();

            return ['document' => $doc->refresh()->toArray()];
        });
    }

    public function extract(Request $request, string $client, string $document): JsonResponse
    {
        $this->authorize($client, true);
        $this->known($request, []);

        return $this->write($request, $client, 'document:extract:'.strtolower($document), [], function () use ($client, $document): array {
            $doc = ClientDocument::query()->where('client_id', strtolower($client))->lockForUpdate()->findOrFail($document);
            if (! in_array($doc->getAttribute('status'), ['extractor_unavailable', 'needs_manual_text', 'failed'], true)) {
                throw new ConflictHttpException('This document is not waiting for a retry.');
            }
            $doc->forceFill(['status' => 'uploaded', 'status_note' => null, 'updated_at' => CarbonImmutable::now()])->save();
            ExtractClientDocument::dispatch(strtolower($client), $doc->getKey())->afterCommit();

            return ['document' => $doc->refresh()->toArray()];
        });
    }

    public function text(Request $request, string $client, string $document): JsonResponse
    {
        $this->authorize($client, true);
        $this->known($request, ['text']);
        $data = $request->validate(['text' => ['required', 'string', 'min:1', 'max:200000']]);

        return $this->write($request, $client, 'document:text:'.strtolower($document), ['text' => $data['text']], fn (): array => ['document' => $this->extract->manualText(strtolower($document), $data['text'])->toArray()]);
    }

    public function glossary(Request $request, string $client): JsonResponse
    {
        $this->authorize($client, true);
        $this->known($request, ['term', 'locale', 'rule', 'preferred', 'note']);
        $data = $request->validate(self::glossaryRules(true));

        return $this->write($request, $client, 'glossary:create', $data, fn (): array => ['glossary' => $this->engine->createGlossary(strtolower($client), $this->actor($request), $data)]);
    }

    public function updateGlossary(Request $request, string $client, string $glossary): JsonResponse
    {
        $this->authorize($client, true);
        $this->known($request, ['term', 'locale', 'rule', 'preferred', 'note']);
        $data = $request->validate(self::glossaryRules(false));

        return $this->write($request, $client, 'glossary:update:'.strtolower($glossary), $data, fn (): array => ['glossary' => $this->engine->updateGlossary(strtolower($client), strtolower($glossary), $data)]);
    }

    public function archiveGlossary(Request $request, string $client, string $glossary): JsonResponse
    {
        $this->authorize($client, true);

        return $this->write($request, $client, 'glossary:archive:'.strtolower($glossary), [], fn (): array => ['glossary' => $this->engine->archive(strtolower($client), strtolower($glossary), 'glossary')]);
    }

    public function lesson(Request $request, string $client): JsonResponse
    {
        $this->authorize($client, true);
        $this->known($request, ['title', 'body', 'kind', 'source_ref']);
        $data = $request->validate(self::lessonRules(true));

        return $this->write($request, $client, 'lesson:create', $data, fn (): array => ['lesson' => $this->engine->createLesson(strtolower($client), $this->actor($request), $data)]);
    }

    public function updateLesson(Request $request, string $client, string $lesson): JsonResponse
    {
        $this->authorize($client, true);
        $this->known($request, ['title', 'body', 'kind', 'source_ref']);
        $data = $request->validate(self::lessonRules(false));

        return $this->write($request, $client, 'lesson:update:'.strtolower($lesson), $data, fn (): array => ['lesson' => $this->engine->updateLesson(strtolower($client), strtolower($lesson), $data)]);
    }

    public function approveLesson(Request $request, string $client, string $lesson): JsonResponse
    {
        $this->authorize($client, true);
        Gate::authorize('control-ai');

        return $this->write($request, $client, 'lesson:approve:'.strtolower($lesson), [], fn (): array => ['lesson' => $this->engine->approveLesson(strtolower($client), strtolower($lesson), $this->actor($request))]);
    }

    public function archiveLesson(Request $request, string $client, string $lesson): JsonResponse
    {
        $this->authorize($client, true);

        return $this->write($request, $client, 'lesson:archive:'.strtolower($lesson), [], fn (): array => ['lesson' => $this->engine->archive(strtolower($client), strtolower($lesson), 'lesson')]);
    }

    /** @return array<string, list<mixed>> */
    private static function glossaryRules(bool $create): array
    {
        $r = $create ? 'required' : 'sometimes';

        return ['term' => [$r, 'string', 'min:1', 'max:160'], 'locale' => [$r, Rule::in(['en', 'ckb', 'ar'])], 'rule' => [$r, Rule::in(['use', 'avoid', 'translate'])],
            'preferred' => ['nullable', 'string', 'max:300'], 'note' => ['nullable', 'string', 'max:1000']];
    }

    /** @return array<string, list<mixed>> */
    private static function lessonRules(bool $create): array
    {
        $r = $create ? 'required' : 'sometimes';

        return ['title' => [$r, 'string', 'min:1', 'max:200'], 'body' => [$r, 'string', 'min:1', 'max:8000'], 'kind' => [$r, Rule::in(['do', 'avoid', 'observation'])], 'source_ref' => ['nullable', 'string', 'max:2000']];
    }

    private function authorize(string $client, bool $write = false): void
    {
        $model = Client::query()->findOrFail($client);
        Gate::authorize('view', $model);
        if ($write) {
            Gate::authorize('manage-clients');
        }
    }

    private function actor(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  Closure(): array<string, mixed>  $work
     */
    private function write(Request $request, string $client, string $operation, array $input, Closure $work): JsonResponse
    {
        try {
            $result = $this->writes->run(strtolower($client), $this->actor($request), $operation, (string) $request->header('Idempotency-Key'), $input, $work);
        } catch (IdempotencyConflict $e) {
            return ApiResponse::error('idempotency_conflict', $e->getMessage(), 409);
        }

        return ApiResponse::ok($result['data'], $result['created'] ? 201 : 200);
    }

    /** @param list<string> $fields */
    private function known(Request $request, array $fields): void
    {
        if (array_diff(array_keys($request->all()), $fields) !== []) {
            throw ValidationException::withMessages(['input' => 'Unsupported fields or local paths.']);
        }
    }
}
