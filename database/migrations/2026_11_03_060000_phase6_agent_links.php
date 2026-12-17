<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * p6.gaps. Additive: a publication or an ad change proposed by an agent step records the run and
 * step that proposed it, so the queue can say who asked. Both columns stay null for owner writes.
 * The tables already hold `client_id` with their global scope and row-level security.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['publications', 'ad_changes'] as $table) {
            Schema::table($table, function (Blueprint $t): void {
                $t->uuid('run_id')->nullable();
                $t->uuid('step_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['publications', 'ad_changes'] as $table) {
            Schema::table($table, function (Blueprint $t): void {
                $t->dropColumn(['run_id', 'step_id']);
            });
        }
    }
};
