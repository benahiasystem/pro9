<?php

namespace Modules\Accounting\Tests;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext};
use Modules\Accounting\Models\{PurchaseClaimCase, PurchaseClaimEvent, SourceDocument, JournalEntry, ThirdParty, Attachment};
use Modules\Accounting\Services\{NativeChangeStream, PurchaseClaimObservation, PurchaseClaimReviewService, PurchaseClaimLedger, PurchaseClaimDecisionService, AttachmentService, AttachmentStorage, OperationService, EntryService};
use Modules\Accounting\Support\{NativeChangeContract, TenantDB as DB, PurchaseClaimHash as PH, ReconciliationHash as H};

trait PurchaseClaimIntegrationAssertions
{
    private function purchaseReviewFixture(): array
    {
        $sale = $this->nativeSourceFixture(); $date = $sale['config']['input']['issue_date'];
        app('config')->set('accounting.private_storage', sys_get_temp_dir() . '/accounting-purchase-review');
        app('config')->set('accounting.attachments.scanner_endpoint', 'tcp://accounting-av:3310');
        DB::table('accounting_memberships')->where('user_id', $this->admin->id)->whereIn('company_id', [$this->a->id, $this->b->id])->update(['roles' => json_encode(['admin', 'accountant'])]);
        $id = DB::table('purchases')->insertGetId(['external_id' => (string) Str::uuid(), 'establishment_id' => 1, 'supplier_id' => 1, 'fiscal_environment' => 'demo', 'series' => 'T001', 'number' => random_int(1, 1000000), 'document_type_id' => '01', 'date_of_issue' => $date, 'state_type_id' => '01', 'currency_type_id' => 'VES', 'supplier' => json_encode(['name' => 'Proveedor ficticio privado', 'number' => 'J-33333333-3', 'api_key' => 'PRIVATE_SUPPLIER_SECRET']), 'total' => '116', 'total_value' => '100', 'total_igv' => '16', 'total_taxes' => '16', 'exchange_rate_sale' => '1', 'created_at' => now(), 'updated_at' => now()]);
        $line = DB::table('purchase_items')->insertGetId(['purchase_id' => $id, 'item_id' => 1, 'item' => json_encode(['id' => 1, 'description' => 'Artículo ficticio', 'unit_type_id' => 'UND', 'private_key' => 'PRIVATE_ITEM_SECRET']), 'quantity' => '1', 'unit_value' => '100', 'unit_price' => '116', 'total_base_igv' => '100', 'percentage_igv' => '16', 'total_igv' => '16', 'total_taxes' => '16', 'total_value' => '100', 'total' => '116']);
        $supply = DB::table('purchase_supplies')->insertGetId(['purchase_id' => $id, 'supply_id' => 1, 'quantity' => '0.5', 'cost' => '2.75']);
        return [...compact('id', 'line', 'supply', 'date'), 'tax_rule_id' => $sale['config']['input']['tax_components'][0]['rule_id']];
    }

    public static function purchaseVatEvidenceCases(): array
    {
        return [
            'controles exactos' => ['complete', 'matched'],
            'suministro sin IVA' => ['supply', 'unverified'],
            'ajustes de cabecera' => ['header_adjustments', 'unverified'],
            'cargo comercial separado' => ['commercial_charge', 'incomplete_header_coverage'],
            'descuento y cargo comercial' => ['discount_and_charge', 'incomplete_header_coverage'],
            'descuento de una alícuota' => ['single_rate_discount', 'matched'],
            'descuento de dos alícuotas' => ['multi_rate_discount', 'matched'],
            'descuento no concilia con el IVA' => ['multi_rate_inconsistent', 'unverified'],
            'diferencia con igual cabecera' => ['different_rates', 'different'],
        ];
    }

    /** @dataProvider purchaseVatEvidenceCases */
    public function test_purchase_vat_uses_only_accredited_and_complete_line_evidence(string $scenario, string $expected): void
    {
        $f = $this->purchaseReviewFixture();
        if ($scenario !== 'supply') {
            DB::table('purchase_supplies')->where('id', $f['supply'])->delete();
        }
        if ($scenario === 'header_adjustments') {
            DB::table('purchases')->where('id', $f['id'])->update(['total_discount' => '2', 'total_charge' => '2']);
        }
        if (in_array($scenario, ['single_rate_discount', 'discount_and_charge'], true)) {
            DB::table('purchases')->where('id', $f['id'])->update([
                'total_discount' => '10', 'total_charge' => $scenario === 'discount_and_charge' ? '5' : '0',
                'total_taxed' => '90', 'total_exonerated' => '0',
                'total_value' => $scenario === 'discount_and_charge' ? '95' : '90',
                'total_igv' => '14.4', 'total_taxes' => '14.4',
                'total' => $scenario === 'discount_and_charge' ? '109.4' : '104.4',
            ]);
        }
        if ($scenario === 'commercial_charge') {
            DB::table('purchases')->where('id', $f['id'])->update([
                'total_charge' => '5', 'total_taxed' => '100', 'total_exonerated' => '0',
                'total_value' => '105', 'total' => '121',
            ]);
        }
        if ($scenario === 'different_rates') {
            $original = (array) DB::table('purchase_items')->where('id', $f['line'])->first();
            unset($original['id']);
            DB::table('purchase_items')->where('id', $f['line'])->update([
                'total_base_igv'=>'77', 'total_value'=>'77', 'total_igv'=>'12.32', 'total_taxes'=>'12.32', 'total'=>'89.32',
            ]);
            foreach ([['8','15','1.20'], ['31','8','2.48']] as [$rate,$base,$vat]) {
                DB::table('purchase_items')->insert(array_replace($original, [
                    'percentage_igv'=>$rate, 'total_base_igv'=>$base, 'total_value'=>$base, 'total_igv'=>$vat,
                    'total_taxes'=>$vat, 'total'=>(string) \Brick\Math\BigDecimal::of($base)->plus($vat),
                ]));
            }
        }
        $multiRate = in_array($scenario, ['multi_rate_discount', 'multi_rate_inconsistent'], true);
        if ($multiRate) {
            $original = (array) DB::table('purchase_items')->where('id', $f['line'])->first();
            unset($original['id']);
            DB::table('purchase_items')->where('id', $f['line'])->update([
                'total_base_igv' => '50', 'total_value' => '50', 'total_igv' => '8', 'total_taxes' => '8', 'total' => '58',
            ]);
            DB::table('purchase_items')->insert(array_replace($original, [
                'percentage_igv' => '8', 'total_base_igv' => '50', 'total_value' => '50',
                'total_igv' => '4', 'total_taxes' => '4', 'total' => '54',
            ]));
            $vat = $scenario === 'multi_rate_discount' ? '10.8' : '11.2';
            DB::table('purchases')->where('id', $f['id'])->update([
                'total_discount' => '10', 'total_taxed' => '90', 'total_exonerated' => '0',
                'total_value' => '90', 'total_igv' => $vat, 'total_taxes' => $vat,
                'total' => (string) \Brick\Math\BigDecimal::of('90')->plus($vat),
            ]);
        }
        $review = $this->accreditPurchaseFixture($f['id']);
        $reader = app(\Modules\Accounting\Services\SabSourceReader::class);
        $purchase = $reader->receive('purchases', $f['id'], $this->admin->id)['data'];
        $components = [['tax' => 'IVA', 'rule_id' => $f['tax_rule_id'],
            'base' => in_array($scenario, ['single_rate_discount', 'discount_and_charge'], true) ? '90' : '100',
            'amount' => in_array($scenario, ['single_rate_discount', 'discount_and_charge'], true) ? '14.4' : '16']];
        if ($multiRate) {
            $tax = app(\Modules\Accounting\Services\TaxConfigurationService::class);
            $rule = $tax->createRule(['tax' => 'IVA', 'scenario' => 'invoice-reduced', 'code' => 'IVA-RED-PILOTO',
                'name' => 'Tasa reducida ficticia', 'rate_percent' => '8', 'effective_from' => $f['date'],
                'source_reference' => 'Soporte ficticio de la regla de prueba.'], $this->admin->id);
            $rule = $tax->approveRule($rule->id, $rule->version, $this->admin->id);
            $components = $scenario === 'multi_rate_discount'
                ? [['tax' => 'IVA', 'rule_id' => $f['tax_rule_id'], 'base' => '45', 'amount' => '7.2'],
                    ['tax' => 'IVA', 'rule_id' => $rule->id, 'base' => '45', 'amount' => '3.6']]
                : [['tax' => 'IVA', 'rule_id' => $f['tax_rule_id'], 'base' => '50', 'amount' => '8'],
                    ['tax' => 'IVA', 'rule_id' => $rule->id, 'base' => '40', 'amount' => '3.2']];
        }
        $documents = app(\Modules\Accounting\Services\DocumentService::class);
        $validated = $documents->validate($purchase->id, $purchase->version, [
            'source_confirmed' => true, 'tax_components' => $components,
        ], $this->admin->id);
        $service = app(\Modules\Accounting\Services\ReconciliationService::class);
        $capture = fn() => $service->show($service->capture([
            'from' => $f['date'], 'to' => $f['date'], 'source_company_id' => (string) $purchase->source_company_id,
        ], $this->admin->id, 'purchase-vat-' . Str::uuid())['run_id']);
        $cut = $capture();
        $record = collect($cut['records'])->firstWhere('identity', 'purchases:' . $f['id']);
        $comparison = $record['fiscal_events'][0]['native_vat_comparison'];
        $this->assertSame($expected, $comparison['status']);
        $this->assertSame($review['claim']['observation_hash'], $comparison['purchase_observation_sha256']);
        $this->assertStringNotContainsString('PRIVATE_ITEM_SECRET', json_encode($comparison));
        if ($scenario === 'complete') {
            $this->assertSame('rate:16', $comparison['buckets'][0]['bucket']);
            $this->assertReconciliationFraction('100', $comparison['buckets'][0]['native']['base']);
            $accounts = app(\Modules\Accounting\Services\CompanyService::class)->defaultChart();
            $entry = $documents->propose($validated->id, $validated->version, $f['date'],
                ['counterparty' => $accounts['2.1.01']->id, 'base' => $accounts['6.1']->id,
                    'vat' => $accounts['1.1.04']->id, 'rounding' => $accounts['6.4']->id], $this->admin->id);
            $entry = $this->postPrepared($entry, 'purchase-vat-post-' . Str::uuid());
            $this->assertSame('116.00000000', $entry->total_debit);
            $this->assertSame($entry->total_debit, $entry->total_credit);
            $payable = \Modules\Accounting\Models\OpenItem::where('source_document_id', $purchase->id)->sole();
            $this->assertSame($accounts['2.1.01']->id, $payable->account_id);
            $postedCut = collect($capture()['records'])->firstWhere('identity', 'purchases:' . $f['id']);
            $postedEvent = $postedCut['fiscal_events'][0];
            $this->assertSame($entry->id, $postedCut['posted_entries'][0]['id']);
            $this->assertTrue($postedCut['posted_entries'][0]['active_effect']);
            $this->assertNotContains('document_not_posted', $postedCut['issues']);
            $this->assertSame('matched', $postedEvent['native_vat_comparison']['status']);
            $this->assertSame([], $postedEvent['different_ledger_fields']);
            $this->assertSame([], $postedEvent['unverified_ledger_fields']);
            DB::table('purchase_items')->where('id', $f['line'])->update(['percentage_igv' => '8']);
            $changed = collect($capture()['records'])->firstWhere('identity', 'purchases:' . $f['id']);
            $this->assertSame('unverified', $changed['fiscal_events'][0]['native_vat_comparison']['status']);
            $this->assertArrayNotHasKey('native_rows', $changed['fiscal_events'][0]['native_vat_comparison']);
            $old = collect($service->show($cut['id'])['records'])->firstWhere('identity', 'purchases:' . $f['id']);
            $this->assertSame($comparison, $old['fiscal_events'][0]['native_vat_comparison']);
        }
        if ($scenario === 'single_rate_discount') {
            $this->assertReconciliationFraction('100', $comparison['native_rows'][0]['base']);
            $this->assertReconciliationFraction('90', $comparison['buckets'][0]['native']['base']);
            $this->assertReconciliationFraction('14.4', $comparison['buckets'][0]['native']['vat']);
            $this->assertReconciliationFraction('10', $comparison['header_discount']['amount']);
        }
        if (in_array($scenario, ['commercial_charge', 'discount_and_charge'], true)) {
            $this->assertReconciliationFraction('5', $comparison['header_charge']['amount']);
            $this->assertSame(['base' => false, 'vat' => true], $comparison['header_matches']);
            $this->assertTrue($comparison['buckets'][0]['matches']);
            $this->assertContains('fiscal_native_vat_requires_review', $record['issues']);
            if ($scenario === 'discount_and_charge') {
                $this->assertReconciliationFraction('10', $comparison['header_discount']['amount']);
            }
        }
        if ($scenario === 'multi_rate_discount') {
            $this->assertReconciliationFraction('0.9', $comparison['header_discount']['taxable_factor']);
            $this->assertSame(['rate:16', 'rate:8'], array_column($comparison['buckets'], 'bucket'));
            $this->assertReconciliationFraction('45', $comparison['buckets'][0]['native']['base']);
            $this->assertReconciliationFraction('7.2', $comparison['buckets'][0]['native']['vat']);
            $this->assertReconciliationFraction('45', $comparison['buckets'][1]['native']['base']);
            $this->assertReconciliationFraction('3.6', $comparison['buckets'][1]['native']['vat']);
        }
        if ($scenario === 'different_rates') {
            $this->assertContains('fiscal_native_vat_requires_review', $record['issues']);
        }
    }

    private function accreditPurchaseFixture(int $id, $request = null): array
    {
        app('config')->set('accounting.private_storage', sys_get_temp_dir() . '/accounting-purchase-review');
        app('config')->set('accounting.attachments.scanner_endpoint', 'tcp://accounting-av:3310');
        DB::table('purchases')->where('id', $id)->whereNull('external_id')->update(['external_id' => (string) Str::uuid()]);
        $review = $this->preparePurchaseReview($id, $request);
        $uploaded = $this->purchaseReviewSupport($review['case']);
        $file = Attachment::findOrFail($uploaded['attachment']['id']);
        $r = $this->purchaseDecisionInput($id, $review['case'], $file);
        $claim = app(PurchaseClaimDecisionService::class)->decide($review['request'], $id, $r['version'], 'accredit', $r['input'], 'purchase-test-accredit-' . Str::uuid());
        return [...$review, 'file' => $file, 'claim' => $claim];
    }

    private function revokePurchaseFixture(int $id, array $review): array
    {
        $r = $this->purchaseDecisionInput($id, $review['case'], $review['file'], 'revoke');
        return app(PurchaseClaimDecisionService::class)->decide($review['request'], $id, $r['version'], 'revoke', $r['input'], 'purchase-test-revoke-' . Str::uuid());
    }

    public function test_purchase_claim_is_required_for_receipt_and_seals_exact_current_evidence(): void
    {
        $f = $this->purchaseReviewFixture();
        $reader = app(\Modules\Accounting\Services\SabSourceReader::class);
        $before = [SourceDocument::count(), JournalEntry::count(), ThirdParty::count()];
        $this->assertNull($reader->visiblePurchase($f['id']));
        $this->assertSame(0, $reader->listing('purchases', [])['total']);
        try {
            $reader->receive('purchases', $f['id'], $this->admin->id);
            $this->fail('Un vínculo vigente del libro no acredita la compra.');
        } catch (ApiProblem $problem) {
            $this->assertSame('PURCHASE_ATTRIBUTION_REQUIRED', $problem->errorCode);
        }
        $this->assertSame($before, [SourceDocument::count(), JournalEntry::count(), ThirdParty::count()]);
        $amounts = \App\Support\Exact\Decimal::snapshot(['total' => '7/3', 'total_value' => '2', 'total_igv' => '1/3', 'total_taxes' => '1/3', 'exchange_rate_sale' => '13/7']);
        DB::table('purchases')->where('id', $f['id'])->update(['calculation_snapshot' => json_encode($amounts)]);
        $review = $this->accreditPurchaseFixture($f['id']);
        $received = $reader->receive('purchases', $f['id'], $this->admin->id)['data'];
        $version = \Modules\Accounting\Models\SourceVersion::where('source_document_id', $received->id)->firstOrFail();
        $proof = $version->snapshot['purchase_review'];
        $raw = $version->getRawOriginal('snapshot');
        $this->assertSame('2.333333333333', $received->amounts['total']);
        $this->assertSame(H::content(\App\Support\Exact\Decimal::fraction('13/7')), H::content($version->snapshot['exact']['exchange_rate_sale']));
        $this->assertSame($review['claim']['event_id'], $proof['event_id']);
        $this->assertFalse($proof['native_buyer_recorded']);
        $this->assertArrayNotHasKey('case_id', $proof);
        $this->assertArrayNotHasKey('support', $proof);
        $this->assertSame(1, $reader->status()['available']['purchases']);
        $this->assertTrue($reader->receive('purchases', $f['id'], $this->admin->id)['unchanged']);
        $amounts['values']['total'] = \App\Support\Exact\Decimal::fraction('8/3');
        DB::table('purchases')->where('id', $f['id'])->update(['calculation_snapshot' => json_encode($amounts)]);
        try {
            $reader->receive('purchases', $f['id'], $this->admin->id);
            $this->fail('El snapshot cambiado necesita una revisión aunque las columnas monetarias no cambien.');
        } catch (ApiProblem $problem) {
            $this->assertSame('PURCHASE_ATTRIBUTION_REQUIRED', $problem->errorCode);
        }
        $this->assertNull($reader->visiblePurchase($f['id']));
        $refresh = $this->accreditPurchaseFixture($f['id'], $review['request']);
        $next = $reader->receive('purchases', $f['id'], $this->admin->id);
        $this->assertSame(2, $next['observed_revision']);
        $this->assertSame('2.666666666667', $next['data']->amounts['total']);
        $this->assertSame($raw, $version->fresh()->getRawOriginal('snapshot'));
        $this->revokePurchaseFixture($f['id'], $refresh);
        $this->assertSame(0, $reader->listing('purchases', [])['total']);
        $this->assertSame('2.666666666667', $next['data']->fresh()->amounts['total']);
    }

    public function test_purchase_payment_moved_to_unassigned_purchase_preserves_only_the_prior_record(): void
    {
        $f = $this->purchaseReviewFixture();
        $this->accreditPurchaseFixture($f['id']);
        $payment = DB::table('purchase_payments')->insertGetId(['purchase_id' => $f['id'], 'date_of_payment' => $f['date'], 'payment' => '16']);
        $filters = ['from' => $f['date'], 'to' => $f['date']];
        $service = app(\Modules\Accounting\Services\ReconciliationService::class);
        $first = $service->show($service->capture($filters, $this->admin->id, 'purchase-visible-' . Str::uuid())['run_id']);
        $sourceId = 'purchase_payments:' . $payment;
        $observed = collect($first['records'])->firstWhere('identity', $sourceId);
        $this->assertSame($f['id'], $observed['document']['native_id']);
        $hidden = (array) DB::table('purchases')->where('id', $f['id'])->first();
        unset($hidden['id']);
        $hidden['external_id'] = (string) Str::uuid();
        $hidden['supplier'] = '{"name":"PROVEEDOR_NO_ACREDITADO","number":"J-99999999-9"}';
        $other = DB::table('purchases')->insertGetId($hidden);
        DB::table('purchase_payments')->where('id', $payment)->update(['purchase_id' => $other, 'payment' => '123456.78', 'reference' => 'PAGO_NO_ACREDITADO']);
        $latest = $service->show($service->capture($filters, $this->admin->id, 'purchase-hidden-' . Str::uuid())['run_id']);
        $preserved = collect($latest['records'])->firstWhere('identity', $sourceId);
        $this->assertSame($f['id'], $preserved['document']['native_id']);
        $this->assertNull($preserved['current']);
        $this->assertSame([], $preserved['metrics']);
        $this->assertArrayNotHasKey('reference', array_filter($preserved['previous_observation'], fn($value) => $value !== null));
        $this->assertStringNotContainsString('PAGO_NO_ACREDITADO', json_encode($latest));
        $this->assertStringNotContainsString('PROVEEDOR_NO_ACREDITADO', json_encode($latest));
        $this->assertNull(collect($latest['records'])->firstWhere('identity', 'purchases:' . $other));
        $view = app(\Modules\Accounting\Services\PaymentMatchService::class)->view('purchases', $payment, 'application');
        $this->assertNull($view['source']);
    }

    private function preparePurchaseReview(int $id, $request = null): array
    {
        $request ??= $this->scheduleMfaRequest(); $service = app(PurchaseClaimReviewService::class); $view = $service->preview($id, $this->admin->id);
        $input = ['observation_hash' => $view['observation']['hash'], 'reason' => 'Revisar pertenencia con soporte ficticio antes de acreditar.', 'consent' => true];
        $key = 'purchase-case-' . Str::uuid(); $receipt = $service->create($request, $id, $view['version'], $input, $key);
        return ['case' => PurchaseClaimCase::findOrFail($receipt['case_id']), 'request' => $request, 'input' => $input, 'key' => $key, 'receipt' => $receipt];
    }

    private function purchaseReviewSupport(PurchaseClaimCase $case): array
    {
        $file = sys_get_temp_dir() . '/purchase-review-' . Str::uuid(); file_put_contents($file, 'Soporte privado enteramente ficticio para revisar pertenencia.');
        try {
            return app(AttachmentService::class)->upload('purchase_claim_case', $case->id, new UploadedFile($file, 'revision-privada-ficticia.txt', null, null, true), ['title' => 'PRIVATE_TITLE_ONLY_REVIEWER', 'reason' => 'PRIVATE_REASON_ONLY_REVIEWER: soporte ficticio de revisión.'], $case->version, $this->admin->id, 'purchase-support-' . Str::uuid());
        } finally { @unlink($file); }
    }

    private function purchaseDecisionInput(int $native, PurchaseClaimCase $case, Attachment $file, string $action = 'accredit'): array
    {
        $state = DB::readSnapshot(fn() => app(PurchaseClaimLedger::class)->state($native)); $active = $state['active'];
        $snapshot = $action === 'revoke' ? $active['evidence']['case_snapshot'] : $case->fresh()->getRawOriginal();
        return ['version' => $state['version'], 'input' => ['case_id' => $snapshot['id'], 'case_version' => (int) $snapshot['version'], 'support_id' => $action === 'revoke' ? $active['evidence']['support']['id'] : $file->id, 'observation_hash' => $snapshot['observation_hash'], 'replaces_id' => $active['id'] ?? null, 'reason' => 'Decisión revisada con evidencia y datos enteramente ficticios.', 'consent' => true]];
    }

    /** Fixture-only immutable events: no public accreditation endpoint is enabled yet. */
    private function fixturePurchaseEvent(int $native, PurchaseClaimCase $case, Attachment $file, string $action = 'accredit', ?array $transfer = null): PurchaseClaimEvent
    {
        return DB::transaction(function () use ($native, $case, $file, $action, $transfer) {
            $state = app(PurchaseClaimLedger::class)->state($native, true); $previous = $state['latest']; $active = $state['active'];
            $snapshot = $action === 'revoke' ? $active['evidence']['case_snapshot'] : $case->fresh()->getRawOriginal();
            $support = $action === 'revoke' ? $active['evidence']['support'] : [...$file->only(['id', 'organization_id', 'company_id', 'resource_type', 'resource_id', 'sha256', 'resource_version', 'scan_status'])];
            $input = ['action' => $action, 'version' => $state['version'], 'case_id' => $snapshot['id'], 'case_version' => (int) $snapshot['version'], 'support_id' => $support['id'], 'observation_hash' => $snapshot['observation_hash'], 'replaces_id' => $active['id'] ?? null, 'reason' => 'Decisión histórica ficticia para verificar formato y restricciones.', 'consent' => true];
            $row = new PurchaseClaimEvent(['head_id' => $state['model']->id, 'sequence' => $state['version'], 'action' => $action, 'case_id' => $action === 'accredit' ? $snapshot['id'] : null, 'support_id' => $action === 'accredit' ? $support['id'] : null, 'previous_id' => $previous['id'] ?? null, 'previous_hash' => $previous['integrity_hash'] ?? null, 'replaces_id' => $active['id'] ?? null, 'reviewed_by' => $this->admin->id, 'reviewed_by_name' => $this->admin->name, 'reason' => $input['reason'], 'request_payload' => $input,
                'evidence' => ['kind' => 'reviewed_claim', 'native_buyer_recorded' => false, 'no_financial_posting' => true, 'case_hash' => $snapshot['integrity_hash'], 'case_version' => (int) $snapshot['version'], 'observation_hash' => $snapshot['observation_hash'], 'case_snapshot' => $snapshot, 'support' => $support, 'transfer_review' => $transfer, 'operation' => ['key' => 'fixture-purchase-event-' . Str::uuid(), 'action' => 'purchase.claim.' . $action, 'user_id' => $this->admin->id]], 'created_at' => now('America/Caracas'), 'updated_at' => now('America/Caracas')]);
            $row->forceFill(['id' => (string) Str::uuid(), 'organization_id' => $case->organization_id, 'company_id' => $case->company_id]); $row->integrity_hash = PH::eventDigest($row->getAttributes()); $row->save();
            $head = $state['model']; $head->fill(['version' => $state['version'] + 1, 'head_event_id' => $row->id, 'head_hash' => $row->integrity_hash, 'active_event_id' => $action === 'accredit' ? $row->id : null]); $head->save();
            return $row;
        });
    }

    public function test_purchase_claim_observation_seals_header_items_and_supplies_without_copying_arbitrary_json(): void
    {
        $f = $this->purchaseReviewFixture(); $capture = fn() => DB::readSnapshot(fn() => app(PurchaseClaimObservation::class)->capture($f['id'])); $first = $capture();
        $this->assertCount(2, $first['facts']['lines']); $this->assertFalse($first['facts']['scope']['native_buyer_recorded']);
        $this->assertStringNotContainsString('PRIVATE_SUPPLIER_SECRET', json_encode($first)); $this->assertStringNotContainsString('PRIVATE_ITEM_SECRET', json_encode($first));
        DB::table('purchase_payments')->insert(['purchase_id' => $f['id'], 'date_of_payment' => $f['date'], 'payment' => '1']);
        DB::table('purchases')->where('id', $f['id'])->update(['updated_at' => now()->addDay()]); $this->assertSame($first['hash'], $capture()['hash']);
        foreach ([['purchase_items', $f['line'], ['quantity' => '9007199254740993.000000000001']], ['purchase_supplies', $f['supply'], ['cost' => '2.750000000001']], ['purchases', $f['id'], ['external_id' => (string) Str::uuid()]], ['purchases', $f['id'], ['supplier' => '{"name":"Otro proveedor ficticio","number":"J-44444444-4"}']]] as [$table, $id, $changes]) {
            $before = $capture(); DB::table($table)->where('id', $id)->update($changes); $this->assertNotSame($before['hash'], $capture()['hash']);
        }
        $this->assertSame('9007199254740993000000000001', $capture()['facts']['lines'][0]['fields']['quantity']['value']['n']);
        $before = $capture(); DB::table('purchase_supplies')->where('id', $f['supply'])->delete(); $this->assertNotSame($before['hash'], $capture()['hash']);
    }

    public function test_purchase_claim_private_review_is_idempotent_and_has_no_financial_or_counterparty_effects(): void
    {
        $f = $this->purchaseReviewFixture(); $before = [SourceDocument::count(), JournalEntry::count(), ThirdParty::count()]; $prepared = $this->preparePurchaseReview($f['id']); $case = $prepared['case'];
        $this->assertSame($before, [SourceDocument::count(), JournalEntry::count(), ThirdParty::count()]);
        $this->assertSame('unaccredited_private_observation', $prepared['receipt']['classification']);
        $this->assertSame($case->integrity_hash, PH::caseDigest($case->getRawOriginal()));
        DB::table('purchases')->where('id', $f['id'])->update(['supplier' => '{"name":"Proveedor posterior","number":"J-55555555-5"}']);
        DB::table('accounting_auth_grants')->update(['expires_at' => now()->subMinute()]);
        $result = app(PurchaseClaimReviewService::class)->create($prepared['request'], $f['id'], 1, $prepared['input'], $prepared['key']);
        $this->assertSame(H::content($prepared['receipt']), H::content($result));
        $this->assertSame(H::content($result), H::content(app(OperationService::class)->status($this->admin->id, 'purchase.case.create', $prepared['key'])['result']));
        $this->assertSame(1, PurchaseClaimCase::count()); $this->assertSame(0, PurchaseClaimEvent::count());
    }

    public function test_purchase_claim_rechecks_native_authority_stale_observation_and_mfa_after_lock(): void
    {
        $f = $this->purchaseReviewFixture(); $request = $this->scheduleMfaRequest(); $service = app(PurchaseClaimReviewService::class); $view = $service->preview($f['id'], $this->admin->id);
        $input = ['observation_hash' => $view['observation']['hash'], 'reason' => 'Preparación ficticia que debe respetar los controles vigentes.', 'consent' => true];
        DB::table('users')->where('id', $this->admin->id)->update(['type' => 'seller']);
        try { $service->preview($f['id'], $this->admin->id); $this->fail('El objeto de sesión antiguo no concede administración nativa.'); } catch (ApiProblem $p) { $this->assertSame('FORBIDDEN_ACTION', $p->errorCode); }
        DB::table('users')->where('id', $this->admin->id)->update(['type' => 'admin']); DB::table('purchase_items')->where('id', $f['line'])->update(['quantity' => '2']);
        try { $service->create($request, $f['id'], 1, $input, 'stale-purchase-' . Str::uuid()); $this->fail('No se prepara con una observación anterior.'); } catch (ApiProblem $p) { $this->assertSame('PURCHASE_REVIEW_STALE', $p->errorCode); }
        $view = $service->preview($f['id'], $this->admin->id); $input['observation_hash'] = $view['observation']['hash'];
        $original = DB::getEventDispatcher(); $events = new \Illuminate\Events\Dispatcher(app()); $advanced = false;
        $events->listen(\Illuminate\Database\Events\QueryExecuted::class, function ($event) use (&$advanced) { if (!$advanced && str_starts_with(strtolower($event->sql), 'select ') && str_contains($event->sql, 'accounting_purchase_claim_heads') && str_contains($event->sql, 'for update')) { $advanced = true; \Illuminate\Support\Facades\Date::setTestNow(now()->addMinutes(2)); } });
        DB::setEventDispatcher($events);
        try { $service->create($request, $f['id'], 1, $input, 'expired-purchase-' . Str::uuid()); $this->fail('La espera no conserva un MFA vencido.'); }
        catch (ApiProblem $p) { $this->assertSame('MFA_REQUIRED', $p->errorCode); }
        finally { DB::setEventDispatcher($original); \Illuminate\Support\Facades\Date::setTestNow(); }
        $this->assertTrue($advanced); $this->assertSame(0, PurchaseClaimCase::count());
        $this->assertSame(0, DB::table('accounting_operation_results')->where('action', 'purchase.case.create')->count());
    }

    public function test_purchase_claim_support_and_receipts_remain_private_after_authority_is_removed(): void
    {
        $f = $this->purchaseReviewFixture(); $prepared = $this->preparePurchaseReview($f['id']); $upload = $this->purchaseReviewSupport($prepared['case']); $case = $prepared['case']->fresh();
        $this->assertSame(2, $case->version); $this->assertSame(2, $upload['attachment']['resource_version']);
        $file = Attachment::findOrFail($upload['attachment']['id']); $this->assertSame('verified', $upload['attachment']['integrity']);
        $audit = DB::table('accounting_audit_events')->where('resource_type', 'purchase_claim_case')->get();
        $this->assertStringNotContainsString('PRIVATE_TITLE_ONLY_REVIEWER', json_encode($audit)); $this->assertStringNotContainsString('PRIVATE_REASON_ONLY_REVIEWER', json_encode($audit));
        $operation = DB::table('accounting_operation_results')->where('action', 'attachment.add')->first();
        DB::table('accounting_memberships')->where('company_id', $this->a->id)->where('user_id', $this->admin->id)->update(['roles' => json_encode(['accountant'])]);
        foreach (['index', 'download', 'receipt'] as $action) {
            try {
                if ($action === 'index') { app(AttachmentService::class)->index('purchase_claim_case', $case->id, $this->admin->id); }
                elseif ($action === 'download') { app(AttachmentService::class)->download($file->id, $this->admin->id); }
                else { app(OperationService::class)->status($this->admin->id, 'attachment.add', $operation->operation_key); }
                $this->fail('Los permisos ordinarios del libro no abren la revisión privada.');
            } catch (ApiProblem $p) { $this->assertSame('FORBIDDEN_ACTION', $p->errorCode); }
        }
    }

    public function test_purchase_claim_preview_rejects_another_logical_tenant_binding_before_showing_native_data(): void
    {
        $f = $this->purchaseReviewFixture();
        DB::table('accounting_purchase_claim_heads')->insert(['id' => (string) Str::uuid(), 'source_identity' => 'purchases:' . $f['id'], 'tenant_identity' => str_repeat('0', 64), 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        try { app(PurchaseClaimReviewService::class)->preview($f['id'], $this->admin->id); $this->fail('Una restauración no se acredita con la conexión nueva.'); }
        catch (ApiProblem $p) { $this->assertSame('PURCHASE_CLAIM_TENANT', $p->errorCode); }
        $this->assertSame(0, PurchaseClaimCase::count());
    }

    public function test_purchase_claim_preparation_rechecks_native_binding_after_an_existing_read_view(): void
    {
        $f = $this->purchaseReviewFixture(); $request = $this->scheduleMfaRequest(); $service = app(PurchaseClaimReviewService::class);
        $view = $service->preview($f['id'], $this->admin->id); $input = ['observation_hash' => $view['observation']['hash'], 'reason' => 'Revisión ficticia del vínculo al confirmar la preparación.', 'consent' => true];
        app('config')->set('database.connections.purchase_binding_writer', DB::getConfig()); $writer = app('db')->connection('purchase_binding_writer');
        $sourceId = $this->a->fresh()->settings['source_company_id']; $original = DB::getEventDispatcher(); $events = new \Illuminate\Events\Dispatcher(app()); $changed = false;
        $events->listen(\Illuminate\Database\Events\QueryExecuted::class, function ($event) use ($writer, $sourceId, &$changed) {
            if (!$changed && str_starts_with(strtolower($event->sql), 'select ') && str_contains($event->sql, 'accounting_purchase_claim_heads') && str_contains($event->sql, 'for update')) {
                $changed = true; $writer->table('companies')->where('id', $sourceId)->update(['number' => 'J-99999999-9']);
            }
        });
        DB::setEventDispatcher($events);
        try { $service->create($request, $f['id'], 1, $input, 'changed-binding-' . Str::uuid()); $this->fail('La vista anterior no acredita un vínculo que cambió.'); }
        catch (ApiProblem $p) { $this->assertSame('SAB_BOOK_NOT_LINKED', $p->errorCode); }
        finally { DB::setEventDispatcher($original); app('db')->purge('purchase_binding_writer'); }
        $this->assertTrue($changed); $this->assertSame(0, PurchaseClaimCase::count());
    }

    public function test_purchase_claim_schema_and_chain_preserve_global_exclusivity_and_can_revoke_without_current_bytes(): void
    {
        $f = $this->purchaseReviewFixture(); $prepared = $this->preparePurchaseReview($f['id']); $case = $prepared['case']; $upload = $this->purchaseReviewSupport($case); $file = Attachment::findOrFail($upload['attachment']['id']);
        $first = $this->fixturePurchaseEvent($f['id'], $case, $file); $state = DB::readSnapshot(fn() => app(PurchaseClaimLedger::class)->state($f['id']));
        $this->assertSame($first->id, $state['active']['id']); $this->assertSame(2, $state['version']);
        foreach (['update', 'delete'] as $action) {
            try { $q = DB::table('accounting_purchase_claim_events')->where('id', $first->id); $action === 'update' ? $q->update(['reason' => 'Alteración prohibida de evidencia previa.']) : $q->delete(); $this->fail('El evento no admite cambios.'); }
            catch (\Illuminate\Database\QueryException $e) { $this->assertSame('45000', $e->errorInfo[0]); }
        }
        try { DB::table('accounting_purchase_claim_heads')->insert(['id' => (string) Str::uuid(), 'source_identity' => 'purchases:' . $f['id'], 'tenant_identity' => str_repeat('a',64), 'version' => 1]); $this->fail('No hay una segunda cabecera para otro libro.'); }
        catch (\Illuminate\Database\QueryException $e) { $this->assertSame('23505', $e->errorInfo[0]); }
        try { DB::table('accounting_purchase_claim_cases')->where('id', $case->id)->update(['native_number' => 'SUSTITUCION']); $this->fail('La observación no se sustituye.'); }
        catch (\Illuminate\Database\QueryException $e) { $this->assertSame('45000', $e->errorInfo[0]); }
        $path = app(AttachmentStorage::class)->require($file); $this->assertStringStartsWith(sys_get_temp_dir() . '/', $path); unlink($path);
        $revoked = $this->fixturePurchaseEvent($f['id'], $case, $file, 'revoke');
        $state = DB::readSnapshot(fn() => app(PurchaseClaimLedger::class)->state($f['id'])); $this->assertNull($state['active']); $this->assertCount(2, $state['events']);
        $this->assertNull($revoked->case_id); $this->assertNull($revoked->support_id); $this->assertSame($case->id, $state['events'][1]['evidence']['case_snapshot']['id']);
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_purchase_claim_chain_verifies_foreign_prefixes_but_does_not_expose_them_as_owned(): void
    {
        $f = $this->purchaseReviewFixture(); $prepared = $this->preparePurchaseReview($f['id']); $caseA = $prepared['case']; $uploadedA = $this->purchaseReviewSupport($caseA); $fileA = Attachment::findOrFail($uploadedA['attachment']['id']);
        $claim = $this->fixturePurchaseEvent($f['id'], $caseA, $fileA);
        app(CompanyContext::class)->run($this->b, function () use ($f) {
            try { app(PurchaseClaimReviewService::class)->preview($f['id'], $this->admin->id); $this->fail('La observación asignada a otro libro no se divulga.'); }
            catch (ApiProblem $p) { $this->assertSame('PURCHASE_REVIEW_UNAVAILABLE', $p->errorCode); $this->assertStringNotContainsString($this->a->id, $p->getMessage()); }
            $state = DB::readSnapshot(fn() => app(PurchaseClaimLedger::class)->state($f['id']));
            $this->assertCount(1, $state['events']); $this->assertNull(app(PurchaseClaimLedger::class)->ownedActive($state)); $this->assertSame(0, PurchaseClaimEvent::count());
        });
        $revoked = $this->fixturePurchaseEvent($f['id'], $caseA, $fileA, 'revoke');
        $native = DB::table('companies')->insertGetId(['name' => 'Vínculo ficticio B', 'number' => $this->b->tax_id]);
        $this->b->settings = [...($this->b->settings ?? []), 'source_company_id' => $native]; $this->b->save();
        app(CompanyContext::class)->run($this->b->fresh(), function () use ($f, $prepared, $revoked) {
            $preparedB = $this->preparePurchaseReview($f['id'], $prepared['request']); $caseB = $preparedB['case']; $uploadedB = $this->purchaseReviewSupport($caseB); $fileB = Attachment::findOrFail($uploadedB['attachment']['id']);
            DB::transaction(function () use ($f, $caseB, $fileB) {
                DB::beginTransaction();
                try {
                    $this->fixturePurchaseEvent($f['id'], $caseB, $fileB);
                    try { DB::readSnapshot(fn() => app(PurchaseClaimLedger::class)->state($f['id'])); $this->fail('La transferencia exige su revisión histórica explícita.'); }
                    catch (ApiProblem $p) { $this->assertSame('PURCHASE_CLAIM_INTEGRITY', $p->errorCode); }
                } finally { DB::rollBack(); }
            });
            $new = $this->fixturePurchaseEvent($f['id'], $caseB, $fileB, 'accredit', ['state' => 'no_active_effects', 'prior_event_id' => $revoked->id, 'prior_event_hash' => $revoked->integrity_hash]);
            $state = DB::readSnapshot(fn() => app(PurchaseClaimLedger::class)->state($f['id'])); $this->assertCount(3, $state['events']); $this->assertSame($new->id, app(PurchaseClaimLedger::class)->ownedActive($state)['id']); $this->assertSame(1, PurchaseClaimEvent::count());
        });
        $state = DB::readSnapshot(fn() => app(PurchaseClaimLedger::class)->state($f['id'])); $this->assertNull(app(PurchaseClaimLedger::class)->ownedActive($state));
    }

    public function test_purchase_claim_decision_preserves_receipts_and_revokes_after_native_and_support_loss(): void
    {
        $f = $this->purchaseReviewFixture(); $prepared = $this->preparePurchaseReview($f['id']); $case = $prepared['case']; $upload = $this->purchaseReviewSupport($case); $file = Attachment::findOrFail($upload['attachment']['id']);
        $service = app(PurchaseClaimDecisionService::class); $r = $this->purchaseDecisionInput($f['id'], $case, $file); $key = 'accredit-purchase-' . Str::uuid();
        $before = [SourceDocument::count(), JournalEntry::count(), ThirdParty::count()];
        $receipt = $service->decide($prepared['request'], $f['id'], $r['version'], 'accredit', $r['input'], $key);
        $this->assertArrayNotHasKey('native_revision', $receipt);
        $this->assertSame(['state' => 'capture_inactive'], $service->view($f['id'], $this->admin->id)['active']['native_revision']);
        $this->assertSame($before, [SourceDocument::count(), JournalEntry::count(), ThirdParty::count()]);
        $proof = DB::readSnapshot(fn() => $service->requireCurrent($f['id']));
        $this->assertSame('reviewed_claim', $proof['kind']); $this->assertFalse($proof['native_buyer_recorded']); $this->assertSame($receipt['event_id'], $proof['event_id']);
        $path = app(AttachmentStorage::class)->require($file); $this->assertStringStartsWith(sys_get_temp_dir() . '/', $path); unlink($path);
        DB::table('purchases')->where('id', $f['id'])->delete(); DB::table('accounting_auth_grants')->update(['expires_at' => now()->subMinute()]);
        $this->assertSame(H::content($receipt), H::content(app(OperationService::class)->status($this->admin->id, 'purchase.claim.accredit', $key)['result']));
        $this->assertSame(H::content($receipt), H::content($service->decide($prepared['request'], $f['id'], $r['version'], 'accredit', $r['input'], $key)));
        DB::table('accounting_auth_grants')->update(['expires_at' => now()->addMinute()]);
        $revoke = $this->purchaseDecisionInput($f['id'], $case, $file, 'revoke');
        $result = $service->decide($prepared['request'], $f['id'], $revoke['version'], 'revoke', $revoke['input'], 'revoke-purchase-' . Str::uuid());
        $this->assertSame('revoke', $result['action']); $this->assertNull($service->view($f['id'], $this->admin->id)['active']);
        $this->assertSame(H::content($receipt), H::content(app(OperationService::class)->status($this->admin->id, 'purchase.claim.accredit', $key)['result']));
        $this->assertSame(2, PurchaseClaimEvent::count()); $this->assertSame(0, JournalEntry::count());
    }

    public function test_purchase_claim_native_revision_binds_the_pending_purchase_header_and_preserves_history(): void
    {
        $stream = app(NativeChangeStream::class);
        $f = $this->purchaseReviewFixture();
        $epoch = $stream->activate()['epoch'];
        DB::table('purchases')->where('id', $f['id'])->update([
            'calculation_snapshot' => json_encode(\App\Support\Exact\Decimal::snapshot(['total' => '349/3'], [])),
        ]);
        $review = $this->accreditPurchaseFixture($f['id']);
        $row = PurchaseClaimEvent::findOrFail($review['claim']['event_id']);
        $proof = $row->evidence['native_revision_observation'];
        $event = DB::table('accounting_native_outbox')->where('epoch', $epoch)->where('resource_table', 'purchases')
            ->where('native_id', $f['id'])->first();
        $this->assertSame('matched', $proof['state']);
        $this->assertSame('1', $proof['revision']);
        $this->assertSame($epoch, $proof['epoch']);
        $this->assertSame($event->event_uuid, $proof['event_id']);
        $this->assertSame(H::content(json_decode($event->body)->after), $proof['image_hash']);
        $this->assertTrue(DB::table('accounting_native_pending')->where('outbox_id', $event->id)->exists());
        $this->assertArrayNotHasKey('native_revision', $review['claim']);

        $service = app(PurchaseClaimDecisionService::class);
        $view = $service->view($f['id'], $this->admin->id);
        $this->assertSame(['state' => 'matched', 'revision' => '1'], $view['active']['native_revision']);
        $payload = json_encode($view);
        $this->assertStringNotContainsString($epoch, $payload);
        $this->assertStringNotContainsString($event->event_uuid, $payload);
        $this->assertStringNotContainsString($proof['image_hash'], $payload);
        $this->assertStringNotContainsString('PRIVATE_SUPPLIER_SECRET', $payload);

        $stream->publish(100, $epoch);
        $this->assertSame($proof['event_hash'], DB::table('accounting_native_inbox')->where('event_uuid', $event->event_uuid)->value('event_hash'));
        DB::table('purchases')->where('id', $f['id'])->delete();
        $result = $this->revokePurchaseFixture($f['id'], $review);
        $history = $service->view($f['id'], $this->admin->id)['history'];
        $this->assertSame($result['event_id'], $history[0]['event_id']);
        $this->assertArrayNotHasKey('native_revision', $history[0]);
        $this->assertSame(['state' => 'matched', 'revision' => '1'], $history[1]['native_revision']);
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_purchase_claim_native_revision_distinguishes_a_row_without_history_from_capture_drift(): void
    {
        $f = $this->purchaseReviewFixture();
        $stream = app(NativeChangeStream::class);
        app(NativeChangeContract::class)->changePaymentContextWhenInactive(false);
        $stream->activate();
        $first = $this->accreditPurchaseFixture($f['id']);
        $proof = PurchaseClaimEvent::findOrFail($first['claim']['event_id'])->evidence['native_revision_observation'];
        $this->assertSame('without_revision', $proof['state']);
        $this->assertSame('0', $proof['revision']);
        $this->assertArrayNotHasKey('event_hash', $proof);
        $this->revokePurchaseFixture($f['id'], $first);

        \Modules\Accounting\Support\PostgresIntegrity::drop('purchases', 'acct_capture_purchases_update');
        $second = $this->accreditPurchaseFixture($f['id'], $first['request']);
        $state = app(PurchaseClaimDecisionService::class)->view($f['id'], $this->admin->id);
        $this->assertSame(['state' => 'unverified'], $state['active']['native_revision']);
        $this->assertTrue($state['usable']); // Human evidence remains available for the ordinary review process.
        $this->assertSame($second['claim']['event_id'], $state['active']['event_id']);
        $this->assertSame(['state' => 'without_revision'], $state['history'][2]['native_revision']);
    }

    public function test_purchase_claim_native_revision_reads_current_head_after_an_earlier_read_view(): void
    {
        $f = $this->purchaseReviewFixture();
        $stream = app(NativeChangeStream::class);
        $stream->activate();
        $writer = $this->captureConnection('purchase_native_revision_writer');
        $attempts = 0;
        try {
            $facts = DB::transaction(function () use ($f, $writer, $stream, &$attempts) {
                $row = DB::table('purchases')->where('id', $f['id'])->first();
                if (++$attempts === 1) {
                    $writer->table('purchases')->where('id', $f['id'])->update(['number' => (int) $row->number + 1000001]);
                }
                DB::table('purchases')->where('id', $f['id'])->lockForUpdate()->first();
                return $stream->purchaseRevisionAtDecision($f['id'], $row->external_id);
            }, 2);
            $this->assertSame(2, $attempts);
            $this->assertSame('matched', $facts['state']);
            $this->assertSame('1', $facts['revision']);
        } finally {
            app('db')->purge('purchase_native_revision_writer');
        }
    }

    public function test_purchase_claim_decision_rejects_stale_native_superseded_support_and_expired_mfa_after_source_lock(): void
    {
        $f = $this->purchaseReviewFixture(); $prepared = $this->preparePurchaseReview($f['id']); $case = $prepared['case']; $upload = $this->purchaseReviewSupport($case); $file = Attachment::findOrFail($upload['attachment']['id']); $service = app(PurchaseClaimDecisionService::class);
        $r = $this->purchaseDecisionInput($f['id'], $case, $file);
        DB::table('purchase_items')->where('id', $f['line'])->update(['quantity' => '2']);
        try { $service->decide($prepared['request'], $f['id'], $r['version'], 'accredit', $r['input'], 'stale-accredit-' . Str::uuid()); $this->fail('No se acredita la observación anterior.'); }
        catch (ApiProblem $p) { $this->assertSame('PURCHASE_REVIEW_STALE', $p->errorCode); }
        DB::table('purchase_items')->where('id', $f['line'])->update(['quantity' => '1']);
        $temp = sys_get_temp_dir() . '/purchase-successor-' . Str::uuid(); file_put_contents($temp, 'Segunda versión ficticia del soporte de compra.');
        try { $successor = app(AttachmentService::class)->upload('purchase_claim_case', $case->id, new UploadedFile($temp, 'sucesor.txt', null, null, true), ['title' => 'Sucesor ficticio', 'reason' => 'Sustituir soporte ficticio con otra versión revisada.', 'supersedes_id' => $file->id], $case->fresh()->version, $this->admin->id, 'purchase-successor-' . Str::uuid()); }
        finally { @unlink($temp); }
        $r = $this->purchaseDecisionInput($f['id'], $case, $file);
        try { $service->decide($prepared['request'], $f['id'], $r['version'], 'accredit', $r['input'], 'old-support-claim-' . Str::uuid()); $this->fail('Un archivo histórico no sustituye al soporte vigente.'); }
        catch (ApiProblem $p) { $this->assertSame('PURCHASE_CLAIM_SUPPORT', $p->errorCode); }
        $current = Attachment::findOrFail($successor['attachment']['id']); $r = $this->purchaseDecisionInput($f['id'], $case, $current);
        $dispatcher = DB::getEventDispatcher(); $events = new \Illuminate\Events\Dispatcher(app()); $expired = false;
        $events->listen(\Illuminate\Database\Events\QueryExecuted::class, function ($event) use (&$expired) {
            if (!$expired && str_starts_with(strtolower($event->sql), 'select ') && str_contains($event->sql, 'from "purchases"') && str_contains($event->sql, 'for update')) { $expired = true; \Illuminate\Support\Facades\Date::setTestNow(now()->addMinutes(2)); }
        });
        DB::setEventDispatcher($events);
        try { $service->decide($prepared['request'], $f['id'], $r['version'], 'accredit', $r['input'], 'expired-final-claim-' . Str::uuid()); $this->fail('No se acredita después de vencer MFA durante los bloqueos.'); }
        catch (ApiProblem $p) { $this->assertSame('MFA_REQUIRED', $p->errorCode); }
        finally { DB::setEventDispatcher($dispatcher); \Illuminate\Support\Facades\Date::setTestNow(); }
        $this->assertTrue($expired); $this->assertSame(0, PurchaseClaimEvent::count());
    }

    public function test_purchase_claim_decision_reserves_mysql_json_space_for_a_maximum_reason_revocation(): void
    {
        $f = $this->purchaseReviewFixture(); $prepared = $this->preparePurchaseReview($f['id']); $case = $prepared['case']; $upload = $this->purchaseReviewSupport($case); $file = Attachment::findOrFail($upload['attachment']['id']); $service = app(PurchaseClaimDecisionService::class);
        $r = $this->purchaseDecisionInput($f['id'], $case, $file); $r['input']['reason'] = str_repeat("\x01", 2000);
        $service->decide($prepared['request'], $f['id'], $r['version'], 'accredit', $r['input'], str_repeat('c', 100));
        $revoke = $this->purchaseDecisionInput($f['id'], $case, $file, 'revoke'); $revoke['input']['reason'] = str_repeat("\x01", 2000);
        $service->decide($prepared['request'], $f['id'], $revoke['version'], 'revoke', $revoke['input'], str_repeat('r', 100));
        $state = DB::readSnapshot(fn() => app(PurchaseClaimLedger::class)->state($f['id']));
        $this->assertSame(3, $state['version']); $this->assertNull($state['active']);
        $this->assertLessThanOrEqual(PurchaseClaimLedger::MAX_CHAIN_BYTES, $state['payload_bytes']);
        $this->assertSame(str_repeat("\x01", 2000), $state['latest']['reason']);
    }

    public function test_purchase_claim_first_decision_detects_foreign_legacy_effects_and_inconsistent_zero_balance_items(): void
    {
        $f = $this->purchaseReviewFixture(); $prepared = $this->preparePurchaseReview($f['id']); $case = $prepared['case']; $upload = $this->purchaseReviewSupport($case); $file = Attachment::findOrFail($upload['attachment']['id']);
        $legacy = app(CompanyContext::class)->run($this->b, function () use ($f) {
            // Restored pre-accreditation fixtures, not a production bypass.
            $party = ThirdParty::create(['name' => 'Proveedor legado ficticio', 'tax_id' => 'J-44444444-4', 'kind' => 'both']);
            $doc = SourceDocument::create(['origin' => 'pro9', 'source_instance_id' => 'pro9', 'source_company_id' => '999', 'source_id' => 'purchases:' . $f['id'], 'kind' => 'purchase_invoice', 'number' => 'LEG-1', 'issue_date' => $f['date'], 'fiscal_date' => $f['date'], 'third_party_id' => $party->id, 'currency' => 'VES', 'exchange_rate' => '1', 'exchange_source' => 'VES ficticio legado', 'exchange_date' => $f['date'], 'amounts' => ['base' => '100', 'vat' => '16', 'other_taxes' => '0', 'total' => '116'], 'fiscal_amounts' => ['base' => '100', 'vat' => '16', 'other_taxes' => '0', 'total' => '116'], 'metadata' => ['source_kind' => 'purchases', 'source_record_id' => $f['id']], 'status' => 'posted']);
            $accounts = \Modules\Accounting\Models\Account::get()->keyBy('code');
            $entry = app(EntryService::class)->create(['accounting_date' => $f['date'], 'concept' => 'Compra histórica ficticia anterior a acreditación.', 'source_document_id' => $doc->id, 'source_revision' => 1, 'lines' => [['account_id' => $accounts['6.1']->id, 'debit' => '116', 'credit' => '0'], ['account_id' => $accounts['1.1.02']->id, 'debit' => '0', 'credit' => '116']]], $this->admin->id);
            $entry->fill(['status' => 'posted', 'posted_at' => now(), 'posted_by' => $this->admin->id, 'reference' => 'LEGACY-' . Str::random(8)])->save();
            $item = \Modules\Accounting\Models\OpenItem::create(['third_party_id' => $party->id, 'account_id' => $accounts['2.1.01']->id, 'source_document_id' => $doc->id, 'origin_entry_id' => $entry->id, 'side' => 'payable', 'reference' => 'LEG-1', 'issue_date' => $f['date'], 'currency' => 'VES', 'original_amount' => '116', 'book_amount' => '116', 'remaining_original' => '0', 'remaining_book' => '0', 'status' => 'settled', 'is_opening' => false]);
            return compact('doc', 'entry', 'item');
        });
        $service = app(PurchaseClaimDecisionService::class); $r = $this->purchaseDecisionInput($f['id'], $case, $file);
        foreach (['native', 'metadata_hint'] as $signal) {
            if ($signal === 'metadata_hint') { DB::table('accounting_source_documents')->where('id', $legacy['doc']->id)->update(['source_id' => 'restored-inconsistent-id']); }
            try { $service->decide($prepared['request'], $f['id'], $r['version'], 'accredit', $r['input'], 'foreign-effects-' . Str::uuid()); $this->fail('No se ignoran efectos anteriores o una identidad incoherente.'); }
            catch (ApiProblem $p) { $this->assertSame('PURCHASE_CLAIM_PRIOR_EFFECTS', $p->errorCode); $this->assertStringNotContainsString($this->b->id, $p->getMessage()); }
        }
        DB::table('accounting_source_documents')->where('id', $legacy['doc']->id)->update(['source_id' => 'purchases:' . $f['id']]);
        // Repair the deliberately incomplete legacy auxiliary before using
        // the real reversal service: no payment applications were restored.
        DB::table('accounting_open_items')->where('id', $legacy['item']->id)->update(['status' => 'open', 'remaining_original' => '116', 'remaining_book' => '116']);
        app(CompanyContext::class)->run($this->b, function () use ($legacy, $f) {
            $reverse = app(EntryService::class)->prepareReversal($legacy['entry']->id, $f['date'], 'Reverso íntegro ficticio del antecedente legado.', $this->admin->id); $this->postPrepared($reverse, 'legacy-reverse-' . Str::uuid());
        });
        DB::table('accounting_open_items')->where('id', $legacy['item']->id)->update(['status' => 'settled']);
        try { $service->decide($prepared['request'], $f['id'], $r['version'], 'accredit', $r['input'], 'unreleased-aux-' . Str::uuid()); $this->fail('Un auxiliar no revertido bloquea aunque tenga saldo cero.'); }
        catch (ApiProblem $p) { $this->assertSame('PURCHASE_CLAIM_PRIOR_EFFECTS', $p->errorCode); }
        DB::table('accounting_open_items')->where('id', $legacy['item']->id)->update(['status' => 'reversed']);
        $result = $service->decide($prepared['request'], $f['id'], $r['version'], 'accredit', $r['input'], 'reviewed-clear-' . Str::uuid());
        $this->assertSame('accredit', $result['action']); $this->assertSame(1, PurchaseClaimEvent::count());
    }

    public function test_purchase_claim_transfer_verifies_released_payment_chains_after_the_native_payment_disappears(): void
    {
        $f = $this->supplierPaymentMatchFixture(); $matches = app(\Modules\Accounting\Services\PaymentMatchService::class);
        $ids = ['application' => \Modules\Accounting\Models\SettlementAllocation::where('journal_entry_id', $f['entry']->id)->firstOrFail()->id, 'cash' => \Modules\Accounting\Models\Settlement::where('journal_entry_id', $f['entry']->id)->firstOrFail()->id];
        foreach ($ids as $purpose => $id) {
            $r = $this->matchInput($f['payment'], $purpose, $id, '100', 'purchases');
            $matches->decide('purchases', $f['payment'], $purpose, $r['version'], 'link', $r['input'], $this->admin->id, 'old-supplier-link-' . Str::uuid());
        }
        foreach ([$f['entry'], $f['invoice']] as $original) {
            $reverse = app(EntryService::class)->prepareReversal($original->id, $f['date'], 'Reverso ficticio antes de reasignar el origen.', $this->admin->id);
            $this->postPrepared($reverse, 'supplier-reverse-' . Str::uuid());
        }
        DB::table('purchase_payments')->where('id', $f['payment'])->delete();
        DB::table('accounting_auth_grants')->where('user_id', $this->admin->id)->update(['expires_at' => now()->addMinute()]);
        $this->revokePurchaseFixture($f['purchase'], $f['review']);
        DB::table('purchases')->where('id', $f['purchase'])->update(['external_id' => (string) Str::uuid()]);
        app('config')->set('accounting.private_storage', sys_get_temp_dir() . '/accounting-purchase-review'); app('config')->set('accounting.attachments.scanner_endpoint', 'tcp://accounting-av:3310');
        DB::table('accounting_memberships')->where('company_id', $this->b->id)->where('user_id', $this->admin->id)->update(['roles' => json_encode(['admin', 'accountant'])]);
        $native = DB::table('companies')->insertGetId(['name' => 'Empresa ficticia B revisada', 'number' => $this->b->tax_id]);
        $this->b->settings = [...($this->b->settings ?? []), 'source_company_id' => $native]; $this->b->save();
        $prepared = app(CompanyContext::class)->run($this->b->fresh(), function () use ($f) {
            $prepared = $this->preparePurchaseReview($f['purchase'], $f['review']['request']); $upload = $this->purchaseReviewSupport($prepared['case']); $file = Attachment::findOrFail($upload['attachment']['id']);
            $r = $this->purchaseDecisionInput($f['purchase'], $prepared['case'], $file);
            try { app(PurchaseClaimDecisionService::class)->decide($prepared['request'], $f['purchase'], $r['version'], 'accredit', $r['input'], 'reserved-other-book-' . Str::uuid()); $this->fail('Los vínculos antiguos reservan aunque ya no exista el pago.'); }
            catch (ApiProblem $p) { $this->assertSame('PURCHASE_CLAIM_PRIOR_EFFECTS', $p->errorCode); }
            return [...$prepared, 'file' => $file];
        });
        foreach (array_keys($ids) as $purpose) {
            $view = $matches->view('purchases', $f['payment'], $purpose); $this->assertNull($view['source']); $link = $view['links'][0];
            $input = ['source_hash' => $link['source_hash'], 'ledger_id' => substr($link['ledger_identity'], strpos($link['ledger_identity'], ':') + 1), 'ledger_version' => $link['ledger_version'], 'ledger_hash' => $link['ledger_hash'], 'amount' => $link['amount'], 'link_id' => $link['id'], 'reason' => 'Liberación explícita de vínculo ficticio después de los reversos.', 'date_difference_reason' => $link['date_difference_reason'], 'destination_attestation' => $link['destination_attestation']];
            $matches->decide('purchases', $f['payment'], $purpose, $view['version'], 'unlink', $input, $this->admin->id, 'release-supplier-' . Str::uuid());
        }
        app(CompanyContext::class)->run($this->b->fresh(), function () use ($f, $prepared) {
            DB::table('accounting_auth_grants')->where('user_id', $this->admin->id)->update(['expires_at' => now()->addMinute()]);
            $r = $this->purchaseDecisionInput($f['purchase'], $prepared['case'], $prepared['file']);
            $receipt = app(PurchaseClaimDecisionService::class)->decide($prepared['request'], $f['purchase'], $r['version'], 'accredit', $r['input'], 'released-history-clear-' . Str::uuid());
            $this->assertSame('accredit', $receipt['action']);
            $state = DB::readSnapshot(fn() => app(PurchaseClaimLedger::class)->state($f['purchase']));
            $this->assertSame(2, $state['active']['evidence']['transfer_review']['links_checked']);
        });
    }
}
