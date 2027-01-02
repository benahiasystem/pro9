<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Inventario de columnas
 * - device_id: uuid
 * - user_id: bigint
 * - establishment_id: bigint
 * - last_seen_at: timestamp with time zone
 * - revoked_at: timestamp with time zone
 * - revoked_by: bigint
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::connection('tenant')->create('sellnow_devices', function (Blueprint $table) {
            $table->uuid('device_id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('establishment_id');
            $table->timestampTz('last_seen_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->unsignedInteger('revoked_by')->nullable();
            $table->primary(['user_id', 'device_id']);
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->drop('sellnow_devices');
    }
};
