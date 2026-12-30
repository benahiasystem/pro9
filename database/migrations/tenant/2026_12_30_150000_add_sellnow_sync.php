<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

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
        Schema::connection('tenant')->table('configurations', function (Blueprint $table) {
            $table->integer('sellnow_offline_hours')->default(24);
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->table('configurations', function (Blueprint $table) {
            $table->dropColumn('sellnow_offline_hours');
        });
        Schema::connection('tenant')->drop('sellnow_devices');
    }
};
