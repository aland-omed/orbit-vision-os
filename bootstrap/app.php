<?php

declare(strict_types=1);

use App\Modules\Identity\Http\ScopeDatabaseForUser;
use App\Modules\Policy\Http\AuthenticateCapabilityToken;
use App\Modules\Policy\Http\AuthenticateServiceToken;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\ResetDatabaseScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(ResetDatabaseScope::class);
        $middleware->alias([
            'capability' => AuthenticateCapabilityToken::class,
            'service' => AuthenticateServiceToken::class,
            'scope.user' => ScopeDatabaseForUser::class,
        ]);
        // The SPA has no server-rendered login page; unauthenticated API calls get JSON 401.
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*', 'internal/*') || $request->expectsJson(),
        );

        // API errors use the {ok, data, error} envelope from docs/API-CONTRACTS.md.
        $api = fn (Request $request): bool => $request->is('api/*', 'internal/*');
        $exceptions->render(fn (AuthenticationException $e, Request $request) => $api($request)
            ? ApiResponse::error('unauthenticated', 'Sign in required.', 401) : null);
        $exceptions->render(fn (AuthorizationException $e, Request $request) => $api($request)
            ? ApiResponse::error('forbidden', 'This action is not allowed for your role.', 403) : null);
        $exceptions->render(fn (AccessDeniedHttpException $e, Request $request) => $api($request)
            ? ApiResponse::error('forbidden', 'This action is not allowed for your role.', 403) : null);
        $exceptions->render(fn (NotFoundHttpException $e, Request $request) => $api($request)
            ? ApiResponse::error('not_found', 'Not found.', 404) : null);
        $exceptions->render(fn (ValidationException $e, Request $request) => $api($request)
            ? new JsonResponse(['ok' => false, 'data' => null, 'error' => ['code' => 'invalid_input', 'message' => $e->getMessage(), 'fields' => $e->errors()]], 422) : null);
        $exceptions->render(fn (HttpExceptionInterface $e, Request $request) => $api($request)
            ? ApiResponse::error(match ($e->getStatusCode()) {
                405 => 'method_not_allowed',
                419 => 'csrf_mismatch',
                429 => 'throttled',
                default => 'http_error',
            }, $e->getStatusCode() === 419 ? 'Session expired. Fetch /api/v1/auth/csrf and retry.' : 'Request not accepted.', $e->getStatusCode()) : null);
        // Last resort: never leak SQL or stack details through the API; the log has them.
        $exceptions->render(fn (Throwable $e, Request $request) => $api($request) && ! $e instanceof HttpExceptionInterface
            ? ApiResponse::error('server_error', 'Something went wrong. The error was logged.', 500) : null);
    })->create();
