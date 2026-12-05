<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Modules\Accounting\Support\{NativeSalesBaselineStorage as Storage, TenantDB as DB};

return new class extends Migration {
    public function up(): void
    {
        $schema = DB::getSchemaBuilder();
        if (!$schema->hasTable(Storage::MANIFESTS)) {
            $schema->create(Storage::MANIFESTS, function (Blueprint $table) {
                $table->uuid('epoch')->primary();
                $table->json('manifest')->nullable();
                $table->char('manifest_hash', 64)->nullable();
            });
        }
        if (!$schema->hasTable(Storage::PAGES)) {
            $schema->create(Storage::PAGES, function (Blueprint $table) {
                $table->uuid('epoch');
                $table->unsignedInteger('page');
                $table->json('records');
                $table->char('page_hash', 64);
                $table->primary(['epoch', 'page'], 'pk_native_sales_baseline_page');
                $table->foreign('epoch', 'fk_native_sales_baseline_page')->references('epoch')->on(Storage::MANIFESTS)->onDelete('restrict');
            });
        }

        Storage::install();
    }

    public function down(): void
    {
        if (DB::table(Storage::MANIFESTS)->exists() || DB::table(Storage::PAGES)->exists()) {
            throw new RuntimeException('La línea base nativa conserva evidencia que debe mantenerse.');
        }
        Storage::dropPostgresGuards();
        DB::getSchemaBuilder()->dropIfExists(Storage::PAGES);
        DB::getSchemaBuilder()->dropIfExists(Storage::MANIFESTS);
    }
};
