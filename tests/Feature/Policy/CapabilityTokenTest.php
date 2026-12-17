<?php

declare(strict_types=1);

use App\Modules\Policy\Application\IssueCapabilityToken;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Policy\Infrastructure\CapabilityToken;
use App\Modules\Shared\Domain\ClientId;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->a = makeClient('Client A');
    $this->b = makeClient('Client B');
});

/**
 * Re-signs the claims of a real token with a chosen key, optionally overriding claims.
 *
 * @param  array<string, mixed>  $override
 */
function resign(string $token, string $key, array $override = []): string
{
    [, $payload] = explode('.', $token);
    $claims = array_merge(json_decode(base64_decode(strtr($payload, '-_', '+/')), true), $override);

    return JWT::encode($claims, $key, 'HS256');
}

/** Runs a request and returns the rejection reason the middleware logged (never sent to the caller). */
function rejectionReason(Closure $request): string
{
    Log::spy();
    $request();
    $reason = null;
    Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use (&$reason): bool {
        $reason = $context['reason'] ?? null;

        return $message === 'capability token rejected';
    });

    return (string) $reason;
}

it('requires a token', function (): void {
    $this->getJson('/internal/v1/clients')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
});

it('rejects a token whose client claim was changed', function (): void {
    [$header, $payload, $signature] = explode('.', tokenFor($this->a));
    $claims = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
    $claims['client_id'] = $this->b->id;
    $forged = $header.'.'.rtrim(strtr(base64_encode((string) json_encode($claims)), '+/', '-_'), '=').'.'.$signature;

    expect(rejectionReason(fn () => $this->withToken($forged)->getJson('/internal/v1/clients')
        ->assertUnauthorized()->assertJsonPath('error.code', 'invalid_token')))->toBe('invalid_signature');
});

it('rejects a real token re-signed with another secret, without saying why', function (): void {
    $jwt = resign(tokenFor($this->a), str_repeat('x', 48));

    expect(rejectionReason(fn () => $this->withToken($jwt)->getJson('/internal/v1/clients')
        ->assertUnauthorized()->assertJsonPath('error.message', 'Capability token rejected.')))->toBe('invalid_signature');
});

it('rejects an unsigned alg:none token', function (): void {
    [, $payload] = explode('.', tokenFor($this->a));
    $none = rtrim(strtr(base64_encode('{"typ":"JWT","alg":"none"}'), '+/', '-_'), '=').'.'.$payload.'.';

    expect(rejectionReason(fn () => $this->withToken($none)->getJson('/internal/v1/clients')->assertUnauthorized()))->toBe('invalid_signature');
});

it('rejects an expired token', function (): void {
    $jwt = resign(tokenFor($this->a), (string) config('orbit.capability_jwt_secret'), ['exp' => time() - 10]);

    expect(rejectionReason(fn () => $this->withToken($jwt)->getJson('/internal/v1/clients')->assertUnauthorized()))->toBe('expired');
});

it('rejects a validly signed token that was never issued', function (): void {
    $jwt = resign(tokenFor($this->a), (string) config('orbit.capability_jwt_secret'), ['jti' => (string) Str::uuid7()]);

    expect(rejectionReason(fn () => $this->withToken($jwt)->getJson('/internal/v1/clients')->assertUnauthorized()))->toBe('unknown');
});

it('rejects a token whose stored row no longer matches its claims', function (): void {
    $token = tokenFor($this->a, [CapabilityScope::GraphRead, CapabilityScope::ContextRead]);
    asOwner(fn () => CapabilityToken::query()->update(['scopes' => ['context:read']]));

    expect(rejectionReason(fn () => $this->withToken($token)->getJson('/internal/v1/clients')->assertUnauthorized()))->toBe('mismatch');
});

it('rejects a revoked token', function (): void {
    $token = tokenFor($this->a);
    asOwner(fn () => CapabilityToken::query()->update(['revoked_at' => now()]));

    expect(rejectionReason(fn () => $this->withToken($token)->getJson('/internal/v1/clients')->assertUnauthorized()))->toBe('revoked');
});

it('rejects a token without the endpoint scope', function (): void {
    $this->withToken(tokenFor($this->a, [CapabilityScope::ContextRead]))->getJson('/internal/v1/clients')
        ->assertForbidden()->assertJsonPath('error.code', 'scope');
});

it('records every issued token without storing the JWT', function (): void {
    $token = tokenFor($this->a);
    $row = asOwner(fn () => CapabilityToken::query()->sole());

    expect($row->client_id)->toBe($this->a->id)
        ->and($row->scopes)->toBe(['graph:read'])
        ->and(json_encode($row->toArray()))->not->toContain($token);
});

it('refuses to issue scopes outside the role matrix', function (string $role, array $scopes, bool $allClients, string $message): void {
    expect(fn () => app(IssueCapabilityToken::class)->handle(
        clientId: $allClients ? null : ClientId::fromString($this->a->id), roleKey: $role, scopes: $scopes,
    ))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'researcher with publish' => ['researcher', [CapabilityScope::PublishSchedule], false, 'may not hold scope publish:schedule'],
    'writer with images' => ['writer', [CapabilityScope::ImageGenerate], false, 'may not hold scope image:generate'],
    'researcher on all clients' => ['researcher', [CapabilityScope::GraphRead], true, 'Only the director'],
    'director writing on all clients' => ['director', [CapabilityScope::RunCreate], true, 'on an all-clients token'],
    'unknown role' => ['intern', [CapabilityScope::GraphRead], false, 'Unknown role'],
    'no scopes' => ['researcher', [], false, 'at least one scope'],
]);

it('refuses a non-positive TTL and a malformed image budget', function (): void {
    $issue = fn (int $ttl, string $budget) => app(IssueCapabilityToken::class)->handle(
        clientId: ClientId::fromString($this->a->id), roleKey: 'designer', scopes: [CapabilityScope::ImageGenerate],
        imageBudgetUsd: $budget, ttlSeconds: $ttl,
    );

    expect(fn () => $issue(0, '1'))->toThrow(InvalidArgumentException::class, 'TTL')
        ->and(fn () => $issue(60, '-1'))->toThrow(InvalidArgumentException::class, 'image_budget_usd')
        ->and(fn () => $issue(60, '1e3'))->toThrow(InvalidArgumentException::class, 'image_budget_usd')
        ->and($issue(60, '2.5000'))->toBeString();
});
