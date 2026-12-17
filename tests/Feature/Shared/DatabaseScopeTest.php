<?php

declare(strict_types=1);

use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Domain\DataScope;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function dbScope(): string
{
    $row = DB::selectOne("select coalesce(current_setting('app.scope', true), '') as s, coalesce(current_setting('app.client_id', true), '') as c");

    return $row->s.'|'.$row->c;
}

beforeEach(function (): void {
    $this->scope = app(DatabaseScope::class);
    $this->a = ClientId::fromString((string) makeClient('Client A')->id);
});

it('restores the outer scope after nested scopes', function (): void {
    $this->scope->runAsOwner(function (): void {
        $this->scope->runAsClient($this->a, fn () => expect(dbScope())->toBe("client|{$this->a}"));
        expect(dbScope())->toBe('owner|')->and($this->scope->scope())->toBe(DataScope::Owner);
    });
    expect(dbScope())->toBe('|');
});

it('restores the scope when the callback throws', function (): void {
    expect(fn () => $this->scope->runAsClient($this->a, fn () => throw new RuntimeException('boom')))->toThrow(RuntimeException::class, 'boom');
    expect(dbScope())->toBe('|')->and($this->scope->scope())->toBe(DataScope::None);
});

it('keeps PHP and Postgres in step when a savepoint inside the scope rolls back', function (): void {
    $this->scope->runAsClient($this->a, function (): void {
        try {
            DB::transaction(function (): void {
                $this->scope->runAsOwner(fn () => null);
                DB::statement('select 1/0');
            });
        } catch (QueryException) {
        }
        expect(dbScope())->toBe("client|{$this->a}")->and($this->scope->scope())->toBe(DataScope::Client);
    });
});

it('keeps PHP and Postgres in step when a transaction opened before the scope rolls back', function (): void {
    DB::beginTransaction();
    $this->scope->runAsOwner(fn () => null);
    DB::rollBack();

    expect(dbScope())->toBe('|')->and($this->scope->scope())->toBe(DataScope::None);
});

it('reports the original error, not an aborted-transaction error, when a query fails', function (): void {
    expect(fn () => $this->scope->runAsClient($this->a, fn () => DB::select("select 'abc'::uuid")))
        ->toThrow(QueryException::class, 'invalid input syntax for type uuid');
});

it('refuses a callback that leaves a transaction open', function (): void {
    expect(fn () => $this->scope->runAsOwner(fn () => DB::beginTransaction()))->toThrow(LogicException::class);
    DB::rollBack();
});

it('keeps the request scope across a sync queued job', function (): void {
    $this->scope->runAsOwner(function (): void {
        dispatch(fn () => null)->onConnection('sync');
        expect(dbScope())->toBe('owner|')->and($this->scope->scope())->toBe(DataScope::Owner);
    });
});

it('does not keep a scope it failed to enter (review regression)', function (): void {
    $this->scope->runAsClient($this->a, function (): void {
        try {
            DB::transaction(function (): void {
                try {
                    DB::select("select 'x'::uuid");
                } catch (QueryException) {
                }
                // The transaction is aborted, so entering owner scope fails with 25P02.
                $this->scope->runAsOwner(fn () => 1);
            });
        } catch (Throwable) {
        }

        expect($this->scope->scope())->toBe(DataScope::Client)
            ->and(dbScope())->toBe("client|{$this->a}");
    });
});

it('refuses a callback that rolls back a transaction opened outside it, then re-syncs', function (): void {
    DB::beginTransaction();
    expect(fn () => $this->scope->runAsOwner(fn () => DB::rollBack()))->toThrow(LogicException::class);
    expect(dbScope())->toBe('|')->and($this->scope->scope())->toBe(DataScope::None);
});
