<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** p6.metrics. Additive: captured insights, baselines and anomaly flags. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('publication_metrics', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('publication_id')->constrained('publications');
            $t->string('window', 12);
            $t->timestampTz('captured_at', 6);
            $t->jsonb('metrics');
            $t->string('source', 20);
            $t->timestampsTz(6);
            $t->unique(['publication_id', 'window']);
            $t->index(['client_id', 'captured_at']);
        });
        DB::statement("alter table publication_metrics add constraint publication_metrics_window check (\"window\" in ('d1', 'd3', 'd7', 'd28', 'story_24h'))");
        DB::statement("alter table publication_metrics add constraint publication_metrics_source check (source in ('live', 'recorded_fixture'))");
        DB::statement("alter table publication_metrics add constraint publication_metrics_object check (jsonb_typeof(metrics) = 'object')");
        RowLevelSecurity::enable('publication_metrics');
        DB::statement('revoke delete, truncate on publication_metrics from orbit_app');

        Schema::create('metric_baselines', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->string('platform', 24);
            $t->string('format', 16);
            $t->string('metric', 40);
            $t->string('window', 12);
            $t->unsignedInteger('sample_size');
            $t->string('source', 20);
            $t->decimal('mean', 18, 6);
            $t->decimal('stddev', 18, 6);
            $t->timestampTz('computed_at', 6);
            $t->timestampsTz(6);
            $t->unique(['client_id', 'platform', 'format', 'metric', 'window', 'source']);
        });
        RowLevelSecurity::enable('metric_baselines');
        DB::statement('revoke delete, truncate on metric_baselines from orbit_app');

        Schema::create('metric_anomalies', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('publication_id')->constrained('publications');
            $t->string('metric', 40);
            $t->string('window', 12);
            $t->decimal('value', 18, 6);
            $t->decimal('baseline_mean', 18, 6);
            $t->decimal('baseline_stddev', 18, 6);
            $t->decimal('z_score', 10, 4);
            $t->string('direction', 8);
            $t->unsignedInteger('sample_size');
            $t->string('source', 20);
            $t->timestampTz('flagged_at', 6);
            $t->unique(['publication_id', 'metric', 'window']);
        });
        DB::statement("alter table metric_anomalies add constraint metric_anomalies_direction check (direction in ('above', 'below'))");
        RowLevelSecurity::enable('metric_anomalies');
        DB::statement('revoke delete, truncate on metric_anomalies from orbit_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('metric_anomalies');
        Schema::dropIfExists('metric_baselines');
        Schema::dropIfExists('publication_metrics');
    }
};
