<?php

declare(strict_types=1);

namespace App\Modules\Creative\Http;

use App\Modules\Creative\Infrastructure\Template;
use App\Modules\Creative\Infrastructure\TemplateVersion;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Template registry reads (docs/API-CONTRACTS.md "Phase 3 templates"). `view-office`; rows come
 * through the caller's database scope. Nothing here writes.
 */
final class TemplateController
{
    public function index(): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $templates = Template::query()->with('versions')->orderBy('key')->get();

        return ApiResponse::ok(['templates' => $templates->map(fn (Template $t): array => $this->template($t) + [
            'latest_version' => ($v = $t->versions->first()) === null ? null : $this->version($v, false),
        ])->all()]);
    }

    public function show(string $template): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $row = Template::query()->with('versions')->find($template);
        if ($row === null) {
            return ApiResponse::error('not_found', 'No such template.', 404);
        }

        return ApiResponse::ok([
            'template' => $this->template($row),
            'versions' => $row->versions->map(fn (TemplateVersion $v): array => $this->version($v, true))->all(),
        ]);
    }

    public function image(string $version, string $locale, string $size): Response
    {
        Gate::authorize(Permission::ViewOffice->value);
        $row = TemplateVersion::query()->with('template')->find($version);
        if ($row === null) {
            return ApiResponse::error('not_found', 'No such template version.', 404);
        }
        $template = $row->template;
        $stored = false;
        foreach ($this->results($row) as $r) {
            $stored = $stored || (($r['locale'] ?? null) === $locale && ($r['size'] ?? null) === $size && ($r['image'] ?? false) === true);
        }
        $path = $template === null ? '' : TemplateVersion::imagePath($template->key, $row->commit_sha, $locale, $size);
        if (! $stored || $path === '' || ! Storage::disk('local')->exists($path)) {
            return ApiResponse::error('not_found', 'No render is stored for this fixture.', 404);
        }

        return new Response(Storage::disk('local')->get($path), 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, max-age=300', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** @return array<string, mixed> */
    private function template(Template $t): array
    {
        return [
            'id' => $t->id,
            'key' => $t->key,
            'name' => $t->name,
            'kind' => $t->kind,
            'client_id' => $t->client_id,
            'sizes' => $t->meta['sizes'] ?? [],
            'locales' => $t->meta['locales'] ?? [],
        ];
    }

    /** @return array<string, mixed> */
    private function version(TemplateVersion $v, bool $withResults): array
    {
        $row = [
            'id' => $v->id,
            'version' => $v->version,
            'commit_sha' => $v->commit_sha,
            'source' => $v->source,
            'fixture_status' => $v->fixture_status,
            'fixtures_passed' => $v->fixtures_passed,
            'fixtures_total' => $v->fixtures_total,
            'fixture_ran_at' => $v->fixture_ran_at?->toIso8601String(),
            'merged_at' => $v->merged_at?->toIso8601String(),
        ];
        if (! $withResults) {
            return $row;
        }
        $report = $v->fixture_report ?? [];
        $results = [];
        foreach ($this->results($v) as $r) {
            $results[] = [
                'locale' => $r['locale'] ?? '',
                'size' => $r['size'] ?? '',
                'status' => $r['status'] ?? 'fail',
                'failures' => $r['failures'] ?? [],
                'warnings' => $r['warnings'] ?? [],
                'golden_status' => $r['golden']['status'] ?? 'missing',
                'golden_ratio' => $r['golden']['ratio'] ?? null,
                'image' => (bool) ($r['image'] ?? false),
            ];
        }
        $row['error'] = is_string($report['error'] ?? null) ? $report['error'] : null;
        $row['chromium'] = is_string($report['chromium'] ?? null) ? $report['chromium'] : null;
        $row['results'] = $results;

        return $row;
    }

    /** @return list<array<string, mixed>> */
    private function results(TemplateVersion $v): array
    {
        $results = $v->fixture_report['results'] ?? [];

        return is_array($results) ? array_values(array_filter($results, 'is_array')) : [];
    }
}
