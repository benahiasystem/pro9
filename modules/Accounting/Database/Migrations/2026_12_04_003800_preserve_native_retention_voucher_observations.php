<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Modules\Accounting\Services\NativeRetentionVoucherObservation as Baseline;
use Modules\Accounting\Support\{PostgresIntegrity as Integrity, TenantDB as DB};

return new class extends Migration {
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') { return; }

        $schema = DB::getSchemaBuilder();
        $schema->create(Baseline::MANIFESTS, function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('epoch')->index();
            $table->json('manifest')->nullable();
            $table->char('manifest_hash', 64)->nullable();
            $table->foreign('epoch', 'acct_ret_obs_epoch_fk')->references('epoch')->on('accounting_native_publish_state')->onDelete('restrict');
        });
        $schema->create(Baseline::ROWS, function (Blueprint $table) {
            $table->uuid('observation_id');
            $table->bigInteger('native_id');
            $table->json('image');
            $table->primary(['observation_id', 'native_id']);
            $table->foreign('observation_id', 'acct_ret_obs_rows_fk')->references('id')->on(Baseline::MANIFESTS)->onDelete('restrict');
        });

        $message = 'La observación fiscal de retenciones es inmutable';
        Integrity::reject(Baseline::MANIFESTS, 'acct_ret_obs_seal', 'UPDATE', $message,
            'OLD.id IS DISTINCT FROM NEW.id OR OLD.epoch IS DISTINCT FROM NEW.epoch OR OLD.manifest IS NOT NULL OR OLD.manifest_hash IS NOT NULL '
            . 'OR NEW.manifest IS NULL OR NEW.manifest_hash IS NULL');
        Integrity::reject(Baseline::MANIFESTS, 'acct_ret_obs_delete', 'DELETE', $message);
        Integrity::reject(Baseline::ROWS, 'acct_ret_obs_row_insert', 'INSERT', $message,
            'NOT EXISTS (SELECT 1 FROM public.' . Baseline::MANIFESTS
            . ' WHERE id = NEW.observation_id AND manifest IS NULL AND manifest_hash IS NULL FOR SHARE)');
        Integrity::reject(Baseline::ROWS, 'acct_ret_obs_row_update', 'UPDATE', $message);
        Integrity::reject(Baseline::ROWS, 'acct_ret_obs_row_delete', 'DELETE', $message);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') { return; }
        if (DB::table(Baseline::MANIFESTS)->exists()) {
            throw new RuntimeException('La observación fiscal de retenciones conserva evidencia que debe mantenerse.');
        }
        foreach (['insert', 'update', 'delete'] as $action) {
            Integrity::drop(Baseline::ROWS, 'acct_ret_obs_row_' . $action);
        }
        Integrity::drop(Baseline::MANIFESTS, 'acct_ret_obs_seal');
        Integrity::drop(Baseline::MANIFESTS, 'acct_ret_obs_delete');
        DB::getSchemaBuilder()->drop(Baseline::ROWS);
        DB::getSchemaBuilder()->drop(Baseline::MANIFESTS);
    }
};
