<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Modules\Accounting\Support\TenantDB as DB;

return new class extends Migration {
    public function up(): void
    {
        DB::getSchemaBuilder()->table('accounting_settlements', function (Blueprint $table) {
            $table->unsignedInteger('igtf_parent_id')->nullable();
            $table->unsignedInteger('igtf_derived_id')->nullable();
            $table->unique(['company_id', 'igtf_parent_id'], 'uq_acc_igtf_receipt');
            $table->unique(['company_id', 'igtf_derived_id'], 'uq_acc_igtf_application');
        });
    }

    public function down(): void
    {
        if (DB::table('accounting_settlements')->whereNotNull('igtf_parent_id')->exists()) {
            throw new RuntimeException('Conserva los vínculos registrados de los cobros de IGTF.');
        }
        DB::getSchemaBuilder()->table('accounting_settlements', function (Blueprint $table) {
            $table->dropUnique('uq_acc_igtf_receipt');
            $table->dropUnique('uq_acc_igtf_application');
            $table->dropColumn(['igtf_parent_id', 'igtf_derived_id']);
        });
    }
};
