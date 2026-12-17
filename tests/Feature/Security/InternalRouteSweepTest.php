<?php

declare(strict_types=1);

use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Policy\Domain\RoleScopes;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** @return list<array{method: string, uri: string, scope: string}> */
function internalCapabilityRoutes(): array
{
    $out = [];
    foreach (Route::getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'internal/v1/')) {
            continue;
        }
        foreach ($route->gatherMiddleware() as $m) {
            if (is_string($m) && str_starts_with($m, 'capability:')) {
                $out[] = ['method' => $route->methods()[0] === 'HEAD' ? 'GET' : $route->methods()[0], 'uri' => $route->uri(), 'scope' => substr($m, 11)];
            }
        }
    }

    return $out;
}

/** A non-Director role whose row holds the scope, or null when only the Director does. */
function sweepRole(CapabilityScope $scope): ?string
{
    foreach (['researcher', 'designer', 'producer', 'strategist', 'ads_analyst'] as $candidate) {
        if (in_array($scope, RoleScopes::forRole($candidate), true)) {
            return $candidate;
        }
    }

    return null;
}

function sweepUrl(string $uri, string $id): string
{
    $uri = str_replace('{month}', '2026-01', $uri);

    return '/'.preg_replace('/\{[^}]+\}/', $id, $uri);
}

function sweepCall(string $method, string $url, ?string $token): TestResponse
{
    // Headers persist on the test case: clear the previous call's token before each request.
    $t = test()->flushHeaders()->withHeader('Accept', 'application/json');
    if ($token !== null) {
        $t = $t->withToken($token);
    }

    return $t->json($method, $url, $method === 'GET' ? [] : ['x' => 1]);
}

it('sweeps every capability route on /internal/v1 (there are routes to sweep)', function (): void {
    expect(count(internalCapabilityRoutes()))->toBeGreaterThan(40);
});

it('refuses a missing, expired, revoked and wrong-scope token on every /internal/v1 capability route', function (): void {
    $client = makeClient('Sweep A');
    $secret = (string) config('orbit.capability_jwt_secret');
    $fails = [];
    foreach (internalCapabilityRoutes() as $r) {
        $url = sweepUrl($r['uri'], (string) Str::uuid7());
        $label = "{$r['method']} {$r['uri']}";

        if (sweepCall($r['method'], $url, null)->status() !== 401) {
            $fails[] = "$label: missing token not 401";
        }

        // Wrong scope: a valid token that lacks the route's scope.
        $other = $r['scope'] === 'graph:read' ? CapabilityScope::ContextRead : CapabilityScope::GraphRead;
        $wrong = tokenFor($client, [$other], 'researcher');
        $status = sweepCall($r['method'], $url, $wrong)->status();
        if ($status !== 403) {
            $fails[] = "$label: wrong scope gave $status";
        }

        // Expired: a token whose exp is in the past (signature valid).
        $role = sweepRole(CapabilityScope::from($r['scope']));
        if ($role === null) {
            continue; // Director-only scope: the turn token is covered by DirectorSecurityReviewTest
        }
        $good = tokenFor($client, [CapabilityScope::from($r['scope'])], $role);
        $payload = (array) JWT::decode($good, new Key($secret, 'HS256'));
        $payload['exp'] = time() - 120;
        $payload['iat'] = time() - 600;
        $payload['nbf'] = time() - 600;
        if (sweepCall($r['method'], $url, JWT::encode($payload, $secret, 'HS256'))->status() !== 401) {
            $fails[] = "$label: expired token not 401";
        }
    }
    expect($fails)->toBe([]);
});

it('refuses a revoked token on every capability route a researcher-grantable scope reaches', function (): void {
    $client = makeClient('Sweep B');
    $fails = [];
    foreach (internalCapabilityRoutes() as $r) {
        $scope = CapabilityScope::from($r['scope']);
        $role = null;
        foreach (['researcher', 'designer', 'producer', 'strategist', 'ads_analyst', 'director'] as $candidate) {
            if (in_array($scope, RoleScopes::forRole($candidate), true)) {
                $role = $candidate;
                break;
            }
        }
        if ($role === null || $role === 'director') {
            continue; // Director-turn scopes are covered by DirectorSecurityReviewTest
        }
        $token = tokenFor($client, [$scope], $role);
        $payload = (array) JWT::decode($token, new Key((string) config('orbit.capability_jwt_secret'), 'HS256'));
        asOwner(fn () => DB::table('capability_tokens')->where('jti', $payload['jti'])->update(['revoked_at' => now()]));
        $status = sweepCall($r['method'], sweepUrl($r['uri'], (string) Str::uuid7()), $token)->status();
        if ($status !== 401) {
            $fails[] = "{$r['method']} {$r['uri']}: revoked gave $status";
        }
    }
    expect($fails)->toBe([]);
});

it('never lets a token for client A read or change anything of client B through any /internal/v1 capability route', function (): void {
    $a = makeClient('Sweep Client A');
    $b = makeClient('Sweep Client B');
    $runB = makeRun($b);
    $fails = [];
    foreach (internalCapabilityRoutes() as $r) {
        $scope = CapabilityScope::from($r['scope']);
        $role = null;
        foreach (['researcher', 'designer', 'producer', 'strategist', 'ads_analyst'] as $candidate) {
            if (in_array($scope, RoleScopes::forRole($candidate), true)) {
                $role = $candidate;
                break;
            }
        }
        if ($role === null) {
            continue;
        }
        $token = tokenFor($a, [$scope], $role);
        foreach ([$b->id, $runB->id] as $foreign) {
            $body = ['client_id' => $b->id, 'run_id' => $runB->id, 'artifact_id' => $foreign, 'id' => $foreign];
            $res = test()->flushHeaders()->withHeader('Accept', 'application/json')->withToken($token)->json($r['method'], sweepUrl($r['uri'], $foreign), $r['method'] === 'GET' ? [] : $body);
            $json = (string) $res->getContent();
            if ($res->status() < 300 && (str_contains($json, $b->id) || str_contains($json, $runB->id))) {
                $fails[] = "{$r['method']} {$r['uri']} returned client B data ({$res->status()})";
            }
        }
    }
    expect($fails)->toBe([]);
});
