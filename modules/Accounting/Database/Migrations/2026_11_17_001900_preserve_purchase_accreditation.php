<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Modules\Accounting\Support\PostgresIntegrity;

return new class extends Migration {
    public function up(): void
    {
        $schema = Schema::connection('tenant');
        $schema->table('accounting_source_documents', function (Blueprint $t) {
            $t->index('source_id', 'idx_purchase_native_source');
            $t->string('hint_source_purchase_id', 32)->nullable()->storedAs("CASE WHEN (metadata ->> 'source_kind') = 'purchases' THEN (metadata ->> 'source_record_id') ELSE NULL END");
            $t->index('hint_source_purchase_id', 'idx_purchase_metadata_source');
        });
        $schema->table('accounting_payment_match_events', function (Blueprint $t) {
            $t->string('native_document_identity', 96)->nullable()->storedAs("(source_snapshot ->> 'document_source_id')");
            $t->index(['native_document_identity', 'organization_id', 'company_id'], 'idx_match_native_document');
            $t->string('book_source_document_id', 36)->nullable()->storedAs("(source_snapshot ->> 'source_document_id')");
            $t->index(['book_source_document_id', 'organization_id', 'company_id'], 'idx_match_book_document');
        });
        $owned = function (Blueprint $t, string $name) {
            $t->uuid('id')->primary(); $t->uuid('organization_id'); $t->uuid('company_id');
            $t->unique(['organization_id', 'company_id', 'id'], 'uq_purchase_' . $name . '_owner');
            $t->foreign(['organization_id', 'company_id'], 'fk_purchase_' . $name . '_book')->references(['organization_id', 'id'])->on('accounting_companies')->onDelete('restrict');
        };
        // No organization/company scope: exclusivity belongs to the physical
        // tenant and native identity, including a transfer between books.
        $schema->create('accounting_purchase_claim_heads', function (Blueprint $t) {
            $t->uuid('id')->primary(); $t->string('source_identity', 96)->unique('uq_purchase_claim_native'); $t->string('tenant_identity', 64);
            $t->unsignedInteger('version')->default(1); $t->uuid('head_event_id')->nullable(); $t->string('head_hash', 64)->nullable(); $t->uuid('active_event_id')->nullable(); $t->timestamps();
        });
        $schema->create('accounting_purchase_claim_cases', function (Blueprint $t) use ($owned) {
            $owned($t, 'case'); $t->uuid('head_id'); $t->string('source_identity', 96); $t->string('book_tax_id', 16); $t->string('source_company_id', 32);
            $t->string('native_number', 120); $t->json('observation'); $t->string('observation_hash', 64); $t->string('integrity_hash', 64);
            $t->unsignedInteger('version')->default(1); $t->unsignedInteger('created_by'); $t->string('created_by_name'); $t->text('reason'); $t->timestamps();
            $t->unique(['head_id', 'id'], 'uq_purchase_case_head');
            $t->unique(['company_id', 'head_id', 'observation_hash'], 'uq_purchase_case_observation');
            $t->foreign('head_id', 'fk_purchase_case_head')->references('id')->on('accounting_purchase_claim_heads')->onDelete('restrict');
            $t->foreign('created_by', 'fk_purchase_case_actor')->references('id')->on('users')->onDelete('restrict');
        });
        $schema->create('accounting_purchase_claim_events', function (Blueprint $t) use ($owned) {
            $owned($t, 'event'); $t->uuid('head_id'); $t->unsignedInteger('sequence'); $t->string('action', 16); $t->uuid('case_id')->nullable(); $t->uuid('support_id')->nullable();
            $t->uuid('previous_id')->nullable(); $t->string('previous_hash', 64)->nullable(); $t->uuid('replaces_id')->nullable();
            $t->unsignedInteger('reviewed_by'); $t->string('reviewed_by_name'); $t->text('reason'); $t->json('evidence'); $t->json('request_payload'); $t->string('integrity_hash', 64); $t->timestamps();
            $t->unique(['head_id', 'sequence'], 'uq_purchase_event_sequence'); $t->unique(['head_id', 'id'], 'uq_purchase_event_head');
            $t->foreign('head_id', 'fk_purchase_event_head')->references('id')->on('accounting_purchase_claim_heads')->onDelete('restrict');
            $t->foreign(['organization_id', 'company_id', 'case_id'], 'fk_purchase_event_case_owner')->references(['organization_id', 'company_id', 'id'])->on('accounting_purchase_claim_cases')->onDelete('restrict');
            $t->foreign(['head_id', 'case_id'], 'fk_purchase_event_case_head')->references(['head_id', 'id'])->on('accounting_purchase_claim_cases')->onDelete('restrict');
            $t->foreign(['organization_id', 'company_id', 'support_id'], 'fk_purchase_event_support')->references(['organization_id', 'company_id', 'id'])->on('accounting_attachments')->onDelete('restrict');
            $t->foreign(['head_id', 'previous_id'], 'fk_purchase_event_previous')->references(['head_id', 'id'])->on('accounting_purchase_claim_events')->onDelete('restrict');
            $t->foreign(['organization_id', 'company_id', 'replaces_id'], 'fk_purchase_event_replaced_owner')->references(['organization_id', 'company_id', 'id'])->on('accounting_purchase_claim_events')->onDelete('restrict');
            $t->foreign(['head_id', 'replaces_id'], 'fk_purchase_event_replaced_head')->references(['head_id', 'id'])->on('accounting_purchase_claim_events')->onDelete('restrict');
            $t->foreign('reviewed_by', 'fk_purchase_event_actor')->references('id')->on('users')->onDelete('restrict');
        });
        $schema->table('accounting_purchase_claim_heads', function (Blueprint $t) {
            foreach (['head_event_id', 'active_event_id'] as $field) { $t->foreign(['id', $field], 'fk_purchase_head_' . $field)->references(['head_id', 'id'])->on('accounting_purchase_claim_events')->onDelete('restrict'); }
        });
        foreach (['UPDATE', 'DELETE'] as $event) { PostgresIntegrity::reject('accounting_purchase_claim_events', 'accounting_purchase_event_' . strtolower($event), $event, 'Acreditacion de compra inmutable'); }
        foreach (['head' => 'heads', 'case' => 'cases'] as $kind => $table) {
            PostgresIntegrity::reject("accounting_purchase_claim_$table", "accounting_purchase_{$kind}_delete", 'DELETE', 'Antecedente de compra conservado');
            $fields = $kind === 'head' ? ['id', 'source_identity', 'tenant_identity', 'created_at'] : ['id', 'organization_id', 'company_id', 'head_id', 'source_identity', 'book_tax_id', 'source_company_id', 'native_number', 'observation', 'observation_hash', 'integrity_hash', 'created_by', 'created_by_name', 'reason', 'created_at'];
            $checks = implode(' OR ', array_map(fn($f) => $f === 'observation'
                ? 'OLD.observation::jsonb IS DISTINCT FROM NEW.observation::jsonb'
                : "OLD.$f IS DISTINCT FROM NEW.$f", $fields)) . ' OR NEW.version <> OLD.version + 1';
            PostgresIntegrity::reject("accounting_purchase_claim_$table", "accounting_purchase_{$kind}_update", 'UPDATE', 'Identidad de compra inmutable', $checks);
        }
    }

    public function down(): void
    {
        foreach (['heads', 'cases', 'events'] as $table) { if (DB::connection('tenant')->table('accounting_purchase_claim_' . $table)->exists()) { throw new RuntimeException('No se eliminan revisiones o acreditaciones de compra conservadas.'); } }
        foreach (['update', 'delete'] as $event) {
            PostgresIntegrity::drop('accounting_purchase_claim_events', "accounting_purchase_event_$event");
        }
        foreach (['update', 'delete'] as $event) {
            PostgresIntegrity::drop('accounting_purchase_claim_heads', "accounting_purchase_head_$event");
        }
        foreach (['update', 'delete'] as $event) {
            PostgresIntegrity::drop('accounting_purchase_claim_cases', "accounting_purchase_case_$event");
        }
        Schema::connection('tenant')->table('accounting_purchase_claim_heads', function (Blueprint $t) { foreach (['head_event_id', 'active_event_id'] as $field) { $t->dropForeign('fk_purchase_head_' . $field); } });
        foreach (['events', 'cases', 'heads'] as $table) { Schema::connection('tenant')->dropIfExists('accounting_purchase_claim_' . $table); }
        Schema::connection('tenant')->table('accounting_payment_match_events', function (Blueprint $t) { $t->dropIndex('idx_match_native_document'); $t->dropIndex('idx_match_book_document'); $t->dropColumn(['native_document_identity', 'book_source_document_id']); });
        Schema::connection('tenant')->table('accounting_source_documents', function (Blueprint $t) { $t->dropIndex('idx_purchase_native_source'); $t->dropIndex('idx_purchase_metadata_source'); $t->dropColumn('hint_source_purchase_id'); });
    }
};
