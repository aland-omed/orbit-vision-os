<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** p7.cost_opt: weekly reconciliation of the ledger estimate against provider usage reports. Agency level. Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cost_reconciliations', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->string('provider', 16);
            $t->timestampTz('period_start', 6);
            $t->timestampTz('period_end', 6);
            $t->decimal('usd_estimate', 12, 6);
            $t->decimal('usd_reported', 12, 6)->nullable();
            $t->decimal('drift_usd', 12, 6)->nullable();
            $t->decimal('drift_ratio', 8, 4)->nullable();
            $t->string('status', 16);
            $t->jsonb('detail');
            $t->string('idempotency_key', 120)->unique();
            $t->timestampTz('created_at', 6);
            $t->index(['provider', 'period_start']);
        });
        DB::statement("alter table cost_reconciliations add constraint cost_reconciliations_status check (status in ('reconciled', 'drift', 'not_configured', 'failed'))");
        DB::statement("alter table cost_reconciliations add constraint cost_reconciliations_reported check ((status in ('reconciled', 'drift')) = (usd_reported is not null))");
        DB::statement('revoke update, delete, truncate on cost_reconciliations from orbit_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('cost_reconciliations');
    }
};
