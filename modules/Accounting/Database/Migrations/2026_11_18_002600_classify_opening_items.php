<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Modules\Accounting\Domain\OpenItemNature;
use Modules\Accounting\Support\TenantDB as DB;

return new class extends Migration {
    public function up(): void
    {
        DB::getSchemaBuilder()->table('accounting_open_items', function (Blueprint $table) {
            $table->enum('nature', OpenItemNature::VALUES)->default(OpenItemNature::DEBT)->after('side');
            $table->string('evidence_reference', 1000)->nullable()->after('reference');
        });
    }

    public function down(): void
    {
        if (DB::table('accounting_open_items')->where('nature', '!=', OpenItemNature::DEBT)->exists()) {
            throw new \RuntimeException('Conserva la clasificación de los saldos a favor y anticipos ya registrados.');
        }
        DB::getSchemaBuilder()->table('accounting_open_items', fn(Blueprint $table) => $table->dropColumn(['nature', 'evidence_reference']));
    }
};
