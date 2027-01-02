<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('hka_local_simulations', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->uuid('operation_key')->unique();
            $table->unsignedBigInteger('establishment_id')->index();
            $table->unsignedBigInteger('user_id')->index();
            $table->char('document_type_id', 2)->index();
            $table->string('number', 40);
            $table->string('scenario', 16);
            $table->string('status', 16)->index();
            $table->json('payload');
            $table->json('response');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hka_local_simulations');
    }
};
