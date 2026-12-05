<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Modules\Accounting\Services\NativePurchasePaymentRemoval;
use Modules\Accounting\Support\{PostgresIntegrity, TenantDB as DB};

return new class extends Migration {
    public function up(): void
    {
        $table = NativePurchasePaymentRemoval::TABLE;
        DB::getSchemaBuilder()->create($table, function (Blueprint $table) {
            $table->uuid('event_uuid')->primary();
            $table->date('effective_date')->index();
            $table->char('currency', 3);
            $table->char('event_body_hash', 64);
        });
        foreach (['UPDATE', 'DELETE'] as $event) {
            PostgresIntegrity::reject($table, 'accounting_purchase_payment_removal_' . strtolower($event),
                $event, 'La evidencia de eliminación del pago es inmutable.');
        }
    }

    public function down(): void
    {
        $table = NativePurchasePaymentRemoval::TABLE;
        if (DB::table($table)->exists()) {
            throw new RuntimeException('La evidencia de eliminación de pagos debe conservarse.');
        }
        foreach (['UPDATE', 'DELETE'] as $event) {
            PostgresIntegrity::drop($table, 'accounting_purchase_payment_removal_' . strtolower($event));
        }
        DB::getSchemaBuilder()->dropIfExists($table);
    }
};
