<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Modules\Accounting\Services\NativeIgtfTaxBaseline as Baseline;
use Modules\Accounting\Support\{PostgresIntegrity as Integrity, TenantDB as DB};

return new class extends Migration {
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') { return; }

        $schema = DB::getSchemaBuilder();
        $schema->create(Baseline::MANIFESTS, function (Blueprint $table) {
            $table->uuid('epoch')->primary();
            $table->json('manifest')->nullable();
            $table->char('manifest_hash', 64)->nullable();
            $table->foreign('epoch', 'acct_igtf_base_epoch_fk')->references('epoch')->on('accounting_native_publish_state')->onDelete('restrict');
        });
        $schema->create(Baseline::ROWS, function (Blueprint $table) {
            $table->uuid('epoch');
            $table->bigInteger('native_id');
            $table->json('image');
            $table->primary(['epoch', 'native_id']);
            $table->foreign('epoch', 'acct_igtf_base_rows_epoch_fk')->references('epoch')->on(Baseline::MANIFESTS)->onDelete('restrict');
        });

        $message = 'La línea base de impuestos IGTF es inmutable';
        Integrity::reject(Baseline::MANIFESTS, 'acct_igtf_base_seal', 'UPDATE', $message,
            'OLD.epoch IS DISTINCT FROM NEW.epoch OR OLD.manifest IS NOT NULL OR OLD.manifest_hash IS NOT NULL '
            . 'OR NEW.manifest IS NULL OR NEW.manifest_hash IS NULL');
        Integrity::reject(Baseline::MANIFESTS, 'acct_igtf_base_delete', 'DELETE', $message);
        Integrity::reject(Baseline::ROWS, 'acct_igtf_base_row_insert', 'INSERT', $message,
            'NOT EXISTS (SELECT 1 FROM public.' . Baseline::MANIFESTS
            . ' WHERE epoch = NEW.epoch AND manifest IS NULL AND manifest_hash IS NULL FOR SHARE)');
        Integrity::reject(Baseline::ROWS, 'acct_igtf_base_row_update', 'UPDATE', $message);
        Integrity::reject(Baseline::ROWS, 'acct_igtf_base_row_delete', 'DELETE', $message);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') { return; }
        if (DB::table(Baseline::MANIFESTS)->exists()) {
            throw new RuntimeException('La línea base de impuestos IGTF conserva evidencia que debe mantenerse.');
        }
        foreach (['insert', 'update', 'delete'] as $action) {
            Integrity::drop(Baseline::ROWS, 'acct_igtf_base_row_' . $action);
        }
        Integrity::drop(Baseline::MANIFESTS, 'acct_igtf_base_seal');
        Integrity::drop(Baseline::MANIFESTS, 'acct_igtf_base_delete');
        DB::getSchemaBuilder()->drop(Baseline::ROWS);
        DB::getSchemaBuilder()->drop(Baseline::MANIFESTS);
    }
};
