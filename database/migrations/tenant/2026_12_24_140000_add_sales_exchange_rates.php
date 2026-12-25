<?php
// ######## INICIO TASAS COMERCIALES ########
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('configurations', function (Blueprint $t) {
            $t->string('sales_rate_mode', 12)->default('bcv_usd');
            $t->decimal('sales_manual_rate', 18, 8)->nullable();
            $t->bigInteger('sales_rate_version')->default(0);
            $t->timestamp('sales_rate_retry_at')->nullable();
        });
        Schema::table('users', fn(Blueprint $t) => $t->boolean('permission_set_temporary_sales_rate')->default(false));
        Schema::create('sales_exchange_rates', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('mode', 12);
            $t->string('origin', 16);
            $t->decimal('rate', 18, 8);
            $t->date('rate_date');
            $t->bigInteger('version');
            $t->bigInteger('user_id')->nullable();
            $t->timestamp('created_at');
            $t->index(['mode','origin','rate_date']);
        });
        Schema::create('sales_rate_claims', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->bigInteger('rate_id');
            $t->foreign('rate_id', 'sales_rate_claim_fk')->references('id')->on('sales_exchange_rates')->onDelete('restrict')->deferrable();
            $t->bigInteger('user_id');
            $t->string('source', 24);
            $t->date('issue_date');
            $t->timestamp('created_at');
            $t->timestamp('used_at')->nullable();
        });
        foreach (['documents','sale_notes','quotations'] as $table) {
            Schema::table($table, fn(Blueprint $t) => $t->uuid('sales_rate_claim_id')->nullable()->unique());
        }
    }

    public function down(): void
    {
        foreach (['documents','sale_notes','quotations'] as $table) {
            Schema::table($table, fn(Blueprint $t) => $t->dropColumn('sales_rate_claim_id'));
        }
        Schema::dropIfExists('sales_rate_claims');
        Schema::dropIfExists('sales_exchange_rates');
        Schema::table('users', fn(Blueprint $t) => $t->dropColumn('permission_set_temporary_sales_rate'));
        Schema::table('configurations', fn(Blueprint $t) => $t->dropColumn(['sales_rate_mode','sales_manual_rate','sales_rate_version','sales_rate_retry_at']));
    }
};
// ######## FIN TASAS COMERCIALES ########
