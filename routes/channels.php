<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\Permission;
use App\Modules\Identity\Infrastructure\User;
use Illuminate\Support\Facades\Broadcast;

// Office and run channels carry every client's activity, so only roles that may view the office
// (owner, producer) can subscribe. Client viewers get their own channels with the portal (p4).
Broadcast::channel('office', fn (User $user): bool => $user->role_rbac->can(Permission::ViewOffice));

Broadcast::channel('run.{runId}', fn (User $user, string $runId): bool => $user->role_rbac->can(Permission::ViewOffice));

// The Director chat (p1.director): one private channel per user, for that user only.
Broadcast::channel('director.{userId}', fn (User $user, string $userId): bool => hash_equals($user->id, strtolower($userId)) && $user->role_rbac->can(Permission::ViewOffice));
