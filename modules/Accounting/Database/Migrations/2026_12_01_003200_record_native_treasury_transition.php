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
        DB::getSchemaBuilder()->create('accounting_native_profile_transitions', function (Blueprint $table) {
            $table->uuid('epoch')->primary();
            $table->char('from_hash', 64);
            $table->char('to_hash', 64);
            $table->unsignedBigInteger('sequence');
            $table->char('stream_hash', 64)->nullable();
            $table->char('receipt_hash', 64);
        });
        foreach (['UPDATE', 'DELETE', 'TRUNCATE'] as $action) {
            $name = 'acct_native_transition_' . strtolower($action);
            if ($action === 'TRUNCATE') {
                DB::unprepared("CREATE FUNCTION public.$name() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'Accounting capture transitions are retained'; END; \$\$");
                DB::unprepared("CREATE TRIGGER $name BEFORE TRUNCATE ON public.accounting_native_profile_transitions FOR EACH STATEMENT EXECUTE FUNCTION public.$name()");
            } else {
                PostgresIntegrity::reject('accounting_native_profile_transitions', $name, $action, 'Accounting capture transitions are retained');
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        if (DB::table('accounting_native_profile_transitions')->exists()) {
            throw new RuntimeException('Conserva la transición de captura y su evidencia antes de revertir.');
        }
        DB::getSchemaBuilder()->drop('accounting_native_profile_transitions');
        foreach (['update_fn', 'delete_fn', 'truncate'] as $function) {
            DB::statement("DROP FUNCTION IF EXISTS public.acct_native_transition_$function()");
        }
    }
};
