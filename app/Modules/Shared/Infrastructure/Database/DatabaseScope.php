<?php

declare(strict_types=1);

namespace App\Modules\Shared\Infrastructure\Database;

use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Domain\DataScope;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Sets the Postgres session settings `app.scope` and `app.client_id` that the row-level
 * security policies read, and keeps the same state for the Eloquent client scope. A third
 * setting, `app.user_id`, names the signed-in user for the per-user tables (the Director's
 * sessions and turns, ADR 0013); it is independent of the client scope and kept across nested
 * scopes until `runAsUser` changes it.
 *
 * The PHP state is the source of truth. Postgres reverts `set_config` when a transaction or
 * savepoint rolls back, so the provider calls `reapply()` after every rollback. Every entry point
 * restores the previous scope in `finally`, and a callback may not leave a transaction open or
 * close one it did not open, so scope and transaction boundaries always nest.
 */
final class DatabaseScope
{
    private DataScope $scope = DataScope::None;

    private ?ClientId $clientId = null;

    private ?string $userId = null;

    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runAsClient(ClientId $clientId, Closure $callback): mixed
    {
        return $this->run(DataScope::Client, $clientId, $this->userId, $callback);
    }

    /**
     * Runs the callback with `app.user_id` set to this user, keeping the current client scope.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runAsUser(string $userId, Closure $callback): mixed
    {
        if (! Str::isUuid($userId)) {
            throw new InvalidArgumentException('A user id must be a UUID.');
        }

        return $this->run($this->scope, $this->clientId, strtolower($userId), $callback);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runAsOwner(Closure $callback): mixed
    {
        return $this->run(DataScope::Owner, null, $this->userId, $callback);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runAsAllClientsRead(Closure $callback): mixed
    {
        return $this->run(DataScope::AllClientsRead, null, $this->userId, $callback);
    }

    public function scope(): DataScope
    {
        return $this->scope;
    }

    public function clientId(): ?ClientId
    {
        return $this->clientId;
    }

    public function userId(): ?string
    {
        return $this->userId;
    }

    /** Clears both settings. Called at the start of each request and around queued jobs. */
    public function reset(): void
    {
        $this->apply(DataScope::None, null, null);
    }

    /** Re-sends the current PHP state to Postgres; called after a transaction or savepoint rollback. */
    public function reapply(): void
    {
        $this->apply($this->scope, $this->clientId, $this->userId);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function run(DataScope $scope, ?ClientId $clientId, ?string $userId, Closure $callback): mixed
    {
        $previousScope = $this->scope;
        $previousClient = $this->clientId;
        $previousUser = $this->userId;
        $level = $this->db->transactionLevel();
        try {
            $this->apply($scope, $clientId, $userId);
        } catch (Throwable $e) {
            // Entering failed (for example inside an aborted transaction): the PHP state must not
            // keep the new scope, or a later rollback would re-apply it.
            $this->scope = $previousScope;
            $this->clientId = $previousClient;
            $this->userId = $previousUser;
            throw $e;
        }

        $failure = null;
        try {
            $result = $callback();
        } catch (Throwable $e) {
            $failure = $e;
        }

        $this->restore($previousScope, $previousClient, $previousUser);

        if ($failure !== null) {
            throw $failure;
        }
        if ($this->db->transactionLevel() !== $level) {
            throw new LogicException('A database scope callback must close every transaction it opens and no other.');
        }

        return $result;
    }

    private function restore(DataScope $scope, ?ClientId $clientId, ?string $userId): void
    {
        try {
            $this->apply($scope, $clientId, $userId);
        } catch (QueryException $e) {
            // In an aborted transaction (25P02) no statement runs until rollback; the PHP state is
            // already restored and the rollback listener re-applies it. Anything else is real.
            if (($e->errorInfo[0] ?? null) !== '25P02') {
                throw $e;
            }
        }
    }

    private function apply(DataScope $scope, ?ClientId $clientId, ?string $userId): void
    {
        $this->scope = $scope;
        $this->clientId = $clientId;
        $this->userId = $userId;
        $this->db->select(
            "select set_config('app.scope', ?, false), set_config('app.client_id', ?, false), set_config('app.user_id', ?, false)",
            [$scope->value, $clientId->value ?? '', $userId ?? ''],
            false,
        );
    }
}
