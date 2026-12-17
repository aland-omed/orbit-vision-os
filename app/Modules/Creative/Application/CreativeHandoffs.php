<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application;

use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Creative\Domain\RasterUpload;
use Illuminate\Support\Facades\Storage;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Private local archive, deliberately separate from role-written artifacts and approvals. */
final class CreativeHandoffs
{
    /**
     * @param  array<string, mixed>  $input
     * @param  list<RasterUpload>  $references
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    public function prepare(string $client, string $user, string $key, array $input, array $references, array $snapshot = []): array
    {
        return $this->locked($client, function () use ($client, $user, $key, $input, $references, $snapshot): array {
            $id = Uuid::uuid5(Uuid::NAMESPACE_URL, "orbit:creative:{$client}:{$user}:{$key}")->toString();
            $hash = hash('sha256', json_encode([$input, array_map(fn (RasterUpload $r): string => $r->originalSha256, $references)], JSON_THROW_ON_ERROR));
            $path = $this->path($client, $id).'/manifest.json';
            if (is_file($path)) {
                $existing = $this->read($client, $id);
                if (($existing['request_hash'] ?? null) !== $hash) {
                    throw new IdempotencyConflict('This handoff key already identifies a different brief.');
                }

                return $existing;
            }
            $now = now()->toIso8601ZuluString('microsecond');
            $refs = [];
            foreach ($references as $index => $r) {
                $this->atomic($this->path($client, $id)."/reference-{$index}.png", $r->png);
                $refs[] = ['index' => $index, 'sha256' => $r->sha256, 'original_sha256' => $r->originalSha256,
                    'width' => $r->width, 'height' => $r->height, 'approved_by' => $user, 'approved_at' => $now];
            }
            $manifest = $input + ['id' => $id, 'client_id' => $client, 'operation' => 'image', 'provider' => 'codex_interactive',
                'mode' => 'human_assisted', 'status' => 'awaiting_owner', 'created_at' => $now, 'created_by' => $user,
                'request_hash' => $hash, 'references' => $refs, 'outputs' => [], 'knowledge_snapshot' => $snapshot];
            $this->writeManifest($client, $id, $manifest);

            return $manifest;
        });
    }

    /** @return array<string, mixed> */
    public function import(string $client, string $id, string $user, string $key, RasterUpload $image, string $note): array
    {
        return $this->locked($client, function () use ($client, $id, $user, $key, $image, $note): array {
            $manifest = $this->read($client, $id);
            $keyHash = hash('sha256', $user.':'.$key);
            $requestHash = hash('sha256', $image->originalSha256.':'.$note);
            $outputs = $this->rows($manifest, 'outputs');
            foreach ($outputs as $output) {
                if (($output['idempotency_hash'] ?? null) === $keyHash) {
                    if (($output['request_hash'] ?? null) !== $requestHash) {
                        throw new IdempotencyConflict('This import key already identifies a different output.');
                    }

                    return $manifest;
                }
            }
            $version = count($outputs) + 1;
            $this->atomic($this->path($client, $id)."/output-{$version}.png", $image->png);
            $outputs[] = ['version' => $version, 'sha256' => $image->sha256, 'original_sha256' => $image->originalSha256,
                'width' => $image->width, 'height' => $image->height, 'source' => 'owner_declared_codex_interactive',
                'provenance_note' => $note, 'imported_by' => $user, 'imported_at' => now()->toIso8601ZuluString('microsecond'),
                'status' => 'review_pending', 'idempotency_hash' => $keyHash, 'request_hash' => $requestHash];
            $manifest['outputs'] = $outputs;
            $manifest['status'] = 'review_pending';
            $this->writeManifest($client, $id, $manifest);

            return $manifest;
        });
    }

    /** @return list<array<string, mixed>> */
    public function index(string $client): array
    {
        $files = glob($this->path($client).'/*/manifest.json') ?: [];
        $rows = [];
        foreach (array_slice($files, -100) as $file) {
            $rows[] = $this->read($client, basename(dirname($file)));
        }
        usort($rows, fn (array $a, array $b): int => strcmp((string) $b['created_at'], (string) $a['created_at']));

        return $rows;
    }

    /** @return array<string, mixed> */
    public function read(string $client, string $id): array
    {
        $client = strtolower($client);
        $id = strtolower($id);
        $path = $this->path($client, $id).'/manifest.json';
        if (! is_file($path)) {
            throw new NotFoundHttpException('Creative handoff not found.');
        }
        $data = json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ($data['client_id'] ?? null) !== $client || ($data['id'] ?? null) !== $id) {
            throw new RuntimeException('Creative manifest integrity check failed.');
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return list<array<string, mixed>>
     */
    public function rows(array $manifest, string $key): array
    {
        $rows = $manifest[$key] ?? [];
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new RuntimeException('Creative manifest list is invalid.');
        }
        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw new RuntimeException('Creative manifest row is invalid.');
            }
        }

        return $rows;
    }

    public function imagePath(string $client, string $id, int $index, bool $reference): string
    {
        $manifest = $this->read($client, $id);
        $rows = $this->rows($manifest, $reference ? 'references' : 'outputs');
        $rowIndex = $reference ? $index : $index - 1;
        if (! isset($rows[$rowIndex])) {
            throw new NotFoundHttpException('Creative image not found.');
        }
        $path = $this->path($client, $id).'/'.($reference ? "reference-{$index}" : "output-{$index}").'.png';
        $hash = hash_file('sha256', $path);
        if ($hash === false || $hash !== ($rows[$rowIndex]['sha256'] ?? null)) {
            throw new RuntimeException('Creative image integrity check failed.');
        }

        return $path;
    }

    private function path(string $client, ?string $id = null): string
    {
        if (! Uuid::isValid($client) || ($id !== null && ! Uuid::isValid($id))) {
            throw new NotFoundHttpException('Creative handoff not found.');
        }

        return Storage::disk('local')->path('creative_handoffs/'.strtolower($client).($id === null ? '' : '/'.strtolower($id)));
    }

    /** @param array<string, mixed> $manifest */
    private function writeManifest(string $client, string $id, array $manifest): void
    {
        $this->atomic($this->path($client, $id).'/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    /** Atomic replacement: interruption cannot expose half a manifest. */
    private function atomic(string $path, string $contents): void
    {
        $this->directory(dirname($path));
        $tmp = tempnam(dirname($path), '.pending-');
        if ($tmp === false) {
            throw new RuntimeException('Creative archive is unavailable.');
        }
        try {
            chmod($tmp, 0600);
            if (file_put_contents($tmp, $contents) !== strlen($contents) || ! rename($tmp, $path)) {
                throw new RuntimeException('Creative archive write failed.');
            }
        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    private function directory(string $path): void
    {
        if (! is_dir($path) && ! mkdir($path, 0700, true) && ! is_dir($path)) {
            throw new RuntimeException('Creative archive directory is unavailable.');
        }
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $action
     * @return T
     */
    private function locked(string $client, \Closure $action): mixed
    {
        $this->directory($this->path($client));
        $file = fopen($this->path($client).'/.lock', 'c');
        if ($file === false) {
            throw new RuntimeException('Creative archive lock is unavailable.');
        }
        chmod($this->path($client).'/.lock', 0600);
        try {
            if (! flock($file, LOCK_EX)) {
                throw new RuntimeException('Creative archive lock failed.');
            }

            return $action();
        } finally {
            flock($file, LOCK_UN);
            fclose($file);
        }
    }
}
