<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Modules\Accounting\Support\PostgresIntegrity;

return new class extends Migration {
    public function up(): void
    {
        Schema::connection('tenant')->create('accounting_reconciliation_task_reviews', function (Blueprint $t) {
            $t->uuid('id')->primary(); $t->uuid('organization_id'); $t->uuid('company_id');
            $t->unique(['organization_id', 'company_id', 'id'], 'uq_recon_review_owner');
            $t->uuid('task_id'); $t->uuid('run_id'); $t->uuid('previous_review_id')->nullable();
            $t->unsignedInteger('version_before'); $t->unsignedInteger('version_after'); $t->unsignedBigInteger('review_after_sequence');
            $t->string('action', 24); $t->string('classification', 32); $t->text('reason');
            $t->unsignedInteger('reviewed_by'); $t->string('reviewed_by_name');
            $t->uuid('confirmation_run_id')->nullable(); $t->json('request_payload'); $t->json('evidence');
            $t->string('previous_hash', 64)->nullable(); $t->string('integrity_hash', 64); $t->timestamps();
            $t->unique(['company_id', 'task_id', 'version_after'], 'uq_recon_review_version');
            $t->foreign(['organization_id', 'company_id', 'task_id'], 'fk_recon_review_task')->references(['organization_id', 'company_id', 'id'])->on('accounting_reconciliation_tasks')->onDelete('restrict');
            foreach (['run_id', 'confirmation_run_id'] as $column) { $t->foreign(['organization_id', 'company_id', $column], 'fk_recon_review_' . $column)->references(['organization_id', 'company_id', 'id'])->on('accounting_reconciliation_runs')->onDelete('restrict'); }
            $t->foreign(['organization_id', 'company_id', 'previous_review_id'], 'fk_recon_review_previous')->references(['organization_id', 'company_id', 'id'])->on('accounting_reconciliation_task_reviews')->onDelete('restrict');
            $t->foreign('reviewed_by')->references('id')->on('users')->onDelete('restrict');
        });
        foreach (['UPDATE', 'DELETE'] as $event) { PostgresIntegrity::reject('accounting_reconciliation_task_reviews', 'accounting_recon_review_' . strtolower($event), $event, 'Decision de conciliacion inmutable'); }
    }

    public function down(): void
    {
        if (DB::connection('tenant')->table('accounting_reconciliation_task_reviews')->exists()) { throw new RuntimeException('La reversión no elimina decisiones de conciliación conservadas.'); }
        foreach (['update', 'delete'] as $event) { PostgresIntegrity::drop('accounting_reconciliation_task_reviews', "accounting_recon_review_$event"); }
        Schema::connection('tenant')->dropIfExists('accounting_reconciliation_task_reviews');
    }
};
