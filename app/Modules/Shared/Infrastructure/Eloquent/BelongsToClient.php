<?php

declare(strict_types=1);

namespace App\Modules\Shared\Infrastructure\Eloquent;

use App\Modules\Shared\Domain\DataScope;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Database\Eloquent\Builder;

/**
 * Global scope for client-scoped models. The application-level twin of the RLS policy:
 * under a client scope, queries are constrained to that client. RLS remains the enforcement
 * point; this scope keeps queries honest and indexes used.
 */
trait BelongsToClient
{
    public static function bootBelongsToClient(): void
    {
        static::addGlobalScope('client', function (Builder $builder): void {
            $scope = app(DatabaseScope::class);
            if ($scope->scope() !== DataScope::Client) {
                return;
            }
            $column = $builder->getModel()->qualifyColumn(static::clientColumn());
            $builder->where(function (Builder $q) use ($column, $scope): void {
                $q->where($column, $scope->clientId()?->value);
                if (static::sharesAgencyRows()) {
                    $q->orWhereNull($column);
                }
            });
        });
    }

    public static function clientColumn(): string
    {
        return 'client_id';
    }

    /**
     * Whether a client scope also sees agency-wide rows (null client). Must match the table's
     * `RowLevelSecurity::enable(..., sharesAgencyRows: ...)`. False for runs, events, costs, tokens.
     */
    public static function sharesAgencyRows(): bool
    {
        return false;
    }
}
