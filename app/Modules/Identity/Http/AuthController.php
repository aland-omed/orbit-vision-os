<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http;

use App\Modules\Identity\Infrastructure\User;
use App\Modules\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Session login for the SPA. The SPA is served through the Vite proxy on the same origin, so the
 * Laravel session cookie and XSRF-TOKEN cookie apply unchanged.
 */
final class AuthController
{
    public function csrf(): JsonResponse
    {
        return ApiResponse::ok(null);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $key = 'login:'.strtolower($request->string('email')->toString()).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return ApiResponse::error('throttled', 'Too many login attempts. Try again in a minute.', 429);
        }

        if (! Auth::attempt($request->only('email', 'password'))) {
            RateLimiter::hit($key, 60);

            return ApiResponse::error('invalid_credentials', 'Email or password is incorrect.', 422);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();

        return ApiResponse::ok($this->present($request->user()));
    }

    public function me(Request $request): JsonResponse
    {
        return ApiResponse::ok($this->present($request->user()));
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return ApiResponse::ok(null);
    }

    /** @return array<string, mixed>|null */
    private function present(mixed $user): ?array
    {
        if (! $user instanceof User) {
            return null;
        }

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'locale' => $user->locale,
            'role' => $user->role_rbac->value,
            'permissions' => array_map(fn ($p) => $p->value, $user->role_rbac->permissions()),
        ];
    }
}
