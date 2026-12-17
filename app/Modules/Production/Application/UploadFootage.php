<?php

declare(strict_types=1);

namespace App\Modules\Production\Application;

use App\Modules\Events\Domain\EventType;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Production\Domain\AssignmentRefused;
use App\Modules\Production\Infrastructure\FootageAsset;
use App\Modules\Production\Infrastructure\ProductionAssignment;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Stores one video for an assignment and ingests it. Idempotent on (assignment, sha256): the same bytes
 * return the stored row and ingest nothing twice. The file is never served from here; metadata is ffprobe's.
 */
final readonly class UploadFootage
{
    public const EXTENSIONS = ['mp4', 'mov', 'm4v', 'webm', 'mkv'];

    public function __construct(private DatabaseScope $scope, private FootageIngest $ingest, private ProductionEvents $events) {}

    /**
     * @return array{footage: FootageAsset, created: bool}
     *
     * @throws AssignmentRefused
     */
    public function handle(string $assignmentId, User $by, UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        if (! in_array($extension, self::EXTENSIONS, true)) {
            throw new AssignmentRefused('invalid_input', 'Footage must be '.implode(', ', self::EXTENSIONS).'.');
        }
        $path = $file->getRealPath();
        $sha = is_string($path) ? hash_file('sha256', $path) : false;
        if ($path === false || $sha === false) {
            throw new AssignmentRefused('invalid_input', 'The upload could not be read.');
        }

        return $this->scope->runAsOwner(fn (): array => DB::transaction(function () use ($assignmentId, $by, $file, $extension, $path, $sha): array {
            $assignment = ProductionAssignment::query()->lockForUpdate()->findOrFail($assignmentId);
            if (in_array($assignment->status, ['cancelled', 'done'], true)) {
                throw new AssignmentRefused('invalid_state', "This assignment is {$assignment->status}.", 409);
            }
            $existing = FootageAsset::query()->where('assignment_id', $assignment->id)->where('sha256', $sha)->first();
            if ($existing instanceof FootageAsset) {
                return ['footage' => $existing, 'created' => false];
            }
            $dir = "orbit/footage/{$assignment->client_id}";
            $key = "{$dir}/{$sha}.{$extension}";
            if (Storage::disk('local')->putFileAs($dir, $file, "{$sha}.{$extension}") === false) {
                throw new AssignmentRefused('storage_failed', 'The file could not be stored.', 500);
            }
            $disk = Storage::disk('local');
            @chmod($disk->path($key), 0600);
            $thumbKey = "{$dir}/{$sha}.jpg";
            $result = $this->ingest->handle($disk->path($key), $disk->path($thumbKey));
            $footage = FootageAsset::query()->create([
                'id' => (string) Str::uuid7(), 'client_id' => $assignment->client_id, 'assignment_id' => $assignment->id, 'storage_key' => $key,
                'original_name' => mb_substr(basename($file->getClientOriginalName()), 0, 255), 'mime' => (string) ($file->getMimeType() ?? 'application/octet-stream'),
                'byte_length' => (int) filesize($path), 'sha256' => $sha, 'status' => $result['status'], 'duration_ms' => $result['duration_ms'],
                'metadata' => $result['metadata'], 'scene_tags' => [], 'thumbnail_key' => $result['thumbnail'] === null ? null : $thumbKey,
                'ingest_error' => $result['error'], 'uploaded_by' => $by->id,
            ]);
            $this->events->record(EventType::ProductionFootageIngested, 'user:'.$by->id, "Footage {$result['status']}: {$footage->original_name}", $assignment->client_id,
                ['assignment_id' => $assignment->id, 'footage_id' => $footage->id, 'status' => $result['status']], null, null, null, "footage:{$footage->id}");

            return ['footage' => $footage, 'created' => true];
        }));
    }
}
