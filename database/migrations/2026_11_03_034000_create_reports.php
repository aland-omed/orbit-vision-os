<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** p6.reports. Additive: monthly reports built from stored data. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reports', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->date('period_start');
            $t->date('period_end');
            $t->string('status', 20)->default('draft');
            $t->jsonb('snapshot');
            $t->jsonb('narrative');
            $t->jsonb('confidence_notes');
            $t->jsonb('data_sources');
            $t->foreignUuid('approval_id')->nullable()->constrained('external_approvals');
            $t->string('pack_path', 300)->nullable();
            $t->char('pack_hash', 64)->nullable();
            $t->timestampTz('generated_at', 6);
            $t->timestampsTz(6);
            $t->unique(['client_id', 'period_start']);
        });
        DB::statement("alter table reports add constraint reports_status check (status in ('draft', 'pending_approval', 'approved', 'rejected'))");
        DB::statement("alter table reports add constraint reports_pack check (pack_path is null or status = 'approved')");
        RowLevelSecurity::enable('reports');
        DB::statement('revoke delete, truncate on reports from orbit_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('reports');
    }
};
