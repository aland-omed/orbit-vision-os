<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** p8.security M3: an ad change being sent has its own status (`applying`) set under the row lock, so two workers cannot both send it. Additive. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table ad_changes drop constraint ad_changes_status');
        DB::statement("alter table ad_changes add constraint ad_changes_status check (status in ('proposed', 'approved', 'applying', 'applied', 'test_recorded', 'rejected', 'failed', 'cancelled'))");
    }

    public function down(): void
    {
        DB::statement('alter table ad_changes drop constraint ad_changes_status');
        DB::statement("alter table ad_changes add constraint ad_changes_status check (status in ('proposed', 'approved', 'applied', 'test_recorded', 'rejected', 'failed', 'cancelled'))");
    }
};
