<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Modules\Accounting\Support\TenantDB as DB;

return new class extends Migration {
    public function up(): void
    {
        DB::getSchemaBuilder()->table('accounting_retentions', function (Blueprint $table) {
            $table->char('active_key', 64)->nullable();
            $table->uuid('journal_entry_id')->nullable();
            $table->uuid('reversal_entry_id')->nullable();
            $table->uuid('forecast_id')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->json('snapshot')->nullable();
            $table->unique(['organization_id', 'company_id', 'active_key'], 'uq_acc_retention_active');
            $table->unique(['organization_id', 'company_id', 'journal_entry_id'], 'uq_acc_retention_entry');
            foreach (['journal_entry_id' => 'accounting_journal_entries', 'reversal_entry_id' => 'accounting_journal_entries',
                'forecast_id' => 'accounting_retentions'] as $field => $parent) {
                $table->foreign(['organization_id', 'company_id', $field], 'fk_acc_retention_' . $field)
                    ->references(['organization_id', 'company_id', 'id'])->on($parent)->restrictOnDelete();
            }
        });
    }

    public function down(): void
    {
        if (DB::table('accounting_retentions')->whereNotNull('snapshot')->exists()) {
            throw new RuntimeException('Conserva la evidencia y los vínculos de las retenciones registradas.');
        }
        DB::getSchemaBuilder()->table('accounting_retentions', function (Blueprint $table) {
            foreach (['journal_entry_id', 'reversal_entry_id', 'forecast_id'] as $field) {
                $table->dropForeign('fk_acc_retention_' . $field);
            }
            $table->dropUnique('uq_acc_retention_active');
            $table->dropUnique('uq_acc_retention_entry');
            $table->dropColumn(['active_key', 'journal_entry_id', 'reversal_entry_id', 'forecast_id', 'version', 'snapshot']);
        });
    }
};
