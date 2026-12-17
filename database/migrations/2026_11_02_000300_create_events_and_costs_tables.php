<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Append-only fact log (docs/PROTOCOLS.md section 1). Recording logic arrives in p0.events.
        Schema::create('events', function (Blueprint $table): void {
            $table->bigIncrements('seq');
            $table->uuid('id')->unique();
            $table->string('type', 64);
            $table->timestampTz('occurred_at');
            $table->uuid('run_id')->nullable();
            $table->uuid('step_id')->nullable();
            $table->string('role_key', 64)->nullable();
            $table->foreignUuid('client_id')->nullable()->constrained('clients');
            $table->string('actor', 128);
            $table->string('summary', 200);
            $table->jsonb('payload')->default('{}');
            $table->string('source', 32);
            $table->index(['run_id', 'seq']);
            $table->index(['client_id', 'seq']);
        });
        DB::statement("alter table events add constraint events_source_check check (source in ('laravel', 'agent_sdk_hook', 'agent_sdk_stream', 'codex_sdk', 'render', 'human'))");
        RowLevelSecurity::enable('events');
        // Append-only, enforced twice: no update or delete policy, and the runtime role has
        // only select and insert on the table.
        DB::statement('drop policy events_update on events');
        DB::statement('drop policy events_delete on events');
        DB::statement('revoke update, delete, truncate on events from orbit_app');

        // Recording logic and budgets arrive in p0.cost_ledger.
        Schema::create('cost_ledger', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('provider', 32);
            $table->string('model', 128)->nullable();
            $table->string('operation', 64);
            $table->bigInteger('input_tokens')->default(0);
            $table->bigInteger('output_tokens')->default(0);
            $table->bigInteger('cache_read_tokens')->default(0);
            $table->bigInteger('cache_write_tokens')->default(0);
            $table->integer('images')->default(0);
            $table->decimal('usd_estimate', 12, 6);
            $table->decimal('usd_reconciled', 12, 6)->nullable();
            $table->uuid('run_id')->nullable()->index();
            $table->uuid('step_id')->nullable()->index();
            $table->foreignUuid('client_id')->nullable()->constrained('clients');
            $table->string('idempotency_key')->unique();
            $table->timestampTz('occurred_at');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['client_id', 'occurred_at']);
        });
        RowLevelSecurity::enable('cost_ledger');
    }

    public function down(): void
    {
        Schema::dropIfExists('cost_ledger');
        Schema::dropIfExists('events');
    }
};
