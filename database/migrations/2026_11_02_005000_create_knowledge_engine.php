<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** p2.knowledge: documents with extraction state, glossaries, lessons, embeddings (pgvector, HNSW). Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create extension if not exists vector');

        // Extracted text is stored as an asset next to image assets; `kind` keeps the two apart.
        Schema::table('client_assets', function (Blueprint $t): void {
            $t->string('kind', 24)->default('image');
        });

        Schema::create('client_documents', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->string('title', 200);
            $t->string('original_name', 255);
            $t->string('kind', 12);
            $t->string('mime', 100);
            $t->string('locale', 8);
            $t->string('storage_key', 255)->unique();
            $t->char('sha256', 64);
            $t->unsignedBigInteger('byte_length');
            $t->string('status', 32)->default('uploaded');
            $t->string('extractor', 120)->nullable();
            $t->string('status_note', 500)->nullable();
            $t->uuid('text_asset_id')->nullable();
            $t->unsignedInteger('proposed_fact_count')->default(0);
            $t->unsignedInteger('extraction_attempts')->default(0);
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampTz('created_at', 6);
            $t->timestampTz('updated_at', 6);
            $t->unique(['client_id', 'id']);
            $t->index(['client_id', 'created_at']);
            $t->foreign(['client_id', 'text_asset_id'])->references(['client_id', 'id'])->on('client_assets');
        });
        DB::statement("alter table client_documents add constraint client_documents_status check (status in ('uploaded','extracting','extracted','extractor_unavailable','needs_manual_text','failed'))");
        DB::statement("alter table client_documents add constraint client_documents_kind check (kind in ('pdf','image'))");
        DB::statement('alter table client_documents add constraint client_documents_text check ((status = \'extracted\') = (text_asset_id is not null))');

        Schema::create('glossaries', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->string('term', 160);
            $t->string('locale', 8);
            $t->string('rule', 12);
            $t->string('preferred', 300)->nullable();
            $t->string('note', 1000)->nullable();
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampTz('archived_at', 6)->nullable();
            $t->timestampTz('created_at', 6);
            $t->timestampTz('updated_at', 6);
            $t->index(['client_id', 'archived_at']);
        });
        DB::statement("alter table glossaries add constraint glossaries_rule check (rule in ('use','avoid','translate'))");
        DB::statement('create unique index glossaries_active_term on glossaries (client_id, locale, lower(term)) where archived_at is null');

        Schema::create('lessons', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->string('title', 200);
            $t->text('body');
            $t->string('kind', 12);
            $t->string('source_ref', 2000)->nullable();
            $t->string('status', 24)->default('suspected');
            $t->foreignUuid('created_by')->constrained('users');
            $t->foreignUuid('approved_by')->nullable()->constrained('users');
            $t->timestampTz('approved_at', 6)->nullable();
            $t->timestampTz('archived_at', 6)->nullable();
            $t->timestampTz('created_at', 6);
            $t->timestampTz('updated_at', 6);
            $t->index(['client_id', 'status', 'archived_at']);
        });
        DB::statement("alter table lessons add constraint lessons_kind check (kind in ('do','avoid','observation'))");
        DB::statement("alter table lessons add constraint lessons_decision check ((status = 'suspected' and approved_at is null and approved_by is null) or (status = 'approved' and approved_at is not null and approved_by is not null))");

        Schema::create('embeddings', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->string('source_type', 24);
            $t->uuid('source_id');
            $t->string('model', 80);
            $t->char('content_sha256', 64);
            $t->timestampTz('created_at', 6);
            $t->unique(['source_type', 'source_id', 'model', 'content_sha256']);
            $t->index(['client_id', 'source_type', 'source_id']);
        });
        DB::statement('alter table embeddings add column embedding vector(1536) not null');
        DB::statement("alter table embeddings add constraint embeddings_source check (source_type in ('fact'))");
        DB::statement('create index embeddings_hnsw on embeddings using hnsw (embedding vector_cosine_ops)');

        foreach (['client_documents', 'glossaries', 'lessons', 'embeddings'] as $table) {
            RowLevelSecurity::enable($table);
            DB::statement("revoke delete, truncate on {$table} from orbit_app");
        }
        DB::statement('revoke update on embeddings from orbit_app');
    }

    public function down(): void
    {
        foreach (['embeddings', 'lessons', 'glossaries', 'client_documents'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('client_assets', fn (Blueprint $t) => $t->dropColumn('kind'));
    }
};
