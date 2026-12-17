<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * p8.security L2: provenance tables are INSERT and SELECT only under a client scope. The update and delete policies
 * of each now admit the owner scope alone (a client-scoped session, the one agent tools and tokens run under,
 * can no longer rewrite or remove a row), on top of the privilege revokes some of these tables already have.
 */
return new class extends Migration
{
    private const TABLES = ['research_sources', 'generated_images', 'events', 'eval_results', 'originality_checks', 'cost_ledger', 'qa_reviews'];

    public function up(): void
    {
        $owner = "coalesce(current_setting('app.scope', true), '') = 'owner'";
        foreach (self::TABLES as $t) {
            DB::statement("drop policy if exists {$t}_update on {$t}");
            DB::statement("drop policy if exists {$t}_delete on {$t}");
            DB::statement("create policy {$t}_update on {$t} for update using ({$owner}) with check ({$owner})");
            DB::statement("create policy {$t}_delete on {$t} for delete using ({$owner})");
        }
    }

    public function down(): void
    {
        $own = "client_id = nullif(current_setting('app.client_id', true), '')::uuid";
        $scope = "coalesce(current_setting('app.scope', true), '')";
        $write = "{$scope} = 'owner' or ({$scope} = 'client' and {$own})";
        foreach (self::TABLES as $t) {
            DB::statement("drop policy if exists {$t}_update on {$t}");
            DB::statement("drop policy if exists {$t}_delete on {$t}");
            DB::statement("create policy {$t}_update on {$t} for update using ({$write}) with check ({$write})");
            DB::statement("create policy {$t}_delete on {$t} for delete using ({$write})");
        }
    }
};
