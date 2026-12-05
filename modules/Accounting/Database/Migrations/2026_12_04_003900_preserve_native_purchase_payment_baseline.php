<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Modules\Accounting\Services\NativePurchasePaymentBaseline;
use Modules\Accounting\Support\{PostgresIntegrity, TenantDB as DB};

return new class extends Migration {
    public function up(): void
    {
        $table = NativePurchasePaymentBaseline::TABLE;
        DB::getSchemaBuilder()->create($table, function (Blueprint $table) {
            $table->uuid('epoch')->primary();
            $table->json('manifest');
            $table->char('manifest_hash', 64);
            $table->json('records');
        });
        foreach (['UPDATE', 'DELETE'] as $event) {
            PostgresIntegrity::reject($table, 'accounting_purchase_payment_baseline_' . strtolower($event),
                $event, 'La línea base de pagos de compras es inmutable.');
        }
    }

    public function down(): void
    {
        $table = NativePurchasePaymentBaseline::TABLE;
        if (DB::table($table)->exists()) {
            throw new RuntimeException('La línea base conserva evidencia que debe mantenerse.');
        }
        foreach (['UPDATE', 'DELETE'] as $event) {
            PostgresIntegrity::drop($table, 'accounting_purchase_payment_baseline_' . strtolower($event));
        }
        DB::getSchemaBuilder()->dropIfExists($table);
    }
};
