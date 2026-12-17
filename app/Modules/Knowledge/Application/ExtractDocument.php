<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Application;

use App\Modules\Knowledge\Infrastructure\ClientAsset;
use App\Modules\Knowledge\Infrastructure\ClientDocument;
use App\Modules\Knowledge\Infrastructure\ClientFact;
use App\Modules\Knowledge\Infrastructure\Extraction\ExtractionResult;
use App\Modules\Knowledge\Infrastructure\Extraction\ImageTextExtractor;
use App\Modules\Knowledge\Infrastructure\Extraction\PdfTextExtractor;
use App\Modules\Knowledge\Infrastructure\Extraction\TextExtractor;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Document extraction state machine: uploaded -> extracting -> extracted | extractor_unavailable |
 * needs_manual_text | failed. Safe to run twice: every transition takes the row lock and only
 * `uploaded` and `extracting` documents move, so a second run (or a concurrent one) finds a terminal
 * state and changes nothing. Text becomes a `client_assets` row of kind `extracted_text`; facts
 * proposed from it are `suspected` and need the owner's approval.
 */
final readonly class ExtractDocument
{
    public const MAX_PROPOSALS = 20;

    public function __construct(private DatabaseScope $scope) {}

    public function handle(string $clientId, string $documentId): void
    {
        $this->scope->runAsClient(ClientId::fromString($clientId), function () use ($documentId): void {
            $doc = DB::transaction(function () use ($documentId): ?ClientDocument {
                $doc = ClientDocument::query()->whereKey($documentId)->lockForUpdate()->first();
                if ($doc === null || ! in_array($doc->getAttribute('status'), ['uploaded', 'extracting'], true)) {
                    return null;
                }
                $doc->forceFill(['status' => 'extracting', 'extraction_attempts' => (int) $doc->getAttribute('extraction_attempts') + 1, 'updated_at' => CarbonImmutable::now()])->save();

                return $doc;
            });
            if ($doc === null) {
                return;
            }
            $extractor = $doc->getAttribute('kind') === 'pdf' ? app(PdfTextExtractor::class) : app(ImageTextExtractor::class);
            $result = $this->extractWith($extractor, Storage::disk('local')->path((string) $doc->getAttribute('storage_key')));
            DB::transaction(function () use ($documentId, $result): void {
                $doc = ClientDocument::query()->whereKey($documentId)->lockForUpdate()->first();
                if ($doc === null || ! in_array($doc->getAttribute('status'), ['uploaded', 'extracting'], true)) {
                    return;
                }
                if ($result->status === 'extracted' && $result->text !== null) {
                    $this->store($doc, $result->text, (string) $result->extractor);

                    return;
                }
                $doc->forceFill(['status' => $result->status, 'extractor' => $result->extractor, 'status_note' => $result->note, 'updated_at' => CarbonImmutable::now()])->save();
            });
        });
    }

    /** Owner-entered text for a document that could not be extracted. Caller holds the client scope and a transaction. */
    public function manualText(string $documentId, string $text): ClientDocument
    {
        $doc = ClientDocument::query()->whereKey($documentId)->lockForUpdate()->firstOrFail();
        if (! in_array($doc->getAttribute('status'), ['needs_manual_text', 'extractor_unavailable', 'failed'], true)) {
            throw new ConflictHttpException('This document does not accept manual text.');
        }
        $this->store($doc, $text, 'manual');

        return $doc->refresh();
    }

    private function extractWith(TextExtractor $extractor, string $path): ExtractionResult
    {
        try {
            return $extractor->extract($path);
        } catch (\Throwable $e) {
            report($e);

            return ExtractionResult::failed('Extraction raised an error.');
        }
    }

    private function store(ClientDocument $doc, string $text, string $extractor): void
    {
        $client = (string) $doc->getAttribute('client_id');
        $id = (string) Str::uuid7();
        $key = "client_assets/{$client}/{$id}.txt";
        if (! Storage::disk('local')->put($key, $text)) {
            throw new RuntimeException('Asset storage is unavailable.');
        }
        chmod(Storage::disk('local')->path($key), 0600);
        $now = CarbonImmutable::now();
        ClientAsset::query()->create(['id' => $id, 'client_id' => $client, 'storage_key' => $key, 'sha256' => hash('sha256', $text),
            'original_sha256' => hash('sha256', $text), 'mime' => 'text/plain', 'width' => 0, 'height' => 0, 'byte_length' => strlen($text),
            'provenance_note' => mb_substr('Text of document "'.$doc->getAttribute('title').'" ('.$extractor.')', 0, 2000), 'kind' => 'extracted_text',
            'created_by' => $doc->getAttribute('created_by'), 'created_at' => $now]);
        $count = $this->propose($doc, $text, $now);
        $doc->forceFill(['status' => 'extracted', 'text_asset_id' => $id, 'extractor' => $extractor, 'status_note' => $count.' suspected facts proposed; they need owner approval.',
            'proposed_fact_count' => $count, 'updated_at' => $now])->save();
    }

    /**
     * Pattern-based proposals, not a model: lines shaped `Label: value`. Each becomes a suspected fact v1
     * (never approved here). A source_ref already present means an earlier run proposed it.
     */
    private function propose(ClientDocument $doc, string $text, CarbonImmutable $now): int
    {
        $created = 0;
        $seen = [];
        $lines = preg_split('/\R/u', $text) ?: [];
        foreach ($lines as $line) {
            if ($created >= self::MAX_PROPOSALS) {
                break;
            }
            if (preg_match('/^\s*(\p{L}[\p{L}\p{N} _\-\/]{1,60}?)\s*[:：]\s*(\S.{0,499})\s*$/u', $line, $m) !== 1) {
                continue;
            }
            $label = trim($m[1]);
            $slug = mb_strtolower($label);
            if (isset($seen[$slug])) {
                continue;
            }
            $seen[$slug] = true;
            $ref = 'document:'.$doc->getKey().'#'.($created + 1);
            if (ClientFact::query()->where('client_id', $doc->getAttribute('client_id'))->where('source_ref', $ref)->exists()) {
                $created++;

                continue;
            }
            ClientFact::query()->create(['id' => (string) Str::uuid7(), 'client_id' => $doc->getAttribute('client_id'), 'lineage_id' => (string) Str::uuid7(), 'version' => 1,
                'subject' => mb_substr((string) $doc->getAttribute('title'), 0, 160), 'attribute' => $slug === 'price' ? 'price (text)' : mb_substr($label, 0, 100),
                'value' => trim($m[2]), 'locale' => $doc->getAttribute('locale'), 'source_ref' => $ref, 'checked_at' => $now, 'status' => 'suspected',
                'created_by' => $doc->getAttribute('created_by'), 'created_at' => $now]);
            $created++;
        }

        return $created;
    }
}
