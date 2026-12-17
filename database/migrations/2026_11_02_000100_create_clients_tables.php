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
        Schema::create('clients', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('sector')->nullable();
            $table->string('city')->nullable();
            $table->jsonb('languages')->default('["ckb"]');
            $table->string('status', 32)->default('active');
            $table->string('timezone', 64)->default('Asia/Baghdad');
            $table->timestampsTz();
        });
        RowLevelSecurity::enable('clients', column: 'id');

        Schema::create('client_members', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('client_id')->constrained('clients')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->boolean('can_approve')->default(false);
            $table->timestampsTz();
            $table->unique(['client_id', 'user_id']);
            $table->index('user_id');
        });
        RowLevelSecurity::enable('client_members');
    }

    public function down(): void
    {
        Schema::dropIfExists('client_members');
        Schema::dropIfExists('clients');
    }
};
