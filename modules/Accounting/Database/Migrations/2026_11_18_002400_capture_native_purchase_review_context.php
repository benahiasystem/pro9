<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Modules\Accounting\Support\{NativeChangeContract, TenantDB as DB};

return new class extends Migration {
    public function up(): void
    {
        $schema = DB::getSchemaBuilder();
        if (!$schema->hasTable(NativeChangeContract::PURCHASE_REVIEW_TABLE)) {
            $schema->create(NativeChangeContract::PURCHASE_REVIEW_TABLE, function (Blueprint $table) {
                $table->unsignedBigInteger('native_id')->primary();
                $table->uuid('epoch');
                $table->uuid('native_external_id');
                $table->uuid('claim_event_id');
                $table->char('claim_event_hash', 64);
                $table->unsignedBigInteger('reviewed_revision');
            });
        }
        app(NativeChangeContract::class)->changePurchaseReviewWhenInactive(true);
    }

    public function down(): void
    {
        app(NativeChangeContract::class)->changePurchaseReviewWhenInactive(false);
        DB::getSchemaBuilder()->dropIfExists(NativeChangeContract::PURCHASE_REVIEW_TABLE);
    }
};
