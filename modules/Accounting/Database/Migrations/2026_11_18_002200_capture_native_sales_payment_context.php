<?php

use Illuminate\Database\Migrations\Migration;
use Modules\Accounting\Support\NativeChangeContract;

return new class extends Migration {
    public function up(): void
    {
        app(NativeChangeContract::class)->changePaymentContextWhenInactive(true);
    }

    public function down(): void
    {
        app(NativeChangeContract::class)->changePaymentContextWhenInactive(false);
    }
};
