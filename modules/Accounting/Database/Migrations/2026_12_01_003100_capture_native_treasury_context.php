<?php

use Illuminate\Database\Migrations\Migration;
use Modules\Accounting\Support\NativeChangeContract;
use Modules\Accounting\Support\TenantDB as DB;

return new class extends Migration {
    public function up(): void
    {
        $contract = app(NativeChangeContract::class);
        $contract->changeTreasuryContextWhenInactive(true);
        if (DB::getDriverName() === 'pgsql' && $contract->installedProfile()['version'] === NativeChangeContract::TREASURY_CONTEXT_VERSION) {
            DB::statement("CREATE INDEX IF NOT EXISTS acct_native_treasury_xid ON public.accounting_native_outbox (epoch, (body::json ->> 'treasury_xid'))");
        }
    }

    public function down(): void
    {
        app(NativeChangeContract::class)->changeTreasuryContextWhenInactive(false);
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS public.acct_native_treasury_xid');
        }
    }
};
