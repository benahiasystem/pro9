<?php

namespace Modules\Accounting\Support;

use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Support\TenantDB as DB;

/** Explicit row evidence. Unstructured native payloads never enter the journal verbatim. */
final class NativeChangeContract
{
    public const VERSION = 1;
    public const PAYMENT_CONTEXT_VERSION = 2;
    public const PURCHASE_REVIEW_VERSION = 3;
    public const TREASURY_CONTEXT_VERSION = 4;
    public const FISCAL_TAX_CONTEXT_VERSION = 5;
    public const PURCHASE_REVIEW_TABLE = 'accounting_native_purchase_review_context';
    public const PURCHASE_RESOURCES = ['purchases', 'purchase_items', 'purchase_supplies', 'purchase_payments'];
    // Logical restores change the database OID; recovery promotion changes the active WAL timeline.
    // The WAL filename identifies the active timeline without waiting for a checkpoint.
    public const POSTGRES_SERVER_IDENTITY = "(SELECT pg_catalog.md5('accounting.pg-database:' || system_identifier::text
        || ':' || db.oid::text || ':' || pg_catalog.left(
            pg_catalog.pg_walfile_name(pg_catalog.pg_current_wal_insert_lsn()), 8)
        )::uuid
        FROM pg_catalog.pg_control_system()
        JOIN pg_catalog.pg_database db ON db.datname = pg_catalog.current_database())";
    public const MAX_BYTES = 524288;
    private const TREASURY_FIELDS = [
        'version' => null, 'currency_type_id' => null, 'date' => null, 'direction' => null, 'exchange_rate' => null,
        'method' => [
            'catalog' => null, 'id' => null, 'collection_kind' => null,
            'currency_type_id' => null, 'cash_currency_type_id' => null, 'bank_account_id' => null,
        ],
        'reversal' => [
            'date' => null, 'reason' => null,
            'amounts' => [
                'version' => null,
                'values' => ['amount' => ['n' => null, 'd' => null], 'principal' => ['n' => null, 'd' => null], 'tax' => ['n' => null, 'd' => null]],
            ],
        ],
    ];
    private const TABLES = [
        'documents' => ['required' => ['id', 'state_type_id', 'total'], 'text' => 'id external_id user_id establishment_id fiscal_environment fiscal_emission_mode document_type_id series number control_number date_of_issue date_of_due state_type_id currency_type_id exchange_rate_sale exchange_rate_source exchange_rate_date total total_value total_igv total_taxes total_exonerated total_unaffected total_exportation total_discount total_charge', 'json' => ['issuer' => ['number'], 'customer' => ['number'], 'calculation_snapshot' => ['version', 'values']]],
        'purchases' => ['required' => ['id', 'state_type_id', 'total', 'deleted_at'], 'text' => 'id external_id user_id establishment_id supplier_id fiscal_environment document_type_id series number date_of_issue date_of_due state_type_id currency_type_id exchange_rate_sale exchange_rate_source exchange_rate_date total total_value total_igv total_taxes total_exonerated total_unaffected total_discount total_charge deleted_at', 'json' => ['supplier' => ['number'], 'calculation_snapshot' => ['version', 'values']]],
        'document_items' => ['required' => ['id', 'document_id', 'quantity'], 'text' => 'id document_id item_id affected_document_item_id quantity unit_value unit_price total_base_igv percentage_igv total_igv total_taxes total_value total_charge total_discount total affectation_igv_type_id', 'json' => ['item' => [], 'calculation_snapshot' => ['version', 'values']]],
        'purchase_items' => ['required' => ['id', 'purchase_id', 'quantity'], 'text' => 'id purchase_id item_id warehouse_id quantity unit_value unit_price total_base_igv percentage_igv total_igv total_taxes total_value total_charge total_discount total affectation_igv_type_id', 'json' => ['item' => [], 'calculation_snapshot' => ['version', 'values']]],
        'purchase_supplies' => ['required' => ['id', 'purchase_id', 'quantity', 'cost'], 'text' => 'id purchase_id supply_id quantity cost', 'json' => ['calculation_snapshot' => ['version', 'values']]],
        'document_payments' => ['required' => ['id', 'document_id', 'payment'], 'text' => 'id document_id date_of_payment payment original_amount tax_amount change currency_type_id exchange_rate exchange_rate_date exchange_rate_source receipt_parent_id reversed_at reversed_by payment_method_type_id', 'json' => ['payment_method_snapshot' => ['collection_kind', 'receipt_origin'], 'fiscal_context' => [], 'calculation_snapshot' => ['version', 'values']]],
        'purchase_payments' => ['required' => ['id', 'purchase_id', 'payment'], 'text' => 'id purchase_id date_of_payment payment payment_method_type_id', 'json' => ['calculation_snapshot' => ['version', 'values']]],
        'global_payments' => ['required' => ['id', 'payment_type', 'payment_id'], 'text' => 'id payment_type payment_id destination_type destination_id cash_session_id', 'json' => ['report_context' => ['version', 'currency_type_id', 'date', 'direction', 'reversal', 'exchange_rate']]],
        'document_emissions' => ['required' => ['id', 'document_id', 'status'], 'text' => 'id document_id status control_number', 'json' => ['payload' => [], 'response' => []]],
        'notes' => ['required' => ['id', 'document_id', 'affected_document_id'], 'text' => 'id document_id affected_document_id note_type_id', 'json' => ['data_affected_document' => [], 'effect_snapshot' => []]],
        'document_received_retentions' => ['required' => ['id', 'document_id', 'tax_kind', 'application_status'], 'text' => 'id document_id tax_kind application_status reversed_at amount applied_amount base taxable_base percentage exchange_rate', 'json' => ['input_snapshot' => [], 'fiscal_context' => [], 'calculation_snapshot' => ['version', 'values']]],
    ];
    private const FISCAL_TAX_TABLE = 'document_taxes';
    private const FISCAL_TAX_SPEC = [
        'required' => ['id', 'document_id', 'document_payment_id', 'tax_kind', 'code', 'base', 'amount', 'base_ves', 'amount_ves', 'percentage', 'calculation_snapshot'],
        'text' => 'id document_id document_payment_id tax_kind code base amount base_ves amount_ves percentage',
        'json' => ['calculation_snapshot' => ['version', 'values']],
    ];
    private const FISCAL_TAX_FRACTIONS = ['base', 'amount', 'base_ves', 'amount_ves', 'percentage'];
    private const FRACTIONS = [
        'quantity', 'cost', 'unit_value', 'unit_price', 'payment', 'original_amount',
        'tax_amount', 'change', 'exchange_rate', 'exchange_rate_sale', 'total', 'total_value',
        'total_base_igv', 'percentage_igv', 'total_igv', 'total_taxes', 'total_exonerated',
        'total_unaffected', 'total_exportation', 'total_discount', 'total_charge',
        'amount', 'applied_amount', 'base', 'taxable_base', 'percentage',
        'converted_principal', 'payment_adjustment', 'requested_amount', 'cash_adjustment',
    ];
    private const CHILDREN = [
        'documents' => ['document_items' => 'document_id', 'document_payments' => 'document_id', 'notes' => 'document_id'],
        'purchases' => ['purchase_items' => 'purchase_id', 'purchase_payments' => 'purchase_id'],
    ];
    public const STORAGE = [
        'accounting_native_capture_control', 'accounting_native_capture_heads',
        'accounting_native_outbox', 'accounting_native_pending', 'accounting_native_publish_state', 'accounting_native_inbox',
    ];

    public function supports(string $resource): bool
    {
        return isset(self::TABLES[$resource]) || $resource === self::FISCAL_TAX_TABLE;
    }

    /** The baseline uses the same bounded header fields as the capture trigger. */
    public function salesBaselineProjection(): string
    {
        return $this->projection('documents', 'd', $this->schema());
    }

    public function purchaseHeaderProjection(): string
    {
        return $this->projection('purchases', 'p', $this->schema());
    }

    public function salesPaymentBaselineProjections(): array
    {
        $columns = $this->schema();
        $parent = $this->paymentParentFields($columns);
        return [
            'payment' => $this->projection('document_payments', 'd', $columns),
            'parent' => "CASE WHEN p.id IS NULL THEN NULL ELSE $parent END",
        ];
    }

    public function purchasePaymentBaselineProjection(): string
    {
        return $this->projection('purchase_payments', 'd', $this->schema());
    }

    private function unavailable(): ApiProblem
    {
        return new ApiProblem('NATIVE_CAPTURE_SCHEMA', 'El esquema de captura nativa no conserva el contrato esperado.', 409);
    }

    private function schema(bool $fiscalTaxes = false): array
    {
        $specs = $fiscalTaxes ? self::TABLES + [self::FISCAL_TAX_TABLE => self::FISCAL_TAX_SPEC] : self::TABLES;
        $required = array_merge(array_keys($specs), self::STORAGE);
        if (DB::getDriverName() === 'pgsql') {
            $tables = DB::table('information_schema.tables')->where('table_schema', 'public')
                ->where('table_type', 'BASE TABLE')->whereIn('table_name', $required)->count();
            if ($tables !== count($required)) { throw $this->unavailable(); }
            $columns = DB::table('information_schema.columns')->where('table_schema', 'public')
                ->whereIn('table_name', array_keys($specs))->get(['table_name', 'column_name'])
                ->groupBy('table_name')->map(fn($rows) => $rows->pluck('column_name')->all())->all();
        } else {
            $tables = DB::table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA = DATABASE()')
                ->whereIn('TABLE_NAME', array_merge(array_keys(self::TABLES), self::STORAGE))->pluck('ENGINE', 'TABLE_NAME');
            if ($tables->count() !== count(self::TABLES) + count(self::STORAGE) || $tables->contains(fn($engine) => $engine !== 'InnoDB')) {
                throw $this->unavailable();
            }
            $columns = DB::table('information_schema.COLUMNS')->whereRaw('TABLE_SCHEMA = DATABASE()')
                ->whereIn('TABLE_NAME', array_keys(self::TABLES))->get(['TABLE_NAME', 'COLUMN_NAME'])
                ->groupBy('TABLE_NAME')->map(fn($rows) => $rows->pluck('COLUMN_NAME')->all())->all();
        }
        foreach ($specs as $table => $contract) {
            if (array_diff($contract['required'], $columns[$table] ?? [])) { throw $this->unavailable(); }
        }
        return $columns;
    }

    private function projection(string $table, string $row, array $columns): string
    {
        if (DB::getDriverName() === 'pgsql') {
            return $this->postgresProjection($table, $row, $columns[$table]);
        }
        $spec = self::TABLES[$table];
        $fields = [];
        foreach (explode(' ', $spec['text']) as $field) {
            if (in_array($field, $columns[$table], true)) {
                $fields[] = "'$field', CAST($row.`$field` AS CHAR CHARACTER SET utf8mb4)";
            }
        }
        foreach ($spec['json'] as $field => $paths) {
            if (!in_array($field, $columns[$table], true)) { continue; }
            $quoted = "$row.`$field`";
            $fields[] = "'{$field}_sha256', SHA2(CAST($quoted AS BINARY), 256)";
            foreach ($paths as $path) {
                // All dynamic names are from the contract above. Native JSON is data.
                if ($field === 'calculation_snapshot' && $path === 'values') {
                    $values = [];
                    foreach (self::FRACTIONS as $operand) {
                        $value = "JSON_EXTRACT($quoted, '$.values.$operand')";
                        $n = "JSON_UNQUOTE(JSON_EXTRACT($value, '$.n'))";
                        $d = "JSON_UNQUOTE(JSON_EXTRACT($value, '$.d'))";
                        $values[] = "'$operand', IF(BINARY $n REGEXP '^[-]?[0-9]{1,120}$' AND BINARY $d REGEXP '^[1-9][0-9]{0,119}$', JSON_OBJECT('n', $n, 'd', $d), NULL)";
                    }
                    $fields[] = "'{$field}_values', IF($quoted IS NULL, NULL, JSON_OBJECT(" . implode(', ', $values) . '))';
                    continue;
                }
                $value = "JSON_EXTRACT($quoted, '$.$path')";
                $scalar = "JSON_UNQUOTE($value)";
                $fields[] = "'{$field}_$path', IF(JSON_TYPE($value) IN ('STRING', 'INTEGER', 'DOUBLE', 'BOOLEAN') AND OCTET_LENGTH($scalar) <= 200, $scalar, NULL)";
            }
        }
        return 'JSON_OBJECT(' . implode(', ', $fields) . ')';
    }

    private function postgresProjection(string $table, string $row, array $columns, bool $treasury = false): string
    {
        $tax = $table === self::FISCAL_TAX_TABLE;
        $spec = $tax ? self::FISCAL_TAX_SPEC : self::TABLES[$table];
        $fields = [];
        foreach (explode(' ', $spec['text']) as $field) {
            if (in_array($field, $columns, true)) {
                $fields[] = "'$field', $row.\"$field\"::text";
            }
        }
        foreach ($spec['json'] as $field => $paths) {
            if (!in_array($field, $columns, true)) { continue; }
            $column = "$row.\"$field\"";
            $json = "($column::json)";
            $fields[] = "'{$field}_sha256', encode(sha256(convert_to($column::text, 'UTF8')), 'hex')";
            foreach ($paths as $path) {
                if ($field === 'calculation_snapshot' && $path === 'values') {
                    $values = [];
                    foreach (($tax ? self::FISCAL_TAX_FRACTIONS : self::FRACTIONS) as $operand) {
                        $n = "($json #>> '{values,$operand,n}')";
                        $d = "($json #>> '{values,$operand,d}')";
                        $values[] = "'$operand', CASE WHEN $n ~ '^[-]?[0-9]{1,120}$' AND $d ~ '^[1-9][0-9]{0,119}$' "
                            ."THEN json_build_object('n', $n, 'd', $d) END";
                    }
                    $fields[] = "'{$field}_values', CASE WHEN $column IS NOT NULL THEN json_build_object("
                        .implode(', ', $values).') END';
                    continue;
                }
                $scalar = "($json ->> '$path')";
                $fields[] = "'{$field}_$path', CASE WHEN json_typeof($json -> '$path') IN ('string', 'number', 'boolean') "
                    ."AND octet_length(convert_to($scalar, 'UTF8')) <= 200 THEN $scalar END";
            }
        }
        if ($treasury && $table === 'global_payments') {
            $fields[] = "'treasury_context', ".$this->postgresTreasuryObject("($row.report_context::json)", self::TREASURY_FIELDS);
        }
        return 'json_build_object('.implode(', ', $fields).')';
    }

    private function postgresTreasuryObject(string $source, array $spec): string
    {
        $fields = [];
        foreach ($spec as $key => $nested) {
            $value = "($source -> '$key')";
            $expression = $nested === null
                ? "CASE WHEN json_typeof($value) IN ('string', 'number', 'boolean') AND octet_length($value::text) <= 200 THEN $value END"
                : $this->postgresTreasuryObject($value, $nested);
            $fields[] = "'$key', $expression";
        }
        return "CASE WHEN json_typeof($source) = 'object' THEN json_build_object(".implode(', ', $fields).') END';
    }

    public function validTreasuryImage(?object $image): bool
    {
        return $image === null || (property_exists($image, 'treasury_context')
            && $this->validTreasuryObject($image->treasury_context, self::TREASURY_FIELDS));
    }

    private function validTreasuryObject(mixed $value, array $spec): bool
    {
        if ($value === null) { return true; }
        if (!$value instanceof \stdClass || count(get_object_vars($value)) !== count($spec)) { return false; }
        foreach ($spec as $key => $nested) {
            if (!property_exists($value, $key)) { return false; }
            $field = $value->$key;
            if ($nested === null ? ($field !== null && !is_scalar($field)) : !$this->validTreasuryObject($field, $nested)) {
                return false;
            }
        }
        return true;
    }

    private function cascades(string $table, array $columns): string
    {
        $children = self::CHILDREN[$table] ?? [];
        if (!$children) { return 'JSON_OBJECT()'; }
        $actual = DB::table('information_schema.REFERENTIAL_CONSTRAINTS as r')
            ->join('information_schema.KEY_COLUMN_USAGE as k', function ($join) {
                $join->on('r.CONSTRAINT_SCHEMA', '=', 'k.CONSTRAINT_SCHEMA')
                    ->on('r.CONSTRAINT_NAME', '=', 'k.CONSTRAINT_NAME')->on('r.TABLE_NAME', '=', 'k.TABLE_NAME');
            })->whereRaw('r.CONSTRAINT_SCHEMA = DATABASE()')->where('r.DELETE_RULE', 'CASCADE')
            ->where('k.REFERENCED_TABLE_NAME', $table)->get(['k.TABLE_NAME', 'k.COLUMN_NAME', 'k.REFERENCED_COLUMN_NAME']);
        $fields = [];
        foreach ($actual as $relationship) {
            $child = $relationship->TABLE_NAME;
            $parent = $relationship->COLUMN_NAME;
            // Undeclared cascades from other functional areas are not part of this row contract.
            if (($children[$child] ?? null) !== $parent || $relationship->REFERENCED_COLUMN_NAME !== 'id') { continue; }
            $projection = $this->projection($child, 'c', $columns);
            $fields[$child] = "'$child', (SELECT COALESCE(JSON_ARRAYAGG($projection), JSON_ARRAY()) FROM `$child` c WHERE c.`$parent` = OLD.id FOR UPDATE)";
        }
        ksort($fields);
        return 'JSON_OBJECT(' . implode(', ', $fields) . ')';
    }

    /** Context only: the row's owner is resolved at capture time on this connection. */
    private function paymentParentImage(string $payment, array $columns): string
    {
        $image = $this->paymentParentFields($columns);
        return '(SELECT ' . $image . ' FROM documents p WHERE p.id = ' . $payment . '.document_id LOCK IN SHARE MODE)';
    }

    private function paymentParentFields(array $columns): string
    {
        $fields = [];
        $postgres = DB::getDriverName() === 'pgsql';
        foreach (['id', 'external_id', 'series', 'number', 'date_of_issue'] as $field) {
            if (in_array($field, $columns['documents'], true)) {
                $fields[] = $postgres ? "'$field', p.\"$field\"::text" : "'$field', CAST(p.`$field` AS CHAR CHARACTER SET utf8mb4)";
            }
        }
        if ($postgres && in_array('issuer', $columns['documents'], true)) {
            $number = "(p.issuer::json ->> 'number')";
            $fields[] = "'issuer_number', CASE WHEN json_typeof(p.issuer::json -> 'number') = 'string' "
                ."AND octet_length(convert_to($number, 'UTF8')) <= 200 THEN $number END";
        } elseif (in_array('issuer', $columns['documents'], true)) {
            $number = "JSON_UNQUOTE(JSON_EXTRACT(p.issuer, '$.number'))";
            $fields[] = "'issuer_number', IF(JSON_TYPE(JSON_EXTRACT(p.issuer, '$.number')) = 'STRING' AND OCTET_LENGTH($number) <= 200, $number, NULL)";
        }
        return ($postgres ? 'json_build_object(' : 'JSON_OBJECT(').implode(', ', $fields).')';
    }

    private function purchaseReviewImage(string $nativeId, string $externalId): string
    {
        return "(SELECT JSON_OBJECT('purchase_id', CAST(c.native_id AS CHAR CHARACTER SET utf8mb4),
            'purchase_external_id', c.native_external_id, 'claim_event_id', c.claim_event_id,
            'claim_event_hash', c.claim_event_hash, 'reviewed_revision', CAST(c.reviewed_revision AS CHAR CHARACTER SET utf8mb4))
            FROM " . self::PURCHASE_REVIEW_TABLE . " c WHERE c.native_id = $nativeId AND c.epoch = capture_epoch AND BINARY c.native_external_id = BINARY $externalId LOCK IN SHARE MODE)";
    }

    public function definitions(bool $paymentContext = false, bool $purchaseReview = false, bool $treasury = false, bool $fiscalTaxes = false): array
    {
        if ($fiscalTaxes && (!$treasury || DB::getDriverName() !== 'pgsql')) { throw $this->unavailable(); }
        $columns = $this->schema($fiscalTaxes);
        if (DB::getDriverName() === 'pgsql') {
            if ($purchaseReview && (!$paymentContext || !DB::getSchemaBuilder()->hasTable(self::PURCHASE_REVIEW_TABLE)
                || !in_array('external_id', $columns['purchases'], true))) {
                throw $this->unavailable();
            }
            if ($treasury && (!$purchaseReview || !in_array('report_context', $columns['global_payments'], true))) {
                throw $this->unavailable();
            }
            return $this->postgresDefinitions($columns, $paymentContext, $purchaseReview, $treasury);
        }
        if ($treasury) { throw $this->unavailable(); }
        if ($purchaseReview && (!$paymentContext ||
            DB::table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA = DATABASE()')
                ->where('TABLE_NAME', self::PURCHASE_REVIEW_TABLE)->value('ENGINE') !== 'InnoDB' ||
            !in_array('external_id', $columns['purchases'], true))) {
            throw $this->unavailable();
        }
        $result = [];
        foreach (self::TABLES as $table => $contract) {
            foreach (['INSERT' => 'insert', 'UPDATE' => 'update', 'DELETE' => 'delete'] as $event => $action) {
                $parentDelete = $action === 'delete' && isset(self::CHILDREN[$table]);
                $timing = $parentDelete ? 'BEFORE' : 'AFTER';
                $ref = $action === 'delete' ? 'OLD' : 'NEW';
                $before = $action === 'insert' ? 'NULL' : $this->projection($table, 'OLD', $columns);
                $after = $action === 'delete' ? 'NULL' : $this->projection($table, 'NEW', $columns);
                $children = $parentDelete ? $this->cascades($table, $columns) : 'JSON_OBJECT()';
                $check = $action === 'update' ? "IF OLD.id <> NEW.id THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Accounting capture: immutable native primary key'; END IF;" : '';
                $limit = self::MAX_BYTES;
                $version = self::VERSION;
                $parentDeclarations = $parentReads = $parentEvidence = $contextFinish = '';
                if ($paymentContext && $table === 'document_payments') {
                    $version = self::PAYMENT_CONTEXT_VERSION;
                    $parentDeclarations = " DECLARE before_parent LONGTEXT;\n DECLARE after_parent LONGTEXT;\n";
                    $parentBefore = $action === 'insert' ? 'NULL' : $this->paymentParentImage('OLD', $columns);
                    $parentAfter = $action === 'delete' ? 'NULL' : $this->paymentParentImage('NEW', $columns);
                    $parentReads = "   SET before_parent = $parentBefore;\n   SET after_parent = $parentAfter;\n";
                    $parentEvidence = ", 'payment_parents', JSON_OBJECT('before', CAST(before_parent AS JSON), 'after', CAST(after_parent AS JSON))";
                }
                if ($purchaseReview && in_array($table, self::PURCHASE_RESOURCES, true)) {
                    $version = self::PURCHASE_REVIEW_VERSION;
                    $parentDeclarations = " DECLARE before_review LONGTEXT;\n DECLARE after_review LONGTEXT;\n";
                    if ($table === 'purchases') {
                        $reviewBefore = $action === 'insert' ? 'NULL' : $this->purchaseReviewImage('OLD.id', 'OLD.external_id');
                        $reviewAfter = $action === 'delete' ? 'NULL' : $this->purchaseReviewImage('NEW.id', 'NEW.external_id');
                        if ($action === 'insert') {
                            $reviewAfter = 'NULL';
                            $contextFinish = '   DELETE FROM ' . self::PURCHASE_REVIEW_TABLE . " WHERE native_id = NEW.id;\n";
                        } elseif ($action === 'delete') {
                            $contextFinish = '   DELETE FROM ' . self::PURCHASE_REVIEW_TABLE . " WHERE native_id = OLD.id;\n";
                        } else {
                            $changed = 'NOT (BINARY OLD.external_id <=> BINARY NEW.external_id) OR NEW.deleted_at IS NOT NULL';
                            $reviewAfter = "IF($changed, NULL, $reviewAfter)";
                            $contextFinish = '   IF ' . $changed . ' THEN DELETE FROM ' . self::PURCHASE_REVIEW_TABLE . " WHERE native_id = NEW.id; END IF;\n";
                        }
                    } else {
                        // Resolve both native parents before consulting the decision projection.
                        // An update can reassign a child; acquire both parent locks by ID.
                        $parentDeclarations .= " DECLARE old_generation CHAR(36);\n DECLARE new_generation CHAR(36);\n";
                        $old = "SET old_generation = (SELECT p.external_id FROM purchases p WHERE p.id = OLD.purchase_id AND p.deleted_at IS NULL LOCK IN SHARE MODE);";
                        $new = "SET new_generation = (SELECT p.external_id FROM purchases p WHERE p.id = NEW.purchase_id AND p.deleted_at IS NULL LOCK IN SHARE MODE);";
                        $parentReads = match ($action) {
                            'insert' => "   $new\n",
                            'delete' => "   $old\n",
                            'update' => "   IF OLD.purchase_id <= NEW.purchase_id THEN $old $new ELSE $new $old END IF;\n",
                        };
                        $reviewBefore = $action === 'insert' ? 'NULL' : $this->purchaseReviewImage('OLD.purchase_id', 'old_generation');
                        $reviewAfter = $action === 'delete' ? 'NULL' : $this->purchaseReviewImage('NEW.purchase_id', 'new_generation');
                    }
                    $parentReads .= "   SET before_review = $reviewBefore;\n   SET after_review = $reviewAfter;\n";
                    $parentEvidence = ", 'purchase_reviews', JSON_OBJECT('before', CAST(before_review AS JSON), 'after', CAST(after_review AS JSON))";
                }
                $body = <<<SQL
BEGIN
 DECLARE control_id TINYINT UNSIGNED;
 DECLARE capture_epoch CHAR(36);
 DECLARE capture_server CHAR(36);
 DECLARE before_row LONGTEXT;
 DECLARE after_row LONGTEXT;
 DECLARE event_body LONGTEXT;
 DECLARE event_identifier CHAR(36);
{$parentDeclarations} SELECT id, epoch, server_uuid INTO control_id, capture_epoch, capture_server FROM accounting_native_capture_control WHERE id = 1 LOCK IN SHARE MODE;
 IF control_id IS NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Accounting capture: control row missing'; END IF;
 IF capture_epoch IS NOT NULL THEN
  IF NOT (capture_server <=> @@server_uuid) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Accounting capture: restored source needs review'; END IF;
  $check
  SET before_row = $before;
  SET after_row = $after;
  IF NOT (BINARY before_row <=> BINARY after_row) THEN
{$parentReads}   SET event_body = JSON_OBJECT('before', CAST(before_row AS JSON), 'after', CAST(after_row AS JSON), 'cascaded_children', $children{$parentEvidence});
{$contextFinish}   IF OCTET_LENGTH(event_body) > $limit THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Accounting capture: native event exceeds retained scope'; END IF;
   INSERT INTO accounting_native_capture_heads (epoch, resource_table, native_id, revision)
    VALUES (capture_epoch, '$table', $ref.id, 1) ON DUPLICATE KEY UPDATE revision = revision + 1;
   SET event_identifier = UUID();
   INSERT INTO accounting_native_outbox (event_uuid, epoch, resource_table, native_id, revision, action, contract_version, body, recorded_at)
    SELECT event_identifier, capture_epoch, '$table', $ref.id, revision, '$action', $version, CAST(event_body AS JSON), UTC_TIMESTAMP(6)
    FROM accounting_native_capture_heads WHERE epoch = capture_epoch AND resource_table = '$table' AND native_id = $ref.id;
   INSERT INTO accounting_native_pending (epoch, outbox_id)
    SELECT capture_epoch, id FROM accounting_native_outbox WHERE event_uuid = event_identifier;
  END IF;
 END IF;
END
SQL;
                $result["acct_capture_{$table}_$action"] = ['table' => $table, 'event' => $event, 'timing' => $timing, 'body' => $body];
            }
        }
        return $result;
    }

    private function postgresDefinitions(array $columns, bool $paymentContext, bool $purchaseReview, bool $treasury): array
    {
        $cascades = [];
        foreach (DB::select("SELECT parent.relname AS parent, child.relname AS child, col.attname AS field
            FROM pg_constraint fk JOIN pg_class parent ON parent.oid = fk.confrelid
            JOIN pg_class child ON child.oid = fk.conrelid
            JOIN pg_attribute col ON col.attrelid = child.oid AND col.attnum = fk.conkey[1]
            JOIN pg_attribute pk ON pk.attrelid = parent.oid AND pk.attnum = fk.confkey[1]
            WHERE fk.contype = 'f' AND fk.confdeltype = 'c' AND cardinality(fk.conkey) = 1
                AND fk.connamespace = 'public'::regnamespace AND parent.relnamespace = 'public'::regnamespace AND pk.attname = 'id'") as $fk) {
            if ((self::CHILDREN[$fk->parent][$fk->child] ?? null) === $fk->field) {
                $cascades[$fk->parent][$fk->child] = $fk->field;
            }
        }
        $result = [];
        foreach (array_keys(self::TABLES + array_intersect_key($columns, [self::FISCAL_TAX_TABLE => true])) as $table) {
            foreach (['insert', 'update', 'delete'] as $action) {
                $treasuryEvent = $treasury && $table === 'global_payments';
                $before = $action === 'insert' ? 'NULL' : $this->postgresProjection($table, 'OLD', $columns[$table], $treasury);
                $after = $action === 'delete' ? 'NULL' : $this->postgresProjection($table, 'NEW', $columns[$table], $treasury);
                $parentDelete = $action === 'delete' && isset(self::CHILDREN[$table]);
                $children = $skip = [];
                if ($action === 'delete') {
                    foreach ($cascades as $parent => $relations) {
                        if (isset($relations[$table])) {
                            $field = $relations[$table];
                            $skip[] = "IF OLD.$field IS NOT NULL AND NOT EXISTS (SELECT 1 FROM public.$parent p WHERE p.id = OLD.$field) THEN RETURN OLD; END IF;";
                        }
                    }
                    foreach ($cascades[$table] ?? [] as $child => $field) {
                        $image = $this->projection($child, 'c', $columns);
                        $children[$child] = "'$child', (SELECT COALESCE(json_agg(image ORDER BY id), '[]'::json) "
                            ."FROM (SELECT id, $image AS image FROM public.$child c WHERE c.$field = OLD.id FOR UPDATE) locked)";
                    }
                }
                ksort($children);
                $childrenSql = 'json_build_object('.implode(', ', $children).')';
                $skipSql = implode("\n", $skip);
                $check = $action === 'update' ? "IF OLD.id IS DISTINCT FROM NEW.id THEN RAISE EXCEPTION USING ERRCODE = '45000', MESSAGE = 'Accounting capture: immutable native primary key'; END IF;" : '';
                [$version, $contextLocks, $contextFields, $contextFinish] =
                    $this->postgresContext($table, $action, $columns, $paymentContext, $purchaseReview);
                if ($treasuryEvent) { $version = self::TREASURY_CONTEXT_VERSION; }
                if ($table === self::FISCAL_TAX_TABLE) { $version = self::FISCAL_TAX_CONTEXT_VERSION; }
                if ($treasury && in_array($table, ['global_payments', 'document_payments', 'purchase_payments', self::FISCAL_TAX_TABLE], true)) {
                    // Record transaction membership without acquiring locks from a movement back to its payment.
                    $contextFields .= ", 'treasury_xid', pg_catalog.pg_current_xact_id()::text";
                }
                if ($treasury && $table === 'document_payments' && $action === 'insert'
                    && in_array('payment_method_snapshot', $columns[$table], true)) {
                    $contextFields .= ", 'treasury_receipt_derived', COALESCE(json_typeof(NEW.payment_method_snapshot::json -> 'receipt_origin') <> 'null', false)";
                }
                if ($treasury && $table === 'purchase_payments' && $action === 'insert'
                    && in_array('currency_type_id', $columns['purchases'], true)) {
                    $contextFields .= ", 'treasury_purchase_currency', (SELECT p.currency_type_id::text
                        FROM public.purchases p WHERE p.id = NEW.purchase_id AND p.deleted_at IS NULL)";
                }
                $append = $this->postgresAppend($table, $action, $version);
                $limit = self::MAX_BYTES;
                $identity = self::POSTGRES_SERVER_IDENTITY;
                $fiscalFilter = $table === self::FISCAL_TAX_TABLE
                    ? " AND (before_row ->> 'tax_kind' = 'IGTF' OR after_row ->> 'tax_kind' = 'IGTF')" : '';
                $body = <<<SQL
SELECT epoch, server_uuid INTO capture_epoch, capture_server
FROM public.accounting_native_capture_control WHERE id = 1 FOR SHARE;
IF NOT FOUND THEN RAISE EXCEPTION USING ERRCODE = '45000', MESSAGE = 'Accounting capture: control row missing'; END IF;
IF capture_epoch IS NOT NULL THEN
    IF capture_server IS DISTINCT FROM ($identity) THEN
        RAISE EXCEPTION USING ERRCODE = '45000', MESSAGE = 'Accounting capture: restored source needs review';
    END IF;
    $check
    $skipSql
    before_row := $before;
    after_row := $after;
    IF before_row::text IS DISTINCT FROM after_row::text$fiscalFilter THEN
        $contextLocks
        event_body := json_build_object('before', before_row, 'after', after_row, 'cascaded_children', $childrenSql$contextFields);
        $contextFinish
        IF octet_length(event_body::text) > $limit THEN
            RAISE EXCEPTION USING ERRCODE = '45000', MESSAGE = 'Accounting capture: native event exceeds retained scope';
        END IF;
        $append
    END IF;
END IF;
SQL;
                $result["acct_capture_{$table}_$action"] = [
                    'table' => $table, 'event' => strtoupper($action), 'timing' => $parentDelete ? 'BEFORE' : 'AFTER',
                    'body' => $body,
                    'declarations' => 'capture_epoch uuid; capture_server uuid; before_row json; after_row json; event_body json;',
                ];
            }
        }
        return $result;
    }

    private function postgresContext(string $table, string $action, array $columns, bool $paymentContext, bool $purchaseReview): array
    {
        $refs = ['before' => $action === 'insert' ? null : 'OLD', 'after' => $action === 'delete' ? null : 'NEW'];
        $locks = $finish = '';
        if ($paymentContext && $table === 'document_payments') {
            $image = $this->paymentParentFields($columns);
            $fields = [];
            foreach ($refs as $side => $row) {
                $fields[] = "'$side', ".($row === null ? 'NULL' :
                    "(SELECT $image FROM public.documents p WHERE p.id = $row.document_id FOR SHARE)");
            }
            return [self::PAYMENT_CONTEXT_VERSION, '', ", 'payment_parents', json_build_object(".implode(', ', $fields).')', ''];
        }
        if (!$purchaseReview || !in_array($table, self::PURCHASE_RESOURCES, true)) {
            return [self::VERSION, '', '', ''];
        }

        $context = self::PURCHASE_REVIEW_TABLE;
        $fields = [];
        if ($table !== 'purchases') {
            $parents = implode(', ', array_map(static fn ($row) => "$row.purchase_id", array_filter($refs)));
            $locks = "PERFORM p.id FROM public.purchases p WHERE p.id IN ($parents) ORDER BY p.id FOR SHARE;";
        }
        $changed = 'OLD.external_id IS DISTINCT FROM NEW.external_id OR NEW.deleted_at IS NOT NULL';
        foreach ($refs as $side => $row) {
            $value = 'NULL';
            if ($row !== null && !($table === 'purchases' && $action === 'insert')) {
                $id = $table === 'purchases' ? "$row.id" : "$row.purchase_id";
                $generation = $table === 'purchases' ? "$row.external_id::text" :
                    "(SELECT p.external_id::text FROM public.purchases p WHERE p.id = $id AND p.deleted_at IS NULL)";
                $value = "(SELECT json_build_object('purchase_id', c.native_id::text, 'purchase_external_id', c.native_external_id,
                    'claim_event_id', c.claim_event_id, 'claim_event_hash', c.claim_event_hash, 'reviewed_revision', c.reviewed_revision::text)
                    FROM public.$context c WHERE c.native_id = $id AND c.epoch = capture_epoch
                    AND c.native_external_id::text = $generation FOR SHARE)";
                if ($table === 'purchases' && $side === 'after') {
                    $value = "CASE WHEN NOT ($changed) THEN $value END";
                }
            }
            $fields[] = "'$side', $value";
        }
        if ($table === 'purchases') {
            $ref = $action === 'delete' ? 'OLD' : 'NEW';
            $finish = "DELETE FROM public.$context WHERE native_id = $ref.id;";
            if ($action === 'update') {
                $finish = "IF $changed THEN $finish END IF;";
            }
        }
        return [self::PURCHASE_REVIEW_VERSION, $locks, ", 'purchase_reviews', json_build_object(".implode(', ', $fields).')', $finish];
    }

    private function postgresAppend(string $table, string $action, int $version): string
    {
        $ref = $action === 'delete' ? 'OLD' : 'NEW';
        return <<<SQL
WITH next_revision AS (
    INSERT INTO public.accounting_native_capture_heads AS head (epoch, resource_table, native_id, revision)
    VALUES (capture_epoch, '$table', $ref.id, 1)
    ON CONFLICT (epoch, resource_table, native_id) DO UPDATE SET revision = head.revision + 1
    RETURNING revision
), new_event AS (
    INSERT INTO public.accounting_native_outbox
        (event_uuid, epoch, resource_table, native_id, revision, action, contract_version, body, recorded_at)
    SELECT gen_random_uuid(), capture_epoch, '$table', $ref.id, revision, '$action', $version,
           event_body, timezone('UTC', clock_timestamp())
    FROM next_revision
    RETURNING id
)
INSERT INTO public.accounting_native_pending (epoch, outbox_id)
SELECT capture_epoch, id FROM new_event;
SQL;
    }

    public function install(bool $paymentContext = false, bool $purchaseReview = false, bool $treasury = false, bool $fiscalTaxes = false): void
    {
        $expected = $this->definitions($paymentContext, $purchaseReview, $treasury, $fiscalTaxes);
        $actual = $this->installed($expected);
        foreach ($expected as $name => $def) {
            if ($this->matches($actual->get($name), $def)) { continue; }
            if (DB::getDriverName() === 'pgsql') {
                PostgresIntegrity::drop($def['table'], $name);
                PostgresIntegrity::install($def['table'], $name, $def['event'], $def['body'], $def['declarations'], $def['timing']);
                continue;
            }
            DB::unprepared("DROP TRIGGER IF EXISTS `$name`");
            DB::unprepared("CREATE TRIGGER `$name` {$def['timing']} {$def['event']} ON `{$def['table']}` FOR EACH ROW {$def['body']}");
        }
    }

    public function withInstallationLock(callable $work, bool $lockFiscalSources = false): mixed
    {
        if (DB::getDriverName() === 'pgsql') {
            return DB::transaction(function () use ($work, $lockFiscalSources) {
                // REPEATABLE READ must acquire its snapshot after the source tables are locked.
                if ($lockFiscalSources) { $this->lockCaptureTablesForUpgrade(true); }
                $held = DB::selectOne("SELECT pg_try_advisory_xact_lock(hashtextextended('acct:native:' || current_database(), 0)) AS held", [], false)->held;
                if (!$held) {
                    throw new ApiProblem('NATIVE_CAPTURE_CONFIGURATION_BUSY', 'Otra tarea está configurando la captura nativa. Vuelve a intentarlo.', 409);
                }
                return $work();
            });
        }
        $lock = "CONCAT('acct:native:', SHA1(DATABASE()))";
        $held = DB::selectOne("SELECT GET_LOCK($lock, 10) AS held", [], false)->held ?? null;
        if ((int) $held !== 1) {
            throw new ApiProblem('NATIVE_CAPTURE_CONFIGURATION_BUSY', 'Otra tarea está configurando la captura nativa. Vuelve a intentarlo.', 409);
        }
        try {
            return $work();
        } finally {
            DB::selectOne("SELECT RELEASE_LOCK($lock)", [], false);
        }
    }

    public function changePaymentContextWhenInactive(bool $enabled): void
    {
        $this->changeInactiveProfile($enabled ? self::PAYMENT_CONTEXT_VERSION : self::VERSION, !$enabled);
    }

    public function changePurchaseReviewWhenInactive(bool $enabled): void
    {
        $this->changeInactiveProfile($enabled ? self::PURCHASE_REVIEW_VERSION : self::PAYMENT_CONTEXT_VERSION, !$enabled);
    }

    public function lockCaptureTablesForUpgrade(bool $requireFiscalTaxes = false): void
    {
        $tables = array_keys(self::TABLES);
        if ($requireFiscalTaxes || DB::getSchemaBuilder()->hasTable(self::FISCAL_TAX_TABLE)) { $tables[] = self::FISCAL_TAX_TABLE; }
        $tables = implode(', ', array_map(fn($table) => 'public.' . $table, $tables));
        DB::statement("LOCK TABLE $tables IN ACCESS EXCLUSIVE MODE NOWAIT");
    }

    public function changeTreasuryContextWhenInactive(bool $enabled): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $this->changeInactiveProfile($enabled ? self::TREASURY_CONTEXT_VERSION : self::PURCHASE_REVIEW_VERSION, !$enabled);
        }
    }

    private function changeInactiveProfile(int $requested, bool $restoring): void
    {
        $this->withInstallationLock(function () use ($requested, $restoring) {
            $control = DB::table('accounting_native_capture_control')->where('id', 1)->first();
            if (!$control) { throw $this->unavailable(); }
            if ($control->epoch !== null) {
                $actual = $this->installedProfile();
                if ($actual['hash'] !== $control->contract_hash) { throw $this->unavailable(); }
                if ($restoring && $actual['version'] > $requested) {
                    throw new \RuntimeException('Conserva la época activa y su contexto antes de revertir la configuración.');
                }
                return;
            }
            foreach (array_slice(self::STORAGE, 1) as $table) {
                if (DB::table($table)->exists()) {
                    throw $this->unavailable();
                }
            }
            if (DB::getDriverName() === 'pgsql' &&
                $this->installed(array_fill_keys($this->fiscalTaxTriggerNames(), null))->isNotEmpty()) {
                throw $this->unavailable();
            }
            $this->install($requested >= self::PAYMENT_CONTEXT_VERSION, $requested >= self::PURCHASE_REVIEW_VERSION,
                $requested === self::TREASURY_CONTEXT_VERSION);
            $this->fingerprint();
        });
    }

    public function fingerprint(): string
    {
        return $this->installedProfile()['hash'];
    }

    public function installedProfile(): array
    {
        $original = $this->definitions();
        $taxNames = DB::getDriverName() === 'pgsql' ? $this->fiscalTaxTriggerNames() : [];
        $actual = $this->installed($original + array_fill_keys($taxNames, null));
        if ($taxNames && $actual->only($taxNames)->isNotEmpty()) {
            $fiscal = $this->definitions(true, true, true, true);
            if ($actual->count() === count($fiscal) && $this->matchesAll($fiscal, $actual)) {
                return ['version' => self::FISCAL_TAX_CONTEXT_VERSION, 'hash' => ReconciliationHash::content($fiscal)];
            }
            throw $this->unavailable();
        }
        if ($actual->count() !== count($original)) { throw $this->unavailable(); }
        if ($this->matchesAll($original, $actual)) {
            return ['version' => self::VERSION, 'hash' => ReconciliationHash::content($original)];
        }
        $payments = $this->definitions(true);
        if ($this->matchesAll($payments, $actual)) {
            return ['version' => self::PAYMENT_CONTEXT_VERSION, 'hash' => ReconciliationHash::content($payments)];
        }
        $purchases = $this->definitions(true, true);
        if ($this->matchesAll($purchases, $actual)) {
            return ['version' => self::PURCHASE_REVIEW_VERSION, 'hash' => ReconciliationHash::content($purchases)];
        }
        if (DB::getDriverName() === 'pgsql') {
            $treasury = $this->definitions(true, true, true);
            if ($this->matchesAll($treasury, $actual)) {
                return ['version' => self::TREASURY_CONTEXT_VERSION, 'hash' => ReconciliationHash::content($treasury)];
            }
        }
        throw $this->unavailable();
    }

    public function retentionOpeningProjections(): array
    {
        $columns = $this->schema(true);
        return [
            'documents' => $this->postgresProjection('documents', 'd', $columns['documents']),
            'document_received_retentions' => $this->postgresProjection('document_received_retentions', 'r',
                $columns['document_received_retentions']),
        ];
    }

    public function fiscalTaxBaselineProjection(): string
    {
        $columns = $this->schema(true);
        if (!in_array('receipt_parent_id', $columns['document_payments'], true)) { throw $this->unavailable(); }
        $tax = $this->postgresProjection(self::FISCAL_TAX_TABLE, 't', $columns[self::FISCAL_TAX_TABLE]);
        $payment = $this->postgresProjection('document_payments', 'q', $columns['document_payments']);
        $owner = $this->paymentParentFields($columns);
        $movement = $this->postgresProjection('global_payments', 'g', $columns['global_payments'], true);
        $type = DB::getPdo()->quote(NativePaymentMovement::TYPES['sales']);
        $exactBase = 'NULL';
        if (in_array('calculation_snapshot', $columns['document_payments'], true)) {
            $n = "(q.calculation_snapshot::json #>> '{values,tax_base_exact,n}')";
            $d = "(q.calculation_snapshot::json #>> '{values,tax_base_exact,d}')";
            $exactBase = "CASE WHEN $n ~ '^[0-9]{1,120}$' AND $d ~ '^[1-9][0-9]{0,119}$' THEN json_build_object('n', $n, 'd', $d) END";
        }
        $ownerImage = "CASE WHEN p.id IS NULL THEN NULL ELSE $owner END";
        return "json_build_object(
            'tax', $tax,
            'receipt', (SELECT json_build_object('payment', $payment, 'owner', $ownerImage, 'tax_base_exact', $exactBase)
                FROM public.document_payments q LEFT JOIN public.documents p ON p.id = q.document_id
                WHERE q.id = t.document_payment_id),
            'applications', (SELECT COALESCE(json_agg(image ORDER BY id), '[]'::json) FROM (
                SELECT q.id, json_build_object('payment', $payment, 'owner', $ownerImage, 'has_movement',
                    EXISTS (SELECT 1 FROM public.global_payments g WHERE g.payment_type = $type AND g.payment_id = q.id)) AS image
                FROM public.document_payments q LEFT JOIN public.documents p ON p.id = q.document_id
                WHERE q.receipt_parent_id = t.document_payment_id ORDER BY q.id LIMIT 2) children),
            'movements', (SELECT COALESCE(json_agg(image ORDER BY id), '[]'::json) FROM (
                SELECT g.id, $movement AS image FROM public.global_payments g
                WHERE g.payment_type = $type AND g.payment_id = t.document_payment_id ORDER BY g.id LIMIT 2) cash_rows)
        )";
    }

    public function validFiscalTaxImage(?object $image): bool
    {
        if ($image === null) { return true; }
        $fields = array_fill_keys(explode(' ', self::FISCAL_TAX_SPEC['text']), true)
            + ['calculation_snapshot_sha256' => true, 'calculation_snapshot_version' => true, 'calculation_snapshot_values' => true];
        if (array_diff_key($fields, (array) $image) || array_diff_key((array) $image, $fields)) { return false; }
        foreach (['id', 'document_id', 'document_payment_id'] as $key) {
            if ($key === 'document_payment_id' && $image->$key === null) { continue; }
            if (!is_string($image->$key) || !preg_match('/^[1-9][0-9]{0,18}$/D', $image->$key)) { return false; }
        }
        foreach (['tax_kind', 'code', 'calculation_snapshot_version'] as $key) {
            if ($image->$key !== null && (!is_string($image->$key) || strlen($image->$key) > 200)) { return false; }
        }
        if ($image->calculation_snapshot_sha256 !== null && (!is_string($image->calculation_snapshot_sha256) ||
            !preg_match('/^[a-f0-9]{64}$/D', $image->calculation_snapshot_sha256))) { return false; }
        $values = $image->calculation_snapshot_values;
        if ($values !== null && (!$values instanceof \stdClass ||
            count(get_object_vars($values)) !== count(self::FISCAL_TAX_FRACTIONS))) { return false; }
        foreach (self::FISCAL_TAX_FRACTIONS as $operand) {
            $decimal = $image->$operand;
            if ($decimal !== null && (!is_string($decimal) || !preg_match('/^-?[0-9]{1,120}(?:\.[0-9]{1,120})?$/D', $decimal))) { return false; }
            if ($values === null) { continue; }
            if (!property_exists($values, $operand)) { return false; }
            $fraction = $values->$operand;
            if ($fraction !== null && (!$fraction instanceof \stdClass || count(get_object_vars($fraction)) !== 2 ||
                !is_string($fraction->n ?? null) || !preg_match('/^-?[0-9]{1,120}$/D', $fraction->n) ||
                !is_string($fraction->d ?? null) || !preg_match('/^[1-9][0-9]{0,119}$/D', $fraction->d))) { return false; }
        }
        return true;
    }

    private function fiscalTaxTriggerNames(): array
    {
        return array_map(fn($action) => 'acct_capture_' . self::FISCAL_TAX_TABLE . '_' . $action, ['insert', 'update', 'delete']);
    }

    private function matchesAll(array $expected, \Illuminate\Support\Collection $actual): bool
    {
        foreach ($expected as $name => $def) {
            if (!$this->matches($actual->get($name), $def)) { return false; }
        }
        return true;
    }

    private function installed(array $expected): \Illuminate\Support\Collection
    {
        if (DB::getDriverName() === 'pgsql') {
            return collect(DB::select("SELECT t.tgname AS name, c.relname AS table_name, t.tgtype AS kind, p.prosrc AS body,
                    t.tgenabled AS enabled, p.proname AS function_name, p.prosecdef AS security_definer,
                    p.proconfig::text AS settings, l.lanname AS language,
                    t.tgqual IS NULL AND t.tgnargs = 0 AND t.tgattr::text = '' AS unconditional
                FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid
                JOIN pg_proc p ON p.oid = t.tgfoid JOIN pg_language l ON l.oid = p.prolang
                WHERE NOT t.tgisinternal AND c.relnamespace = 'public'::regnamespace AND p.pronamespace = c.relnamespace
                AND t.tgname IN (".implode(', ', array_fill(0, count($expected), '?')).")", array_keys($expected)))->keyBy('name');
        }
        return DB::table('information_schema.TRIGGERS')->whereRaw('TRIGGER_SCHEMA = DATABASE()')
            ->whereIn('TRIGGER_NAME', array_keys($expected))->get()->keyBy('TRIGGER_NAME');
    }

    private function matches(?object $row, array $def): bool
    {
        if (isset($def['declarations'])) {
            $kind = ['INSERT' => 4, 'DELETE' => 8, 'UPDATE' => 16][$def['event']] + ($def['timing'] === 'BEFORE' ? 3 : 1);
            return $row && $row->table_name === $def['table'] && (int) $row->kind === $kind
                && $row->function_name === $row->name.'_fn' && $row->enabled === 'O'
                && !$row->security_definer && $row->unconditional && $row->language === 'plpgsql'
                && $row->settings === '{"search_path=pg_catalog, public, pg_temp"}'
                && $row->body === PostgresIntegrity::source($def['body'], $def['declarations']);
        }
        return $row && $row->EVENT_OBJECT_TABLE === $def['table'] && $row->EVENT_MANIPULATION === $def['event'] &&
            $row->ACTION_TIMING === $def['timing'] && trim($row->ACTION_STATEMENT) === trim($def['body']);
    }

    public function uninstall(): void
    {
        if (DB::getDriverName() === 'pgsql' && DB::getSchemaBuilder()->hasTable(self::FISCAL_TAX_TABLE)) {
            foreach ($this->fiscalTaxTriggerNames() as $name) { PostgresIntegrity::drop(self::FISCAL_TAX_TABLE, $name); }
        }
        foreach ($this->definitions() as $name => $def) {
            if (DB::getDriverName() === 'pgsql') {
                PostgresIntegrity::drop($def['table'], $name);
            } else {
                DB::unprepared("DROP TRIGGER IF EXISTS `$name`");
            }
        }
    }
}
