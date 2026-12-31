<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Inventario de columnas
 * - id: bigint
 * - original_id: bigint
 * - compensation_id: bigint
 * - actor_id: bigint
 * - reason: varchar(400)
 * - created_at: timestamp with time zone
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::connection('tenant')->create('integration_transfer_reversals',function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('original_id')->unique();
            $table->unsignedBigInteger('compensation_id')->unique();
            $table->unsignedBigInteger('actor_id');
            $table->string('reason',400);
            $table->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('integration_transfer_reversals');
    }
};
