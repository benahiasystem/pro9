<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Modules\Accounting\Support\TenantDB as DB;

return new class extends Migration {
    public function up(): void
    {
        DB::getSchemaBuilder()->table('accounting_settlements', function (Blueprint $table) {
            $table->unsignedInteger('native_refund_id')->nullable();
            $table->unique(['company_id', 'native_refund_id'], 'uq_acc_native_refund');
        });
    }

    public function down(): void
    {
        if (DB::table('accounting_settlements')->whereNotNull('native_refund_id')->exists()) {
            throw new RuntimeException('Conserva las identidades de devoluciones ya registradas.');
        }
        DB::getSchemaBuilder()->table('accounting_settlements', function (Blueprint $table) {
            $table->dropUnique('uq_acc_native_refund');
            $table->dropColumn('native_refund_id');
        });
    }
};
