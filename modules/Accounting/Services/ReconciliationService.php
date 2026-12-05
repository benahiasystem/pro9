<?php

namespace Modules\Accounting\Services;

use App\Models\Tenant\User;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, Permissions, ReconciliationSchedulePlan as Plan};
use Modules\Accounting\Models\{ReconciliationRun, ReconciliationPage, ReconciliationTask, OperationResult, FiscalRecord};
use Modules\Accounting\Support\{TenantDB as DB, ReconciliationHash, ReconciliationScheduleClock as Clock};

final class ReconciliationService
{
    private const PAGE_SIZE = 100;
    private const MAX_BYTES = 20 * 1024 * 1024;

    private function actor(int $id, string $permission, bool $lock = false): User
    {
        $actor = User::without('establishment')->whereKey($id)->where('active', true)->where('locked', false)->when($lock, fn($q) => $q->lockForUpdate())->first();
        if (!$actor) { throw new ApiProblem('FORBIDDEN_ACTION', 'La cuenta no puede consultar o conservar esta conciliación.', 403); }
        $permissions = app(Permissions::class);
        if ($lock) {
            $membership = DB::table('accounting_memberships')->where('company_id', app(CompanyContext::class)->id())->where('user_id', $id)->where('active', true)->lockForUpdate()->first();
            if (!$membership) { throw new ApiProblem('FORBIDDEN_COMPANY', 'No tienes acceso a esta empresa.', 403); }
            $allowed = $permissions->forMembership($membership);
            foreach ([$permission, 'audit'] as $action) { if (!in_array($action, $allowed, true)) { throw new ApiProblem('FORBIDDEN_ACTION', 'Tu rol no permite conservar esta captura.', 403); } }
        } else { $permissions->require($actor, $permission); }
        return $actor;
    }

    private function dates(array $input): array
    {
        $out = [];
        foreach (['from', 'to'] as $field) {
            $value = $input[$field] ?? ''; $date = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
            if (!$date || $date->format('Y-m-d') !== $value || $value < '2000-01-01' || $value > '2100-12-31') { throw new ApiProblem('RECONCILIATION_DATES_REQUIRED', 'Selecciona fechas válidas entre los años 2000 y 2100.'); }
            $out[$field] = $value;
        }
        if ($out['from'] > $out['to'] || (new \DateTimeImmutable($out['from']))->diff(new \DateTimeImmutable($out['to']))->days > 366) { throw new ApiProblem('RECONCILIATION_RANGE_INVALID', 'El intervalo debe estar ordenado y no superar 367 días.'); }
        return $out;
    }

    public function capture(array $input, int $user, ?string $key): array
    {
        if (DB::transactionLevel() !== 0) { throw new ApiProblem('RECONCILIATION_ROOT_TRANSACTION_REQUIRED', 'La captura debe iniciar su propia transacción para bloquear el libro antes de establecer la vista consistente.', 409); }
        $filters = $this->dates($input); $actor = $this->actor($user, 'reconcile');
        $fiscalHash = $input['fiscal_boundary_hash'] ?? null;
        if ($fiscalHash !== null && (!is_string($fiscalHash) || !preg_match('/^[a-f0-9]{64}$/D', $fiscalHash))) {
            throw new ApiProblem('NATIVE_IGTF_BOUNDARY_CHECKPOINT', 'Indica una huella fiscal válida.');
        }
        $sourceId = (string) ($input['source_company_id'] ?? app(CompanyContext::class)->company()->settings['source_company_id'] ?? '');
        if (!preg_match('/^[1-9][0-9]{0,19}$/D', $sourceId)) { throw new ApiProblem('SAB_BOOK_NOT_LINKED', 'Selecciona el vínculo de SAB antes de conservar esta captura.', 409); }
        return DB::readSnapshot(function () use ($filters, $actor, $user, $key, $sourceId, $fiscalHash) {
            // Serialize capture publication before establishing its read view.
            // A second-precision timestamp or random UUID is not chronology.
            $lockedBook = DB::table('accounting_companies')->where('organization_id', app(CompanyContext::class)->organizationId())->where('id', app(CompanyContext::class)->id())->lockForUpdate()->first();
            if (!$lockedBook) { throw new ApiProblem('RECONCILIATION_BOOK_UNAVAILABLE', 'El libro ya no está disponible para esta captura.', 404); }
            $actor = $this->actor($user, 'reconcile', true);
            $request = [...$filters, 'source_company_id' => $sourceId];
            if ($fiscalHash !== null) { $request['fiscal_boundary_hash'] = $fiscalHash; }
            return app(OperationService::class)->execute($user, 'source.reconcile', $key, $request,
                fn() => $this->publishCapture($filters, $actor, $user, $sourceId, $lockedBook, fiscalHash: $fiscalHash));
        });
    }

    private function sealRemovedSaleNoteMovements(array &$records, array $boundary): array
    {
        $ids = [];
        foreach ($records as $record) {
            foreach ($record['current']['receipt_links'] ?? [] as $receipt) {
                if (isset($receipt['source_context_sha256'])) {
                    $ids[] = $receipt['cash']['movement']['id'];
                }
            }
        }
        $events = app(NativeChangeStream::class)->publishedMovementImages($boundary['epoch'], $boundary['sequence'],
            array_values(array_unique($ids)));
        $counts = ['matched' => 0, 'unverified' => 0];
        foreach ($records as &$record) {
            if (!isset($record['current']['receipt_links'])) { continue; }
            foreach ($record['current']['receipt_links'] as &$receipt) {
                if (!isset($receipt['source_context_sha256'])) { continue; }
                $event = $events[$receipt['cash']['movement']['id']] ?? null;
                $image = $event ? json_decode($event->body, false, 512, JSON_THROW_ON_ERROR)->after : null;
                if (($image->payment_type ?? null) === \App\Models\Tenant\SaleNotePayment::class &&
                    ($image->payment_id ?? null) === $receipt['id'] &&
                    ($image->report_context_sha256 ?? null) === $receipt['source_context_sha256']) {
                    $receipt['published_movement'] = ['status' => 'matched', 'event_id' => $event->event_uuid,
                        'sequence' => (int) $event->stream_sequence];
                    ++$counts['matched'];
                } else {
                    $receipt['published_movement'] = ['status' => 'unverified'];
                    ++$counts['unverified'];
                }
            }
            unset($receipt);
        }
        unset($record);
        return $counts;
    }

    private function publishCapture(array $filters, User $actor, int $user, string $sourceId, object $lockedBook, ?array $execution = null, ?string $fiscalHash = null): array
    {
        DB::assertReadSnapshot();
        if (!$lockedBook->active) { throw new ApiProblem('RECONCILIATION_BOOK_UNAVAILABLE', 'El libro no está activo.', 409); }
        $settings = json_decode($lockedBook->settings ?? '{}', true, 512, JSON_THROW_ON_ERROR);
        if ((string) ($settings['source_company_id'] ?? '') !== $sourceId) { throw new ApiProblem('SOURCE_BINDING_CHANGED', 'El vínculo de SAB cambió desde que preparaste la captura. Conserva su identidad, consulta o cancela el envío y revisa la empresa seleccionada.', 409); }
        $link = app(SabSourceReader::class)->reconciliationLink();
        if ($link['id'] !== $sourceId || preg_replace('/[^A-Z0-9]/', '', strtoupper($link['tax_id'])) !== preg_replace('/[^A-Z0-9]/', '', strtoupper($lockedBook->tax_id))) { throw new ApiProblem('SOURCE_BINDING_CHANGED', 'El vínculo y el RIF del origen no coinciden con la empresa revisada.', 409); }
        $fiscalBoundary = $fiscalHash === null ? null
            : app(NativeIgtfPublicationBoundary::class)->forReconciliation($fiscalHash, $filters['to']);
        $sequence = (int) ReconciliationRun::max('sequence') + 1;
        $previous = ReconciliationRun::where('source_company_id', $link['id'])->where('from_date', $filters['from'])->where('to_date', $filters['to'])->orderByDesc('sequence')->first();
        $priorRecords = $previous ? $this->verified($previous)['records'] : [];
        $started = $execution ? (new \DateTimeImmutable($execution['observed_at']))->setTimezone(new \DateTimeZone('America/Caracas'))->format('Y-m-d H:i:s') : now('America/Caracas')->toDateTimeString();
        $records = app(ReconciliationDataset::class)->capture($filters['from'], $filters['to'], $link, $priorRecords, $fiscalBoundary !== null);
        if ($fiscalBoundary !== null) {
            $fiscalBoundary['proof']['igtf_comparison'] = app(NativeIgtfCutComparison::class)
                ->seal($records, $fiscalBoundary, $lockedBook->tax_id);
            $fiscalBoundary['proof']['retention_state_evidence'] = app(NativeRetentionCutState::class)
                ->seal($records, $fiscalBoundary, $lockedBook->tax_id, $filters['from']);
            $fiscalBoundary['proof']['sale_note_movement_evidence'] = $this->sealRemovedSaleNoteMovements($records, $fiscalBoundary['proof']);
            $fiscalBoundary['proof']['retention_application_basis'] = [
                'source' => 'active_application_in_sealed_invoice_currency',
                'accounting' => 'application_as_of_accounting_date_end',
            ];
        }
        $replay = app(NativeSalesReplayEvidence::class)->seal($records, $filters, $lockedBook->tax_id);
        $purchasePayments = app(NativePurchasePaymentEvidence::class)->seal($records, $filters, $link['id']);
        $paymentReversals = app(PaymentCashReversalEvidence::class);
        $paymentReversals->seal($records, $filters);
        $context = app(CompanyContext::class); $id = (string) Str::uuid(); $tasks = []; $pages = [];
        foreach ($records as &$record) {
            $record['evidence_hash'] = ReconciliationHash::content($record);
            $record['task_id'] = $record['issues'] ? (string) Str::uuid() : null;
            if ($record['task_id']) { $tasks[] = ['id' => $record['task_id'], 'source_identity' => $record['identity'], 'evidence_hash' => $record['evidence_hash'], 'title' => 'Revisar ' . ($record['document']['number'] ?? $record['identity'])]; }
        }
        unset($record);
        if (strlen(json_encode($records, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > self::MAX_BYTES) { throw new ApiProblem('RECONCILIATION_SCOPE_TOO_LARGE', 'La evidencia supera 20 MiB. No se publicó una captura parcial.', 413); }
        $descriptors = [];
        foreach (array_chunk($records, self::PAGE_SIZE) as $i => $rows) {
            $number = $i + 1; $hash = ReconciliationHash::page($context->organizationId(), $context->id(), $id, $number, $rows);
            if (strlen(json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > 1024 * 1024) { throw new ApiProblem('RECONCILIATION_RECORD_TOO_LARGE', 'Una página de evidencia supera 1 MiB. Revisa el volumen de los registros implicados; no se publicó la captura.', 413); }
            $pages[] = ['page_number' => $number, 'record_count' => count($rows), 'records' => $rows, 'content_hash' => $hash];
            $descriptors[] = ['page' => $number, 'count' => count($rows), 'first' => $rows[0]['identity'], 'last' => $rows[count($rows) - 1]['identity'], 'hash' => $hash];
        }
        $groups = app(ReconciliationTotals::class)->summarize($records);
        $manifest = ['format' => 'accounting.reconciliation.v1', 'company' => ['id' => $context->id(), 'name' => $lockedBook->name, 'tax_id' => $lockedBook->tax_id], 'source' => $link, 'filters' => $filters, 'snapshot' => ['isolation' => 'REPEATABLE READ', 'started_at' => $started, 'finished_at' => now('America/Caracas')->toDateTimeString(), 'state_basis' => 'current_state_at_capture', 'date_filters' => 'issue_date for documents; payment_date for payments; accounting_date for ledger'], 'coverage' => ['native_documents' => ['sales', 'purchases'], 'native_attribution' => ['sales' => 'Historical issuer RIF must match this book; known foreign rows without own antecedents are excluded; unknown current document/payment details are redacted', 'purchases' => 'Current purchase and payment data require valid reviewed accreditation for this book; unassigned data are excluded and own historical evidence remains', 'historical_evidence' => 'Prior captures and receipts retain their original content; current attribution does not certify older observations'], 'native_applications' => ['document_payments', 'purchase_payments'], 'native_sales_cash' => 'Physical receipt requires the saved SAB movement, a verified destination, and exact operands; derived/reused receipts do not create another physical receipt', 'native_purchase_cash' => 'Physical payment requires the saved SAB movement, a verified destination, currency and exact amount; the payment row supports documentary application', 'accounting_settlements' => true, 'accounting_settlement_scope' => 'Receipts and payments are eligible for native matching. Opening refunds appear as separate accounting cash. Non-cash compensations are excluded from payment reconciliation.', 'payment_identity_links' => ['format' => 'accounting.payment-match.v1', 'application' => 'reviewed many-to-many allocations', 'cash' => 'separate reviewed movements with per-link destination attestation', 'basis' => 'current_state_at_capture', 'stale_reservations' => 'retained_until_explicit_unlink', 'verified_link_dates' => 'both_at_or_before_cut_end'], 'other_native_origins' => 'Sale note applications without verified evidence, historical commercial receipts without a verified advance, unreconciled refund tax components and fiscal annexes require further comparison'], 'capture_complete' => true, 'comparison_complete' => false, 'no_differences_within_evaluated_scope' => !$tasks, 'record_count' => count($records), 'difference_count' => count($tasks), 'page_size' => self::PAGE_SIZE, 'pages' => $descriptors, 'group_count' => count($groups), 'groups' => $groups, 'previous_run_id' => $previous?->id];
        $manifest['coverage']['payment_reversals'] = $paymentReversals->coverage($records);
        $manifest['reviewed_cash_reversal_totals'] = true;
        $manifest['reviewed_application_reversal_totals'] = true;
        if ($fiscalBoundary !== null) { $manifest['fiscal_boundary'] = $fiscalBoundary['proof']; }
        $manifest['coverage']['document_fiscal_events'] = [
            'basis' => 'fiscal_event_date', 'scope' => 'received_native_sales_and_purchases',
            'evidence' => 'fiscal_snapshot_hash_and_posted_amount_comparison',
            'totals' => 'fiscal_documents: signed VES snapshots and separately observed ledger amounts grouped by fiscal date, document kind, status and profile',
            'document_reversals_included_by_accounting_date' => true,
            'ledger_through' => 'cut_end_by_accounting_date',
            'native_header_comparison' => 'document_currency_against_frozen_validation_with_USD_rate',
            'native_sales_vat_breakdown' => 'observed_document_tax_rows_and_matching_fiscal_revision',
            'native_purchase_vat_breakdown' => 'accredited_items_and_matching_fiscal_revision_with_verifiable_adjustments',
            'full_fiscal_annex_comparison' => false,
        ];
        $manifest['coverage']['accounting_settlement_state'] = 'accounting_effect_at_cut_end';
        $manifest['coverage']['opening_antecedents'] = [
            'document_link_basis' => 'observed_at_capture',
            'selection_dates' => ['opening_accounting_date', 'opening_reversal_accounting_date', 'application_accounting_date', 'application_reversal_accounting_date'],
            'balance_basis' => 'posted_opening_and_active_allocations_through_cut_end',
        ];
        $manifest['vat_annex'] = $this->vatAnnex($records, $filters);
        $manifest['coverage']['native_sale_note_commercial_lineage'] = [
            'origins' => ['quotations', 'technical_services'], 'basis' => 'direct_link_to_attributed_sale_note',
            'financial_amounts_included' => false,
        ];
        $manifest['coverage']['native_commercial_receipts'] = [
            'origins' => ['quotations', 'technical_services'],
            'basis' => ['recorded_commercial_issuer', 'attributed_conversion'],
            'selection_dates' => ['payment_date', 'native_reversal_date', 'posted_advance_reversal_date'],
            'cash_included' => 'one_verified_original_movement',
            'commercial_change_basis' => 'recorded_change_is_information_without_separate_disbursement',
            'book_comparison' => 'verified_commercial_advance_posting_and_reversal',
            'reused_invoice_application_comparison' => 'document_payment_match_summary',
            'historical_receipts_without_a_verified_advance_remain_pending' => true,
        ];
        $manifest['coverage']['native_invoice_commercial_lineage'] = [
            'origins' => ['quotations', 'technical_services'], 'basis' => 'direct_link_to_attributed_invoice',
            'financial_amounts_included' => false,
        ];
        $manifest['coverage']['native_receipt_refunds'] = 'Ordinary principal refunds of SAB credit notes with verified origin and disbursement. Cash events use the source or accounting date of each disbursement and reversal. The cut compares the effective state as of its end and keeps the original receipt separate.';
        $manifest['coverage']['native_received_retentions'] = ['taxes' => ['IVA', 'ISLR'], 'basis' => 'current_state_at_capture',
            'states_at_previous_dates_reconstructed' => false, 'cash_effect_evaluated' => false,
            'dated_reversals' => 'previous_application_in_invoice_currency_when_preserved'];
        $manifest['coverage']['retention_book_vouchers'] = ['taxes' => ['IVA', 'ISLR'],
            'directions' => ['issued', 'received'], 'basis' => ['voucher_date', 'accounting_date', 'reversal_date'],
            'book_comparison' => 'posted_lines_and_auxiliary_allocations', 'ledger_state_basis' => 'accounting_state_at_cut_end',
            'without_native_evidence' => 'review_required', 'forecasts_included' => false];
        $manifest['coverage']['native_igtf_receipts'] = ['basis' => 'current_state_at_capture',
            'source_dates' => ['payment_date', 'reversal_date'], 'includes_dated_book_effects' => true,
            'verified_receipt_totals' => ['source' => 'payment_date', 'accounting' => 'accounting_date'],
            'review_when_verified_dates_differ' => true,
            'historical_book_effects' => 'verified_settlement_fingerprint_and_posted_lines',
            'historical_native_tax_effects' => 'saved_settlement_and_verified_current_receipt_application_tax_and_reversal',
            'unverified_source_amounts_included' => false, 'cash_counted_in_this_scope' => false];
        $manifest['coverage']['native_igtf_refunds'] = [
            'selection_dates' => ['date_of_payment', 'reversed_at'],
            'book_comparison' => 'verified_posting_snapshot_and_reversal',
            'cash_included' => 'matched_disbursements_and_dated_reversal_offsets',
        ];
        $manifest['coverage']['native_igtf_adjustments'] = [
            'selection_dates' => ['created_at', 'reversed_at'],
            'related_refund_effects' => 'verified_refund_postings_and_reversals_through_cut_end_for_selected_adjustments',
            'refund_subtotals' => 'active_and_reversed_document_amounts_without_cash_metrics',
            'refund_tax_carrying_subtotals' => 'verified_original_liability_measurement_in_VES_and_unverified_refund_identities',
            'reversal_basis' => 'reversal_date_at_or_before_cut_end; later reversal requires historical state review',
            'book_comparison' => false, 'cash_included' => false,
        ];
        $manifest['coverage']['native_change_disbursements'] = ['basis' => 'verified_source_movements_with_dated_reversal',
            'currency' => 'disbursement_currency', 'included_in_net_receipts' => false,
            'book_comparison' => 'verified_posted_igtf_and_ordinary_receipt_change_lines'];
        $manifest['coverage']['native_sale_note_lineage'] = ['basis' => ['recorded_issuer', 'attributed_invoice_link'],
            'standalone_notes_included' => DB::getSchemaBuilder()->hasColumn('sale_notes', 'issuer_rif'),
            'source_amounts_included' => true,
            'source_document_amounts' => ['base', 'vat', 'taxes', 'total', 'payable'],
            'conversion_relationship' => 'observed_direct_and_related_note_ids',
            'selection_dates' => ['issue_date', 'payment_date', 'native_movement_reversal_date', 'book_effect_date', 'book_reversal_date', 'linked_compensation_date', 'linked_compensation_reversal_date'],
            'receipt_reuse_evidence_included' => true,
            'physical_cash_scope' => 'verified_net_original_note_receipts_and_separately_dated_reversals',
            'receipt_application_amounts_included' => true,
            'converted_receipts_book_comparison' => 'same_cut_invoice_application_or_verified_compensation',
            'converted_receipt_compensations' => [
                'origins' => ['reclassified_direct_receipt', 'restored_commercial_advance'],
                'different_currency_basis' => 'native_USD_advance_and_VES_invoice_operands',
                'totals_currency' => 'invoice_currency',
                'reversals_at_cut_end' => true,
            ],
            'book_effects' => 'verified_sale_note_postings_and_dated_reversals',
            'receipt_funding' => 'verified_commercial_source_and_posted_advance_when_available',
            'standalone_receipt_applications_compared' => 'verified_full_and_partial_commercial_advance_applications_with_separate_native_currencies_and_carrying_values',
            'direct_note_receipts_compared_to_book' => 'unique_native_movement_clearing_posting_and_verified_reversal',
            'amounts_and_payments_compared' => false];
        if ($replay !== null) { $manifest['native_sales_replay'] = $replay; }
        if ($purchasePayments !== null) { $manifest['native_purchase_payments'] = $purchasePayments; }
        if ($execution !== null) { $manifest['execution'] = $execution; }
        if (strlen(json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > 2 * 1024 * 1024) { throw new ApiProblem('RECONCILIATION_SCOPE_TOO_LARGE', 'El manifiesto supera 2 MiB. Selecciona un intervalo menor; no se publicó una captura parcial.', 413); }
        $run = new ReconciliationRun(['id' => $id, 'source_company_id' => $link['id'], 'from_date' => $filters['from'], 'to_date' => $filters['to'], 'captured_at' => $started, 'sequence' => $sequence, 'created_by' => $user, 'created_by_name' => $actor->name, 'record_count' => count($records), 'page_count' => count($pages), 'difference_count' => count($tasks), 'manifest' => $manifest]);
        $run->forceFill(['organization_id' => $context->organizationId(), 'company_id' => $context->id()]);
        $run->manifest_hash = ReconciliationHash::manifest($run->getAttributes()); $run->save();
        foreach ($pages as $page) { ReconciliationPage::create(['run_id' => $id, ...$page]); }
        $positions = [];
        foreach ($records as $i => $record) { $positions[$record['identity']] = intdiv($i, self::PAGE_SIZE) + 1; }
        foreach ($tasks as $task) { ReconciliationTask::create(['run_id' => $id, ...$task, 'page_number' => $positions[$task['source_identity']]]); }
        app(AuditService::class)->record($user, 'source.reconciliation_captured', 'reconciliation_run', $id, ['filters' => $filters, 'manifest_hash' => $run->manifest_hash, 'records' => count($records), 'pages' => count($pages), 'differences' => count($tasks), 'no_financial_posting' => true, ...($execution !== null ? ['execution' => $execution] : [])]);
        // Read the actual stored JSON and all pages before publishing a
        // result. Any failure rolls back the whole run and its tasks.
        $this->verified($run->fresh(), $execution !== null);
        return $execution !== null ? $this->scheduledReceipt($run) : $this->receipt($run);
    }

    private function receipt(ReconciliationRun $run): array
    {
        return ['run_id' => $run->id, 'company_id' => $run->company_id, 'manifest_hash' => $run->manifest_hash, 'record_count' => $run->record_count, 'difference_count' => $run->difference_count];
    }

    private function scheduledReceipt(ReconciliationRun $run): array
    {
        return [...$this->receipt($run), 'execution' => $run->manifest['execution']];
    }

    /** Internal entry point, never an alternative request body for manual cuts. */
    public function captureScheduled(array $claim): array
    {
        return app(ReconciliationScheduleRuntime::class)->locked(function ($observed) use ($claim) {
            $days = app(ReconciliationScheduleDayService::class); $attempts = app(ReconciliationScheduleAttemptService::class);
            $proof = $days->partition($claim['partition_id'] ?? ''); $verified = $attempts->verify($proof);
            $payload = $days->payload($proof); $user = $proof['grant']->authorized_by; $key = $proof['part']->operation_key;
            if ($verified['projection']['state'] === 'confirmed') {
                $old = OperationResult::where('user_id', $user)->where('action', 'source.reconcile.scheduled')->where('operation_key', $key)->first();
                if (!$old) { throw $attempts->invalid(); }
                return $this->confirmedScheduledOperationResult($old);
            }
            $state = app(ReconciliationScheduleHistory::class)->head(); $authority = app(ReconciliationScheduleRuntime::class)->authority($state);
            if ($authority['grant']->id !== $proof['grant']->id || $authority['grant']->integrity_hash !== $proof['grant']->integrity_hash) { throw new ApiProblem('RECONCILIATION_SCHEDULE_INACTIVE', 'La autorización de este intervalo dejó de estar vigente.', 409); }
            $attempts->requireFence($proof, $claim);
            $execution = [...$payload['execution'], 'authorization_version' => $proof['grant']->version_after, 'delegated_user' => $proof['grant']->definition['delegated_user'], 'observed_user' => ['id' => (int) $authority['actor']->id, 'name' => $authority['actor']->name], 'attempt_id' => $claim['attempt_id'], 'epoch' => $claim['epoch'], ...Plan::observation($proof['grant']->definition['plan'], $proof['day']->getRawOriginal('slot_date'), $observed), 'independent_partition_snapshots' => true];
            $result = app(OperationService::class)->execute($user, 'source.reconcile.scheduled', $key, $payload, function () use ($proof, $claim, $observed, $execution, $payload, $authority, $attempts, $user) {
                $attempts->requireFence($proof, $claim);
                $book = (object) app(CompanyContext::class)->company()->getRawOriginal();
                $receipt = $this->publishCapture(['from' => $payload['from'], 'to' => $payload['to']], $authority['actor'], $user, $payload['source_company_id'], $book, $execution);
                // Still under the same book/user/membership locks. An expired
                // lease rolls back run, pages, tasks, audit and operation too.
                $attempts->confirm($proof, $claim, $receipt, $observed);
                return $receipt;
            });
            $operation = OperationResult::where('user_id', $user)->where('action', 'source.reconcile.scheduled')->where('operation_key', $key)->first();
            if (!$operation || ReconciliationHash::content($result) !== ReconciliationHash::content($this->confirmedScheduledOperationResult($operation))) { throw $attempts->invalid(); }
            return $result;
        });
    }

    private function verifyScheduledEvidence(ReconciliationRun $run, bool $publishing = false): array
    {
        $execution = $run->manifest['execution'];
        $days = app(ReconciliationScheduleDayService::class); $proof = $days->partition($execution['partition_id'] ?? ''); $payload = $days->payload($proof);
        $attempts = app(ReconciliationScheduleAttemptService::class)->verify($proof);
        $observed = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $execution['observed_at'] ?? '');
        if (!$observed || $observed->format(\DateTimeInterface::ATOM) !== $execution['observed_at']) { throw new \RuntimeException(); }
        $start = collect($attempts['events'])->firstWhere('id', $execution['attempt_id'] ?? '');
        $expected = [...$payload['execution'], 'authorization_version' => $proof['grant']->version_after, 'delegated_user' => $proof['grant']->definition['delegated_user'], 'observed_user' => ['id' => $run->created_by, 'name' => $run->created_by_name], 'attempt_id' => $start?->id, 'epoch' => $start?->projection_after['epoch'], ...Plan::observation($proof['grant']->definition['plan'], $proof['day']->getRawOriginal('slot_date'), $observed), 'independent_partition_snapshots' => true];
        $local = $observed->setTimezone(new \DateTimeZone(Plan::TIMEZONE))->format('Y-m-d H:i:s');
        if (!$start || $start->action !== 'claimed' || $start->getRawOriginal('created_at') > Clock::raw($observed) || $run->created_by !== $proof['grant']->authorized_by || $run->source_company_id !== $payload['source_company_id'] || $run->from_date !== $payload['from'] || $run->to_date !== $payload['to'] || $run->getRawOriginal('captured_at') !== $local || $run->manifest['snapshot']['started_at'] !== $local || ReconciliationHash::content($execution) !== ReconciliationHash::content($expected)) { throw new \RuntimeException(); }
        if (!$publishing && ($attempts['projection']['state'] !== 'confirmed' || $attempts['latest']?->attempt_id !== $start->id || $attempts['latest']?->evidence['observed_at'] !== Clock::raw($observed) || ReconciliationHash::content($attempts['projection']['receipt']) !== ReconciliationHash::content($this->scheduledReceipt($run)))) { throw new \RuntimeException(); }
        return $proof;
    }

    public function confirmedScheduledOperationResult(OperationResult $operation): array
    {
        return DB::readSnapshot(function () use ($operation) {
            try {
                $run = ReconciliationRun::find($operation->result['run_id'] ?? '');
                if (!$run || $operation->state !== 'confirmed' || $operation->action !== 'source.reconcile.scheduled') { throw new \RuntimeException(); }
                $proof = $this->verifyScheduledEvidence($run); $payload = app(ReconciliationScheduleDayService::class)->payload($proof);
                if ($operation->user_id != $proof['grant']->authorized_by || $operation->operation_key !== $proof['part']->operation_key || !hash_equals($operation->content_hash, hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))) || ReconciliationHash::content($operation->request_payload) !== ReconciliationHash::content($payload) || ReconciliationHash::content($operation->result) !== ReconciliationHash::content($this->scheduledReceipt($run))) { throw new \RuntimeException(); }
                $this->verified($run); return $this->scheduledReceipt($run);
            } catch (\Throwable) { throw new ApiProblem('RECONCILIATION_SCHEDULE_RECEIPT_INTEGRITY', 'El recibo programado no coincide con su autorización, intervalo, intento y captura conservados.', 409); }
        });
    }

    public function confirmedOperationResult(OperationResult $operation): array
    {
        try {
            $run = is_string($operation->result['run_id'] ?? null) ? ReconciliationRun::find($operation->result['run_id']) : null;
            if (($operation->request_payload['fiscal_boundary_hash'] ?? null) !== ($run?->manifest['fiscal_boundary']['receipt_hash'] ?? null)) {
                throw new \RuntimeException();
            }
            if (!$run || isset($run->manifest['execution']) || $operation->action !== 'source.reconcile' || $operation->state !== 'confirmed' || $run->created_by !== (int) $operation->user_id || (string) ($operation->request_payload['source_company_id'] ?? '') !== $run->source_company_id || $this->dates($operation->request_payload ?? []) !== ['from' => $run->from_date, 'to' => $run->to_date] || ReconciliationHash::content($operation->result) !== ReconciliationHash::content($this->receipt($run))) { throw new \RuntimeException(); }
        } catch (\Throwable) { throw new ApiProblem('RECONCILIATION_RECEIPT_INTEGRITY', 'El recibo no coincide con el manifiesto conservado. Mantén la identidad del envío.', 409); }
        $this->verified($run);
        return $this->receipt($run);
    }

    private function vatAnnex(array $records, array $filters): array
    {
        $events = collect($records)->flatMap(fn($record) => array_map(
            fn($event) => [...$event, 'source_kind' => $record['source_kind']],
            $record['fiscal_events'] ?? []
        ))->keyBy('id');
        $snapshots = FiscalRecord::whereIn('id', $events->keys())->get(['id', 'rule_snapshot'])->keyBy('id');
        $rows = $events->map(function ($event) use ($snapshots) {
            $snapshot = $snapshots->get($event['id'])?->rule_snapshot;
            if (!is_array($snapshot) || !hash_equals($event['snapshot_sha256'], ReconciliationHash::content($snapshot))) {
                throw new ApiProblem('RECONCILIATION_FISCAL_SNAPSHOT_CHANGED', 'El anexo requiere la validación fiscal conservada en este corte.', 409);
            }
            return [...$event, 'rule_snapshot' => $snapshot];
        });
        $groups = [];
        $register = app(OrdinaryFiscalRegister::class);
        foreach ($rows->groupBy(['source_kind', 'profile'])->sortKeys() as $kind => $profiles) {
            foreach ($profiles->sortKeys() as $profile => $eventsByProfile) {
                $months = $register->months($eventsByProfile->sortBy([['fiscal_date', 'asc'], ['id', 'asc']])->values()->all(),
                    $filters['from'], $filters['to']);
                $groups[] = ['source_kind' => $kind, 'profile' => $profile, 'record_count' => $eventsByProfile->count(), 'months' => $months];
            }
        }
        return [
            'scope' => 'received_native_sales_and_purchases_in_cut',
            'basis' => 'frozen_fiscal_snapshots',
            'currency' => 'VES',
            'groups' => $groups,
        ];
    }

    private function verified(ReconciliationRun $run, bool $publishing = false): array
    {
        try {
            if (!hash_equals($run->manifest_hash, ReconciliationHash::manifest($run->getRawOriginal()))) { throw new \RuntimeException(); }
            $manifest = $run->manifest; $pages = ReconciliationPage::where('run_id', $run->id)->orderBy('page_number')->get(); $records = []; $identities = []; $descriptors = [];
            if ($pages->count() !== $run->page_count || $pages->count() > 50) { throw new \RuntimeException(); }
            foreach ($pages as $i => $page) {
                $rows = $page->records;
                if ($page->page_number !== $i + 1 || !is_array($rows) || !array_is_list($rows) || !$rows || count($rows) > self::PAGE_SIZE || count($rows) !== $page->record_count || !hash_equals($page->content_hash, ReconciliationHash::page($run->organization_id, $run->company_id, $run->id, $page->page_number, $rows))) { throw new \RuntimeException(); }
                foreach ($rows as $row) {
                    $evidence = $row; unset($evidence['evidence_hash'], $evidence['task_id']);
                    if (!is_string($row['identity'] ?? null) || isset($identities[$row['identity']]) || !hash_equals($row['evidence_hash'], ReconciliationHash::content($evidence))) { throw new \RuntimeException(); }
                    $identities[$row['identity']] = true; $records[] = $row;
                }
                $descriptors[] = ['page' => $page->page_number, 'count' => count($rows), 'first' => $rows[0]['identity'], 'last' => $rows[count($rows) - 1]['identity'], 'hash' => $page->content_hash];
            }
            $ordered = array_column($records, 'identity'); $sorted = $ordered; sort($sorted, SORT_STRING);
            if ($ordered !== $sorted || count($records) !== $run->record_count || $run->record_count > ReconciliationDataset::MAX_RECORDS || $manifest['record_count'] !== $run->record_count || $manifest['difference_count'] !== $run->difference_count || ReconciliationHash::content($descriptors) !== ReconciliationHash::content($manifest['pages']) || ReconciliationHash::content(app(ReconciliationTotals::class)->summarize($records)) !== ReconciliationHash::content($manifest['groups'])) { throw new \RuntimeException(); }
            $tasks = ReconciliationTask::where('run_id', $run->id)->get()->keyBy('source_identity'); $different = 0;
            foreach ($records as $i => $row) {
                $task = $tasks->get($row['identity']);
                if ($row['issues']) { $different++; if (!$task || $task->id !== $row['task_id'] || $task->evidence_hash !== $row['evidence_hash'] || $task->page_number !== intdiv($i, self::PAGE_SIZE) + 1) { throw new \RuntimeException(); } }
                elseif ($task || $row['task_id'] !== null) { throw new \RuntimeException(); }
            }
            if ($different !== $run->difference_count || $tasks->count() !== $different) { throw new \RuntimeException(); }
            $matchThrough = ($manifest['coverage']['payment_identity_links']['verified_link_dates'] ?? null) === 'both_at_or_before_cut_end'
                ? $manifest['filters']['to'] : null;
            app(PaymentMatchReconciliation::class)->verify($records, $matchThrough);
            app(NativeSalesReplayEvidence::class)->verifySealed($manifest, $records);
            app(NativePurchasePaymentEvidence::class)->verifySealed($manifest, $records);
            $paymentReversals = app(PaymentCashReversalEvidence::class);
            $paymentReversals->verify($records, $manifest['filters'], ($manifest['reviewed_cash_reversal_totals'] ?? false) === true,
                ($manifest['reviewed_application_reversal_totals'] ?? false) === true);
            if (isset($manifest['coverage']['payment_reversals']) &&
                ReconciliationHash::content($manifest['coverage']['payment_reversals']) !==
                ReconciliationHash::content($paymentReversals->coverage($records))) {
                throw app(PaymentMatchBook::class)->invalid();
            }
            if (isset($manifest['execution'])) { $this->verifyScheduledEvidence($run, $publishing); }
            return compact('manifest', 'records');
        } catch (\Throwable) { throw new ApiProblem('RECONCILIATION_INTEGRITY', 'El manifiesto, sus páginas o sus tareas no conservan el contenido completo. No se mostrarán cifras parciales; revisa la recuperación de la evidencia.', 409); }
    }

    public function listing(array $filters): array
    {
        return DB::readSnapshot(function () use ($filters) {
            $page = ReconciliationRun::when(!empty($filters['from']), fn($q) => $q->where('from_date', '>=', $filters['from']))->when(!empty($filters['to']), fn($q) => $q->where('to_date', '<=', $filters['to']))->orderByDesc('sequence')->paginate(20, ['id', 'company_id', 'sequence', 'source_company_id', 'from_date', 'to_date', 'captured_at', 'created_by_name', 'record_count', 'page_count', 'difference_count', 'manifest_hash', DB::raw("COALESCE(manifest #>> '{execution,kind}', 'on_demand') AS execution_kind")], 'page', $filters['page'] ?? 1);
            $page->setCollection($page->getCollection()->map(fn($run) => [...$run->toArray(), 'captured_at' => $run->captured_at->setTimezone('America/Caracas')->toIso8601String()]));
            return $page->toArray();
        });
    }

    /** Immutable evidence only; task decisions have their own verified projection. */
    public function evidence(string $id): array
    {
        DB::assertReadSnapshot();
        $run = ReconciliationRun::findOrFail($id);
        return ['run' => $run, ...$this->verified($run)];
    }

    /** The company lock held by closing serializes this selection with new cuts. */
    public function closingEvidence(string $sourceId, string $from, string $to): ?array
    {
        DB::assertReadSnapshot();
        $run = ReconciliationRun::where('source_company_id', $sourceId)
            ->where('from_date', $from)->where('to_date', $to)->orderByDesc('sequence')->first();
        if (!$run) { return null; }

        ['manifest' => $manifest, 'records' => $records] = $this->verified($run);
        $book = app(CompanyContext::class)->company();
        $normalize = fn(string $taxId) => preg_replace('/[^A-Z0-9]/', '', strtoupper($taxId));
        if ($normalize($manifest['source']['tax_id']) !== $normalize($book->tax_id)) { return null; }

        $tasks = ReconciliationTask::where('run_id', $run->id)->orderBy('source_identity')->get();
        $summaries = collect(app(ReconciliationTaskService::class)->summaries($tasks, $run, $records));
        $taskEvidence = $summaries->map(fn($task) => array_intersect_key($task, array_flip([
            'id', 'evidence_hash', 'version', 'status', 'classification', 'confirmation_run_id',
        ])))->all();

        return [
            'run_id' => $run->id,
            'sequence' => $run->sequence,
            'manifest_hash' => $run->manifest_hash,
            'record_count' => $run->record_count,
            'difference_count' => $run->difference_count,
            'task_status_counts' => array_replace(['open' => 0, 'reviewed' => 0, 'confirmed' => 0], $summaries->countBy('status')->all()),
            'task_evidence_sha256' => ReconciliationHash::content($taskEvidence),
            'comparison_complete' => ($manifest['comparison_complete'] ?? false) === true,
            'fiscal_boundary' => $manifest['fiscal_boundary'] ?? null,
        ];
    }

    public function show(string $id, int $page = 1): array
    {
        return DB::readSnapshot(function () use ($id, $page) {
            $run = ReconciliationRun::findOrFail($id); $verified = $this->verified($run);
            if ($page < 1 || $page > max(1, $run->page_count)) { throw new ApiProblem('RECONCILIATION_PAGE_NOT_FOUND', 'La página no pertenece al manifiesto conservado.', 404); }
            $tasks = ReconciliationTask::where('run_id', $id)->where('page_number', $page)->orderBy('source_identity')->get();
            return [...$run->only(['id', 'company_id', 'sequence', 'created_by_name', 'manifest_hash']), 'captured_at' => $run->captured_at->setTimezone('America/Caracas')->toIso8601String(), 'integrity' => 'verified', 'manifest' => $verified['manifest'], 'page' => $page, 'last_page' => max(1, $run->page_count), 'records' => array_slice($verified['records'], ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE), 'tasks' => app(ReconciliationTaskService::class)->summaries($tasks, $run, $verified['records'])];
        });
    }
}
