<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** p7.lessons: candidate lessons with evidence and confidence, decided by the owner. Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lesson_candidates', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->string('title', 200);
            $t->text('body');
            $t->string('kind', 12);
            $t->string('origin', 16);
            $t->jsonb('evidence');
            $t->decimal('confidence', 3, 2);
            $t->string('status', 12)->default('candidate');
            $t->string('dedupe_key', 64);
            $t->foreignUuid('run_id')->nullable()->constrained('workflow_runs');
            $t->foreignUuid('decided_by')->nullable()->constrained('users');
            $t->timestampTz('decided_at', 6)->nullable();
            $t->text('decision_note')->nullable();
            $t->foreignUuid('lesson_id')->nullable()->constrained('lessons');
            $t->timestampsTz(6);
            $t->unique(['client_id', 'dedupe_key']);
            $t->index(['client_id', 'status']);
        });
        DB::statement("alter table lesson_candidates add constraint lesson_candidates_kind check (kind in ('do', 'avoid', 'observation'))");
        DB::statement("alter table lesson_candidates add constraint lesson_candidates_origin check (origin in ('rejections', 'model'))");
        DB::statement('alter table lesson_candidates add constraint lesson_candidates_confidence check (confidence between 0 and 1)');
        DB::statement("alter table lesson_candidates add constraint lesson_candidates_evidence check (jsonb_typeof(evidence) = 'array' and jsonb_array_length(evidence) >= 1)");
        DB::statement("alter table lesson_candidates add constraint lesson_candidates_decision check ((status = 'candidate' and decided_at is null and decided_by is null and lesson_id is null) or (status = 'accepted' and decided_at is not null and decided_by is not null and lesson_id is not null) or (status = 'rejected' and decided_at is not null and decided_by is not null and lesson_id is null))");
        RowLevelSecurity::enable('lesson_candidates');
        DB::statement('revoke delete, truncate on lesson_candidates from orbit_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('lesson_candidates');
    }
};
