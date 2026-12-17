<?php

declare(strict_types=1);

use App\Modules\Creative\Infrastructure\TemplatesRepo;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Role-matrix sweep over every session route of /api/v1 (p8.security). The expectation per route is the strongest
 * statement that holds without fixtures: a role that holds none of the permissions a route is gated on never gets a
 * success. The gate is read from the route's own code path by calling it, so a new route is covered automatically.
 */
beforeEach(function (): void {
    app()->instance(TemplatesRepo::class, new TemplatesRepo(sys_get_temp_dir().'/orbit-no-such-templates-repo'));
});

/** @return list<array{method: string, uri: string}> */
function sessionRoutes(): array
{
    $out = [];
    foreach (Route::getRoutes() as $route) {
        $mw = $route->gatherMiddleware();
        if (! str_starts_with($route->uri(), 'api/v1/') || ! in_array('auth', $mw, true)) {
            continue;
        }
        $method = $route->methods()[0] === 'HEAD' ? 'GET' : $route->methods()[0];
        $out[] = ['method' => $method, 'uri' => $route->uri()];
    }

    return $out;
}

/** Routes every signed-in role may reach by design. */
const OPEN_TO_EVERY_ROLE = ['api/v1/auth/logout', 'api/v1/auth/me', 'api/v1/portal/review-packs'];

it('sweeps a real number of session routes', function (): void {
    expect(count(sessionRoutes()))->toBeGreaterThan(100);
});

it('gives client_viewer, videographer, editor and producer no success on the routes reserved for the owner', function (): void {
    // Owner-only by the Role enum: control-ai (the emergency stop, runs, evals, roles) and approve-publish-ads.
    $ownerOnly = ['POST api/v1/system/pause', 'POST api/v1/system/resume', 'POST api/v1/template-tasks', 'POST api/v1/template-tasks/{task}/merge', 'POST api/v1/template-tasks/{task}/reject', 'POST api/v1/template-tasks/{task}/confirm'];
    $id = (string) Str::uuid7();
    foreach ([Role::ClientViewer, Role::Videographer, Role::Editor, Role::Producer] as $role) {
        $user = asOwner(fn () => User::factory()->role($role)->create());
        foreach (sessionRoutes() as $r) {
            if (! in_array("{$r['method']} {$r['uri']}", $ownerOnly, true)) {
                continue;
            }
            $res = test()->actingAs($user)->withHeader('Accept', 'application/json')->json($r['method'], '/'.preg_replace('/\{[^}]+\}/', $id, $r['uri']), []);
            expect($res->status())->toBeIn([403, 404], "{$role->value} {$r['method']} {$r['uri']}");
        }
    }
});

it('never returns a server error for any role on any session route with an empty body', function (): void {
    $id = (string) Str::uuid7();
    $fails = [];
    foreach ([Role::ClientViewer, Role::Videographer, Role::Editor, Role::Producer] as $role) {
        $user = asOwner(fn () => User::factory()->role($role)->create());
        foreach (sessionRoutes() as $r) {
            if (in_array($r['uri'], OPEN_TO_EVERY_ROLE, true) || str_ends_with($r['uri'], 'auth/logout')) {
                continue;
            }
            $res = test()->actingAs($user)->withHeader('Accept', 'application/json')->json($r['method'], '/'.preg_replace('/\{[^}]+\}/', $id, $r['uri']), []);
            if ($res->status() >= 500) {
                $fails[] = "{$role->value} {$r['method']} {$r['uri']} => {$res->status()}";
            }
        }
    }
    expect($fails)->toBe([]);
});

it('keeps the cost, client-management and AI-control surfaces away from the field roles', function (): void {
    $id = (string) Str::uuid7();
    $matrix = [
        'GET api/v1/costs' => [Role::ClientViewer, Role::Videographer, Role::Editor],
        'GET api/v1/dashboard/counters' => [Role::ClientViewer, Role::Videographer, Role::Editor],
        'POST api/v1/clients' => [Role::ClientViewer, Role::Videographer, Role::Editor],
        'POST api/v1/system/pause' => [Role::ClientViewer, Role::Videographer, Role::Editor, Role::Producer],
    ];
    foreach ($matrix as $route => $roles) {
        [$method, $uri] = explode(' ', $route);
        foreach ($roles as $role) {
            $user = asOwner(fn () => User::factory()->role($role)->create());
            $res = test()->actingAs($user)->withHeader('Accept', 'application/json')->json($method, '/'.str_replace('{id}', $id, $uri), []);
            expect($res->status())->toBeIn([403, 404], "{$role->value} {$route}");
        }
    }
});
