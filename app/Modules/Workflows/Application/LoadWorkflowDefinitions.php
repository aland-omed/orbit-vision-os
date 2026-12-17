<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

use App\Modules\Workflows\Domain\InvalidWorkflowDefinition;
use App\Modules\Workflows\Domain\WorkflowDefinition;
use App\Modules\Workflows\Infrastructure\StoredWorkflowDefinition;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use Illuminate\Support\Facades\DB;
use JsonException;
use stdClass;

/**
 * Loads database/workflows/*.json (and, through `handleAll`, the `ask_{role}` definitions in
 * database/workflows/ask) into `workflow_definitions`. Every file is validated first; a
 * version is immutable, so a changed file under an already-loaded version is refused (add a
 * version instead). Safe to run twice: unchanged versions are left alone.
 */
final readonly class LoadWorkflowDefinitions
{
    /**
     * Subdirectories of database/workflows that `orbit:workflows:load` and the seeder load with
     * the root: the one-step "Ask this role" definitions (p1.agent_panel). `testing/` is never one.
     */
    public const SUBDIRECTORIES = ['ask'];

    /**
     * The root directory and every standard subdirectory, in that order, then the data fix that
     * deactivates loaded ask versions the current rules refuse (review L1: ask_* v1 declared no
     * scopes, so its tokens carried the role's full row).
     *
     * @return array{loaded: list<string>, unchanged: list<string>, deactivated: list<string>}
     */
    public function handleAll(): array
    {
        $report = $this->handle();
        foreach (self::SUBDIRECTORIES as $subdirectory) {
            $more = $this->handle(database_path("workflows/{$subdirectory}"));
            $report = ['loaded' => [...$report['loaded'], ...$more['loaded']], 'unchanged' => [...$report['unchanged'], ...$more['unchanged']]];
        }

        return $report + ['deactivated' => $this->deactivateRefusedAskVersions()];
    }

    /**
     * Active `ask_*` versions that no longer pass WorkflowDefinition::fromArray are set inactive.
     * Safe to run twice. A run of such a version cannot start anyway: its definition no longer
     * parses, so the dispatcher blocks the step (`definition_missing`).
     *
     * @return list<string> `key@version` entries deactivated by this call
     */
    public function deactivateRefusedAskVersions(): array
    {
        return DB::transaction(function (): array {
            $deactivated = [];
            $rows = StoredWorkflowDefinition::query()->where('active', true)
                ->whereRaw('left(key, ?) = ?', [strlen(WorkflowDefinition::ASK_PREFIX), WorkflowDefinition::ASK_PREFIX])
                ->orderBy('key')->orderBy('version')->lockForUpdate()->get();
            foreach ($rows as $row) {
                try {
                    WorkflowDefinition::fromArray($row->definition, null);
                } catch (InvalidWorkflowDefinition) {
                    $row->update(['active' => false]);
                    $deactivated[] = "{$row->key}@{$row->version}";
                }
            }

            return $deactivated;
        });
    }

    /** @return array{loaded: list<string>, unchanged: list<string>} `key@version` entries */
    public function handle(?string $directory = null): array
    {
        $directory ??= database_path('workflows');
        $files = glob(rtrim($directory, '/').'/*.json') ?: [];
        sort($files);

        $parsed = [];
        foreach ($files as $file) {
            $parsed[] = $this->parse($file);
        }

        $report = ['loaded' => [], 'unchanged' => []];
        DB::transaction(function () use ($parsed, &$report): void {
            foreach ($parsed as [$definition, $data, $checksum]) {
                $id = "{$definition->key}@{$definition->version}";
                // Serialize concurrent loaders of the same version.
                DB::select('select pg_advisory_xact_lock(hashtext(?))', ["workflow-definition:{$id}"]);
                $existing = StoredWorkflowDefinition::query()->where('key', $definition->key)->where('version', $definition->version)->first();
                if ($existing !== null) {
                    if (! hash_equals($existing->checksum, $checksum)) {
                        throw InvalidWorkflowDefinition::because($definition->key, "version {$definition->version} is already loaded with different content; add a new version");
                    }
                    $report['unchanged'][] = $id;

                    continue;
                }
                StoredWorkflowDefinition::query()->create([
                    'key' => $definition->key,
                    'version' => $definition->version,
                    'name' => $definition->name,
                    'definition' => $data,
                    'checksum' => $checksum,
                    'active' => true,
                ]);
                $report['loaded'][] = $id;
            }
        });

        return $report;
    }

    /** @return array{0: WorkflowDefinition, 1: array<mixed>, 2: string} */
    private function parse(string $file): array
    {
        $json = (string) file_get_contents($file);
        try {
            $objects = json_decode($json, false, 64, JSON_THROW_ON_ERROR);
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw InvalidWorkflowDefinition::because(basename($file), "not valid JSON: {$e->getMessage()}");
        }
        if (! is_array($data)) {
            throw InvalidWorkflowDefinition::because(basename($file), 'must be a JSON object');
        }
        // jsonb round trips through PHP arrays, where `{}` and `[]` look the same: refuse `{}`.
        $empty = self::firstEmptyObject($objects, '');
        if ($empty !== null) {
            throw InvalidWorkflowDefinition::because(basename($file), "empty object at {$empty}; omit it or give it a property");
        }
        $definition = WorkflowDefinition::fromArray($data, WorkflowDefinitions::maxDeadlineSeconds());
        if (basename($file, '.json') !== $definition->key) {
            throw InvalidWorkflowDefinition::because($definition->key, 'the file name must equal the key');
        }

        return [$definition, $data, hash('sha256', (string) json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))];
    }

    private static function firstEmptyObject(mixed $value, string $path): ?string
    {
        if ($value instanceof stdClass) {
            $props = get_object_vars($value);
            if ($props === []) {
                return $path === '' ? '/' : $path;
            }
            foreach ($props as $k => $v) {
                $found = self::firstEmptyObject($v, "{$path}/{$k}");
                if ($found !== null) {
                    return $found;
                }
            }
        } elseif (is_array($value)) {
            foreach ($value as $i => $v) {
                $found = self::firstEmptyObject($v, "{$path}/{$i}");
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }
}
