<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::connection('tenant')->create('integration_requests', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('establishment_id');
            $table->uuid('request_id');
            $table->string('operation', 180);
            $table->char('fingerprint', 64);
            $table->text('response')->nullable();
            $table->smallInteger('status')->nullable();
            $table->timestampsTz();
            $table->unique(['user_id', 'request_id']);
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->drop('integration_requests');
    }
};
