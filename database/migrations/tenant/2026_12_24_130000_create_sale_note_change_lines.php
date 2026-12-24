<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('sale_note_change_lines', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sale_note_id')->index();
            $table->unsignedBigInteger('sale_note_payment_id');
            $table->unsignedSmallInteger('position');
            $table->char('payment_method_type_id', 2)->collation('sab_ci_ai')->index();
            $table->string('currency_type_id', 255)->collation('sab_ci_ai')->index();
            $table->decimal('original_amount', 30, 12);
            $table->decimal('exchange_rate', 18, 8);
            $table->date('date_of_payment');
            $table->string('reference', 255)->collation('sab_ci_ai')->nullable();
            $table->json('calculation_snapshot');
            $table->json('context');
            $table->timestamps();
            $table->unique(['sale_note_payment_id', 'position'], 'sale_note_change_position_unique');
            $table->foreign('sale_note_id', 'sale_note_change_note_fk')->references('id')->on('sale_notes')->restrictOnDelete()->deferrable();
            $table->foreign('sale_note_payment_id', 'sale_note_change_payment_fk')->references('id')->on('sale_note_payments')->cascadeOnDelete()->deferrable();
            $table->foreign('payment_method_type_id', 'sale_note_change_method_fk')->references('id')->on('payment_method_types')->restrictOnDelete()->deferrable();
            $table->foreign('currency_type_id', 'sale_note_change_currency_fk')->references('id')->on('cat_currency_types')->restrictOnDelete()->deferrable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_note_change_lines');
    }
};
