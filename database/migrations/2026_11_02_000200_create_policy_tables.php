<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('system_flags', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->jsonb('value');
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });

        // client_id null means `*` (the Director's all-clients read token).
        Schema::create('capability_tokens', function (Blueprint $table): void {
            $table->uuid('jti')->primary();
            $table->uuid('run_id')->nullable()->index();
            $table->uuid('step_id')->nullable()->index();
            $table->foreignUuid('client_id')->nullable()->constrained('clients')->cascadeOnDelete();
            $table->string('role_key', 64);
            $table->jsonb('scopes');
            $table->decimal('image_budget_usd', 10, 4)->default(0);
            $table->timestampTz('expires_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['client_id', 'expires_at']);
        });
        RowLevelSecurity::enable('capability_tokens');
    }

    public function down(): void
    {
        Schema::dropIfExists('capability_tokens');
        Schema::dropIfExists('system_flags');
    }
};
