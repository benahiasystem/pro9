<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Modules\Accounting\Services\NativeIgtfPublicationBoundary as Boundary;
use Modules\Accounting\Support\{PostgresIntegrity as Integrity, TenantDB as DB};

return new class extends Migration {
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') { return; }
        DB::getSchemaBuilder()->create(Boundary::TABLE, function (Blueprint $table) {
            $table->uuid('epoch');
            $table->char('receipt_hash', 64)->primary();
            $table->json('receipt');
            $table->foreign('epoch', 'acct_igtf_boundary_epoch_fk')->references('epoch')
                ->on('accounting_native_publish_state')->onDelete('restrict');
        });
        foreach (['UPDATE', 'DELETE'] as $event) {
            Integrity::reject(Boundary::TABLE, 'acct_igtf_boundary_' . strtolower($event), $event,
                'El punto de publicación fiscal es inmutable');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') { return; }
        if (DB::table(Boundary::TABLE)->exists()) {
            throw new RuntimeException('Los puntos de publicación fiscal conservan evidencia que debe mantenerse.');
        }
        foreach (['update', 'delete'] as $event) {
            Integrity::drop(Boundary::TABLE, 'acct_igtf_boundary_' . $event);
        }
        DB::getSchemaBuilder()->drop(Boundary::TABLE);
    }
};
