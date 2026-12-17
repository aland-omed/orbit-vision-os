<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Infrastructure;

use App\Modules\Publishing\Domain\PlatformRejected;
use App\Modules\Publishing\Domain\TransportFailure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\Response;

/**
 * The one HTTP path to platform APIs (publishing, insights, ads reads). It classifies failures:
 * connection errors, 429 and 5xx are `TransportFailure` (retried); any other non-2xx is
 * `PlatformRejected` (never retried). Messages carry the platform's error text and the status,
 * never the request URL or token.
 */
final readonly class PlatformHttp
{
    public function __construct(private Http $http) {}

    /**
     * @param  array<string, mixed>  $data  query for GET, JSON body otherwise (form when `$form`)
     * @param  array<string, string>  $headers
     */
    public function send(string $method, string $url, array $data = [], ?string $bearer = null, bool $form = false, array $headers = [], ?string $rawBody = null): Response
    {
        try {
            $pending = $this->http->acceptJson()->timeout(30)->withHeaders($headers);
            if ($bearer !== null) {
                $pending = $pending->withToken($bearer);
            }
            if ($form) {
                $pending = $pending->asForm();
            }
            $options = strtoupper($method) === 'GET' ? ['query' => $data] : ($form ? ['form_params' => $data] : ['json' => $data]);
            if ($rawBody !== null) {
                $options = ['body' => $rawBody];
            }
            $response = $pending->send(strtoupper($method), $url, $options);
        } catch (ConnectionException $e) {
            throw new TransportFailure('The platform could not be reached.', 0, $e);
        }
        if ($response->status() === 429 || $response->serverError()) {
            throw new TransportFailure("The platform answered HTTP {$response->status()}.");
        }
        if (! $response->successful()) {
            $detail = $response->json('error.message') ?? $response->json('error.error_user_msg') ?? '';
            if (! is_string($detail)) {
                $detail = is_string($response->json('error.code')) ? $response->json('error.code') : '';
            }
            throw new PlatformRejected("The platform rejected the request (HTTP {$response->status()})".($detail === '' ? '.' : ': '.mb_substr($detail, 0, 300)));
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function json(string $method, string $url, array $data = [], ?string $bearer = null, bool $form = false): array
    {
        $json = $this->send($method, $url, $data, $bearer, $form)->json();

        return is_array($json) ? $json : [];
    }
}
