<?php

declare(strict_types=1);

namespace App\Providers;

use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        parent::boot();

        // Review M7: Horizon's default lets every request into the `local` environment. It shows job payloads and can
        // retry jobs, so in every environment it needs a signed-in owner (the `auth` middleware in config/horizon.php
        // and this gate; nothing is bypassed for local).
        Horizon::auth(static fn ($request): bool => $request->user() instanceof User && Gate::forUser($request->user())->allows('viewHorizon'));

        // Horizon::routeSmsNotificationsTo('15556667777');
        // Horizon::routeMailNotificationsTo('example@example.com');
        // Horizon::routeSlackNotificationsTo('slack-webhook-url', '#channel');
    }

    /**
     * Register the Horizon gate.
     *
     * This gate determines who can access Horizon in non-local environments.
     */
    protected function gate(): void
    {
        Gate::define('viewHorizon', static fn ($user = null): bool => $user instanceof User && $user->role_rbac === Role::Owner);
    }
}
