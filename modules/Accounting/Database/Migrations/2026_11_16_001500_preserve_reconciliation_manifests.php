<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Modules\Accounting\Support\PostgresIntegrity;

return new class extends Migration {
    public function up(): void
    {
        $schema = Schema::connection('tenant');
        $owner = function (Blueprint $t, string $short) {
            $t->uuid('id')->primary(); $t->uuid('organization_id'); $t->uuid('company_id');
            $t->unique(['organization_id', 'company_id', 'id'], 'uq_recon_' . $short . '_owner');
            $t->foreign(['organization_id', 'company_id'], 'fk_recon_' . $short . '_company')->references(['organization_id', 'id'])->on('accounting_companies')->onDelete('restrict');
        };
        $schema->create('accounting_reconciliation_runs', function (Blueprint $t) use ($owner) {
            $owner($t, 'run'); $t->string('source_company_id', 100); $t->date('from_date'); $t->date('to_date');
            $t->unsignedBigInteger('sequence'); $t->unique(['company_id', 'sequence'], 'uq_recon_run_sequence');
            $t->dateTime('captured_at'); $t->unsignedInteger('created_by'); $t->string('created_by_name');
            $t->unsignedInteger('record_count'); $t->unsignedInteger('page_count'); $t->unsignedInteger('difference_count');
            $t->json('manifest'); $t->string('manifest_hash', 64); $t->timestamps();
            $t->foreign('created_by')->references('id')->on('users')->onDelete('restrict');
            $t->index(['company_id', 'captured_at'], 'idx_recon_run_date');
        });
        $schema->create('accounting_reconciliation_pages', function (Blueprint $t) use ($owner) {
            $owner($t, 'page'); $t->uuid('run_id'); $t->unsignedInteger('page_number'); $t->unsignedInteger('record_count');
            $t->json('records'); $t->string('content_hash', 64); $t->timestamps();
            $t->unique(['company_id', 'run_id', 'page_number'], 'uq_recon_page');
            $t->foreign(['organization_id', 'company_id', 'run_id'], 'fk_recon_page_run')->references(['organization_id', 'company_id', 'id'])->on('accounting_reconciliation_runs')->onDelete('restrict');
        });
        $schema->create('accounting_reconciliation_tasks', function (Blueprint $t) use ($owner) {
            $owner($t, 'task'); $t->uuid('run_id'); $t->string('source_identity', 120); $t->unsignedInteger('page_number');
            $t->string('evidence_hash', 64); $t->string('title'); $t->string('status', 24)->default('open'); $t->unsignedInteger('version')->default(1);
            $t->text('reason')->nullable(); $t->unsignedInteger('reviewed_by')->nullable(); $t->string('reviewed_by_name')->nullable(); $t->dateTime('reviewed_at')->nullable(); $t->uuid('confirmation_run_id')->nullable(); $t->timestamps();
            $t->unique(['company_id', 'run_id', 'source_identity'], 'uq_recon_task_identity');
            foreach (['run_id', 'confirmation_run_id'] as $column) { $t->foreign(['organization_id', 'company_id', $column], 'fk_recon_task_' . $column)->references(['organization_id', 'company_id', 'id'])->on('accounting_reconciliation_runs')->onDelete('restrict'); }
            $t->foreign('reviewed_by')->references('id')->on('users')->onDelete('restrict');
        });
        foreach (['runs', 'pages'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $event) { PostgresIntegrity::reject("accounting_reconciliation_$table", "accounting_recon_{$table}_" . strtolower($event), $event, 'Manifiesto de conciliación inmutable'); }
        }
        PostgresIntegrity::reject('accounting_reconciliation_tasks', 'accounting_recon_task_upd', 'UPDATE', 'Evidencia de tarea inmutable', implode(' OR ', array_map(static fn ($field) => "OLD.$field IS DISTINCT FROM NEW.$field", [
            'id', 'organization_id', 'company_id', 'run_id', 'source_identity', 'page_number', 'evidence_hash', 'title', 'created_at',
        ])));
        PostgresIntegrity::reject('accounting_reconciliation_tasks', 'accounting_recon_task_del', 'DELETE', 'Tarea de conciliación conservada');
    }

    public function down(): void
    {
        foreach (['runs', 'pages', 'tasks'] as $table) { if (DB::connection('tenant')->table('accounting_reconciliation_' . $table)->exists()) { throw new RuntimeException('La reversión no elimina manifiestos o tareas conservados.'); } }
        foreach (['runs', 'pages'] as $table) { foreach (['update', 'delete'] as $event) { PostgresIntegrity::drop("accounting_reconciliation_$table", "accounting_recon_{$table}_$event"); } }
        foreach (['upd', 'del'] as $event) { PostgresIntegrity::drop('accounting_reconciliation_tasks', "accounting_recon_task_$event"); }
        foreach (['tasks', 'pages', 'runs'] as $table) { Schema::connection('tenant')->dropIfExists('accounting_reconciliation_' . $table); }
    }
};
