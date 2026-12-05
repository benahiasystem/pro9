<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::connection('tenant')->table('accounting_obligations', function (Blueprint $table) {
            $table->unsignedInteger('version')->default(1);
            $table->uuid('account_id')->nullable();
            $table->uuid('journal_entry_id')->nullable();
            $table->text('reconciliation_reason')->nullable();
            $table->timestamp('reconciled_at')->nullable();
            $table->unsignedInteger('reconciled_by')->nullable();
            $table->foreign(['organization_id', 'company_id', 'account_id'], 'accounting_obligation_account_fk')
                ->references(['organization_id', 'company_id', 'id'])->on('accounting_accounts')->restrictOnDelete();
            $table->foreign(['organization_id', 'company_id', 'journal_entry_id'], 'accounting_obligation_entry_fk')
                ->references(['organization_id', 'company_id', 'id'])->on('accounting_journal_entries')->restrictOnDelete();
            $table->index(['company_id', 'status', 'due_date'], 'accounting_obligation_status_date_idx');
            $table->index(['company_id', 'journal_entry_id', 'status'], 'accounting_obligation_entry_status_idx');
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->table('accounting_obligations', function (Blueprint $table) {
            $table->dropForeign('accounting_obligation_account_fk');
            $table->dropForeign('accounting_obligation_entry_fk');
            $table->dropIndex('accounting_obligation_status_date_idx');
            $table->dropIndex('accounting_obligation_entry_status_idx');
            $table->dropColumn(['version', 'account_id', 'journal_entry_id', 'reconciliation_reason', 'reconciled_at', 'reconciled_by']);
        });
    }
};
