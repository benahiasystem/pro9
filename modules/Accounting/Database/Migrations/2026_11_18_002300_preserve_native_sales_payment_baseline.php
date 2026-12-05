<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Modules\Accounting\Support\{NativeSalesBaselineStorage as Storage, TenantDB as DB};

return new class extends Migration {
    public function up(): void
    {
        $schema = DB::getSchemaBuilder();
        if (!$schema->hasTable(Storage::PAYMENT_MANIFESTS)) {
            $schema->create(Storage::PAYMENT_MANIFESTS, function (Blueprint $table) {
                $table->uuid('epoch')->primary();
                $table->json('manifest')->nullable();
                $table->char('manifest_hash', 64)->nullable();
                $table->foreign('epoch', 'fk_native_pay_base_sales_base')->references('epoch')
                    ->on(Storage::MANIFESTS)->onDelete('restrict');
            });
        }
        if (!$schema->hasTable(Storage::PAYMENT_PAGES)) {
            $schema->create(Storage::PAYMENT_PAGES, function (Blueprint $table) {
                $table->uuid('epoch');
                $table->unsignedInteger('page');
                $table->json('records');
                $table->char('page_hash', 64);
                $table->primary(['epoch', 'page'], 'pk_native_pay_base_page');
                $table->foreign('epoch', 'fk_native_pay_base_page')->references('epoch')
                    ->on(Storage::PAYMENT_MANIFESTS)->onDelete('restrict');
            });
        }
        Storage::install(true);
    }

    public function down(): void
    {
        if (DB::table(Storage::PAYMENT_MANIFESTS)->exists() || DB::table(Storage::PAYMENT_PAGES)->exists()) {
            throw new RuntimeException('La línea base de cobros conserva evidencia que debe mantenerse.');
        }
        Storage::dropPostgresGuards(true);
        DB::getSchemaBuilder()->dropIfExists(Storage::PAYMENT_PAGES);
        DB::getSchemaBuilder()->dropIfExists(Storage::PAYMENT_MANIFESTS);
    }
};
