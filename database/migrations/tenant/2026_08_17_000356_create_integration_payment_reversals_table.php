<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Inventario de columnas
 * - id: bigint
 * - payment_table: varchar(40)
 * - payment_id: bigint
 * - parent_id: bigint
 * - user_id: bigint
 * - reason: varchar(500)
 * - evidence: text
 * - created_at: timestamp with time zone
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::connection('tenant')->create('integration_payment_reversals', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('payment_table', 40);
            $table->unsignedBigInteger('payment_id');
            $table->unsignedBigInteger('parent_id');
            $table->unsignedBigInteger('user_id');
            $table->string('reason',500);
            $table->text('evidence');
            $table->timestampTz('created_at');
            $table->unique(['payment_table','payment_id']);
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('integration_payment_reversals');
    }
};
