<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Modules\Accounting\Support\TenantDB as DB;

return new class extends Migration {
    public function up(): void
    {
        DB::getSchemaBuilder()->table('accounting_native_inbox', function (Blueprint $table) {
            foreach (['before', 'after'] as $side) {
                $column = "purchase_{$side}_claim";
                $table->char($column, 36)->nullable()->storedAs("body #>> '{purchase_reviews,$side,claim_event_id}'");
                $table->index(['epoch', 'resource_table', 'native_id', $column, 'revision'], "native_purchase_history_$side");
            }
        });
    }

    public function down(): void
    {
        DB::getSchemaBuilder()->table('accounting_native_inbox', function (Blueprint $table) {
            foreach (['before', 'after'] as $side) {
                $table->dropIndex("native_purchase_history_$side");
                $table->dropColumn("purchase_{$side}_claim");
            }
        });
    }
};
