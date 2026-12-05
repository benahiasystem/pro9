<?php

namespace Modules\Accounting\Tests;

/** Minimal native SAB tables, only for the guarded accounting_module_test DB. */
final class NativeSourceTestSchema
{
    public static function create(mixed $schema): void
    {
        if (!$schema->hasTable('companies')) {
            $schema->create('companies', function ($t) { $t->increments('id'); $t->string('name'); $t->string('number'); });
        }
        foreach (['documents' => 'customer', 'purchases' => 'supplier'] as $table => $party) {
            if (!$schema->hasTable($table)) {
                $schema->create($table, function ($t) use ($party, $table) {
                    $t->increments('id'); $t->string('series'); $t->unsignedInteger('number'); $t->string('document_type_id', 2); $t->date('date_of_issue'); $t->string('state_type_id', 2); $t->string('currency_type_id', 3); $t->json($party);
                    if ($table === 'documents') { $t->json('issuer')->nullable(); }
                    foreach (['total', 'total_value', 'total_igv', 'total_taxes', 'exchange_rate_sale'] as $field) { $t->decimal($field, 38, 12); }
                    $t->json('calculation_snapshot')->nullable(); $t->string('control_number')->nullable(); $t->string('exchange_rate_source')->nullable(); $t->date('exchange_rate_date')->nullable(); $t->string('fiscal_emission_mode')->default('local'); $t->unsignedInteger('customer_id')->nullable(); $t->timestamps();
                    if ($table === 'documents') { $t->string('fiscal_environment')->default('demo'); }
                    if ($table === 'purchases') { $t->softDeletes(); }
                });
            }
        }
        if (!$schema->hasColumn('documents', 'issuer')) { $schema->table('documents', fn($t) => $t->json('issuer')->nullable()); }
        if (!$schema->hasColumn('documents', 'external_id')) { $schema->table('documents', fn($t) => $t->uuid('external_id')->nullable()); }
        if (!$schema->hasTable('document_items')) {
            $schema->create('document_items', function ($t) {
                $t->increments('id'); $t->unsignedInteger('document_id'); $t->unsignedInteger('item_id');
                $t->decimal('quantity', 30, 12); $t->json('item')->nullable(); $t->json('calculation_snapshot')->nullable();
                $t->foreign('document_id')->references('id')->on('documents')->onDelete('cascade');
            });
        }
        if (!$schema->hasTable('notes')) {
            $schema->create('notes', function ($t) {
                $t->increments('id'); $t->unsignedInteger('document_id')->unique(); $t->unsignedInteger('affected_document_id');
                $t->enum('note_type', ['credit', 'debit'])->default('credit');
                $t->string('note_debit_type_id')->nullable();
                $t->uuid('creation_key')->nullable();
                $t->json('effect_snapshot')->nullable();
                $t->foreign('document_id')->references('id')->on('documents')->onDelete('cascade');
            });
        }
        if (!$schema->hasTable('document_received_retentions')) {
            $schema->create('document_received_retentions', function ($t) {
                $t->increments('id'); $t->unsignedInteger('document_id'); $t->string('tax_kind');
                $t->string('application_status'); $t->dateTime('reversed_at')->nullable(); $t->decimal('amount', 30, 12);
                $t->string('voucher_number')->nullable(); $t->date('voucher_date')->nullable();
                $t->string('agent_number')->nullable(); $t->string('concept_id')->nullable();
                $t->unsignedInteger('agent_id')->nullable(); $t->json('fiscal_context')->nullable();
                foreach (['base', 'percentage', 'exchange_rate', 'taxable_base', 'subtrahend', 'applied_amount'] as $column) {
                    $t->decimal($column, 30, 12)->default(0);
                }
                $t->string('currency_type_id')->nullable(); $t->string('attachment')->nullable();
                $t->json('calculation_snapshot')->nullable();
            });
        }
        foreach (['external_id', 'supplier_id', 'establishment_id', 'fiscal_environment', 'date_of_due', 'payment_condition_id'] as $column) {
            if (!$schema->hasColumn('purchases', $column)) {
                $schema->table('purchases', function ($t) use ($column) {
                    if ($column === 'external_id') { $t->uuid($column)->nullable(); }
                    elseif (in_array($column, ['supplier_id', 'establishment_id'], true)) { $t->unsignedInteger($column)->nullable(); }
                    elseif ($column === 'date_of_due') { $t->date($column)->nullable(); }
                    else { $t->string($column)->nullable(); }
                });
            }
        }
        foreach (['total_discount', 'total_charge', 'total_taxed', 'total_exonerated'] as $column) {
            if (!$schema->hasColumn('purchases', $column)) {
                $schema->table('purchases', fn($table) => $table->decimal($column, 30, 12)->default('0'));
            }
        }
        foreach (['purchase_items', 'purchase_supplies'] as $table) {
            if (!$schema->hasTable($table)) {
                $schema->create($table, function ($t) use ($table) {
                    $t->increments('id'); $t->unsignedInteger('purchase_id'); $t->unsignedInteger($table === 'purchase_items' ? 'item_id' : 'supply_id'); $t->decimal('quantity', 30, 12); $t->string('affectation_igv_type_id', 2)->default('10'); $t->json('calculation_snapshot')->nullable();
                    if ($table === 'purchase_supplies') { $t->decimal('cost', 30, 12); $t->timestamps(); return; }
                    $t->json('item'); $t->unsignedInteger('warehouse_id')->nullable(); $t->string('price_type_id')->default('01');
                    foreach (['unit_value', 'unit_price', 'total_base_igv', 'percentage_igv', 'total_igv', 'total_base_other_taxes', 'percentage_other_taxes', 'total_other_taxes', 'total_taxes', 'total_value', 'total_charge', 'total_discount', 'total'] as $field) { $t->decimal($field, 30, 12)->default('0'); }
                    foreach (['attributes', 'discounts', 'charges'] as $field) { $t->json($field)->nullable(); }
                });
            }
        }
        if (!$schema->hasTable('document_emissions')) {
            $schema->create('document_emissions', function ($t) {
                $t->increments('id'); $t->unsignedInteger('document_id'); $t->string('status');
                $t->uuid('operation_key')->nullable(); $t->string('control_number')->nullable(); $t->json('response')->nullable();
            });
        }
        if (!$schema->hasTable('document_note_refunds')) {
            $schema->create('document_note_refunds', function ($t) {
                $t->increments('id'); $t->unsignedInteger('document_id'); $t->unsignedInteger('affected_document_id');
                $t->unsignedInteger('adjustment_id')->nullable(); $t->unsignedInteger('document_payment_id'); $t->string('component'); $t->uuid('operation_key')->unique();
                $t->char('request_hash', 64); $t->json('context'); $t->json('calculation_snapshot');
                $t->date('date_of_payment'); $t->string('payment_method_type_id'); $t->string('currency_type_id', 3);
                $t->string('exchange_rate_source'); $t->string('reference')->nullable();
                $t->decimal('original_amount', 30, 12); $t->decimal('amount', 30, 12); $t->decimal('exchange_rate', 30, 12);
                $t->timestamp('reversed_at')->nullable(); $t->uuid('reversal_key')->nullable();
                $t->unsignedInteger('reversed_by')->nullable(); $t->string('reversal_reason')->nullable();
            });
        }
        if (!$schema->hasTable('document_taxes')) {
            $schema->create('document_taxes', function ($t) {
                $t->increments('id'); $t->unsignedInteger('document_id'); $t->unsignedInteger('document_payment_id')->nullable()->unique();
                $t->string('tax_kind'); $t->string('code'); $t->json('calculation_snapshot')->nullable();
                foreach (['percentage', 'base', 'amount', 'base_ves', 'amount_ves'] as $column) {
                    $t->decimal($column, 30, 12);
                }
            });
        }
        if (!$schema->hasTable('document_change_disbursements')) {
            $schema->create('document_change_disbursements', function ($t) {
                $t->increments('id'); $t->unsignedInteger('document_id'); $t->unsignedInteger('document_payment_id');
                $t->unsignedInteger('position'); $t->string('payment_method_type_id'); $t->string('currency_type_id', 3);
                $t->date('date_of_payment'); $t->dateTime('reversed_at')->nullable(); $t->json('calculation_snapshot');
                $t->decimal('original_amount', 30, 12); $t->decimal('exchange_rate', 30, 12);
            });
        }
        foreach (['document_payments' => 'document_id', 'purchase_payments' => 'purchase_id'] as $table => $parent) {
            if (!$schema->hasTable($table)) {
                $schema->create($table, function ($t) use ($table, $parent) {
                    $t->increments('id'); $t->unsignedInteger($parent); $t->date('date_of_payment'); $t->decimal('payment', 38, 12); $t->string('reference')->nullable(); $t->string('payment_method_type_id')->nullable(); $t->json('calculation_snapshot')->nullable();
                    if ($table === 'document_payments') {
                        $t->string('currency_type_id', 3)->nullable(); $t->decimal('original_amount', 38, 12)->nullable(); $t->decimal('tax_amount', 38, 12)->nullable(); $t->decimal('exchange_rate', 38, 12)->nullable();
                        $t->string('exchange_rate_source')->nullable(); $t->date('exchange_rate_date')->nullable(); $t->unsignedInteger('receipt_parent_id')->nullable(); $t->dateTime('reversed_at')->nullable(); $t->json('payment_method_snapshot')->nullable();
                        $t->decimal('change', 38, 12)->default(0); $t->json('fiscal_context')->nullable();
                        $t->uuid('operation_key')->nullable();
                        $t->unsignedInteger('reversed_by')->nullable(); $t->string('reversal_reason')->nullable();
                    }
                });
            }
        }
        // The guarded scratch database can outlive a previous test revision.
        foreach (['change', 'fiscal_context'] as $column) {
            if (!$schema->hasColumn('document_payments', $column)) {
                $schema->table('document_payments', function ($t) use ($column) {
                    if ($column === 'change') { $t->decimal('change', 38, 12)->default(0); }
                    else { $t->json('fiscal_context')->nullable(); }
                });
            }
        }
        if (!$schema->hasTable('global_payments')) {
            $schema->create('global_payments', function ($t) { $t->increments('id'); $t->string('payment_type'); $t->unsignedInteger('payment_id'); $t->string('destination_type')->nullable(); $t->unsignedInteger('destination_id')->nullable(); $t->json('report_context')->nullable(); });
        }
        foreach (['destination_type', 'destination_id', 'cash_session_id'] as $column) {
            if (!$schema->hasColumn('global_payments', $column)) { $schema->table('global_payments', function ($t) use ($column) { if ($column === 'destination_type') { $t->string($column)->nullable(); } else { $t->unsignedInteger($column)->nullable(); } }); }
        }
    }
}
