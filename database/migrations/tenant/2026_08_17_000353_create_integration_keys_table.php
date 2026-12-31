<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Inventario de columnas
 * - id: uuid
 * - user_id: bigint
 * - establishment_id: bigint
 * - label: varchar(80)
 * - token_hash: char(64)
 * - scopes: jsonb
 * - expires_at: timestamp with time zone
 * - revoked_at: timestamp with time zone
 * - created_at: timestamp with time zone
 * - updated_at: timestamp with time zone
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::connection('tenant')->create('integration_keys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('establishment_id');
            $table->string('label', 80);
            $table->char('token_hash', 64)->unique();
            $table->jsonb('scopes');
            $table->timestampTz('expires_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
            $table->index(['user_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('integration_keys');
    }
};
