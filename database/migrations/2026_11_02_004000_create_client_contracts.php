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
        Schema::create('client_contacts', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->string('name', 200);
            $t->string('role', 120)->nullable();
            $t->string('email', 254)->nullable();
            $t->string('phone', 40)->nullable();
            $t->string('preferred_language', 8)->nullable();
            $t->boolean('is_primary')->default(false);
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampsTz(6);
            $t->index(['client_id', 'name']);
        });
        Schema::create('contracts', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->string('title', 200);
            $t->date('starts_on');
            $t->date('ends_on')->nullable();
            $t->string('period_unit', 16)->default('month');
            $t->unsignedBigInteger('value_minor');
            $t->char('currency', 3);
            $t->string('status', 16)->default('draft');
            $t->text('notes')->nullable();
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampsTz(6);
            $t->unique(['client_id', 'id']);
            $t->index(['client_id', 'status']);
        });
        Schema::create('contract_deliverables', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->uuid('contract_id');
            $t->string('kind', 40);
            $t->unsignedInteger('quantity_per_period');
            $t->timestampsTz(6);
            $t->unique(['contract_id', 'kind']);
            $t->unique(['client_id', 'id']);
            $t->unique(['contract_id', 'id']);
        });
        Schema::create('deliverable_ledger', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->uuid('contract_id');
            $t->uuid('deliverable_id');
            $t->date('period_start');
            $t->date('occurred_on');
            $t->string('entry_type', 16);
            $t->integer('quantity');
            $t->text('reason');
            $t->char('idempotency_key', 64)->unique();
            $t->char('request_hash', 64);
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampTz('created_at', 6);
            $t->index(['contract_id', 'period_start']);
            $t->index(['client_id', 'created_at']);
        });
        DB::statement('alter table client_contacts add constraint client_contacts_language check (preferred_language is null or preferred_language in (\'en\', \'ckb\', \'ar\'))');
        DB::statement('create unique index client_contacts_one_primary on client_contacts (client_id) where is_primary');
        DB::statement("alter table contracts add constraint contracts_period_unit check (period_unit in ('month'))");
        DB::statement("alter table contracts add constraint contracts_status check (status in ('draft', 'active', 'ended', 'cancelled'))");
        DB::statement("alter table contracts add constraint contracts_currency check (currency in ('USD', 'EUR', 'IQD'))");
        DB::statement('alter table contracts add constraint contracts_window check (ends_on is null or ends_on >= starts_on)');
        DB::statement('alter table contract_deliverables add constraint contract_deliverables_contract foreign key (client_id, contract_id) references contracts (client_id, id)');
        DB::statement("alter table contract_deliverables add constraint contract_deliverables_kind check (kind ~ '^[a-z][a-z0-9_]{0,39}$')");
        DB::statement('alter table contract_deliverables add constraint contract_deliverables_quantity check (quantity_per_period between 1 and 10000)');
        DB::statement('alter table deliverable_ledger add constraint deliverable_ledger_contract foreign key (client_id, contract_id) references contracts (client_id, id)');
        DB::statement('alter table deliverable_ledger add constraint deliverable_ledger_deliverable foreign key (contract_id, deliverable_id) references contract_deliverables (contract_id, id)');
        DB::statement("alter table deliverable_ledger add constraint deliverable_ledger_type check (entry_type in ('planned', 'delivered', 'approved', 'carried_over', 'adjusted'))");
        DB::statement("alter table deliverable_ledger add constraint deliverable_ledger_quantity check (quantity <> 0 and (entry_type = 'adjusted' or quantity > 0))");
        DB::statement('alter table deliverable_ledger add constraint deliverable_ledger_reason check (length(btrim(reason)) > 0)');
        foreach (['client_contacts', 'contracts', 'contract_deliverables', 'deliverable_ledger'] as $table) {
            RowLevelSecurity::enable($table);
            DB::statement("revoke delete, truncate on {$table} from orbit_app");
        }
        DB::statement('revoke update on deliverable_ledger from orbit_app');
    }

    public function down(): void
    {
        foreach (['deliverable_ledger', 'contract_deliverables', 'contracts', 'client_contacts'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
