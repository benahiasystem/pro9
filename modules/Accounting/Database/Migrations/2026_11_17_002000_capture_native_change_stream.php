<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Modules\Accounting\Support\{NativeChangeContract, PostgresIntegrity, TenantDB as DB};

return new class extends Migration {
    public function up(): void
    {
        $schema = DB::getSchemaBuilder();
        if (!$schema->hasTable('accounting_native_capture_control')) {
            $schema->create('accounting_native_capture_control', function (Blueprint $table) {
                $table->unsignedTinyInteger('id')->primary();
                $table->uuid('epoch')->nullable()->unique();
                $table->uuid('server_uuid')->nullable();
                $table->char('tenant_hash', 64)->nullable();
                $table->char('contract_hash', 64)->nullable();
                $table->dateTime('activated_at', 6)->nullable();
            });
        }
        DB::table('accounting_native_capture_control')->insertOrIgnore(['id' => 1]);
        if (DB::table('accounting_native_capture_control')->whereNotNull('epoch')->exists()) {
            throw new RuntimeException('No se reinstalan triggers de una época de captura activa.');
        }
        if (!$schema->hasTable('accounting_native_capture_heads')) {
            $schema->create('accounting_native_capture_heads', function (Blueprint $table) {
                $table->uuid('epoch');
                $table->string('resource_table', 40);
                $table->unsignedBigInteger('native_id');
                $table->unsignedBigInteger('revision');
                $table->primary(['epoch', 'resource_table', 'native_id'], 'pk_native_capture_head');
            });
        }
        if (!$schema->hasTable('accounting_native_outbox')) {
            $schema->create('accounting_native_outbox', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->uuid('event_uuid')->unique();
                $table->uuid('epoch');
                $table->string('resource_table', 40);
                $table->unsignedBigInteger('native_id');
                $table->unsignedBigInteger('revision');
                $table->string('action', 8);
                $table->unsignedSmallInteger('contract_version');
                $table->json('body');
                $table->dateTime('recorded_at', 6);
                $table->unique(['epoch', 'resource_table', 'native_id', 'revision'], 'uq_native_outbox_revision');
                $table->index(['epoch', 'id'], 'idx_native_outbox_scan');
            });
        }
        if (!$schema->hasTable('accounting_native_publish_state')) {
            $schema->create('accounting_native_publish_state', function (Blueprint $table) {
                $table->uuid('epoch')->primary();
                $table->unsignedBigInteger('cursor')->default(0);
                $table->char('last_hash', 64)->nullable();
            });
        }
        if (!$schema->hasTable('accounting_native_pending')) {
            $schema->create('accounting_native_pending', function (Blueprint $table) {
                $table->uuid('epoch');
                $table->unsignedBigInteger('outbox_id');
                $table->primary(['epoch', 'outbox_id'], 'pk_native_pending');
                $table->foreign('outbox_id', 'fk_native_pending_event')->references('id')->on('accounting_native_outbox')->onDelete('restrict');
            });
        }
        if (!$schema->hasTable('accounting_native_inbox')) {
            $schema->create('accounting_native_inbox', function (Blueprint $table) {
                $table->uuid('epoch');
                $table->unsignedBigInteger('stream_sequence');
                $table->uuid('event_uuid')->unique();
                $table->string('resource_table', 40);
                $table->unsignedBigInteger('native_id');
                $table->unsignedBigInteger('revision');
                $table->string('action', 8);
                $table->unsignedSmallInteger('contract_version');
                $table->json('body');
                $table->dateTime('recorded_at', 6);
                $table->char('event_hash', 64);
                $table->char('previous_hash', 64)->nullable();
                $table->char('stream_hash', 64);
                $table->primary(['epoch', 'stream_sequence'], 'pk_native_inbox_sequence');
                $table->unique(['epoch', 'resource_table', 'native_id', 'revision'], 'uq_native_inbox_revision');
            });
        }

        foreach (['outbox', 'inbox'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $action) {
                PostgresIntegrity::reject(
                    'accounting_native_'.$table,
                    'acct_native_'.$table.'_'.strtolower($action),
                    $action,
                    'Accounting native history is immutable'
                );
            }
        }
        PostgresIntegrity::reject('accounting_native_capture_control', 'acct_native_control_delete', 'DELETE',
            'Accounting capture control is retained');
        PostgresIntegrity::reject('accounting_native_capture_control', 'acct_native_control_update', 'UPDATE',
            'Accounting capture epoch changes require review',
            'OLD.id IS DISTINCT FROM NEW.id OR OLD.epoch IS NOT NULL OR NEW.epoch IS NULL OR '
            .'NEW.server_uuid IS NULL OR NEW.tenant_hash IS NULL OR NEW.contract_hash IS NULL OR NEW.activated_at IS NULL');
        $contract = app(NativeChangeContract::class);
        $contract->install();
        $contract->fingerprint();
    }

    public function down(): void
    {
        if (DB::table('accounting_native_capture_control')->whereNotNull('epoch')->exists() ||
            DB::table('accounting_native_outbox')->exists() || DB::table('accounting_native_inbox')->exists()) {
            throw new RuntimeException('Conserva el historial nativo y su época antes de retirar la captura.');
        }
        app(NativeChangeContract::class)->uninstall();
        foreach (['outbox', 'inbox'] as $table) {
            foreach (['update', 'delete'] as $action) {
                PostgresIntegrity::drop('accounting_native_'.$table, 'acct_native_'.$table.'_'.$action);
            }
        }
        PostgresIntegrity::drop('accounting_native_capture_control', 'acct_native_control_delete');
        PostgresIntegrity::drop('accounting_native_capture_control', 'acct_native_control_update');
        foreach (array_reverse(NativeChangeContract::STORAGE) as $table) {
            DB::getSchemaBuilder()->dropIfExists($table);
        }
    }
};
