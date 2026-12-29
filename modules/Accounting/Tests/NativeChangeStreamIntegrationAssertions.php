<?php

namespace Modules\Accounting\Tests;

use App\Support\Exact\Decimal;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Services\NativeChangeCheckpoint;
use Modules\Accounting\Services\NativeChangeStream;
use Modules\Accounting\Support\TenantDB as DB;

trait NativeChangeStreamIntegrationAssertions
{
    public function test_fiscal_capture_retains_igtf_changes_with_their_receipt_transaction(): void
    {
        $document = DB::table('documents')->insertGetId([...$this->capturedDocument(2028), 'external_id' => (string) Str::uuid()]);
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate(true)['epoch'];
        $this->assertSame($epoch, $stream->activate(true)['epoch']);
        $taxInput = [
            'document_id' => $document, 'tax_kind' => 'IGTF', 'code' => 'IGTF',
            'base' => '50', 'amount' => '1.50', 'base_ves' => '50', 'amount_ves' => '1.50', 'percentage' => '3',
            'calculation_snapshot' => json_encode(Decimal::snapshot(['amount' => '1.50', 'amount_ves' => '1.50'],
                ['private_note' => 'PRIVATE TAX METADATA']), JSON_THROW_ON_ERROR),
        ];
        $id = DB::transaction(function () use ($document, $taxInput) {
            $parent = DB::table('document_payments')->insertGetId([
                'document_id' => $document, 'date_of_payment' => '2026-11-10', 'payment' => '50',
                'currency_type_id' => 'USD', 'payment_method_type_id' => 'cash-usd',
            ]);
            DB::table('document_payments')->insert([
                'document_id' => $document, 'date_of_payment' => '2026-11-10', 'payment' => '1.50', 'receipt_parent_id' => $parent, 'currency_type_id' => 'USD',
            ]);
            DB::table('document_payments')->where('id', $parent)->update(['payment' => '51']);
            DB::table('global_payments')->insert([
                'payment_type' => \App\Models\Tenant\DocumentPayment::class, 'payment_id' => $parent,
                'destination_type' => \App\Models\Tenant\Cash::class, 'destination_id' => 7, 'cash_session_id' => 7,
                'report_context' => json_encode(['version' => 2, 'currency_type_id' => 'USD', 'date' => '2026-11-10',
                    'direction' => 'income', 'method' => ['catalog' => 'payment_method_types', 'id' => 'cash-usd',
                        'collection_kind' => 'cash', 'cash_currency_type_id' => 'USD']], JSON_THROW_ON_ERROR),
            ]);
            return DB::table('document_taxes')->insertGetId([...$taxInput, 'document_payment_id' => $parent]);
        });
        DB::transaction(function () use ($id): void {
            DB::table('document_taxes')->where('id', $id)->update(['amount' => '2']);
            DB::table('document_taxes')->where('id', $id)->update(['amount' => '1.50']);
        });
        DB::beginTransaction();
        try {
            DB::table('document_taxes')->where('id', $id)->update(['amount' => '9']);
        } finally {
            DB::rollBack();
        }
        $replay = app(\Modules\Accounting\Services\NativeIgtfTaxReplay::class);
        $this->assertSame(2, $stream->publish(2, $epoch)['published']);
        try {
            $replay->verify($epoch, (string) $id);
            $this->fail('La publicación parcial puede partir la transacción de origen.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NATIVE_IGTF_REPLAY_PENDING', $problem->errorCode);
        }
        $this->assertSame(5, $stream->publish(100, $epoch)['published']);
        $fromInsert = $replay->verify($epoch, (string) $id);
        $this->assertSame('captured_insert', $fromInsert['initial_basis']);
        $this->assertSame('continuous', $fromInsert['joint_replay']['status']);
        $this->assertSame('active', $fromInsert['joint_replay']['treasury_state']);
        $this->assertSame(1, $fromInsert['joint_replay']['events']['receipt']);
        $this->assertFalse($fromInsert['joint_replay']['tax_base_exact_preserved']);
        $publication = app(\Modules\Accounting\Services\NativeIgtfPublicationBoundary::class);
        $anchor = ['sequence' => $fromInsert['published_through'], 'hash' => $fromInsert['stream_hash']];
        $sealed = $publication->seal($epoch, $anchor);
        $this->assertSame($anchor['sequence'], $sealed['sequence']);
        $this->assertSame($anchor['hash'], $sealed['stream_hash']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T.*Z$/D', $sealed['observed_at_utc']);

        $parentId = DB::table('document_taxes')->where('id', $id)->value('document_payment_id');
        DB::table('document_payments')->insert([
            'document_id' => $document, 'receipt_parent_id' => $parentId, 'date_of_payment' => '2026-11-10',
            'payment' => '1.50', 'currency_type_id' => 'USD',
        ]);
        try {
            $publication->seal($epoch, $anchor);
            $this->fail('No se puede sellar una cola pendiente.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NATIVE_IGTF_BOUNDARY_PENDING', $problem->errorCode);
        }
        $whilePending = $replay->verify($epoch, (string) $id, fiscalBoundaryHash: $sealed['receipt_hash']);
        $this->assertSame($fromInsert['joint_replay'], $whilePending['joint_replay']);
        $this->assertSame($sealed, $whilePending['fiscal_boundary']);

        $this->assertSame(1, $stream->publish(100, $epoch)['published']);
        try {
            $publication->seal($epoch, $anchor);
            $this->fail('Un punto anterior no puede sellarse como si fuera el cursor actual.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NATIVE_IGTF_BOUNDARY_CHECKPOINT', $problem->errorCode);
        }
        $laterReplay = $replay->verify($epoch, (string) $id, fiscalBoundaryHash: $sealed['receipt_hash']);
        $this->assertSame($whilePending, $laterReplay);
        try {
            $replay->verify($epoch, (string) $id, fiscalBoundaryHash: str_repeat('0', 64));
            $this->fail('Se requiere la huella del recibo sellado.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NATIVE_IGTF_BOUNDARY_CHECKPOINT', $problem->errorCode);
        }
        $afterDuplicate = $replay->verify($epoch, (string) $id);
        $this->assertSame('requires_review', $afterDuplicate['joint_replay']['status']);
        $this->assertSame('payment_links_changed', $afterDuplicate['joint_replay']['reason']);

        DB::table('document_taxes')->where('id', $id)->delete();
        $this->assertSame(1, $stream->publish(100, $epoch)['published']);
        $verified = $stream->verify($epoch);
        $this->assertSame(5, $verified['capture_profile_version']);
        $this->assertTrue($verified['treasury_context_captured']);
        $this->assertTrue($verified['fiscal_tax_changes_captured']);
        $journal = DB::table('accounting_native_inbox')->where('epoch', $epoch);
        $taxes = (clone $journal)->where('resource_table', 'document_taxes')->orderBy('stream_sequence')->get();
        $this->assertSame(['insert', 'update', 'update', 'delete'], $taxes->pluck('action')->all());
        $this->assertSame([5, 5, 5, 5], $taxes->pluck('contract_version')->map(fn($version) => (int) $version)->all());
        $taxBodies = $taxes->map(fn($row) => json_decode($row->body, true, 512, JSON_THROW_ON_ERROR));
        foreach ($taxes as $tax) { $this->assertStringNotContainsString('PRIVATE', $tax->body); }
        $this->assertSame(['n' => '3', 'd' => '2'], $taxBodies[0]['after']['calculation_snapshot_values']['amount_ves']);
        $this->assertTrue(Decimal::of($taxBodies[1]['after']['amount'])->isEqualTo('2'));
        $this->assertSame($taxBodies[0]['after'], $taxBodies[2]['after']);
        $this->assertNull($taxBodies[3]['after']);
        foreach ($journal->where('resource_table', 'document_payments')->where('action', 'insert')->orderBy('stream_sequence')->limit(2)->get() as $payment) {
            $paymentBody = json_decode($payment->body, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($taxBodies[0]['treasury_xid'], $paymentBody['treasury_xid']);
        }
        $this->assertSame($taxBodies[1]['treasury_xid'], $taxBodies[2]['treasury_xid']);

        $fiscalTimeline = $replay->verify($epoch, (string) $id, ['sequence' => $verified['sequence'], 'hash' => $verified['stream_hash']]);
        $this->assertTrue($fiscalTimeline['external_checkpoint_matched']);
        $this->assertSame(4, $fiscalTimeline['events']);
        $this->assertSame(1, $fiscalTimeline['generations']);
        $this->assertSame(0, $fiscalTimeline['image_gaps']);
        $this->assertSame('deleted', $fiscalTimeline['tax_row_state']);
        $this->assertNull($fiscalTimeline['last_image_hash']);
        $evidence = $fiscalTimeline['latest_insertion_evidence'];
        $this->assertSame($taxes[0]->event_uuid, $evidence['tax_event_id']);
        $this->assertNotSame($evidence['receipt_event_id'], $evidence['application_event_id']);
        $this->assertNotNull($evidence['treasury_event_id']);

        DB::table('document_taxes')->insert([...$taxInput, 'id' => $id,
            'document_payment_id' => $taxBodies[0]['after']['document_payment_id']]);
        DB::table('document_taxes')->where('id', $id)->update(['tax_kind' => 'IVA', 'code' => 'IVA']);
        DB::table('document_taxes')->where('id', $id)->update(['amount' => '2.50']);
        DB::table('document_taxes')->where('id', $id)->update(['tax_kind' => 'IGTF', 'code' => 'IGTF']);
        $this->assertSame(3, $stream->publish(100, $epoch)['published']);
        $afterGap = $replay->verify($epoch, (string) $id);
        $this->assertSame(2, $afterGap['generations']);
        $this->assertSame(1, $afterGap['image_gaps']);
        $this->assertSame('continuity_unverified', $afterGap['tax_row_state']);
        $this->assertNull($afterGap['latest_insertion_evidence']);
    }

    public function test_fiscal_replay_anchors_preexisting_tax_to_the_locked_activation_baseline(): void
    {
        $document = DB::table('documents')->insertGetId([...$this->capturedDocument(2029), 'external_id' => (string) Str::uuid()]);
        $payment = DB::table('document_payments')->insertGetId([
            'document_id' => $document, 'date_of_payment' => '2026-11-10', 'payment' => '50',
            'currency_type_id' => 'USD', 'payment_method_type_id' => 'cash-usd',
            'calculation_snapshot' => json_encode(Decimal::snapshot(['tax_base_exact' => '50/3'],
                ['private' => 'PRIVATE BASELINE']), JSON_THROW_ON_ERROR),
        ]);
        DB::table('document_payments')->insert([
            'document_id' => $document, 'receipt_parent_id' => $payment, 'date_of_payment' => '2026-11-10',
            'payment' => '1.50', 'currency_type_id' => 'USD',
        ]);
        $movement = DB::table('global_payments')->insertGetId([
            'payment_type' => \App\Models\Tenant\DocumentPayment::class, 'payment_id' => $payment,
            'destination_type' => \App\Models\Tenant\Cash::class, 'destination_id' => 7, 'cash_session_id' => 7,
            'report_context' => json_encode(['version' => 2, 'currency_type_id' => 'USD', 'date' => '2026-11-10',
                'direction' => 'income', 'method' => ['catalog' => 'payment_method_types', 'id' => 'cash-usd',
                    'collection_kind' => 'cash', 'cash_currency_type_id' => 'USD'], 'private' => 'PRIVATE TREASURY'],
                JSON_THROW_ON_ERROR),
        ]);
        $id = DB::table('document_taxes')->insertGetId([
            'document_id' => $document, 'document_payment_id' => $payment, 'tax_kind' => 'IGTF', 'code' => 'IGTF',
            'base' => '50', 'amount' => '1.50', 'base_ves' => '50', 'amount_ves' => '1.50', 'percentage' => '3',
        ]);
        $ambiguousPayment = DB::table('document_payments')->insertGetId([
            'document_id' => $document, 'date_of_payment' => '2026-11-10', 'payment' => '50',
        ]);
        foreach (range(1, 3) as $unused) {
            DB::table('document_payments')->insert([
                'document_id' => $document, 'receipt_parent_id' => $ambiguousPayment,
                'date_of_payment' => '2026-11-10', 'payment' => '1.50',
            ]);
        }
        $ambiguousTax = DB::table('document_taxes')->insertGetId([
            'document_id' => $document, 'document_payment_id' => $ambiguousPayment, 'tax_kind' => 'IGTF', 'code' => 'IGTF',
            'base' => '50', 'amount' => '1.50', 'base_ves' => '50', 'amount_ves' => '1.50', 'percentage' => '3',
        ]);
        $stream = app(NativeChangeStream::class);
        app(\Modules\Accounting\Support\NativeChangeContract::class)->install(true, true, true, true);
        try {
            $stream->activate();
            $this->fail('Incluso el perfil V5 preinstalado requiere una activación con bloqueo fiscal.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NATIVE_FISCAL_PROFILE_ACTIVATION_REQUIRED', $problem->errorCode);
        }
        $writer = $this->captureConnection('igtf_baseline_writer');
        $writer->beginTransaction();
        try {
            $writer->table('document_taxes')->where('id', $id)->update(['amount' => '1.75']);
            try {
                $stream->activate(true);
                $this->fail('No se debe sellar un punto inicial mientras escribe otra conexión.');
            } catch (QueryException $error) {
                $this->assertSame('55P03', $error->errorInfo[0]);
            }
            $writer->commit();
        } finally {
            while ($writer->transactionLevel() > 0) { $writer->rollBack(); }
            app('db')->purge('igtf_baseline_writer');
        }

        $activation = $stream->activate(true);
        $epoch = $activation['epoch'];
        $this->assertSame(2, $activation['fiscal_tax_baseline']['row_count']);
        $baseline = DB::table(\Modules\Accounting\Services\NativeIgtfTaxBaseline::ROWS)->where('epoch', $epoch)->where('native_id', $id)->sole();
        $image = json_decode($baseline->image, false, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue(Decimal::of($image->tax->amount)->isEqualTo('1.75'));
        $this->assertSame(['n' => '50', 'd' => '3'], (array) $image->receipt->tax_base_exact);
        $this->assertStringNotContainsString('PRIVATE', $baseline->image);
        $replay = app(\Modules\Accounting\Services\NativeIgtfTaxReplay::class);
        $observed = $replay->verify($epoch, (string) $id);
        $this->assertSame('present', $observed['tax_row_state']);
        $this->assertSame(0, $observed['events']);
        $this->assertSame('activation_baseline', $observed['initial_basis']);
        $publication = app(\Modules\Accounting\Services\NativeIgtfPublicationBoundary::class);
        $zero = $publication->seal($epoch, null);
        $this->assertSame(0, $zero['sequence']);
        $this->assertNull($zero['stream_hash']);
        $this->assertSame($observed['baseline_manifest_hash'], $zero['baseline_manifest_hash']);
        $writer = $this->captureConnection('igtf_boundary_writer');
        $writer->beginTransaction();
        try {
            $writer->table('document_taxes')->where('id', $id)->update(['amount' => '9']);
            try {
                $publication->seal($epoch, null);
                $this->fail('El sello fiscal debe esperar a que cierre la escritura de origen.');
            } catch (QueryException $error) {
                $this->assertSame('55P03', $error->errorInfo[0]);
            }
        } finally {
            $writer->rollBack();
            app('db')->purge('igtf_boundary_writer');
        }
        try {
            DB::table(\Modules\Accounting\Services\NativeIgtfPublicationBoundary::TABLE)
                ->where('receipt_hash', $zero['receipt_hash'])->delete();
            $this->fail('El recibo fiscal debe permanecer sellado.');
        } catch (QueryException $error) {
            $this->assertSame('45000', $error->errorInfo[0]);
        }
        $joint = $observed['opening_joint_evidence'];
        $this->assertSame('linked', $joint['status']);
        $this->assertSame('active', $joint['treasury_state']);
        $this->assertSame(1, $joint['application_count_up_to_two']);
        $this->assertSame(1, $joint['movement_count_up_to_two']);
        $this->assertTrue($joint['tax_base_exact_preserved']);
        $this->assertSame('continuous', $observed['joint_replay']['status']);
        $this->assertSame('active', $observed['joint_replay']['treasury_state']);
        $this->assertSame($joint['evidence_hash'], $observed['joint_replay']['state_hash']);
        $ambiguous = $replay->verify($epoch, (string) $ambiguousTax)['opening_joint_evidence'];
        $this->assertSame('requires_review', $ambiguous['status']);
        $this->assertSame('unverified', $ambiguous['treasury_state']);
        $this->assertSame(2, $ambiguous['application_count_up_to_two']);
        $this->assertSame($activation['fiscal_tax_baseline']['manifest_hash'], $observed['baseline_manifest_hash']);
        $this->assertTrue($replay->verify($epoch, (string) $id, baselineHash: $observed['baseline_manifest_hash'])['external_baseline_matched']);
        try {
            $replay->verify($epoch, (string) $id, baselineHash: str_repeat('0', 64));
            $this->fail('El ancla externa debe corresponder a la línea base.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NATIVE_IGTF_BASELINE_CHECKPOINT', $problem->errorCode);
        }
        try {
            DB::table(\Modules\Accounting\Services\NativeIgtfTaxBaseline::ROWS)->where('epoch', $epoch)->delete();
            $this->fail('Las filas de la línea base deben permanecer selladas.');
        } catch (QueryException $error) {
            $this->assertSame('45000', $error->errorInfo[0]);
        }

        DB::table('document_taxes')->where('id', $id)->update(['amount' => '2']);
        $this->assertSame(1, $stream->publish(100, $epoch)['published']);
        $result = $replay->verify($epoch, (string) $id);
        $this->assertSame('present', $result['tax_row_state']);
        $this->assertSame(0, $result['image_gaps']);
        $this->assertNotSame($observed['last_image_hash'], $result['last_image_hash']);
        $opening = $replay->verify($epoch, (string) $id, fiscalBoundaryHash: $zero['receipt_hash']);
        $this->assertSame(0, $opening['published_through']);
        $this->assertSame($observed['last_image_hash'], $opening['last_image_hash']);
        $this->assertSame($observed['baseline_manifest_hash'], $result['baseline_manifest_hash']);
        $this->assertNull($result['latest_insertion_evidence']);
        DB::table('global_payments')->where('id', $movement)->update(['destination_id' => 8]);
        $this->assertSame(1, $stream->publish(100, $epoch)['published']);
        $afterMovement = $replay->verify($epoch, (string) $id);
        $this->assertSame($joint, $afterMovement['opening_joint_evidence']);
        $this->assertSame('continuous', $afterMovement['joint_replay']['status']);
        $this->assertSame(1, $afterMovement['joint_replay']['events']['movement']);
        $this->assertSame('unverified', $afterMovement['joint_replay']['treasury_state']);
        $this->assertNotSame($joint['evidence_hash'], $afterMovement['joint_replay']['state_hash']);

        DB::table('document_payments')->where('id', $payment)->update([
            'calculation_snapshot' => json_encode(Decimal::snapshot(['tax_base_exact' => '17']), JSON_THROW_ON_ERROR),
        ]);
        $this->assertSame(1, $stream->publish(100, $epoch)['published']);
        $afterReceipt = $replay->verify($epoch, (string) $id);
        $this->assertSame('continuous', $afterReceipt['joint_replay']['status']);
        $this->assertSame(1, $afterReceipt['joint_replay']['events']['receipt']);
        $this->assertFalse($afterReceipt['joint_replay']['tax_base_exact_preserved']);

        DB::table('document_payments')->insert([
            'document_id' => $document, 'receipt_parent_id' => $payment, 'date_of_payment' => '2026-11-10',
            'payment' => '1.50', 'currency_type_id' => 'USD',
        ]);
        $this->assertSame(1, $stream->publish(100, $epoch)['published']);
        $afterDuplicate = $replay->verify($epoch, (string) $id);
        $this->assertSame('requires_review', $afterDuplicate['joint_replay']['status']);
        $this->assertSame('payment_links_changed', $afterDuplicate['joint_replay']['reason']);
        $this->assertArrayNotHasKey('state_hash', $afterDuplicate['joint_replay']);
    }

    public function test_fiscal_replay_preserves_the_legacy_tax_only_baseline_hash(): void
    {
        $epoch = (string) Str::uuid();
        $binding = ['contract_hash' => str_repeat('a', 64)];
        $image = ['id' => '17', 'document_id' => '8', 'document_payment_id' => '9',
            'tax_kind' => 'IGTF', 'code' => 'IGTF', 'base' => '50', 'amount' => '1.50', 'base_ves' => '50',
            'amount_ves' => '1.50', 'percentage' => '3', 'calculation_snapshot_sha256' => null,
            'calculation_snapshot_version' => null, 'calculation_snapshot_values' => null];
        $hash = \Modules\Accounting\Support\ReconciliationHash::class;
        $manifest = ['format' => 'accounting.native-igtf-tax-baseline.v1', 'epoch' => $epoch,
            'binding' => $binding, 'checkpoint_sequence' => 0, 'row_count' => 1, 'rows_hash' => hash('sha256', $hash::content($image))];
        $manifestHash = $hash::content($manifest);
        $baseline = \Modules\Accounting\Services\NativeIgtfTaxBaseline::class;
        DB::table('accounting_native_publish_state')->insert(['epoch' => $epoch, 'cursor' => 0]);
        DB::table($baseline::MANIFESTS)->insert(['epoch' => $epoch]);
        DB::table($baseline::ROWS)->insert(['epoch' => $epoch, 'native_id' => 17, 'image' => json_encode($image, JSON_THROW_ON_ERROR)]);
        DB::table($baseline::MANIFESTS)->where('epoch', $epoch)->update([
            'manifest' => json_encode($manifest, JSON_THROW_ON_ERROR), 'manifest_hash' => $manifestHash,
        ]);
        $result = DB::readSnapshot(fn() => app($baseline)->initialRow(['epoch' => $epoch, 'binding' => $binding], '17'));
        $this->assertSame($manifestHash, $result['manifest_hash']);
        $this->assertSame($image, (array) $result['image']);
        $this->assertNull($result['joint']);
    }

    public function test_fiscal_boundary_is_sealed_in_the_book_cut_and_reconciliation_intent(): void
    {
        $fixture = $this->nativeSourceFixture();
        $epoch = app(NativeChangeStream::class)->activate(true)['epoch'];
        $publication = app(\Modules\Accounting\Services\NativeIgtfPublicationBoundary::class);
        $receipt = $publication->seal($epoch, null);
        $day = $receipt['observed_date'];
        $input = ['from' => $day, 'to' => $day, 'source_company_id' => (string) $fixture['document']->source_company_id,
            'fiscal_boundary_hash' => $receipt['receipt_hash']];
        $service = app(\Modules\Accounting\Services\ReconciliationService::class);
        $key = 'fiscal-cut-' . Str::uuid();
        $result = $service->capture($input, $this->admin->id, $key);
        $cut = $service->show($result['run_id']);
        $bound = $cut['manifest']['fiscal_boundary'];
        $this->assertSame($receipt['receipt_hash'], $bound['receipt_hash']);
        $this->assertSame($receipt['observed_at_utc'], $bound['observed_at_utc']);
        $this->assertSame($day, $bound['observed_date']);
        $this->assertSame(0, $bound['sequence']);
        $this->assertFalse($bound['amounts_reconstructed_from_boundary']);
        $this->assertArrayNotHasKey('binding', $bound);
        $this->assertFalse($cut['manifest']['comparison_complete']);
        $closingEvidence = DB::readSnapshot(fn() => $service->closingEvidence($input['source_company_id'], $day, $day));
        $this->assertSame($result['manifest_hash'], $closingEvidence['manifest_hash']);
        $this->assertSame($bound, $closingEvidence['fiscal_boundary']);
        $this->assertSame($result, $service->capture($input, $this->admin->id, $key));

        $operation = \Modules\Accounting\Models\OperationResult::where('operation_key', $key)->sole();
        $this->assertSame($result, $service->confirmedOperationResult($operation));
        $operation->request_payload = [...$operation->request_payload, 'fiscal_boundary_hash' => str_repeat('f', 64)];
        try {
            $service->confirmedOperationResult($operation);
            $this->fail('El recibo recuperado debe corresponder a la huella solicitada.');
        } catch (ApiProblem $problem) {
            $this->assertSame('RECONCILIATION_RECEIPT_INTEGRITY', $problem->errorCode);
        }

        foreach ([
            [[...$input, 'fiscal_boundary_hash' => str_repeat('0', 64)], $key, 'IDEMPOTENCY_CONFLICT'],
            [[...$input, 'fiscal_boundary_hash' => str_repeat('0', 64)], 'unknown-fiscal-' . Str::uuid(), 'NATIVE_IGTF_BOUNDARY_CHECKPOINT'],
            [[...$input, 'from' => '2000-01-01', 'to' => '2000-01-01'], 'wrong-date-fiscal-' . Str::uuid(), 'NATIVE_IGTF_BOUNDARY_DATE'],
        ] as [$request, $requestKey, $code]) {
            try {
                $service->capture($request, $this->admin->id, $requestKey);
                $this->fail('El punto fiscal inválido debe impedir una captura parcial.');
            } catch (ApiProblem $problem) {
                $this->assertSame($code, $problem->errorCode);
            }
        }
        $this->assertSame(1, \Modules\Accounting\Models\ReconciliationRun::count());
        $this->assertSame($cut, $service->show($result['run_id']));
    }

    public function test_sealed_retention_state_uses_published_own_insertions_and_ignores_later_reversal(): void
    {
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate(true)['epoch'];
        $fixture = $this->nativeSourceFixture((string) Str::uuid());
        $date = $fixture['config']['input']['issue_date'];
        $nativeId = DB::table('document_received_retentions')->insertGetId([
            'document_id' => $fixture['id'], 'tax_kind' => 'IVA', 'application_status' => 'applied',
            'voucher_number' => str_replace('-', '', substr($date, 0, 7)) . '00000022',
            'voucher_date' => $date, 'agent_number' => $fixture['config']['party']->tax_id,
            'currency_type_id' => 'VES', 'exchange_rate' => '1', 'base' => '160',
            'percentage' => '75', 'amount' => '120', 'applied_amount' => '120',
        ]);
        $tail = $stream->publish(100, $epoch);
        $publication = app(\Modules\Accounting\Services\NativeIgtfPublicationBoundary::class);
        $seal = $publication->seal($epoch, ['sequence' => $tail['sequence'], 'hash' => $tail['stream_hash']]);
        $row = DB::table('document_received_retentions')->where('id', $nativeId);
        $row->update(['application_status' => 'reversed', 'applied_amount' => '0',
            'reversed_at' => $seal['observed_date'] . ' 12:00:00', 'currency_type_id' => 'USD',
            'base' => '200', 'amount' => '150']);
        $stream->publish(100, $epoch);
        $service = app(\Modules\Accounting\Services\ReconciliationService::class);
        $input = ['from' => $date, 'to' => $seal['observed_date'],
            'source_company_id' => (string) $fixture['document']->source_company_id,
            'fiscal_boundary_hash' => $seal['receipt_hash']];
        $capture = function () use ($service, $input, $nativeId): array {
            $result = $service->capture($input, $this->admin->id, 'retention-sealed-' . Str::uuid());
            $cut = $service->show($result['run_id']);
            $record = collect($cut['records'])->first(fn($row) => ($row['document']['retention_id'] ?? null) === (string) $nativeId);
            return [$cut, $record];
        };
        [$cut, $record] = $capture();
        $this->assertSame('reversed', $record['current']['status']);
        $this->assertSame('USD', $record['current']['voucher']['currency']);
        $this->assertSame('VES', $record['sealed_retention_voucher']['currency']);
        $this->assertSame(Decimal::fraction('160'), $record['sealed_retention_voucher']['amounts']['base']);
        $this->assertSame(Decimal::fraction('120'), $record['sealed_retention_voucher']['amounts']['amount']);
        $this->assertSame(Decimal::fraction('75'), $record['sealed_retention_voucher']['percentage']);
        $this->assertSame('verified', $record['sealed_retention_state']['integrity']);
        $this->assertSame('applied', $record['sealed_retention_state']['state']);
        $this->assertSame(['currency' => 'VES', 'amount' => Decimal::fraction('120')],
            $record['sealed_retention_state']['application']);
        $group = collect($cut['manifest']['groups'])->firstWhere('scope', 'retention_sealed_applications');
        $this->assertSame(Decimal::fraction('120'), $group['sides']['source']['amounts']['applied']['total']);
        $this->assertSame($seal['sequence'], $record['sealed_retention_state']['stream_sequence']);
        $this->assertSame(1, $cut['manifest']['fiscal_boundary']['retention_state_evidence']['verified']);
        $this->assertFalse($cut['manifest']['comparison_complete']);

        DB::table('documents')->where('id', $fixture['id'])->update(['external_id' => (string) Str::uuid()]);
        $stream->publish(100, $epoch);
        [$reused, $record] = $capture();
        $this->assertSame(['integrity' => 'unverified'], $record['sealed_retention_state']);
        $this->assertSame(['status' => 'unverified'], $record['sealed_retention_voucher']);
        $this->assertContains('retention_sealed_voucher_unverified', $record['issues']);
        $this->assertContains('retention_sealed_state_unverified', $record['issues']);
        $this->assertSame(0, $reused['manifest']['fiscal_boundary']['retention_state_evidence']['verified']);
    }

    public function test_fiscal_seal_recovers_retention_after_its_invoice_is_deleted(): void
    {
        $fixture = $this->nativeSourceFixture((string) Str::uuid());
        $date = $fixture['config']['input']['issue_date'];
        $values = ['document_id' => $fixture['id'], 'tax_kind' => 'IVA', 'application_status' => 'applied',
            'voucher_number' => str_replace('-', '', substr($date, 0, 7)) . '00000026',
            'voucher_date' => $date, 'agent_number' => $fixture['config']['party']->tax_id,
            'currency_type_id' => 'VES', 'exchange_rate' => '1', 'base' => '160',
            'percentage' => '75', 'amount' => '120', 'applied_amount' => '120'];
        $id = DB::table('document_received_retentions')->insertGetId($values);
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate(true)['epoch'];
        $seal = app(\Modules\Accounting\Services\NativeIgtfPublicationBoundary::class)->seal($epoch, null);
        $service = app(\Modules\Accounting\Services\ReconciliationService::class);
        $capture = function (?int $sourceCompanyId = null) use ($service, $fixture, $seal, $date, $id): array {
            $result = $service->capture(['from' => $date, 'to' => $seal['observed_date'],
                'source_company_id' => (string) ($sourceCompanyId ?? $fixture['document']->source_company_id),
                'fiscal_boundary_hash' => $seal['receipt_hash']], $this->admin->id, 'removed-retention-' . Str::uuid());
            $cut = $service->show($result['run_id']);
            return collect($cut['records'])->filter(fn($row) => ($row['document']['retention_id'] ?? null) === (string) $id)
                ->values()->all();
        };
        DB::table('document_received_retentions')->where('id', $id)->delete();
        $invoice = (array) DB::table('documents')->where('id', $fixture['id'])->first();
        DB::table('documents')->where('id', $fixture['id'])->delete();
        $this->assertSame([], $capture());
        $stream->publish(100, $epoch);
        $removed = $capture();
        $this->assertCount(1, $removed);
        $this->assertNull($removed[0]['current']);
        $this->assertSame('applied', $removed[0]['sealed_retention_state']['state']);
        $this->assertSame(Decimal::fraction('120'), $removed[0]['sealed_retention_voucher']['amounts']['amount']);
        $this->assertNotNull($removed[0]['task_id']);
        $otherSource = DB::table('companies')->insertGetId(['name' => 'Empresa ficticia B', 'number' => $this->b->tax_id]);
        $this->b->settings = [...($this->b->settings ?? []), 'source_company_id' => $otherSource];
        $this->b->save();
        app(\Modules\Accounting\Domain\CompanyContext::class)->run($this->b->fresh(), function () use ($capture, $otherSource) {
            $this->assertSame([], $capture($otherSource));
        });

        DB::table('documents')->insert([...$invoice, 'external_id' => (string) Str::uuid()]);
        $stream->publish(100, $epoch);
        foreach ($capture() as $record) {
            $this->assertSame(['status' => 'unverified'], $record['sealed_retention_voucher']);
            $this->assertSame(['integrity' => 'unverified'], $record['sealed_retention_state']);
        }
    }

    public function test_fiscal_seal_rediscovers_a_removed_retention_without_treating_a_reused_id_as_its_successor(): void
    {
        $fixture = $this->nativeSourceFixture((string) Str::uuid());
        $date = $fixture['config']['input']['issue_date'];
        $values = ['document_id' => $fixture['id'], 'tax_kind' => 'IVA', 'application_status' => 'applied',
            'voucher_number' => str_replace('-', '', substr($date, 0, 7)) . '00000026',
            'voucher_date' => $date, 'agent_number' => $fixture['config']['party']->tax_id,
            'currency_type_id' => 'VES', 'exchange_rate' => '1', 'base' => '160',
            'percentage' => '75', 'amount' => '120', 'applied_amount' => '120'];
        $id = DB::table('document_received_retentions')->insertGetId($values);
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate(true)['epoch'];
        $seal = app(\Modules\Accounting\Services\NativeIgtfPublicationBoundary::class)->seal($epoch, null);
        $service = app(\Modules\Accounting\Services\ReconciliationService::class);
        $capture = function () use ($service, $fixture, $seal, $date, $id): array {
            $result = $service->capture(['from' => $date, 'to' => $seal['observed_date'],
                'source_company_id' => (string) $fixture['document']->source_company_id,
                'fiscal_boundary_hash' => $seal['receipt_hash']], $this->admin->id, 'removed-retention-' . Str::uuid());
            $cut = $service->show($result['run_id']);
            return collect($cut['records'])->filter(fn($row) => ($row['document']['retention_id'] ?? null) === (string) $id)
                ->values()->all();
        };
        DB::table('document_received_retentions')->where('id', $id)->delete();
        $this->assertSame([], $capture(), 'Una eliminación pendiente no acredita la ausencia.');
        $stream->publish(100, $epoch);
        $removed = $capture();
        $this->assertCount(1, $removed);
        $this->assertNull($removed[0]['current']);
        $this->assertSame('applied', $removed[0]['sealed_retention_state']['state']);
        $this->assertSame(Decimal::fraction('120'), $removed[0]['sealed_retention_voucher']['amounts']['amount']);
        $this->assertSame(['retention_sealed_applications', 'retention_sealed_vouchers'], array_column($removed[0]['metrics'], 'scope'));
        $this->assertContains('retention_source_removed_after_seal', $removed[0]['issues']);
        $this->assertNotNull($removed[0]['task_id']);
        $this->assertCount(1, $capture(), 'No se duplica el antecedente del corte anterior.');

        DB::table('document_received_retentions')->insert([...$values, 'id' => $id, 'voucher_number' => $values['voucher_number'] . 'N',
            'amount' => '25', 'applied_amount' => '25']);
        $stream->publish(100, $epoch);
        $reused = $capture();
        $this->assertCount(1, $reused);
        $this->assertSame(Decimal::fraction('25'), $reused[0]['current']['voucher']['exact']['amount']);
        $this->assertSame(['status' => 'unverified'], $reused[0]['sealed_retention_voucher']);
    }

    public function test_fiscal_seal_carries_the_immutable_opening_state_for_existing_retentions(): void
    {
        $fixture = $this->nativeSourceFixture((string) Str::uuid());
        $date = $fixture['config']['input']['issue_date'];
        $id = DB::table('document_received_retentions')->insertGetId([
            'document_id' => $fixture['id'], 'tax_kind' => 'IVA', 'application_status' => 'applied',
            'voucher_number' => str_replace('-', '', substr($date, 0, 7)) . '00000024',
            'voucher_date' => $date, 'agent_number' => $fixture['config']['party']->tax_id,
            'currency_type_id' => 'VES', 'exchange_rate' => '1', 'base' => '160',
            'percentage' => '75', 'amount' => '120', 'applied_amount' => '120',
            'calculation_snapshot' => json_encode(Decimal::snapshot(['applied_amount' => '120'])),
        ]);
        $stream = app(NativeChangeStream::class);
        $activation = $stream->activate(true);
        $epoch = $activation['epoch'];
        $this->assertSame(2, $activation['retention_opening_baseline']['row_count']);
        $publication = app(\Modules\Accounting\Services\NativeIgtfPublicationBoundary::class);
        $seal = $publication->seal($epoch, null);
        $this->assertSame($activation['retention_opening_baseline']['manifest_hash'], $seal['retention_opening_hash']);

        DB::table('document_received_retentions')->where('id', $id)->update([
            'application_status' => 'reversed', 'applied_amount' => '0', 'reversed_at' => $date . ' 13:00:00',
        ]);
        $tail = $stream->publish(100, $epoch);
        $after = $publication->seal($epoch, ['sequence' => $tail['sequence'], 'hash' => $tail['stream_hash']]);
        $service = app(\Modules\Accounting\Services\ReconciliationService::class);
        $capture = function (array $point) use ($service, $fixture, $date, $id): array {
            $receipt = $service->capture(['from' => $date, 'to' => $point['observed_date'],
                'source_company_id' => (string) $fixture['document']->source_company_id,
                'fiscal_boundary_hash' => $point['receipt_hash']], $this->admin->id, 'retention-opening-' . Str::uuid());
            $cut = $service->show($receipt['run_id']);
            return collect($cut['records'])->first(fn($row) => ($row['document']['retention_id'] ?? null) === (string) $id)
                ['sealed_retention_state'];
        };
        $opening = $capture($seal);
        $this->assertSame('applied', $opening['state']);
        $this->assertSame(0, $opening['stream_sequence']);
        $this->assertSame(Decimal::fraction('120'), $opening['application']['amount']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $opening['opening_image_hash']);
        $this->assertArrayNotHasKey('event_hash', $opening);
        $published = $capture($after);
        $this->assertSame('reversed', $published['state']);
        $this->assertSame(Decimal::fraction('0'), $published['application']['amount']);
        $this->assertSame($tail['sequence'], $published['stream_sequence']);
        $this->assertArrayHasKey('event_hash', $published);

        DB::table('document_received_retentions')->where('id', $id)->update([
            'application_status' => 'applied', 'applied_amount' => '121', 'reversed_at' => null,
        ]);
        $different = $stream->publish(100, $epoch);
        $inconsistent = $publication->seal($epoch, ['sequence' => $different['sequence'], 'hash' => $different['stream_hash']]);
        $this->assertSame(['currency' => 'VES', 'amount' => null], $capture($inconsistent)['application']);

        $legacy = array_diff_key($seal, ['retention_opening_hash' => true, 'retention_voucher_observation' => true, 'receipt_hash' => true]);
        $legacyHash = \Modules\Accounting\Support\ReconciliationHash::content($legacy);
        DB::table(\Modules\Accounting\Services\NativeIgtfPublicationBoundary::TABLE)->insert([
            'epoch' => $epoch, 'receipt_hash' => $legacyHash, 'receipt' => json_encode($legacy, JSON_THROW_ON_ERROR),
        ]);
        $this->assertSame(['integrity' => 'unverified'], $capture([...$legacy, 'receipt_hash' => $legacyHash]));
        try {
            DB::table(\Modules\Accounting\Services\NativeRetentionOpeningBaseline::ROWS)->where('epoch', $epoch)->delete();
            $this->fail('Las filas de la línea base sellada deben conservarse.');
        } catch (\Illuminate\Database\QueryException $error) {
            $this->assertStringContainsString('línea base de retenciones es inmutable', $error->getMessage());
        }
    }

    public function test_fiscal_capture_does_not_replace_an_active_treasury_profile(): void
    {
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $before = $stream->verify($epoch);
        try {
            $stream->activate(true);
            $this->fail('Una época de tesorería activa debe conservar sus disparadores.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NATIVE_FISCAL_PROFILE_REQUIRES_NEW_EPOCH', $problem->errorCode);
        }
        $this->assertSame(4, $before['capture_profile_version']);
        $this->assertFalse($before['fiscal_tax_changes_captured']);
        $this->assertSame($before, $stream->verify($epoch));
    }

    public function test_native_stream_publishes_only_bounded_treasury_context(): void
    {
        $document = DB::table('documents')->insertGetId($this->capturedDocument(2026));
        $service = app(NativeChangeStream::class);
        $epoch = $service->activate()['epoch'];
        $context = ['version' => 2, 'currency_type_id' => 'VES', 'date' => '2026-11-10', 'direction' => 'income',
            'method' => ['catalog' => 'payment_method_types', 'id' => '03', 'collection_kind' => 'account',
                'bank_account_id' => '9', 'description' => 'PRIVATE ACCOUNT DESCRIPTION'],
            'party' => 'PRIVATE PARTY'];
        $id = DB::transaction(function () use ($context, $document) {
            $payment = DB::table('document_payments')->insertGetId([
                'document_id' => $document, 'date_of_payment' => '2026-11-10', 'payment' => '116',
            ]);
            return DB::table('global_payments')->insertGetId([
                'payment_type' => \App\Models\Tenant\DocumentPayment::class, 'payment_id' => $payment,
                'destination_type' => \App\Models\Tenant\BankAccount::class, 'destination_id' => 9,
                'report_context' => json_encode($context, JSON_THROW_ON_ERROR),
            ]);
        });
        $context['reversal'] = ['date' => '2026-11-11 10:30:00', 'reason' => 'Eliminación del registro comercial',
            'amounts' => ['version' => 1, 'values' => ['amount' => ['n' => '811', 'd' => '7']]],
            'user_id' => 99];
        DB::table('global_payments')->where('id', $id)->update(['report_context' => json_encode($context, JSON_THROW_ON_ERROR)]);
        $this->assertSame(3, $service->publish(3, $epoch)['published']);
        $verified = $service->verify($epoch);
        $this->assertSame(4, $verified['capture_profile_version']);
        $this->assertTrue($verified['treasury_context_captured']);
        $journal = DB::table('accounting_native_inbox')->where('epoch', $epoch);
        $payment = json_decode((clone $journal)->where('resource_table', 'document_payments')->sole()->body, true, 512, JSON_THROW_ON_ERROR);
        $events = $journal->where('resource_table', 'global_payments')->orderBy('stream_sequence')->get();
        $this->assertSame([4, 4], $events->pluck('contract_version')->map(fn($version) => (int) $version)->all());
        $first = json_decode($events[0]->body, true, 512, JSON_THROW_ON_ERROR);
        $second = json_decode($events[1]->body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($payment['treasury_xid'], $first['treasury_xid']);
        $this->assertNotSame($first['treasury_xid'], $second['treasury_xid']);
        $this->assertSame($payment['after']['id'], $first['after']['payment_id']);
        $this->assertSame($first['after'], $second['before']);
        $this->assertSame('9', $second['after']['treasury_context']['method']['bank_account_id']);
        $this->assertSame(['n' => '811', 'd' => '7'], $second['after']['treasury_context']['reversal']['amounts']['values']['amount']);
        $this->assertArrayNotHasKey('user_id', $second['after']['treasury_context']['reversal']);
        $this->assertStringNotContainsString('PRIVATE', $events[1]->body);
    }

    public function test_treasury_migration_reports_an_active_v3_epoch_without_changing_its_evidence(): void
    {
        $contract = app(\Modules\Accounting\Support\NativeChangeContract::class);
        $contract->changePurchaseReviewWhenInactive(true);
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $document = DB::table('documents')->insertGetId($this->capturedDocument(2027));
        $stream->publish(100, $epoch);
        $journal = DB::table('accounting_native_inbox')->where('epoch', $epoch);
        $before = (array) (clone $journal)->sole();

        $migration = require __DIR__ . '/../Database/Migrations/2026_12_01_003100_capture_native_treasury_context.php';
        $migration->up();
        $verified = $stream->verify($epoch);
        $this->assertSame(3, $verified['capture_profile_version']);
        $this->assertFalse($verified['treasury_context_captured']);
        $this->assertSame($before, (array) (clone $journal)->sole());

        DB::transaction(function () use ($document): void {
            $payment = DB::table('document_payments')->insertGetId([
                'document_id' => $document, 'date_of_payment' => '2026-11-10', 'payment' => '116',
            ]);
            DB::table('global_payments')->insert([
                'payment_type' => \App\Models\Tenant\DocumentPayment::class, 'payment_id' => $payment,
                'destination_type' => \App\Models\Tenant\BankAccount::class, 'destination_id' => 9,
            ]);
        });
        $stream->publish(100, $epoch);
        $movement = (clone $journal)->where('resource_table', 'global_payments')->sole();
        $this->assertArrayNotHasKey('treasury_xid', json_decode($movement->body, true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame($before, (array) $journal->where('event_uuid', $before['event_uuid'])->sole());
    }

    public function test_treasury_upgrade_keeps_the_published_hash_and_captures_new_movements(): void
    {
        $contract = app(\Modules\Accounting\Support\NativeChangeContract::class);
        $contract->changePurchaseReviewWhenInactive(true);
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $doc = DB::table('documents')->insertGetId($this->capturedDocument(2028));
        $published = $stream->publish(100, $epoch);
        $anchor = ['sequence' => $published['sequence'], 'hash' => $published['stream_hash']];
        $baseline = app(\Modules\Accounting\Services\NativeSalesBaseline::class);
        $baseline->capture($epoch, $anchor);
        $baselineBefore = $baseline->verify($epoch, $anchor);
        $original = $contract->fingerprint();
        $control = (array) DB::table('accounting_native_capture_control')->sole();
        DB::table('documents')->where('id', $doc)->update(['state_type_id' => '11']);
        try {
            $stream->upgradeTreasury($epoch, $anchor);
            $this->fail('No se cambia el perfil mientras queden eventos pendientes.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NATIVE_STREAM_TRANSITION_PENDING', $problem->errorCode);
        }
        $this->assertSame($original, $contract->fingerprint());
        $published = $stream->publish(100, $epoch, $anchor);
        $anchor = ['sequence' => $published['sequence'], 'hash' => $published['stream_hash']];
        $receipt = $stream->upgradeTreasury($epoch, $anchor);
        $this->assertSame($original, $receipt['from_hash']);
        $this->assertSame($contract->fingerprint(), $receipt['to_hash']);
        $this->assertSame($receipt, $stream->upgradeTreasury($epoch, $anchor));
        $this->assertSame($control, (array) DB::table('accounting_native_capture_control')->sole());
        DB::transaction(function () use ($doc): void {
            $payment = DB::table('document_payments')->insertGetId([
                'document_id' => $doc, 'date_of_payment' => '2026-11-10', 'payment' => '116',
            ]);
            DB::table('global_payments')->insert([
                'payment_type' => \App\Models\Tenant\DocumentPayment::class, 'payment_id' => $payment,
                'destination_type' => \App\Models\Tenant\BankAccount::class, 'destination_id' => 9,
            ]);
        });
        $stream->publish(100, $epoch, $anchor);
        $verified = $stream->verify($epoch, $anchor);
        $this->assertTrue($verified['external_checkpoint_matched']);
        $this->assertTrue($verified['treasury_context_captured']);
        $this->assertSame($receipt, $verified['profile_transition']);
        $this->assertSame($baselineBefore['manifest_hash'], $baseline->verify($epoch, $anchor)['manifest_hash']);
        $recovered = DB::readSnapshot(fn() => $stream->verifyRecoverySnapshot($epoch,
            ['sequence' => $verified['sequence'], 'hash' => $verified['stream_hash']], [$anchor]));
        $this->assertSame($receipt, $recovered['profile_transition']);
        $this->assertSame($anchor['sequence'] + 2, $verified['sequence']);
        $movement = DB::table('accounting_native_inbox')->where('epoch', $epoch)
            ->where('resource_table', 'global_payments')->sole();
        $this->assertSame(4, (int) $movement->contract_version);
        $this->assertArrayHasKey('treasury_xid', json_decode($movement->body, true, 512, JSON_THROW_ON_ERROR));
        try {
            DB::table('accounting_native_profile_transitions')->where('epoch', $epoch)->delete();
            $this->fail('El recibo de la transición es inmutable.');
        } catch (QueryException $error) {
            $this->assertSame('45000', (string) $error->getCode());
        }
    }

    public function test_treasury_upgrade_supports_an_active_empty_epoch(): void
    {
        app(\Modules\Accounting\Support\NativeChangeContract::class)->changePurchaseReviewWhenInactive(true);
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $receipt = $stream->upgradeTreasury($epoch, ['sequence' => 0, 'hash' => null]);
        $this->assertSame(0, $receipt['sequence']);
        $this->assertNull($receipt['stream_hash']);
        $this->assertSame($receipt, $stream->verify($epoch)['profile_transition']);
    }

    public function test_treasury_upgrade_scheduled_journal_blocks_recovery_at_the_same_pretransition_cursor(): void
    {
        $directory = sys_get_temp_dir() . '/accounting-checkpoint-' . Str::uuid();
        app('config')->set('accounting.native_change_schedule.checkpoints', $directory);
        app(\Modules\Accounting\Support\NativeChangeContract::class)->changePurchaseReviewWhenInactive(true);
        $stream = app(NativeChangeStream::class);
        $checkpoint = app(NativeChangeCheckpoint::class);
        $hostname = 'treasury-transition.example.invalid';
        $epoch = $stream->activate()['epoch'];
        DB::table('documents')->insert($this->capturedDocument(2029));
        $published = $stream->publish(100, $epoch);
        $seed = ['sequence' => $published['sequence'], 'hash' => $published['stream_hash']];
        try {
            $checkpoint->arm($hostname, $epoch, $seed);
            try {
                $checkpoint->upgradeTreasuryManually($hostname, $epoch, $seed);
                $this->fail('Una época programada debe conservar su recibo externo.');
            } catch (ApiProblem $problem) {
                $this->assertSame('NATIVE_STREAM_TRANSITION_SCHEDULED', $problem->errorCode);
            }
            $path = $directory . '/' . hash('sha256', $hostname . "\0" . $epoch) . '.json';
            $receiptHash = null;
            try {
                $stream->upgradeTreasury($epoch, $seed, function ($receipt) use ($path, &$receiptHash) {
                    $receiptHash = $receipt['receipt_hash'];
                    $journal = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
                    $journal['profile_transition_hash'] = $receiptHash;
                    file_put_contents($path, json_encode($journal, JSON_THROW_ON_ERROR));
                    throw new \RuntimeException('Simula interrupción tras guardar el recibo.');
                });
                $this->fail('La transacción debía revertirse.');
            } catch (\RuntimeException $error) {
                $this->assertSame('Simula interrupción tras guardar el recibo.', $error->getMessage());
            }
            $this->assertSame(3, $stream->verify($epoch, $seed)['capture_profile_version']);
            foreach ([
                fn() => DB::readSnapshot(fn() => $checkpoint->verifyRecovery($hostname, $epoch, $seed)),
                fn() => $checkpoint->run($hostname, $epoch, $seed, 1),
            ] as $operation) {
                try {
                    $operation();
                    $this->fail('Se requiere el mismo recibo en la base y en el registro externo.');
                } catch (ApiProblem $problem) {
                    $this->assertSame('NATIVE_STREAM_TRANSITION_MISMATCH', $problem->errorCode);
                }
            }

            $receipt = $checkpoint->upgradeTreasury($hostname, $epoch, $seed);
            $this->assertSame($receiptHash, $receipt['receipt_hash']);
            $recovered = DB::readSnapshot(fn() => $checkpoint->verifyRecovery($hostname, $epoch, $seed));
            $this->assertSame($receipt, $recovered['profile_transition']);
            DB::table('documents')->insert($this->capturedDocument(2030));
            $this->assertSame(1, $checkpoint->run($hostname, $epoch, $seed, 1)['published']);
        } finally {
            (new Filesystem())->deleteDirectory($directory);
        }
    }

    public function test_treasury_upgrade_restores_real_postgresql_dumps_against_the_external_receipt(): void
    {
        $directory = sys_get_temp_dir() . '/accounting-restore-transition-' . Str::uuid();
        app('config')->set('accounting.native_change_schedule.checkpoints', $directory);
        app(\Modules\Accounting\Support\NativeChangeContract::class)->changePurchaseReviewWhenInactive(true);
        $backup = new \App\Database\PostgresBackup();
        $stream = app(NativeChangeStream::class);
        $checkpoint = app(NativeChangeCheckpoint::class);
        $control = app('db')->connection('control');
        \Tests\Support\PostgresTestEnvironment::assertServer($control);
        $source = DB::getConfig();
        $hostname = 'treasury-restore.example.invalid';
        $epoch = $stream->activate()['epoch'];
        DB::table('documents')->insert($this->capturedDocument(2031));
        $published = $stream->publish(100, $epoch);
        $seed = ['sequence' => $published['sequence'], 'hash' => $published['stream_hash']];
        $restoredDatabases = [];
        $createdRoles = [];
        $oldStorage = config('accounting.private_storage');
        $storage = app(\Modules\Accounting\Support\PrivateStorage::class);
        $reports = app(\Modules\Accounting\Services\ReportExportService::class);
        $readiness = app(\Modules\Accounting\Services\RecoveryReadiness::class);
        try {
            $checkpoint->arm($hostname, $epoch, $seed);
            $baseline = app(\Modules\Accounting\Services\NativeSalesBaseline::class);
            $sealed = $baseline->capture($epoch, $seed);
            $backup->dump($source, $directory . '/before.dump');
            $receipt = $checkpoint->upgradeTreasury($hostname, $epoch, $seed);
            config(['accounting.private_storage' => $directory . '/source-private']);
            $view = app(\Modules\Accounting\Services\ReportService::class)->build('journal', []);
            $saved = $reports->capture('journal', $view['filters'], $view['review_token'], $this->admin->id);
            $job = \Modules\Accounting\Models\ReportJob::findOrFail($saved['id']);
            $reports->download($job->id, 'csv', $this->admin->id);
            $artifact = \Modules\Accounting\Models\ReportArtifact::where('report_job_id', $job->id)->sole();
            $files = [];
            $digests = [];
            foreach ([$job->path, $artifact->path] as $path) {
                $archivePath = 'accounting/' . $job->organization_id . '/' . $job->company_id . '/' . $path;
                $files[$archivePath] = $storage->resolve($path);
                $digests[$archivePath] = hash_file('sha256', $files[$archivePath]);
            }
            $sourceReadiness = $readiness->verify($hostname, 'scheduled', $epoch, $seed, null);
            $this->assertSame('checks_passed', $sourceReadiness['state']);
            $serverVersion = $backup->dump($source, $directory . '/after.dump');
            $backup->pack([$source['database'] => $directory . '/after.dump'], $files, $directory . '/after.zip', ['server_version' => $serverVersion], $digests);
            $backup->extract($directory . '/after.zip', 'databases/', $directory . '/restored-dumps');
            config(['accounting.private_storage' => $directory . '/restored-private']);

            $targetReviews = [];
            $authorizedTarget = null;
            $authorizationPath = $directory . '/capture-authorization.json';
            $signer = sodium_crypto_sign_keypair();
            config(['accounting.capture_recovery.public_key' => bin2hex(sodium_crypto_sign_publickey($signer))]);
            $authorizations = app(\Modules\Accounting\Support\CaptureRecoveryAuthorization::class);
            $format = $authorizations::FORMAT;
            $signed = function (string $review, int $expiry) use ($format, $signer): string {
                $payload = json_encode(['format' => $format, 'review_sha256' => $review,
                    'expires_at' => $expiry, 'source_fence_sha256' => hash('sha256', 'Cese de escritura ficticio')],
                    JSON_THROW_ON_ERROR);
                $signature = sodium_crypto_sign_detached($format . "\0" . $payload, sodium_crypto_sign_secretkey($signer));
                return json_encode(['payload' => $payload, 'signature' => bin2hex($signature)], JSON_THROW_ON_ERROR);
            };
            foreach (['before', 'after', 'after'] as $stage) {
                $database = 'sab_fiscal_test_' . bin2hex(random_bytes(6));
                $target = $this->provisionCaptureRestoreOwner($control, $source, $database, $createdRoles);
                $restoredDatabases[] = $database;
                $dump = $stage === 'before' ? $directory . '/before.dump'
                    : $directory . '/restored-dumps/' . $source['database'] . '.dump';
                $backup->restore($target, $dump);
                app('db')->purge('tenant');
                app('config')->set('database.connections.tenant', $target);
                $role = DB::selectOne("SELECT current_user AS name, rolsuper FROM pg_roles WHERE rolname = current_user");
                $this->assertSame($database, $role->name);
                $this->assertSame(0, (int) $role->rolsuper);
                if ($stage === 'after') {
                    $backup->extract($directory . '/after.zip', 'accounting/', $storage::tenantRoot($database));
                }

                $physical = DB::readSnapshot(fn() => $stream->verifyRecoverySnapshot($epoch, $seed));
                $this->assertSame($seed['hash'], $physical['stream_hash']);
                $this->assertFalse($physical['binding_matches'], 'El clon restaurado lleva otro nombre de base.');
                if ($stage === 'before') {
                    try {
                        DB::readSnapshot(fn() => $checkpoint->verifyRecovery($hostname, $epoch, $seed));
                        $this->fail('El respaldo anterior no contiene la transición confirmada.');
                    } catch (ApiProblem $problem) {
                        $this->assertSame('NATIVE_STREAM_TRANSITION_MISMATCH', $problem->errorCode);
                    }
                    continue;
                }
                $checked = DB::readSnapshot(fn() => $checkpoint->verifyRecovery($hostname, $epoch, $seed));
                $this->assertSame($receipt, $checked['profile_transition']);
                $restored = $readiness->verify($hostname, 'scheduled', $epoch, $seed, $sourceReadiness['controls_sha256']);
                $this->assertTrue($restored['external_controls_matched']);
                $this->assertSame('NATIVE_STREAM_BINDING', $restored['native']['code']);
                $this->assertSame('blocked', $restored['state']);
                $this->assertTrue($restored['capture_binding_reviewable']);
                $review = $restored['capture_binding_review'];
                $this->assertSame($sourceReadiness['controls_sha256'], $review['controls_sha256']);
                $this->assertSame($receipt['receipt_hash'], $review['transition_sha256']);
                $this->assertSame($seed['hash'], $review['stream_hash']);
                $this->assertNotSame($review['retained'], $review['restored']);
                $this->assertSame($review, $readiness->verify($hostname, 'scheduled', $epoch, $seed,
                    $sourceReadiness['controls_sha256'])['capture_binding_review']);
                if ($targetReviews === []) {
                    $this->assertNull($authorizations->verify($signed($review['review_sha256'], now()->timestamp), $review));
                    file_put_contents($authorizationPath, $signed($review['review_sha256'], now()->timestamp + 3600));
                    $verifiedAuthorization = $authorizations->read($authorizationPath, $review);
                    $this->assertSame($review['review_sha256'], $verifiedAuthorization['review_sha256']);
                    $this->assertNull($authorizations->read($authorizationPath, array_replace($review, ['hostname' => 'other.invalid'])));
                    $this->assertSame(hash('sha256', 'Cese de escritura ficticio'), $verifiedAuthorization['source_fence_sha256']);
                    $this->assertNull($authorizations->verify(str_replace('signature', 'altered', file_get_contents($authorizationPath)), $review));
                } else {
                    $this->assertNull($authorizations->read($authorizationPath, $review));
                }
                $targetReviews[] = $review['review_sha256'];
                $unanchored = $readiness->verify($hostname, 'scheduled', $epoch, $seed, null);
                $this->assertFalse($unanchored['capture_binding_reviewable']);
                $wrongControls = $readiness->verify($hostname, 'scheduled', $epoch, $seed, str_repeat('0', 64));
                $this->assertFalse($wrongControls['capture_binding_reviewable']);
                $this->assertArrayNotHasKey('capture_binding_review', $wrongControls);
                $artifactPath = $storage->resolve($artifact->path);
                $this->assertTrue(rename($artifactPath, $artifactPath . '.retained'));
                $missingFile = $readiness->verify($hostname, 'scheduled', $epoch, $seed, $sourceReadiness['controls_sha256']);
                $this->assertTrue($missingFile['external_controls_matched']);
                $this->assertFalse($missingFile['capture_binding_reviewable']);
                $this->assertTrue(rename($artifactPath . '.retained', $artifactPath));
                if (count($targetReviews) === 1) {
                    $authorizedTarget = $target;
                    $intent = $checkpoint->recordBindingIntent($hostname, $epoch, $seed, $sourceReadiness['controls_sha256'], $authorizationPath);
                    $this->assertSame($verifiedAuthorization['authorization_sha256'], $intent['authorization_sha256']);
                    $this->assertSame($intent, $checkpoint->recordBindingIntent(
                        $hostname, $epoch, $seed, $sourceReadiness['controls_sha256'], $authorizationPath));
                    file_put_contents($authorizationPath, $signed($review['review_sha256'], now()->timestamp + 7200));
                    $renewed = $checkpoint->recordBindingIntent($hostname, $epoch, $seed, $sourceReadiness['controls_sha256'], $authorizationPath);
                    $this->assertSame($intent['review_sha256'], $renewed['review_sha256']);
                    $this->assertNotSame($intent['authorization_sha256'], $renewed['authorization_sha256']);
                } else {
                    try {
                        $checkpoint->recordBindingIntent($hostname, $epoch, $seed, $sourceReadiness['controls_sha256'], $authorizationPath);
                        $this->fail('El segundo destino no puede sustituir la intención autorizada.');
                    } catch (ApiProblem $problem) {
                        $this->assertSame('NATIVE_STREAM_BINDING_AUTHORIZATION', $problem->errorCode);
                    }
                }
                $this->assertSame($artifact->sha256, hash_file('sha256', $artifactPath));
            }
            $this->assertCount(2, array_unique($targetReviews));
            app('db')->purge('tenant');
            app('config')->set('database.connections.tenant', $source);
            try {
                $checkpoint->run($hostname, $epoch, $seed, 1);
                $this->fail('La publicación programada debe esperar la resolución de la intención.');
            } catch (ApiProblem $problem) {
                $this->assertSame('NATIVE_STREAM_BINDING_INTENT_PENDING', $problem->errorCode);
            }
            try {
                $checkpoint->publishManually($hostname, $epoch, $seed, 1);
                $this->fail('La publicación manual debe respetar el diario asignado.');
            } catch (ApiProblem $problem) {
                $this->assertSame('NATIVE_STREAM_PUBLICATION_SCHEDULED', $problem->errorCode);
            }
            try {
                $checkpoint->publishManually('alias.example.invalid', $epoch, $seed, 1, [$hostname, 'alias.example.invalid']);
                $this->fail('Un dominio alternativo no habilita otra publicación.');
            } catch (ApiProblem $problem) {
                $this->assertSame('NATIVE_STREAM_JOURNAL_HOSTNAME', $problem->errorCode);
            }
            app('db')->purge('tenant');
            app('config')->set('database.connections.tenant', $authorizedTarget);
            $applied = $checkpoint->applyBindingIntent($hostname, $epoch, $seed,
                $sourceReadiness['controls_sha256'], $authorizationPath);
            $this->assertSame($targetReviews[0], $applied['review_sha256']);
            $this->assertSame($applied, $checkpoint->applyBindingIntent($hostname, $epoch, $seed,
                $sourceReadiness['controls_sha256'], $authorizationPath));
            $ready = $readiness->verify($hostname, 'scheduled', $epoch, $seed, $sourceReadiness['controls_sha256']);
            $this->assertSame('ready', $ready['state']);
            $this->assertSame($applied['receipt_sha256'], $ready['native']['binding_receipt_sha256']);
            $this->assertSame($applied['original_tenant_hash'], \Modules\Accounting\Support\NativeSourceTenant::evidenceIdentity());
            $this->assertSame($sealed['manifest_hash'], $baseline->verify($epoch, $seed)['manifest_hash']);
            DB::table('documents')->insert($this->capturedDocument(2032));
            $this->assertSame($seed['sequence'] + 1, $checkpoint->run($hostname, $epoch, $seed, 1)['sequence']);
            $restoredJob = \Modules\Accounting\Models\ReportJob::findOrFail($job->id);
            $download = $reports->download($restoredJob->id, 'csv', $this->admin->id);
            $this->assertSame($artifact->sha256, hash_file('sha256', $download['path']));

            $latestControls = $readiness->verify($hostname, 'scheduled', $epoch, $seed, null)['controls_sha256'];
            $backup->dump($authorizedTarget, $directory . '/after-first-recovery.dump');
            $database = 'sab_fiscal_test_' . bin2hex(random_bytes(6));
            $target = $this->provisionCaptureRestoreOwner($control, $source, $database, $createdRoles);
            $restoredDatabases[] = $database;
            $backup->restore($target, $directory . '/after-first-recovery.dump');
            $backup->extract($directory . '/after.zip', 'accounting/', $storage::tenantRoot($database));
            app('db')->purge('tenant');
            app('config')->set('database.connections.tenant', $target);

            $nextReview = $readiness->verify($hostname, 'scheduled', $epoch, $seed, $latestControls)['capture_binding_review'];
            $this->assertSame($applied['receipt_sha256'], $nextReview['previous_binding_receipt_sha256']);
            $this->assertNull($authorizations->read($authorizationPath, $nextReview));
            file_put_contents($authorizationPath, $signed($nextReview['review_sha256'], now()->timestamp + 3600));
            $checkpoint->recordBindingIntent($hostname, $epoch, $seed, $latestControls, $authorizationPath);
            app('db')->purge('tenant');
            app('config')->set('database.connections.tenant', $authorizedTarget);
            $originAfterIntent = $readiness->verify($hostname, 'scheduled', $epoch, $seed, $latestControls);
            $this->assertSame('blocked', $originAfterIntent['state']);
            $this->assertSame('NATIVE_STREAM_BINDING_INTENT_PENDING', $originAfterIntent['native']['code']);
            app('db')->purge('tenant');
            app('config')->set('database.connections.tenant', $target);
            $second = $checkpoint->applyBindingIntent($hostname, $epoch, $seed, $latestControls, $authorizationPath);
            $this->assertSame(2, $second['revision']);
            $this->assertSame($applied['receipt_sha256'], $second['previous_receipt_sha256']);
            $this->assertSame($applied['original_tenant_hash'], $second['original_tenant_hash']);
            $this->assertSame($sealed['manifest_hash'], $baseline->verify($epoch, $seed)['manifest_hash']);
            DB::table('documents')->insert($this->capturedDocument(2033));
            $this->assertSame($seed['sequence'] + 2, $checkpoint->run($hostname, $epoch, $seed, 1)['sequence']);
            $this->assertSame(2, DB::table(\Modules\Accounting\Support\NativeSourceTenant::REBINDINGS)->count());
        } finally {
            config(['accounting.private_storage' => $oldStorage]);
            app('db')->purge('tenant');
            app('config')->set('database.connections.tenant', $source);
            foreach ($restoredDatabases as $database) {
                $control->statement('DROP DATABASE "' . $database . '" WITH (FORCE)');
            }
            foreach ($createdRoles as $role) {
                $control->statement('DROP ROLE "' . $role . '"');
            }
            (new Filesystem())->deleteDirectory($directory);
        }
    }

    public function test_retention_opening_restores_postgresql_and_binds_external_recovery_controls(): void
    {
        $fixture = $this->nativeSourceFixture((string) Str::uuid());
        $date = $fixture['config']['input']['issue_date'];
        $retention = DB::table('document_received_retentions')->insertGetId([
            'document_id' => $fixture['id'], 'tax_kind' => 'ISLR', 'application_status' => 'applied',
            'voucher_number' => 'RET-FICTICIA-01', 'voucher_date' => $date,
            'agent_number' => $fixture['config']['party']->tax_id, 'currency_type_id' => 'VES',
            'exchange_rate' => '1', 'base' => '100', 'percentage' => '10', 'amount' => '10', 'applied_amount' => '10',
        ]);
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate(true)['epoch'];
        DB::table('documents')->insert($this->capturedDocument(2041));
        $context = json_encode(['version' => 2, 'date' => $date, 'currency_type_id' => 'VES',
            'sale_note_origin' => ['version' => 1, 'applied' => Decimal::fraction('19.73')]], JSON_THROW_ON_ERROR);
        $movementId = DB::table('global_payments')->insertGetId([
            'payment_type' => \App\Models\Tenant\SaleNotePayment::class, 'payment_id' => 2041,
            'destination_type' => \App\Models\Tenant\Cash::class, 'destination_id' => 1,
            'cash_session_id' => 1, 'report_context' => $context,
        ]);
        $published = $stream->publish(100, $epoch);
        $anchor = ['sequence' => $published['sequence'], 'hash' => $published['stream_hash']];
        $publication = app(\Modules\Accounting\Services\NativeIgtfPublicationBoundary::class);
        $seal = $publication->seal($epoch, $anchor);
        $readiness = app(\Modules\Accounting\Services\RecoveryReadiness::class);
        $checkpoint = app(NativeChangeCheckpoint::class);
        $host = 'retention-restore.example.invalid';
        $directory = sys_get_temp_dir() . '/accounting-restore-retention-' . Str::uuid();
        mkdir($directory, 0700);
        config(['accounting.native_change_schedule.checkpoints' => $directory]);
        $checkpoint->arm($host, $epoch, $anchor);
        $backup = new \App\Database\PostgresBackup();
        $control = app('db')->connection('control');
        \Tests\Support\PostgresTestEnvironment::assertServer($control);
        $source = DB::getConfig();
        $roles = [];
        $database = 'sab_fiscal_test_' . bin2hex(random_bytes(6));
        $oldStorage = config('accounting.private_storage');
        $storage = app(\Modules\Accounting\Support\PrivateStorage::class);
        $attachmentStorage = app(\Modules\Accounting\Services\AttachmentStorage::class);
        $reports = app(\Modules\Accounting\Services\ReportService::class);
        $reconciliation = app(\Modules\Accounting\Services\ReconciliationService::class);
        $annex = app(\Modules\Accounting\Services\RetentionCutCsv::class);
        $renderAnnex = fn(string $id) => DB::readSnapshot(fn() => $annex->write($reconciliation->evidence($id)));
        $vat = app(\Modules\Accounting\Services\VatAnnexCsv::class);
        $controller = app(\Modules\Accounting\Http\Controllers\ReconciliationController::class);
        $vatExports = fn(string $id) => [
            $controller->vatAnnex($this->a->id, $id, $reconciliation, $vat),
            $controller->vatComparison($this->a->id, $id, $reconciliation, $vat),
        ];
        $filters = ['from' => $date, 'to' => $seal['observed_date'],
            'source_company_id' => (string) $fixture['document']->source_company_id,
            'fiscal_boundary_hash' => $seal['receipt_hash']];
        try {
            config(['accounting.private_storage' => $directory . '/source-private',
                'accounting.attachments.scanner_endpoint' => 'tcp://accounting-av:3310']);
            $accounts = \Modules\Accounting\Models\Account::whereIn('code', ['1.1.02', '3.1'])->pluck('id', 'code');
            $entry = app(\Modules\Accounting\Services\EntryService::class)->create([
                'accounting_date' => $date, 'concept' => 'Saldo ficticio respaldado',
                'lines' => [
                    ['account_id' => $accounts['1.1.02'], 'debit' => '19.73', 'credit' => '0'],
                    ['account_id' => $accounts['3.1'], 'debit' => '0', 'credit' => '19.73'],
                ],
            ], $this->admin->id);
            $supportBytes = "Soporte ficticio de restauración.\n";
            file_put_contents($directory . '/support.txt', $supportBytes);
            $upload = new \Illuminate\Http\UploadedFile($directory . '/support.txt', 'support.txt', null, null, true);
            $attachment = app(\Modules\Accounting\Services\AttachmentService::class)->upload('journal_entry',
                $entry->id, $upload, ['title' => 'Soporte del respaldo', 'reason' => 'Evidencia ficticia del asiento de restauración.'],
                $entry->version, $this->admin->id, 'restore-support-' . Str::uuid());
            $record = \Modules\Accounting\Models\Attachment::findOrFail($attachment['attachment']['id']);
            $this->postPrepared($entry->fresh(), 'restore-entry-' . Str::uuid());
            $this->postReconciliationTaskDocument([...$fixture, 'filters' => ['from' => $date]]);
            $reportFilters = ['from' => $date, 'to' => $date];
            $balance = $reports->build('trial-balance', $reportFilters);
            $this->assertSame('1179.73', $reports->build('journal', $reportFilters)['totals']['debit']);

            $result = $reconciliation->capture($filters, $this->admin->id, 'retention-before-recovery-' . Str::uuid());
            $annexBefore = $renderAnnex($result['run_id']);
            $this->assertStringContainsString('RET-FICTICIA-01', $annexBefore);
            $cutBefore = $reconciliation->show($result['run_id']);
            $invoiceEvidence = collect($cutBefore['records'])->firstWhere('identity', 'documents:' . $fixture['id']);
            $this->assertSame('matched', $invoiceEvidence['fiscal_events'][0]['native_vat_comparison']['status']);
            $this->assertSame('rate:16', $invoiceEvidence['fiscal_events'][0]['native_vat_comparison']['buckets'][0]['bucket']);
            $vatBefore = $vatExports($result['run_id']);
            $this->assertStringNotContainsString('Sin eventos fiscales', $vatBefore[0]->getContent());
            $this->assertStringContainsString($invoiceEvidence['evidence_hash'], $vatBefore[1]->getContent());


            $expected = $readiness->verify($host, 'scheduled', $epoch, $anchor, null);
            $this->assertSame('checks_passed', $expected['state']);
            $this->assertSame($seal['retention_opening_hash'], $expected['native']['retention_opening_recovery']['manifest_hash']);
            $this->assertSame(hash('sha256', $seal['receipt_hash']), $expected['native']['retention_opening_recovery']['receipts_sha256']);
            $archivePath = 'accounting/' . $record->organization_id . '/' . $record->company_id . '/' . $record->path;
            $serverVersion = $backup->dump($source, $directory . '/native.dump');
            $package = $directory . '/native.zip';
            $backup->pack([$source['database'] => $directory . '/native.dump'],
                [$archivePath => $attachmentStorage->require($record)], $package, ['server_version' => $serverVersion], [$archivePath => $record->sha256]);
            $backup->extract($package, 'databases/', $directory . '/restored-dumps');
            config(['accounting.private_storage' => $directory . '/restored-private']);
            $backup->extract($package, 'accounting/', $storage::tenantRoot($database));
            $target = $this->provisionCaptureRestoreOwner($control, $source, $database, $roles);
            $backup->restore($target, $directory . '/restored-dumps/' . $source['database'] . '.dump');
            app('db')->purge('tenant');
            app('config')->set('database.connections.tenant', $target);
            $this->assertSame(0, (int) DB::selectOne('SELECT rolsuper FROM pg_roles WHERE rolname = current_user')->rolsuper);

            $restored = $readiness->verify($host, 'scheduled', $epoch, $anchor, $expected['controls_sha256']);
            $this->assertTrue($restored['external_controls_matched']);
            $this->assertSame('blocked', $restored['state']);
            $this->assertSame('NATIVE_STREAM_BINDING', $restored['native']['code']);
            $this->assertSame($expected['native']['retention_opening_recovery'], $restored['native']['retention_opening_recovery']);

            $signer = sodium_crypto_sign_keypair();
            config(['accounting.capture_recovery.public_key' => bin2hex(sodium_crypto_sign_publickey($signer))]);
            $format = \Modules\Accounting\Support\CaptureRecoveryAuthorization::FORMAT;
            $payload = json_encode(['format' => $format,
                'review_sha256' => $restored['capture_binding_review']['review_sha256'],
                'expires_at' => now()->timestamp + 3600, 'source_fence_sha256' => hash('sha256', 'Cese de escritura ficticio')],
                JSON_THROW_ON_ERROR);
            $authorization = $directory . '/binding.json';
            file_put_contents($authorization, json_encode(['payload' => $payload,
                'signature' => bin2hex(sodium_crypto_sign_detached($format . "\0" . $payload, sodium_crypto_sign_secretkey($signer)))],
                JSON_THROW_ON_ERROR));
            chmod($authorization, 0600);
            $checkpoint->recordBindingIntent($host, $epoch, $anchor, $expected['controls_sha256'], $authorization);
            $checkpoint->applyBindingIntent($host, $epoch, $anchor, $expected['controls_sha256'], $authorization);
            $this->assertSame('ready', $readiness->verify($host, 'scheduled', $epoch, $anchor, $expected['controls_sha256'])['state']);
            $state = DB::readSnapshot(function () use ($stream, $publication, $epoch, $seal, $retention) {
                $boundary = $stream->verifiedSnapshot($epoch);
                $receipt = $publication->resolve($boundary, $seal['receipt_hash']);
                $rows = app(\Modules\Accounting\Services\NativeRetentionOpeningBaseline::class)
                    ->requireSelected($boundary, $receipt['retention_opening_hash'], ['document_received_retentions' => [$retention]]);
                return $rows['document_received_retentions'][$retention]->application_status;
            });
            $this->assertSame('applied', $state);
            DB::readSnapshot(function () use ($stream, $epoch, $seal, $movementId, $context) {
                $boundary = $stream->verifiedSnapshot($epoch);
                $event = $stream->publishedMovementImages($epoch, $seal['sequence'], [$movementId])[$movementId];
                $this->assertLessThanOrEqual($boundary['sequence'], (int) $event->stream_sequence);
                $image = json_decode($event->body, false, 512, JSON_THROW_ON_ERROR)->after;
                $stored = DB::table('global_payments')->where('id', $movementId)->value('report_context');
                $this->assertSame($context, $stored);
                $this->assertSame(hash('sha256', $stored), $image->report_context_sha256);
                $this->assertSame([], $stream->publishedMovementImages($epoch, (int) $event->stream_sequence - 1, [$movementId]));
            });

            $restoredBalance = $reports->build('trial-balance', $reportFilters);
            $this->assertSame($balance['rows'], $restoredBalance['rows']);
            $this->assertSame($balance['totals'], $restoredBalance['totals']);
            $this->assertSame($supportBytes, file_get_contents($attachmentStorage->require($record->fresh())));
            $this->assertSame($annexBefore, $renderAnnex($result['run_id']));
            foreach ($vatExports($result['run_id']) as $index => $restoredVat) {
                $bytes = $restoredVat->getContent();
                $this->assertSame($vatBefore[$index]->getContent(), $bytes);
                $digest = $restoredVat->headers->get('X-Accounting-Artifact-SHA256');
                $this->assertSame(hash('sha256', $bytes), $digest);
                $this->assertSame($vatBefore[$index]->headers->get('X-Accounting-Artifact-SHA256'), $digest);
            }
            $result = $reconciliation->capture($filters, $this->admin->id, 'retention-after-recovery-' . Str::uuid());
            $cut = $reconciliation->show($result['run_id']);
            $retained = collect($cut['records'])->first(fn($row) => ($row['document']['retention_id'] ?? null) === (string) $retention);
            $this->assertSame('applied', $retained['sealed_retention_state']['state']);
            $this->assertSame($seal['retention_opening_hash'], $cut['manifest']['fiscal_boundary']['retention_opening_hash']);

            $currentControls = $readiness->verify($host, 'scheduled', $epoch, $anchor, null)['controls_sha256'];
            $observationTable = \Modules\Accounting\Services\NativeRetentionVoucherObservation::ROWS;
            try {
                DB::transaction(function () use ($observationTable, $seal, $readiness, $host, $epoch, $anchor, $currentControls) {
                    DB::unprepared("ALTER TABLE $observationTable DISABLE TRIGGER USER");
                    DB::table($observationTable)->where('observation_id', $seal['retention_voucher_observation']['id'])->delete();
                    DB::unprepared("ALTER TABLE $observationTable ENABLE TRIGGER USER");
                    $missingVoucher = $readiness->verify($host, 'scheduled', $epoch, $anchor, $currentControls);
                    $this->assertSame('NATIVE_RETENTION_VOUCHER_OBSERVATION_INTEGRITY', $missingVoucher['native']['code']);
                    $this->assertSame('blocked', $missingVoucher['state']);
                    throw new \RuntimeException('discard intentionally damaged fixture');
                });
            } catch (\RuntimeException $error) {
                $this->assertSame('discard intentionally damaged fixture', $error->getMessage());
            }

            $table = $publication::TABLE;
            DB::unprepared("ALTER TABLE $table DISABLE TRIGGER USER");
            DB::table($table)->where('receipt_hash', $seal['receipt_hash'])->delete();
            DB::unprepared("ALTER TABLE $table ENABLE TRIGGER USER");
            $missingReceipt = $readiness->verify($host, 'scheduled', $epoch, $anchor, $currentControls);
            $this->assertFalse($missingReceipt['external_controls_matched']);
            $this->assertSame(0, $missingReceipt['native']['retention_opening_recovery']['receipt_count']);

            $table = \Modules\Accounting\Services\NativeRetentionOpeningBaseline::ROWS;
            DB::unprepared("ALTER TABLE $table DISABLE TRIGGER USER");
            DB::table($table)->where('epoch', $epoch)->where('resource', 'documents')->delete();
            DB::unprepared("ALTER TABLE $table ENABLE TRIGGER USER");
            $damaged = $readiness->verify($host, 'scheduled', $epoch, $anchor, $currentControls);
            $this->assertSame('NATIVE_RETENTION_OPENING_INTEGRITY', $damaged['native']['code']);
            $this->assertFalse($damaged['external_controls_matched']);
            $this->assertSame('blocked', $damaged['state']);
        } finally {
            config(['accounting.private_storage' => $oldStorage]);
            app('db')->purge('tenant');
            app('config')->set('database.connections.tenant', $source);
            foreach ($roles as $role) {
                $control->statement('DROP DATABASE IF EXISTS "' . $role . '" WITH (FORCE)');
                $control->statement('DROP ROLE "' . $role . '"');
            }
            (new Filesystem())->deleteDirectory($directory);
        }
    }

    private function provisionCaptureRestoreOwner($control, array $source, string $database, array &$createdRoles): array
    {
        $password = bin2hex(random_bytes(16));
        $identifier = \App\Database\PostgresBootstrap::identifier($database);
        $pdo = $control->getPdo();
        $pdo->exec('CREATE ROLE ' . $identifier . ' LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE PASSWORD ' . $pdo->quote($password));
        $createdRoles[] = $database;
        $control->statement('CREATE DATABASE ' . $identifier . ' OWNER ' . $identifier . ' TEMPLATE template0');
        return array_replace($source, ['database' => $database, 'username' => $database, 'password' => $password]);
    }

    private function capturedDocument(int $number): array
    {
        return [
            'series' => 'RAW', 'number' => $number, 'document_type_id' => '01', 'state_type_id' => '01',
            'date_of_issue' => '2026-11-10', 'currency_type_id' => 'VES', 'total' => '116.00', 'total_value' => '100.00',
            'total_igv' => '16.00', 'total_taxes' => '16.00', 'exchange_rate_sale' => '1',
            'issuer' => '{"number":"J-10000000-1","api_token":"NEVER_COPY_NATIVE_SECRET"}',
            'customer' => '{"number":{"private_contact":"NEVER_COPY_NATIVE_CONTACT"}}',
            'calculation_snapshot' => json_encode(Decimal::snapshot(['total' => '811/7'], ['hidden' => 'NEVER_COPY_NATIVE_INPUT'])),
        ];
    }

    private function captureConnection(string $alias): mixed
    {
        app('config')->set('database.connections.' . $alias, DB::getConfig());
        return app('db')->connection($alias);
    }

    public function test_native_stream_preserves_raw_revision_history_without_applying_a_financial_effect(): void
    {
        $service = app(NativeChangeStream::class);
        $id = DB::table('documents')->insertGetId($this->capturedDocument(1));
        $this->assertSame(0, DB::table('accounting_native_outbox')->count());
        $active = $service->activate();
        $this->assertTrue(Str::isUuid($active['epoch']));
        $this->assertSame($active['epoch'], $service->activate()['epoch']);

        DB::beginTransaction();
        try {
            DB::table('documents')->where('id', $id)->update(['state_type_id' => '11']);
            $this->assertSame(1, DB::table('accounting_native_outbox')->count());
            $this->assertSame(1, DB::table('accounting_native_pending')->count());
        } finally {
            DB::rollBack();
        }
        $this->assertSame(0, DB::table('accounting_native_outbox')->count());
        $this->assertSame(0, DB::table('accounting_native_pending')->count());
        $this->assertSame('01', DB::table('documents')->where('id', $id)->value('state_type_id'));
        DB::table('documents')->where('id', $id)->update(['state_type_id' => '11']);
        DB::table('documents')->where('id', $id)->update(['state_type_id' => '01']);
        $payment = DB::table('document_payments')->insertGetId(['document_id' => $id, 'date_of_payment' => '2026-11-10', 'payment' => '15']);
        DB::table('document_payments')->where('id', $payment)->update(['reversed_at' => '2026-11-17 09:00:00']);
        DB::table('document_payments')->where('id', $payment)->delete();
        $rows = DB::table('accounting_native_outbox')->orderBy('id')->get();
        $this->assertSame([1, 2, 1, 2, 3], array_map('intval', $rows->pluck('revision')->all()));
        $this->assertSame(['update', 'update', 'insert', 'update', 'delete'], $rows->pluck('action')->all());
        $body = json_decode($rows[0]->body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('01', $body['before']['state_type_id']);
        $this->assertSame('11', $body['after']['state_type_id']);
        $this->assertSame('116.000000000000', $body['after']['total']);
        $this->assertSame('811', $body['after']['calculation_snapshot_values']['total']['n']);
        $this->assertSame('7', $body['after']['calculation_snapshot_values']['total']['d']);
        $this->assertStringNotContainsString('NEVER_COPY', json_encode($rows));
        $this->assertSame(2, $service->publish(2)['published']);
        $result = $service->publish();
        $this->assertSame(3, $result['published']);
        $this->assertSame(5, $result['sequence']);
        $this->assertSame(0, $service->publish()['published']);
        $inbox = DB::table('accounting_native_inbox')->orderBy('stream_sequence')->get();
        $this->assertSame($rows->pluck('event_uuid')->all(), $inbox->pluck('event_uuid')->all());
        $this->assertSame($rows[0]->body, $inbox[0]->body);
        $this->assertEquals($inbox[0]->stream_hash, $inbox[1]->previous_hash);
        $this->assertSame(0, DB::table('accounting_source_documents')->count());
        $this->assertSame(0, DB::table('accounting_journal_entries')->count());
        foreach (['accounting_native_outbox', 'accounting_native_inbox'] as $table) {
            try {
                DB::table($table)->delete();
                $this->fail('El historial confirmado se conserva.');
            } catch (QueryException $problem) {
                $this->assertSame('45000', $problem->errorInfo[0]);
            }
        }
    }

    public function test_native_stream_publishes_a_lower_id_that_commits_after_a_higher_id(): void
    {
        $fixture = $this->paymentMatchFixture(['100'], ['100']);
        $document = $fixture['document']->fresh();
        $projection = fn() => array_map(fn($table) => DB::table($table)->orderBy('id')->get()
            ->map(fn($row) => (array) $row)->all(), [
                'accounting_source_documents', 'accounting_fiscal_records',
                'accounting_journal_entries', 'accounting_journal_lines', 'accounting_open_items',
                'accounting_settlements', 'accounting_settlement_allocations', 'document_payments',
            ]);
        $before = $projection();
        $this->assertCount(1, $before[0]);
        $this->assertCount(1, $before[1]);
        $this->assertCount(2, $before[2]);
        $this->assertCount(1, $before[5]);

        $service = app(NativeChangeStream::class);
        $service->activate();
        $writer = $this->captureConnection('capture_late_writer');
        $writer->beginTransaction();
        try {
            $writer->table('documents')->where('id', $fixture['id'])->update([
                'total' => '2320', 'total_value' => '2000', 'total_igv' => '320', 'total_taxes' => '320',
            ]);
            $firstId = $writer->table('accounting_native_outbox')->value('id');
            $newer = DB::table('documents')->insertGetId($this->capturedDocument(2));
            $secondId = DB::table('accounting_native_outbox')->value('id');
            $this->assertLessThan($secondId, $firstId);
            $this->assertSame(1, $service->publish()['published']);
            $this->assertSame($newer, (int) DB::table('accounting_native_inbox')->value('native_id'));
            $writer->commit();
        } finally {
            if ($writer->transactionLevel()) { $writer->rollBack(); }
            app('db')->purge('capture_late_writer');
        }

        $published = $service->publish();
        $this->assertSame(2, $published['sequence']);
        $this->assertSame($fixture['id'], (int) DB::table('accounting_native_inbox')->where('stream_sequence', 2)->value('native_id'));
        $replay = $service->publish();
        $this->assertSame(0, $replay['published']);
        $this->assertSame($published['stream_hash'], $replay['stream_hash']);

        $reader = app(\Modules\Accounting\Services\SabSourceReader::class);
        $observed = $reader->receive('sales', $fixture['id'], $this->admin->id);
        $repeated = $reader->receive('sales', $fixture['id'], $this->admin->id);
        $this->assertTrue($observed['requires_reconciliation']);
        $this->assertTrue($repeated['unchanged']);
        $this->assertSame($document->id, $repeated['data']->id);
        $this->assertSame($observed['incident_id'], $repeated['incident_id']);
        $this->assertSame(2, $repeated['observed_revision']);
        $this->assertSame(2, DB::table('accounting_source_versions')->where('source_document_id', $document->id)->count());
        $this->assertSame(1, DB::table('accounting_incidents')->where('resource_id', $document->id)->where('kind', 'source_changed')->count());
        $this->assertSame($before, $projection());
    }

    public function test_native_stream_captures_existing_cascade_children_before_parent_deletion(): void
    {
        $id = DB::table('documents')->insertGetId($this->capturedDocument(1));
        $item = DB::table('document_items')->insertGetId(['document_id' => $id, 'item_id' => 1, 'quantity' => '9007199254740993.000000000001']);
        $service = app(NativeChangeStream::class);
        $service->activate();
        $writer = $this->captureConnection('capture_cascade_writer');
        $attempts = 0;
        $lateItem = null;
        try {
            DB::transaction(function () use ($id, $writer, &$attempts, &$lateItem) {
                $this->assertSame(++$attempts, DB::table('document_items')->where('document_id', $id)->count());
                if ($attempts === 1) {
                    $lateItem = $writer->table('document_items')->insertGetId(['document_id' => $id, 'item_id' => 2, 'quantity' => '3']);
                }
                DB::table('documents')->where('id', $id)->delete();
            }, 2);
            $this->assertSame(2, $attempts);
        } finally {
            app('db')->purge('capture_cascade_writer');
        }
        $this->assertFalse(DB::table('document_items')->where('id', $item)->exists());
        $this->assertSame(2, $service->publish()['published']);
        $row = DB::table('accounting_native_inbox')->where('resource_table', 'documents')->first();
        $body = json_decode($row->body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('delete', $row->action);
        $this->assertNull($body['after']);
        $children = collect($body['cascaded_children']['document_items'])->keyBy('id');
        $this->assertSame('9007199254740993.000000000001', $children[$item]['quantity']);
        $this->assertSame('3.000000000000', $children[$lateItem]['quantity']);
    }

    public function test_native_stream_distinguishes_purchase_payment_reparenting_and_soft_deletion(): void
    {
        $row = $this->capturedDocument(1);
        unset($row['issuer'], $row['customer']);
        $row['supplier'] = '{"number":"J-10000000-2","credentials":"NEVER_COPY_NATIVE_SUPPLIER"}';
        $first = DB::table('purchases')->insertGetId($row);
        $row['number'] = 2;
        $second = DB::table('purchases')->insertGetId($row);
        $payment = DB::table('purchase_payments')->insertGetId(['purchase_id' => $first, 'date_of_payment' => '2026-11-10', 'payment' => '1']);
        $stream = app(NativeChangeStream::class);
        $stream->activate();
        DB::transaction(function () use ($payment, $second, $first) {
            DB::table('purchase_payments')->where('id', $payment)->update(['purchase_id' => $second]);
            DB::table('purchases')->where('id', $first)->update(['deleted_at' => '2026-11-17 09:40:00']);
        });
        $this->assertSame(2, $stream->publish()['published']);
        $inbox = DB::table('accounting_native_inbox')->orderBy('stream_sequence')->get();
        $transfer = json_decode($inbox[0]->body, true, 512, JSON_THROW_ON_ERROR);
        $purchase = json_decode($inbox[1]->body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame((string) $first, $transfer['before']['purchase_id']);
        $this->assertSame((string) $second, $transfer['after']['purchase_id']);
        $this->assertSame('update', $inbox[1]->action);
        $this->assertNull($purchase['before']['deleted_at']);
        $this->assertSame('2026-11-17 09:40:00', $purchase['after']['deleted_at']);
        $this->assertStringNotContainsString('NEVER_COPY_NATIVE_SUPPLIER', $inbox[1]->body);
    }

    public function test_native_stream_cannot_activate_over_missing_capture_triggers(): void
    {
        $service = app(NativeChangeStream::class);
        \Modules\Accounting\Support\PostgresIntegrity::drop('documents', 'acct_capture_documents_insert');
        try {
            $service->activate();
            $this->fail('La instalación parcial no puede declarar una época activa.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NATIVE_CAPTURE_SCHEMA', $problem->errorCode);
        }
        $this->assertNull(DB::table('accounting_native_capture_control')->value('epoch'));
    }

    public function test_native_stream_verifier_checks_published_prefix_and_outbox_partition(): void
    {
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $id = DB::table('documents')->insertGetId($this->capturedDocument(1));
        DB::table('documents')->where('id', $id)->update(['state_type_id' => '11']);
        DB::table('documents')->where('id', $id)->update(['state_type_id' => '01']);
        $first = $stream->publish(1, $epoch);
        $anchor = ['sequence' => $first['sequence'], 'hash' => $first['stream_hash']];
        $checked = $stream->verify($epoch, $anchor);
        $this->assertSame(1, $checked['sequence']);
        $this->assertSame(2, $checked['pending']);
        $this->assertTrue($checked['external_checkpoint_matched']);
        $this->assertSame(3, $stream->publish(100, $epoch, $anchor)['sequence']);
        $this->assertSame(0, $stream->verify($epoch)['pending']);

        // Simulate a restore with a missing interior row and retained tail.
        \Modules\Accounting\Support\PostgresIntegrity::drop('accounting_native_inbox', 'acct_native_inbox_delete');
        DB::table('accounting_native_inbox')->where('stream_sequence', 2)->delete();
        try {
            $stream->verify($epoch, $anchor);
            $this->fail('La fila final sola no demuestra el prefijo completo.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NATIVE_STREAM_INTEGRITY', $problem->errorCode);
        }
        DB::table('documents')->where('id', $id)->update(['state_type_id' => '11']);
        try {
            $stream->publish(100, $epoch, $anchor);
            $this->fail('La publicación anclada no debe avanzar sobre el hueco.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NATIVE_STREAM_INTEGRITY', $problem->errorCode);
        }
        $this->assertSame(3, (int) DB::table('accounting_native_publish_state')->value('cursor'));
        $this->assertSame(1, DB::table('accounting_native_pending')->count());
    }

    public function test_native_stream_external_anchor_rejects_an_older_coherent_prefix(): void
    {
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        DB::table('documents')->insert($this->capturedDocument(1));
        $head = $stream->publish(1, $epoch);
        DB::table('documents')->insert($this->capturedDocument(2));
        $this->assertSame(1, $stream->verify($epoch)['sequence']);
        $this->assertFalse($stream->verify($epoch)['external_checkpoint_matched']);
        foreach ([['sequence' => 2, 'hash' => $head['stream_hash']], ['sequence' => 1, 'hash' => str_repeat('0', 64)]] as $external) {
            try {
                $stream->publish(100, $epoch, $external);
                $this->fail('Una bandeja anterior al punto de control externo no puede publicar.');
            } catch (ApiProblem $problem) {
                $this->assertSame('NATIVE_STREAM_CHECKPOINT_MISMATCH', $problem->errorCode);
            }
        }
        $this->assertSame(1, DB::table('accounting_native_pending')->count());
        $this->assertSame(1, (int) DB::table('accounting_native_publish_state')->value('cursor'));
        $this->assertSame(2, $stream->publish(100, $epoch, ['sequence' => 1, 'hash' => $head['stream_hash']])['sequence']);
    }

    public function test_native_stream_automatic_publication_checks_the_latest_checkpoint_after_restore(): void
    {
        $directory = sys_get_temp_dir() . '/accounting-checkpoint-' . Str::uuid();
        app('config')->set('accounting.native_change_schedule.checkpoints', $directory);
        $stream = app(NativeChangeStream::class);
        $checkpoint = app(NativeChangeCheckpoint::class);
        $epoch = $stream->activate()['epoch'];
        $hostname = 'book.accounting.localhost';
        $path = $directory . '/' . hash('sha256', $hostname . "\0" . $epoch) . '.json';
        DB::table('documents')->insert($this->capturedDocument(1));
        $head = $stream->publish(1, $epoch);
        $seed = ['sequence' => 1, 'hash' => $head['stream_hash']];
        try {
            try {
                DB::readSnapshot(fn() => $checkpoint->verifyRecovery($hostname, $epoch, $seed));
                $this->fail('La recuperación necesita el diario externo.');
            } catch (ApiProblem $problem) {
                $this->assertSame('NATIVE_STREAM_EXTERNAL_STATE', $problem->errorCode);
            }
            $this->assertDirectoryDoesNotExist($directory);
            try {
                $checkpoint->run($hostname, $epoch, $seed, 1);
                $this->fail('La tarea requiere un diario inicializado por el operador.');
            } catch (ApiProblem $problem) {
                $this->assertSame('NATIVE_STREAM_EXTERNAL_STATE', $problem->errorCode);
            }
            $this->assertTrue($checkpoint->arm($hostname, $epoch, $seed)['armed']);
            DB::table('documents')->insert($this->capturedDocument(2));
            $published = $checkpoint->run($hostname, $epoch, $seed, 1);
            $this->assertSame(2, $published['sequence']);
            $journal = file_get_contents($path);
            $this->assertSame(['sequence' => 2, 'hash' => $published['stream_hash']], json_decode($journal, true)['committed']);
            $verified = DB::readSnapshot(fn() => $checkpoint->verifyRecovery($hostname, $epoch, $seed));
            $this->assertSame(2, $verified['sequence']);
            $this->assertNull($verified['pending_checkpoint']);
            $this->assertSame($journal, file_get_contents($path));

            // Reconstruct a coherent earlier database snapshot in the fixture.
            \Modules\Accounting\Support\PostgresIntegrity::drop('accounting_native_inbox', 'acct_native_inbox_delete');
            DB::table('accounting_native_inbox')->where('stream_sequence', 2)->delete();
            DB::table('accounting_native_publish_state')->update(['cursor' => 1, 'last_hash' => $seed['hash']]);
            DB::table('accounting_native_pending')->insert(['epoch' => $epoch, 'outbox_id' => DB::table('accounting_native_outbox')->max('id')]);
            $this->assertSame(1, $stream->verify($epoch, $seed)['sequence']);
            try {
                DB::readSnapshot(fn() => $checkpoint->verifyRecovery($hostname, $epoch, $seed));
                $this->fail('La recuperación no puede aceptar un cursor anterior al diario.');
            } catch (ApiProblem $problem) {
                $this->assertSame('NATIVE_STREAM_CHECKPOINT_MISMATCH', $problem->errorCode);
            }
            try {
                $checkpoint->run($hostname, $epoch, $seed, 1);
                $this->fail('El diario externo debe impedir reanudar sobre el respaldo antiguo.');
            } catch (ApiProblem $problem) {
                $this->assertSame('NATIVE_STREAM_CHECKPOINT_MISMATCH', $problem->errorCode);
            }
            $this->assertSame($journal, file_get_contents($path));
            $this->assertSame(1, DB::table('accounting_native_pending')->count());
        } finally {
            (new Filesystem())->deleteDirectory($directory);
        }
    }

    public function test_native_stream_automatic_publication_recovers_a_confirmed_pending_intent(): void
    {
        $directory = sys_get_temp_dir() . '/accounting-checkpoint-' . Str::uuid();
        app('config')->set('accounting.native_change_schedule.checkpoints', $directory);
        $stream = app(NativeChangeStream::class);
        $checkpoint = app(NativeChangeCheckpoint::class);
        $epoch = $stream->activate()['epoch'];
        $hostname = 'book.accounting.localhost';
        $path = $directory . '/' . hash('sha256', $hostname . "\0" . $epoch) . '.json';
        DB::table('documents')->insert($this->capturedDocument(1));
        $head = $stream->publish(1, $epoch);
        $seed = ['sequence' => 1, 'hash' => $head['stream_hash']];
        try {
            $checkpoint->arm($hostname, $epoch, $seed);
            DB::table('documents')->insert($this->capturedDocument(2));
            $persistIntent = function (array $intent) use ($path): void {
                $state = json_decode(file_get_contents($path), true);
                $state['pending'] = $intent;
                file_put_contents($path, json_encode($state));
            };
            $stream->publish(1, $epoch, $seed, $persistIntent);
            $this->assertSame(2, json_decode(file_get_contents($path), true)['pending']['sequence']);
            $journal = file_get_contents($path);
            $verified = DB::readSnapshot(fn() => $checkpoint->verifyRecovery($hostname, $epoch, $seed));
            $this->assertSame(1, $verified['committed_checkpoint']['sequence']);
            $this->assertSame(2, $verified['pending_checkpoint']['sequence']);
            $this->assertSame($journal, file_get_contents($path));

            DB::table('documents')->insert($this->capturedDocument(3));
            $published = $checkpoint->run($hostname, $epoch, $seed, 1);
            $state = json_decode(file_get_contents($path), true);
            $this->assertSame(['sequence' => 3, 'hash' => $published['stream_hash']], $state['committed']);
            $this->assertNull($state['pending']);
            $this->assertSame(0, DB::table('accounting_native_pending')->count());

            DB::table('documents')->insert($this->capturedDocument(4));
            try {
                $stream->publish(1, $epoch, $state['committed'], function (array $intent) use ($persistIntent): void {
                    $persistIntent($intent);
                    throw new \RuntimeException('Interrupción antes del commit');
                });
                $this->fail('La interrupción debe revertir la publicación.');
            } catch (\RuntimeException $interruption) {
                $this->assertSame('Interrupción antes del commit', $interruption->getMessage());
            }
            $journal = file_get_contents($path);
            try {
                DB::readSnapshot(fn() => $checkpoint->verifyRecovery($hostname, $epoch, $seed));
                $this->fail('La intención debe seguir pendiente si la restauración no contiene su evento.');
            } catch (ApiProblem $problem) {
                $this->assertSame('NATIVE_STREAM_CHECKPOINT_MISMATCH', $problem->errorCode);
            }
            $this->assertSame($journal, file_get_contents($path));
            try {
                $checkpoint->run($hostname, $epoch, $seed, 1);
                $this->fail('La intención de resultado incierto requiere revisión.');
            } catch (ApiProblem $problem) {
                $this->assertSame('NATIVE_STREAM_CHECKPOINT_MISMATCH', $problem->errorCode);
            }
            $this->assertSame(3, $stream->verify($epoch)['sequence']);
            $this->assertSame(4, json_decode(file_get_contents($path), true)['pending']['sequence']);
            $this->assertSame(1, DB::table('accounting_native_pending')->count());
        } finally {
            (new Filesystem())->deleteDirectory($directory);
        }
    }

    public function test_native_stream_activation_waits_for_a_writer_that_saw_capture_disabled(): void
    {
        $service = app(NativeChangeStream::class);
        $writer = $this->captureConnection('capture_early_writer');
        $writer->beginTransaction();
        $previous = DB::selectOne('SHOW lock_timeout', [], false)->lock_timeout;
        DB::statement("SET lock_timeout = '1s'");
        try {
            $writer->table('documents')->insert($this->capturedDocument(1));
            try {
                $service->activate();
                $this->fail('La activación no puede adelantarse al commit de la escritura anterior.');
            } catch (QueryException $problem) {
                $this->assertSame('55P03', $problem->errorInfo[0]);
            }
            $writer->commit();
        } finally {
            DB::selectOne("SELECT set_config('lock_timeout', ?, false)", [$previous], false);
            if ($writer->transactionLevel()) { $writer->rollBack(); }
            app('db')->purge('capture_early_writer');
        }
        $service->activate();
        $this->assertSame(0, DB::table('accounting_native_outbox')->count());
        DB::table('documents')->insert($this->capturedDocument(2));
        $this->assertSame(1, $service->publish()['published']);
    }

    public function test_native_stream_recovery_checks_copied_history_without_authorizing_publication(): void
    {
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $empty = DB::readSnapshot(fn() => $stream->verifyRecoverySnapshot($epoch, ['sequence' => 0, 'hash' => null]));
        $this->assertSame(0, $empty['sequence']);
        $this->assertTrue($empty['binding_matches']);
        DB::table('documents')->insert($this->capturedDocument(1));
        $published = $stream->publish(1, $epoch);
        $anchor = ['sequence' => 1, 'hash' => $published['stream_hash']];

        // The throwaway schema now represents a copy from another server.
        \Modules\Accounting\Support\PostgresIntegrity::drop('accounting_native_capture_control', 'acct_native_control_update');
        DB::table('accounting_native_capture_control')->update(['server_uuid' => (string) Str::uuid()]);
        $recovered = DB::readSnapshot(fn() => $stream->verifyRecoverySnapshot($epoch, $anchor));
        $this->assertTrue($recovered['external_checkpoint_matched']);
        $this->assertFalse($recovered['binding_matches']);
        try {
            $stream->publish(1, $epoch, $anchor);
            $this->fail('La prueba histórica no puede habilitar la publicación desde otro servidor.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NATIVE_STREAM_BINDING', $problem->errorCode);
        }
    }
}
