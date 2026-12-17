<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * p3.image_tool: one `generated_images` row per Images API call (docs/PRINCIPLES.md section 9: model, prompt
 * reference, reference assets, size, quality, cost, moderation), plus a `client_assets` row per output
 * (`kind: generated_image`). Additive. A generated asset has no human creator, so `client_assets.created_by`
 * becomes nullable (a relaxation; every existing row keeps its value and uploads still always set it).
 * Rows are append-only for the application role.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table client_assets alter column created_by drop not null');
        DB::statement("alter table client_assets add constraint client_assets_creator check (created_by is not null or kind = 'generated_image')");

        Schema::create('generated_images', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('run_id')->constrained('workflow_runs');
            $t->foreignUuid('step_id')->constrained('run_steps');
            $t->string('operation', 16);
            $t->string('model', 64);
            $t->string('size', 16);
            $t->string('quality', 16);
            $t->string('background', 16);
            $t->char('prompt_sha256', 64);
            $t->string('prompt_text', 4000);
            $t->string('prompt_ref', 200)->nullable();
            $t->jsonb('reference_asset_ids');
            $t->uuid('mask_asset_id')->nullable();
            $t->jsonb('asset_ids');
            $t->unsignedSmallInteger('images');
            $t->unsignedInteger('input_tokens');
            $t->unsignedInteger('output_tokens');
            $t->decimal('usd_estimate', 12, 6);
            $t->jsonb('moderation');
            $t->string('idempotency_key', 255)->unique();
            $t->char('request_hash', 64);
            $t->timestampTz('created_at', 6);
            $t->index(['client_id', 'created_at']);
            $t->index('step_id');
        });
        DB::statement("alter table generated_images add constraint generated_images_operation check (operation in ('image.generate','image.edit'))");
        DB::statement('alter table generated_images add constraint generated_images_count check (images between 1 and 3)');
        RowLevelSecurity::enable('generated_images');
        DB::statement('revoke update, delete, truncate on generated_images from orbit_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('generated_images');
        DB::statement('alter table client_assets drop constraint client_assets_creator');
    }
};
