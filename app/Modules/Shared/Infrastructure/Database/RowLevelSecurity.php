<?php

declare(strict_types=1);

namespace App\Modules\Shared\Infrastructure\Database;

use Illuminate\Support\Facades\DB;

/**
 * Migration helper that enables forced row-level security on a client-scoped table.
 *
 * Read policy: owner and all-clients-read scopes see every row; client scope sees only its own
 * client's rows. Agency-wide rows (null client) are visible to a client scope only on tables that
 * opt in with `sharesAgencyRows` (shared lessons, templates, policies), never on runs, events,
 * costs or tokens.
 * Write policy: owner scope writes any row; client scope writes only its own client's rows.
 * With no scope set nothing is visible.
 */
final class RowLevelSecurity
{
    /**
     * The standard policies, then the read policy widened by one SQL clause for the person a row belongs to
     * (for example `assignee_user_id = nullif(current_setting('app.user_id', true), '')::uuid`). Writes stay
     * owner or client scoped: the person's own writes go through checked actions.
     */
    public static function enableWithOwnRows(string $table, string $ownClause): void
    {
        self::enable($table);
        $scope = "coalesce(current_setting('app.scope', true), '')";
        $client = "client_id = nullif(current_setting('app.client_id', true), '')::uuid";
        DB::statement("drop policy {$table}_read on {$table}");
        DB::statement("create policy {$table}_read on {$table} for select using ({$scope} in ('owner', 'all') or ({$scope} = 'client' and {$client}) or ({$ownClause}))");
    }

    public static function enable(string $table, string $column = 'client_id', bool $sharesAgencyRows = false): void
    {
        $own = "{$column} = nullif(current_setting('app.client_id', true), '')::uuid";
        $scope = "coalesce(current_setting('app.scope', true), '')";

        $read = "{$scope} in ('owner', 'all') or ({$scope} = 'client' and ({$own}"
            .($sharesAgencyRows ? " or {$column} is null" : '').'))';
        $write = "{$scope} = 'owner' or ({$scope} = 'client' and {$own})";

        DB::statement("alter table {$table} enable row level security");
        DB::statement("alter table {$table} force row level security");
        DB::statement("create policy {$table}_read on {$table} for select using ({$read})");
        DB::statement("create policy {$table}_insert on {$table} for insert with check ({$write})");
        DB::statement("create policy {$table}_update on {$table} for update using ({$write}) with check ({$write})");
        DB::statement("create policy {$table}_delete on {$table} for delete using ({$write})");
    }
}
