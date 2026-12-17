<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every SDK session Laravel learned for a step row, by start (re-review M1): a superseded session's
 * late completion is still recognised and its costs recorded. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('step_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('step_id')->constrained('run_steps')->cascadeOnDelete();
            $table->foreignUuid('run_id')->constrained('workflow_runs')->cascadeOnDelete();
            $table->foreignUuid('client_id')->nullable()->constrained('clients');
            $table->integer('start_count');
            $table->string('session_id', 128);
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->unique(['step_id', 'session_id']);
            $table->index('client_id');
        });
        RowLevelSecurity::enable('step_sessions');
        DB::statement('create trigger step_sessions_inherit_client before insert or update on step_sessions for each row execute function orbit_inherit_step_client()');
    }

    public function down(): void
    {
        Schema::dropIfExists('step_sessions');
    }
};
