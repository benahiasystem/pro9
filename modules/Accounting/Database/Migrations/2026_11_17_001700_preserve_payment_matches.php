<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Modules\Accounting\Support\PostgresIntegrity;

return new class extends Migration {
    public function up(): void
    {
        $schema = Schema::connection('tenant');
        $owned = function (Blueprint $t, string $tag) {
            $t->uuid('id')->primary(); $t->uuid('organization_id'); $t->uuid('company_id');
            $t->unique(['organization_id', 'company_id', 'id'], 'uq_match_' . $tag . '_owner');
            $t->foreign(['organization_id', 'company_id'], 'fk_match_' . $tag . '_company')->references(['organization_id', 'id'])->on('accounting_companies')->onDelete('restrict');
        };
        $schema->create('accounting_payment_match_heads', function (Blueprint $t) use ($owned) {
            $owned($t, 'head'); $t->string('purpose', 24); $t->string('endpoint_key', 120); $t->unsignedInteger('version')->default(1);
            $t->uuid('head_event_id')->nullable(); $t->string('head_hash', 64)->nullable(); $t->json('reserved'); $t->timestamps();
            $t->unique(['company_id', 'purpose', 'endpoint_key'], 'uq_match_endpoint');
        });
        $schema->create('accounting_payment_match_events', function (Blueprint $t) use ($owned) {
            $owned($t, 'event'); $t->unsignedBigInteger('book_sequence'); $t->string('purpose', 24); $t->string('action', 24);
            $t->string('source_identity', 120); $t->string('ledger_identity', 120); $t->string('currency', 3); $t->string('direction', 16);
            $t->unsignedInteger('source_version_before'); $t->unsignedInteger('source_version_after'); $t->unsignedInteger('ledger_version_before'); $t->unsignedInteger('ledger_version_after');
            $t->uuid('released_link_id')->nullable(); $t->uuid('source_previous_id')->nullable(); $t->uuid('ledger_previous_id')->nullable();
            $t->string('source_previous_hash', 64)->nullable(); $t->string('ledger_previous_hash', 64)->nullable();
            $t->json('amount'); $t->json('source_snapshot'); $t->json('ledger_snapshot'); $t->string('source_hash', 64); $t->string('ledger_hash', 64);
            $t->text('reason'); $t->text('date_difference_reason')->nullable(); $t->unsignedInteger('reviewed_by'); $t->string('reviewed_by_name');
            $t->json('request_payload'); $t->json('evidence'); $t->string('integrity_hash', 64); $t->timestamps();
            $t->unique(['company_id', 'book_sequence'], 'uq_match_sequence'); $t->unique(['company_id', 'released_link_id'], 'uq_match_release');
            $t->unique(['company_id', 'purpose', 'source_identity', 'source_version_after'], 'uq_match_source_version');
            $t->unique(['company_id', 'purpose', 'ledger_identity', 'ledger_version_after'], 'uq_match_ledger_version');
            foreach (['released_link_id', 'source_previous_id', 'ledger_previous_id'] as $field) { $t->foreign(['organization_id', 'company_id', $field], 'fk_match_' . $field)->references(['organization_id', 'company_id', 'id'])->on('accounting_payment_match_events')->onDelete('restrict'); }
            $t->foreign('reviewed_by')->references('id')->on('users')->onDelete('restrict');
        });
        $schema->table('accounting_payment_match_heads', function (Blueprint $t) { $t->foreign(['organization_id', 'company_id', 'head_event_id'], 'fk_match_head_event')->references(['organization_id', 'company_id', 'id'])->on('accounting_payment_match_events')->onDelete('restrict'); });
        foreach (['UPDATE', 'DELETE'] as $event) { PostgresIntegrity::reject('accounting_payment_match_events', 'accounting_match_event_' . strtolower($event), $event, 'Asociacion de pago inmutable'); }
        PostgresIntegrity::reject('accounting_payment_match_heads', 'accounting_match_head_del', 'DELETE', 'Cabecera de asociaciones conservada');
        PostgresIntegrity::reject('accounting_payment_match_heads', 'accounting_match_head_upd', 'UPDATE', 'Identidad de asociaciones inmutable', implode(' OR ', array_map(static fn ($field) => "OLD.$field IS DISTINCT FROM NEW.$field", [
            'id', 'organization_id', 'company_id', 'purpose', 'endpoint_key', 'created_at',
        ])));
    }

    public function down(): void
    {
        foreach (['heads', 'events'] as $table) { if (DB::connection('tenant')->table('accounting_payment_match_' . $table)->exists()) { throw new RuntimeException('No se eliminan asociaciones o cabeceras conservadas.'); } }
        foreach (['update', 'delete'] as $event) {
            PostgresIntegrity::drop('accounting_payment_match_events', "accounting_match_event_$event");
        }
        foreach (['del', 'upd'] as $event) {
            PostgresIntegrity::drop('accounting_payment_match_heads', "accounting_match_head_$event");
        }
        Schema::connection('tenant')->table('accounting_payment_match_heads', fn(Blueprint $t) => $t->dropForeign('fk_match_head_event'));
        Schema::connection('tenant')->dropIfExists('accounting_payment_match_events'); Schema::connection('tenant')->dropIfExists('accounting_payment_match_heads');
    }
};
