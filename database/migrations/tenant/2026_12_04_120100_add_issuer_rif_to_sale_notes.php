<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('sale_notes', function (Blueprint $table) {
            $table->string('issuer_rif', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sale_notes', function (Blueprint $table) {
            $table->dropColumn('issuer_rif');
        });
    }
};
