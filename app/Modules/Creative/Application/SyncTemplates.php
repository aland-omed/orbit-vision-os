<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application;

use App\Modules\Creative\Infrastructure\RenderServiceClient;
use App\Modules\Creative\Infrastructure\Template;
use App\Modules\Creative\Infrastructure\TemplateVersion;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Registers the agency starter templates of a templates-repo commit and records the fixture run
 * per version (docs/API-CONTRACTS.md "Phase 3 templates"). The render service does the rendering
 * and the checks; this action stores what it reported. A service that cannot be reached or that
 * refuses leaves the version `error` with the reason, never `pass`.
 */
final class SyncTemplates
{
    public function __construct(private readonly RenderServiceClient $render, private readonly DatabaseScope $scope) {}

    /** @return list<array{key: string, version: int, commit: string, status: string, passed: int, total: int}> */
    public function handle(?string $commit = null, string $source = 'seed'): array
    {
        return $this->scope->runAsOwner(function () use ($commit, $source): array {
            $listing = $this->render->templates($commit);
            $sha = $listing['commit'];
            $out = [];
            foreach ($listing['templates'] as $entry) {
                $key = (string) $entry['key'];
                $template = $this->upsert($entry, null);

                $version = TemplateVersion::query()->where('template_id', $template->id)->where('commit_sha', $sha)->first()
                    ?? TemplateVersion::query()->create([
                        'template_id' => $template->id,
                        'client_id' => null,
                        'version' => ((int) TemplateVersion::query()->where('template_id', $template->id)->max('version')) + 1,
                        'commit_sha' => $sha,
                        'source' => $source,
                        'fixture_status' => 'pending',
                        'merged_at' => $source === 'seed' ? now() : null,
                        'created_at' => now(),
                    ]);

                $out[] = $this->record($version, $key, $sha);
            }

            return $out;
        });
    }

    /**
     * Creates or updates the `templates` row of a render-service listing entry (agency template when no client).
     *
     * @param  array<string, mixed>  $entry
     */
    public function upsert(array $entry, ?string $clientId): Template
    {
        $key = (string) $entry['key'];
        $query = Template::query()->where('key', $key);
        $template = ($clientId === null ? $query->whereNull('client_id') : $query->where('client_id', $clientId))->first() ?? new Template(['client_id' => $clientId, 'key' => $key]);
        $template->fill([
            'name' => (string) $entry['title'],
            'kind' => (string) $entry['kind'],
            'schema' => $entry['schema'] ?? [],
            'meta' => ['sizes' => $entry['sizes'], 'scale' => $entry['scale'], 'locales' => $entry['locales'], 'safe_zones' => $entry['safe_zones'] ?? null],
        ])->save();

        return $template;
    }

    /** @return array{key: string, version: int, commit: string, status: string, passed: int, total: int} */
    private function record(TemplateVersion $version, string $key, string $sha): array
    {
        $version->forceFill($this->fixtureOutcome($key, $sha))->forceFill(['fixture_ran_at' => now()])->save();

        return ['key' => $key, 'version' => $version->version, 'commit' => $sha, 'status' => $version->fixture_status, 'passed' => $version->fixtures_passed, 'total' => $version->fixtures_total];
    }

    /**
     * Runs the fixtures of one template at a commit through the render service, stores the PNGs, and returns the
     * `template_versions` attributes. A service that cannot be reached leaves `error`, never `pass`.
     *
     * @return array{fixture_status: string, fixtures_passed: int, fixtures_total: int, fixture_report: array<string, mixed>}
     */
    public function fixtureOutcome(string $key, string $sha): array
    {
        try {
            $run = $this->render->fixtures($key, $sha);
            $results = [];
            $disk = Storage::disk('local');
            foreach ((array) ($run['results'] ?? []) as $r) {
                $image = false;
                if (is_string($r['png_base64'] ?? null)) {
                    $png = base64_decode($r['png_base64'], true);
                    if ($png !== false && str_starts_with($png, "\x89PNG")) {
                        $disk->put(TemplateVersion::imagePath($key, $sha, (string) $r['locale'], (string) $r['size']), $png);
                        $image = true;
                    }
                }
                unset($r['png_base64']);
                $r['image'] = $image;
                $results[] = $r;
            }
            $total = count($results);
            $passed = count(array_filter($results, static fn (array $r): bool => ($r['status'] ?? '') === 'pass'));
            // `pass` needs the service's own verdict and every result passing, not either alone.
            $status = ($run['status'] ?? '') === 'pass' && $total > 0 && $passed === $total ? 'pass' : 'fail';

            return ['fixture_status' => $status, 'fixtures_passed' => $passed, 'fixtures_total' => $total, 'fixture_report' => ['chromium' => $run['chromium'] ?? null, 'results' => $results]];
        } catch (Throwable $e) {
            return ['fixture_status' => 'error', 'fixtures_passed' => 0, 'fixtures_total' => 0, 'fixture_report' => ['error' => mb_substr($e->getMessage(), 0, 500)]];
        }
    }
}
