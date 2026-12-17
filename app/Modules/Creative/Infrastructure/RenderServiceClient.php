<?php

declare(strict_types=1);

namespace App\Modules\Creative\Infrastructure;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Laravel to render service calls (docs/API-CONTRACTS.md section D and Phase 3 templates). */
final class RenderServiceClient
{
    /** @return array{commit: string, templates: list<array<string, mixed>>} */
    public function templates(?string $commit = null): array
    {
        /** @var array{commit: string, templates: list<array<string, mixed>>} */
        return $this->call(fn () => $this->request(30)->get('/templates', $commit === null ? [] : ['version' => $commit]));
    }

    /** @return array<string, mixed> */
    public function fixtures(string $key, string $commit): array
    {
        return $this->call(fn () => $this->request(600)->post('/fixtures', ['template_key' => $key, 'template_version' => $commit, 'include_images' => true]));
    }

    /**
     * One composition (`POST /render`) or one low-resolution draft (`POST /preview`) from the render service.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws RenderServiceError
     */
    public function render(array $payload, bool $preview): array
    {
        return $this->call(fn () => $this->request(120)->post($preview ? '/preview' : '/render', $payload));
    }

    /**
     * Pixel measurements of one composed output (`POST /qa/pixels`): logo region, brand colours, decoded size.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws RenderServiceError
     */
    public function qaPixels(array $payload): array
    {
        return $this->call(fn () => $this->request(120)->post('/qa/pixels', $payload));
    }

    private function request(int $timeout): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('orbit.render_service_url'), '/'))
            ->withToken((string) config('orbit.service_token'))
            ->acceptJson()
            ->timeout($timeout);
    }

    /**
     * @param  callable(): Response  $send
     * @return array<string, mixed>
     */
    private function call(callable $send): array
    {
        try {
            $response = $send();
        } catch (ConnectionException $e) {
            throw new RenderServiceError('render_unavailable', 'render service unreachable: '.$e->getMessage(), $e);
        }
        $body = $response->json();
        if (! is_array($body) || ($body['ok'] ?? false) !== true || ! is_array($body['data'] ?? null)) {
            $code = is_array($body) && is_array($body['error'] ?? null) ? (string) ($body['error']['code'] ?? 'error') : 'http_'.$response->status();
            $error = is_array($body) && is_array($body['error'] ?? null) ? $code.': '.($body['error']['message'] ?? 'no message') : 'HTTP '.$response->status();
            throw new RenderServiceError($code, "render service refused: {$error}");
        }

        return $body['data'];
    }
}
