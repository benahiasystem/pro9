<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Inventario de columnas
 * - id: bigint
 * - public_id: uuid
 * - user_id: bigint
 * - establishment_id: bigint
 * - key_id: uuid
 * - report: varchar(32)
 * - date_start: date
 * - date_end: date
 * - status: varchar(16)
 * - rows: bigint
 * - checksum: char(64)
 * - expires_at: timestamp with time zone
 * - created_at: timestamp with time zone
 * - updated_at: timestamp with time zone
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::connection('tenant')->create('integration_exports', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->uuid('public_id')->unique();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('establishment_id');
            $table->uuid('key_id')->nullable();
            $table->string('report', 32);
            $table->date('date_start');
            $table->date('date_end');
            $table->string('status', 16)->default('queued');
            $table->unsignedInteger('rows')->default(0);
            $table->char('checksum',64)->nullable();
            $table->timestampTz('expires_at')->index();
            $table->timestampsTz();
            $table->index(['user_id','establishment_id','id']);
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('integration_exports');
    }
};
