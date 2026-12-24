<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('cash', function (Blueprint $table) {
            $table->string('closing_origin', 16)->nullable();
            $table->bigInteger('closed_by')->nullable();
            $table->string('closed_by_name')->nullable();
            $table->text('closing_reason')->nullable();
        });
        Schema::table('cash_currency_balances', function (Blueprint $table) {
            $table->decimal('counted', 30, 12)->nullable();
            $table->decimal('difference', 30, 12)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cash_currency_balances', fn(Blueprint $t) => $t->dropColumn(['counted', 'difference']));
        Schema::table('cash', fn(Blueprint $t) => $t->dropColumn(['closing_origin', 'closed_by', 'closed_by_name', 'closing_reason']));
    }
};
