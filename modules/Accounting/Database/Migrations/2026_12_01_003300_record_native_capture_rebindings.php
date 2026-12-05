<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Modules\Accounting\Support\{PostgresIntegrity, TenantDB as DB};

return new class extends Migration {
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::getSchemaBuilder()->create('accounting_native_capture_rebindings', function (Blueprint $table) {
            $table->uuid('epoch');
            $table->unsignedInteger('revision');
            $table->primary(['epoch', 'revision']);
            $table->char('previous_receipt_sha256', 64)->nullable();
            $table->uuid('original_server_uuid');
            $table->char('original_tenant_hash', 64);
            $table->uuid('restored_server_uuid');
            $table->char('restored_tenant_hash', 64);
            $table->char('review_sha256', 64);
            $table->char('authorization_sha256', 64);
            $table->char('source_fence_sha256', 64);
        });
        foreach (['UPDATE', 'DELETE'] as $action) {
            PostgresIntegrity::reject('accounting_native_capture_rebindings', 'acct_capture_rebinding_' . strtolower($action),
                $action, 'Accounting capture rebindings are retained');
        }
        DB::unprepared(<<<'SQL'
CREATE FUNCTION public.acct_capture_rebinding_truncate() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION USING ERRCODE = '45000', MESSAGE = 'Accounting capture rebindings are retained';
END;
$$;
CREATE TRIGGER acct_capture_rebinding_truncate BEFORE TRUNCATE ON public.accounting_native_capture_rebindings
FOR EACH STATEMENT EXECUTE FUNCTION public.acct_capture_rebinding_truncate();
SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        if (DB::table('accounting_native_capture_rebindings')->exists()) {
            throw new RuntimeException('La evidencia de autenticación de captura debe conservarse.');
        }
        foreach (['update', 'delete'] as $action) {
            PostgresIntegrity::drop('accounting_native_capture_rebindings', 'acct_capture_rebinding_' . $action);
        }
        DB::getSchemaBuilder()->drop('accounting_native_capture_rebindings');
        DB::statement('DROP FUNCTION public.acct_capture_rebinding_truncate()');
    }
};
