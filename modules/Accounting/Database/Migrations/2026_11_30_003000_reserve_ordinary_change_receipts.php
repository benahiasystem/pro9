<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Modules\Accounting\Support\TenantDB as DB;

return new class extends Migration {
    public function up(): void
    {
        DB::getSchemaBuilder()->table('accounting_settlements', function (Blueprint $table) {
            $table->unsignedInteger('ordinary_change_payment_id')->nullable();
            $table->unique(['company_id', 'ordinary_change_payment_id'], 'uq_acc_ordinary_change');
        });
    }

    public function down(): void
    {
        if (DB::table('accounting_settlements')->whereNotNull('ordinary_change_payment_id')->exists()) {
            throw new RuntimeException('Conserva las identidades de cobros con vuelto ya registrados.');
        }
        DB::getSchemaBuilder()->table('accounting_settlements', function (Blueprint $table) {
            $table->dropUnique('uq_acc_ordinary_change');
            $table->dropColumn('ordinary_change_payment_id');
        });
    }
};
