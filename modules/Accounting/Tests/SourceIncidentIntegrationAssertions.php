<?php

namespace Modules\Accounting\Tests;

use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext};
use Modules\Accounting\Models\{Incident, SourceVersion, SourceResolution, OperationResult};
use Modules\Accounting\Services\{DocumentService, EntryService, SabSourceReader, SourceIncidentService, AuditIntegrityService, OperationService};
use Modules\Accounting\Support\TenantDB as DB;

trait SourceIncidentIntegrationAssertions
{
    public static function corruptedSourceReceipts(): array
    {
        return [['reason'], ['evidence'], ['document'], ['request'], ['missing_resolution']];
    }

    /** @dataProvider corruptedSourceReceipts */
    public function test_restored_source_receipts_reject_inconsistent_cache_on_status_cancel_and_replay(string $change): void
    {
        $fixture = $this->postedNativeCase(); $observed = $this->observeNative($fixture, []); $case = $observed['case'];
        $service = app(SourceIncidentService::class); $input = [...$observed['input'], 'action' => 'acknowledge_metadata'];
        $result = $service->resolve($case['incident']['id'], $case['incident']['version'], $input, $this->admin->id, 'source-original-' . Str::uuid());
        $original = (array) DB::table('accounting_source_resolutions')->where('id', $result['resolution']['id'])->first();
        // Insert an inconsistent restored receipt without disabling immutability
        // or rewriting any confirmed operation/resolution.
        if ($change === 'reason') { $result['resolution']['reason'] = 'Motivo alterado dentro del recibo restaurado.'; }
        if ($change === 'evidence') { $result['resolution']['evidence_json'] = '{"importe_alterado":"999999"}'; }
        if ($change === 'document') { $result['document']['version']++; }
        if ($change === 'request') { $input['reason'] = 'Solicitud restaurada con otro motivo que no coincide.'; }
        if ($change === 'missing_resolution') { $result['resolution']['id'] = (string) Str::uuid(); }
        $payload = ['incident_id' => $case['incident']['id'], 'incident_version' => $case['incident']['version'], ...$input];
        $key = 'source-restored-' . Str::uuid();
        $operation = OperationResult::create(['user_id' => $this->admin->id, 'action' => 'source.resolve', 'operation_key' => $key, 'content_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), 'request_payload' => $payload, 'state' => 'confirmed', 'result' => $result]);
        $stored = (array) DB::table('accounting_operation_results')->where('id', $operation->id)->first();
        foreach (['status', 'cancel', 'replay'] as $path) {
            try {
                if ($path === 'replay') { $service->resolve($case['incident']['id'], $case['incident']['version'], $input, $this->admin->id, $key); }
                else { app(OperationService::class)->$path($this->admin->id, 'source.resolve', $key, 'La cancelación no puede aceptar una confirmación alterada.'); }
                $this->fail('Un recibo restaurado no certifica una resolución diferente.');
            } catch (ApiProblem $problem) { $this->assertSame('SOURCE_RECEIPT_INTEGRITY', $problem->errorCode); }
        }
        $this->assertSame($original, (array) DB::table('accounting_source_resolutions')->where('id', $original['id'])->first());
        $this->assertSame($stored, (array) DB::table('accounting_operation_results')->where('id', $operation->id)->first());
    }

    public function test_history_detects_a_corrupted_restored_decision_without_presenting_its_modified_reason(): void
    {
        $fixture = $this->postedNativeCase(); $observed = $this->observeNative($fixture, []); $case = $observed['case']; $now = now('America/Caracas')->toDateTimeString();
        // Simulate a corrupt restore by inserting a mismatched sealed row. SQL
        // immutability remains enabled; no existing evidence is updated.
        $row = new SourceResolution(['id' => (string) Str::uuid(), 'incident_id' => $case['incident']['id'], 'source_document_id' => $fixture['document']->id, 'source_version_id' => $case['observed']['id'], 'action' => 'acknowledge_metadata', 'reason' => 'Motivo ficticio original conservado.', 'base_revision' => 1, 'reviewed_by' => $this->admin->id, 'reviewed_by_name' => $this->admin->name, 'evidence' => ['before_document' => $fixture['document']->toArray(), 'after_document' => $fixture['document']->toArray()], 'created_at' => $now, 'updated_at' => $now]);
        $row->forceFill(['organization_id' => app(CompanyContext::class)->organizationId(), 'company_id' => app(CompanyContext::class)->id()]);
        $row->integrity_hash = \Modules\Accounting\Support\SourceResolutionHash::digest($row->getAttributes()); $originalHash = $row->integrity_hash;
        $row->reason = 'MOTIVO ALTERADO QUE NO DEBE MOSTRARSE COMO EVIDENCIA'; $row->save();
        $history = app(\Modules\Accounting\Services\SourceHistoryService::class)->show($fixture['document']->id, $case['observed']['id']);
        $this->assertSame('failed', $history['resolutions'][0]['integrity']);
        $this->assertSame('', $history['resolutions'][0]['reason']); $this->assertSame('', $history['resolutions'][0]['action']);
        $this->assertSame($originalHash, $row->fresh()->integrity_hash);
        $this->assertSame('MOTIVO ALTERADO QUE NO DEBE MOSTRARSE COMO EVIDENCIA', $row->fresh()->reason);
        $payload = ['incident_id' => $case['incident']['id'], 'incident_version' => $case['incident']['version'], ...$observed['input'], 'action' => 'acknowledge_metadata'];
        $key = 'source-corrupt-history-' . Str::uuid();
        OperationResult::create(['user_id' => $this->admin->id, 'action' => 'source.resolve', 'operation_key' => $key, 'content_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), 'request_payload' => $payload, 'state' => 'confirmed', 'result' => ['resolution' => ['id' => $row->id, 'integrity' => 'verified']]]);
        foreach (['status', 'cancel', 'replay'] as $path) {
            try {
                if ($path === 'replay') { app(SourceIncidentService::class)->resolve($case['incident']['id'], $case['incident']['version'], [...$observed['input'], 'action' => 'acknowledge_metadata'], $this->admin->id, $key); }
                else { app(OperationService::class)->$path($this->admin->id, 'source.resolve', $key, 'La recuperación debe comprobar la resolución conservada.'); }
                $this->fail('La confirmación no puede reutilizar una resolución alterada.');
            } catch (ApiProblem $problem) { $this->assertSame('SOURCE_RESOLUTION_INTEGRITY', $problem->errorCode); }
        }
        $this->expectException(ApiProblem::class); $this->expectExceptionMessage('no coincide con su evidencia');
        app(SourceIncidentService::class)->show($case['incident']['id']);
    }

    public function test_reapplying_a_received_revision_cannot_erase_its_reviewed_fields_or_fiscal_record(): void
    {
        $fixture = $this->nativeSourceFixture(); $observed = $this->observeNative($fixture, ['total' => '2320', 'total_value' => '2000', 'total_igv' => '320', 'total_taxes' => '320']);
        $document = $fixture['document']->fresh(); $components = $fixture['config']['input']['tax_components']; $components[0]['base'] = '2000'; $components[0]['amount'] = '320';
        app(DocumentService::class)->validate($document->id, $document->version, ['source_confirmed' => true, 'received_on' => now('America/Caracas')->format('Y-m-d'), 'exchange_source' => 'Tasa revisada del libro VES', 'rate_evidence_reference' => 'Evidencia ficticia conservada', 'tax_components' => $components], $this->admin->id);
        $document->refresh(); $service = app(SourceIncidentService::class); $case = $service->show($observed['case']['incident']['id']);
        $before = (array) DB::table('accounting_source_documents')->where('id', $document->id)->first();
        $fiscal = DB::table('accounting_fiscal_records')->where('source_document_id', $document->id)->get()->map(fn($r) => (array) $r)->all();
        $this->assertFalse($case['actions']['apply_after_reversal']); $this->assertTrue($case['actions']['review_received']);
        $version = SourceVersion::where('source_document_id', $document->id)->findOrFail($case['observed']['id']);
        foreach (['resolve', 'direct'] as $path) {
            try {
                if ($path === 'resolve') { $service->resolve($case['incident']['id'], $case['incident']['version'], [...$observed['input'], 'document_version' => $document->version, 'action' => 'apply_after_reversal'], $this->admin->id, 'source-reapply-' . Str::uuid()); }
                else { app(SabSourceReader::class)->applyObserved($document, $version, $this->admin->id); }
                $this->fail('La revisión aplicada no reemplaza la clasificación ya revisada.');
            } catch (ApiProblem $problem) { $this->assertSame('SOURCE_REVISION_ALREADY_APPLIED', $problem->errorCode); }
        }
        $this->assertSame($before, (array) DB::table('accounting_source_documents')->where('id', $document->id)->first());
        $this->assertSame($fiscal, DB::table('accounting_fiscal_records')->where('source_document_id', $document->id)->get()->map(fn($r) => (array) $r)->all());
        $this->assertSame(0, SourceResolution::count()); $this->assertSame('open', Incident::findOrFail($case['incident']['id'])->status);
    }

    public function test_unposted_received_change_requires_validation_instead_of_metadata_acknowledgment(): void
    {
        $fixture = $this->nativeSourceFixture(); $observed = $this->observeNative($fixture, ['total' => '2320', 'total_value' => '2000', 'total_igv' => '320', 'total_taxes' => '320']); $case = $observed['case'];
        $this->assertFalse(in_array(true, $case['actions'], true));
        try { app(SourceIncidentService::class)->resolve($case['incident']['id'], $case['incident']['version'], [...$observed['input'], 'action' => 'acknowledge_metadata'], $this->admin->id, 'source-unvalidated-' . Str::uuid()); $this->fail('La validación del documento recibido no se omite al reconocer un cambio.'); }
        catch (ApiProblem $problem) { $this->assertSame('SOURCE_FINANCIAL_CHANGE', $problem->errorCode); }
        $document = $fixture['document']->fresh(); $components = $fixture['config']['input']['tax_components']; $components[0]['base'] = '2000'; $components[0]['amount'] = '320';
        app(DocumentService::class)->validate($document->id, $document->version, ['source_confirmed' => true, 'tax_components' => $components], $this->admin->id);
        $this->assertTrue(app(SourceIncidentService::class)->show($case['incident']['id'])['actions']['review_received']);
    }

    public static function unsupportedNativeChanges(): array
    {
        return [[['currency_type_id' => 'XXX']], [['document_type_id' => '99']], [['customer' => json_encode(['name' => 'Tercero incompleto', 'number' => ''])]]];
    }

    /** @dataProvider unsupportedNativeChanges */
    public function test_unsupported_native_changes_are_observed_once_without_replacing_registered_values(array $change): void
    {
            $fixture = $this->postedNativeCase(); $document = $fixture['document'];
            $before = (array) DB::table('accounting_source_documents')->where('id', $document->id)->first();
            $observed = $this->observeNative($fixture, $change); $case = $observed['case'];
            $this->assertSame($before, (array) DB::table('accounting_source_documents')->where('id', $document->id)->first());
            $this->assertNotEmpty($case['projection_issues']);
            $this->assertFalse(in_array(true, $case['actions'], true));
            $again = app(SabSourceReader::class)->receive('sales', $fixture['id'], $this->admin->id);
            $this->assertTrue($again['unchanged']);
            $this->assertSame($case['incident']['id'], $again['incident_id']);
            $this->assertSame(2, SourceVersion::where('source_document_id', $document->id)->count());
            $this->assertSame(1, Incident::where('resource_id', $document->id)->where('status', 'open')->count());
        $this->assertSame(1, app(SabSourceReader::class)->status()['pending']);
    }

    public function test_disappeared_native_source_is_an_idempotent_observation_without_inferring_annulment(): void
    {
        $fixture = $this->postedNativeCase(); $document = $fixture['document'];
        $before = (array) DB::table('accounting_source_documents')->where('id', $document->id)->first();
        $entryBefore = (array) DB::table('accounting_journal_entries')->where('id', $fixture['entry']->id)->first();
        DB::table('documents')->where('id', $fixture['id'])->delete();
        $received = app(SabSourceReader::class)->receive('sales', $fixture['id'], $this->admin->id);
        $again = app(SabSourceReader::class)->receive('sales', $fixture['id'], $this->admin->id);
        $case = app(SourceIncidentService::class)->show($received['incident_id']);
        $this->assertTrue($again['unchanged']); $this->assertSame($received['incident_id'], $again['incident_id']);
        $this->assertFalse(in_array(true, $case['actions'], true));
        $this->assertSame('missing', json_decode($case['observed_snapshot_json'], true)['availability']);
        $this->assertSame('verified', $case['observed']['integrity']['state']);
        $this->assertSame($before, (array) DB::table('accounting_source_documents')->where('id', $document->id)->first());
        $this->assertSame($entryBefore, (array) DB::table('accounting_journal_entries')->where('id', $fixture['entry']->id)->first());
    }

    public function test_source_resolution_receipts_recheck_audit_permission_before_returning_history(): void
    {
        $fixture = $this->postedNativeCase(); $observed = $this->observeNative($fixture, []); $case = $observed['case']; $key = 'source-private-receipt-' . Str::uuid();
        $input = [...$observed['input'], 'action' => 'acknowledge_metadata'];
        app(SourceIncidentService::class)->resolve($case['incident']['id'], $case['incident']['version'], $input, $this->admin->id, $key);
        $operations = app(\Modules\Accounting\Services\OperationService::class);
        $this->assertSame('confirmed', $operations->status($this->admin->id, 'source.resolve', $key)['status']);
        DB::table('accounting_memberships')->where('company_id', $this->a->id)->where('user_id', $this->admin->id)->update(['roles' => json_encode(['viewer'])]);
        foreach (['status', 'cancel'] as $method) {
            try { $operations->$method($this->admin->id, 'source.resolve', $key, 'Cancelar un envío ya revisado requiere autorización vigente.'); $this->fail('La recuperación respeta el permiso actual de auditoría.'); }
            catch (ApiProblem $problem) { $this->assertSame('FORBIDDEN_ACTION', $problem->errorCode); }
        }
    }

    private function postedNativeCase(): array
    {
        $fixture = $this->nativeSourceFixture(); $documents = app(DocumentService::class); $document = $fixture['document'];
        $document = $documents->validate($document->id, $document->version, ['source_confirmed' => true, 'tax_components' => $fixture['config']['input']['tax_components']], $this->admin->id);
        $entry = $documents->propose($document->id, $document->version, now('America/Caracas')->format('Y-m-d'), $this->invoiceAccounts(), $this->admin->id);
        $entry = $this->postPrepared($entry, 'source-case-original-' . Str::uuid());
        return [...$fixture, 'document' => $document->fresh(), 'entry' => $entry];
    }

    private function observeNative(array $fixture, array $change): array
    {
        DB::table('documents')->where('id', $fixture['id'])->update([...$change, 'updated_at' => now()->addMinute()]);
        $received = app(SabSourceReader::class)->receive('sales', $fixture['id'], $this->admin->id);
        $case = app(SourceIncidentService::class)->show($received['incident_id']);
        return ['case' => $case, 'input' => ['source_version_id' => $case['observed']['id'], 'document_version' => $case['document']['version'], 'reason' => 'Revisión explícita del cambio de origen ficticio con su evidencia conservada.']];
    }

    public function test_source_incident_rejects_applying_monetary_change_with_active_posted_effects(): void
    {
        $fixture = $this->postedNativeCase(); $observed = $this->observeNative($fixture, ['total' => '2320', 'total_value' => '2000', 'total_igv' => '320', 'total_taxes' => '320']);
        $case = $observed['case']; $this->assertFalse($case['business_basis_unchanged']); $this->assertFalse($case['actions']['apply_after_reversal']);
        try { app(SourceIncidentService::class)->resolve($case['incident']['id'], $case['incident']['version'], [...$observed['input'], 'action' => 'apply_after_reversal'], $this->admin->id, 'source-block-' . Str::uuid()); $this->fail('La corrección no sustituye efectos activos.'); }
        catch (ApiProblem $e) { $this->assertSame('SOURCE_EFFECTS_ACTIVE', $e->errorCode); }
        $this->assertSame(0, SourceResolution::count()); $this->assertSame('open', Incident::findOrFail($case['incident']['id'])->status);
        $this->assertSame('1160.000000000000', $fixture['document']->fresh()->amounts['total']);
    }

    public function test_metadata_only_source_acknowledgment_keeps_registered_document_and_entry_unchanged_and_replays_receipt(): void
    {
        $fixture = $this->postedNativeCase();
        $before = (array) DB::table('accounting_source_documents')->where('id', $fixture['document']->id)->first();
        $entryBefore = (array) DB::table('accounting_journal_entries')->where('id', $fixture['entry']->id)->first();
        $observed = $this->observeNative($fixture, []); $case = $observed['case'];
        $this->assertTrue($case['business_basis_unchanged']); $this->assertTrue($case['actions']['acknowledge_metadata']);
        $key = 'source-ack-' . Str::uuid(); $input = [...$observed['input'], 'action' => 'acknowledge_metadata'];
        $service = app(SourceIncidentService::class); $resolved = $service->resolve($case['incident']['id'], $case['incident']['version'], $input, $this->admin->id, $key);
        $again = $service->resolve($case['incident']['id'], $case['incident']['version'], $input, $this->admin->id, $key);
        $this->assertSame($resolved['resolution']['id'], $again['resolution']['id']); $this->assertSame(1, SourceResolution::count());
        $this->assertSame('verified', $resolved['resolution']['integrity']);
        $operations = app(OperationService::class);
        foreach (['status', 'cancel'] as $path) {
            $receipt = $operations->$path($this->admin->id, 'source.resolve', $key, 'Un recibo confirmado conserva su decisión original.');
            $this->assertSame('confirmed', $receipt['status']); $this->assertSame($resolved['resolution']['id'], $receipt['result']['resolution']['id']);
        }
        $this->assertSame('verified', app(\Modules\Accounting\Services\SourceHistoryService::class)->show($fixture['document']->id, $case['observed']['id'])['resolutions'][0]['integrity']);
        $this->assertSame($before, (array) DB::table('accounting_source_documents')->where('id', $fixture['document']->id)->first());
        $this->assertSame($entryBefore, (array) DB::table('accounting_journal_entries')->where('id', $fixture['entry']->id)->first());
        app(SabSourceReader::class)->assertCurrent($fixture['document']->fresh());
        $this->assertFalse(app(SabSourceReader::class)->receive('sales', $fixture['id'], $this->admin->id)['requires_reconciliation']);
        $this->assertSame('resolved', $service->show($case['incident']['id'])['incident']['status']);
        $this->assertSame('verified', app(AuditIntegrityService::class)->verify()['state']);
    }

    public function test_monetary_source_correction_requires_posted_reversal_then_creates_a_fresh_reviewable_projection(): void
    {
        $fixture = $this->postedNativeCase(); $observed = $this->observeNative($fixture, ['total' => '2320', 'total_value' => '2000', 'total_igv' => '320', 'total_taxes' => '320']);
        $case = $observed['case']; $entries = app(EntryService::class); $date = now('America/Caracas')->format('Y-m-d');
        $reverse = $entries->prepareReversal($fixture['entry']->id, $date, 'Corregir el cambio monetario ficticio con su reverso revisado.', $this->admin->id);
        $this->assertFalse(app(SourceIncidentService::class)->show($case['incident']['id'])['actions']['apply_after_reversal']);
        $reverse = $this->postPrepared($reverse, 'source-case-reversal-' . Str::uuid());
        $this->assertTrue(app(SourceIncidentService::class)->show($case['incident']['id'])['actions']['apply_after_reversal']);
        $entryBefore = (array) DB::table('accounting_journal_entries')->where('id', $fixture['entry']->id)->first();
        $reverseBefore = (array) DB::table('accounting_journal_entries')->where('id', $reverse->id)->first();
        $result = app(SourceIncidentService::class)->resolve($case['incident']['id'], $case['incident']['version'], [...$observed['input'], 'action' => 'apply_after_reversal'], $this->admin->id, 'source-apply-' . Str::uuid());
        $document = $fixture['document']->fresh(); $this->assertSame(2, $document->source_revision); $this->assertSame('received', $document->status); $this->assertNull($document->validated_by);
        $this->assertSame('2320.000000000000', $document->amounts['total']);
        $this->assertSame($entryBefore, (array) DB::table('accounting_journal_entries')->where('id', $fixture['entry']->id)->first());
        $this->assertSame($reverseBefore, (array) DB::table('accounting_journal_entries')->where('id', $reverse->id)->first());
        $evidence = json_decode($result['resolution']['evidence_json'], true);
        $this->assertSame('1160.000000000000', $evidence['before_document']['amounts']['total']);
        $this->assertSame('2320.000000000000', $evidence['after_document']['amounts']['total']);
        $this->assertCount(1, $evidence['prior_fiscal_records']);
        $this->assertSame(2, SourceVersion::where('source_document_id', $document->id)->count());
        $components = $fixture['config']['input']['tax_components']; $components[0]['base'] = '2000'; $components[0]['amount'] = '320';
        $documents = app(DocumentService::class); $document = $documents->validate($document->id, $document->version, ['source_confirmed' => true, 'tax_components' => $components], $this->admin->id);
        $replacement = $documents->propose($document->id, $document->version, $date, $this->invoiceAccounts(), $this->admin->id);
        $this->assertNotSame($fixture['entry']->id, $replacement->id);
        $replacement = $this->postPrepared($replacement, 'source-case-replacement-' . Str::uuid());
        $this->assertSame(2, $replacement->source_revision); $this->assertSame('2320.00000000', $replacement->total_debit);
    }

    public function test_voided_native_source_after_reversal_is_excluded_without_posting_another_invoice(): void
    {
        $fixture = $this->postedNativeCase(); $observed = $this->observeNative($fixture, ['state_type_id' => '09']); $case = $observed['case'];
        $reverse = app(EntryService::class)->prepareReversal($fixture['entry']->id, now('America/Caracas')->format('Y-m-d'), 'Reversar la anulación ficticia recibida de SAB.', $this->admin->id);
        $this->postPrepared($reverse, 'source-void-reversal-' . Str::uuid());
        app(SourceIncidentService::class)->resolve($case['incident']['id'], $case['incident']['version'], [...$observed['input'], 'action' => 'apply_after_reversal'], $this->admin->id, 'source-void-apply-' . Str::uuid());
        $doc = $fixture['document']->fresh(); $this->assertSame('excluded', $doc->status); $this->assertSame('09', $doc->metadata['source_state']);
        try { app(DocumentService::class)->validate($doc->id, $doc->version, ['source_confirmed' => true], $this->admin->id); $this->fail('Un origen anulado no se vuelve a validar como factura vigente.'); }
        catch (ApiProblem $e) { $this->assertSame('DOCUMENT_STATE', $e->errorCode); }
    }

    public function test_source_resolution_rejects_a_native_change_that_happened_after_the_reviewed_snapshot(): void
    {
        $fixture = $this->postedNativeCase(); $observed = $this->observeNative($fixture, []); $case = $observed['case'];
        DB::table('documents')->where('id', $fixture['id'])->update(['state_type_id' => '09', 'updated_at' => now()->addMinutes(2)]);
        try { app(SourceIncidentService::class)->resolve($case['incident']['id'], $case['incident']['version'], [...$observed['input'], 'action' => 'acknowledge_metadata'], $this->admin->id, 'source-stale-' . Str::uuid()); $this->fail('No se reconoce un origen distinto del revisado.'); }
        catch (ApiProblem $e) { $this->assertSame('SOURCE_REVIEW_STALE', $e->errorCode); }
        $this->assertSame(0, SourceResolution::count()); $this->assertSame('open', Incident::findOrFail($case['incident']['id'])->status);
    }

    public function test_source_resolution_rechecks_review_permission_and_company_ownership(): void
    {
        $fixture = $this->postedNativeCase(); $observed = $this->observeNative($fixture, []); $case = $observed['case'];
        DB::table('accounting_memberships')->where('company_id', $this->a->id)->where('user_id', $this->admin->id)->update(['roles' => json_encode(['admin'])]);
        try { app(SourceIncidentService::class)->resolve($case['incident']['id'], $case['incident']['version'], [...$observed['input'], 'action' => 'acknowledge_metadata'], $this->admin->id, 'source-no-review-' . Str::uuid()); $this->fail('Administrar el vínculo no autoriza revisar su efecto contable.'); }
        catch (ApiProblem $e) { $this->assertSame('FORBIDDEN_ACTION', $e->errorCode); }
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        app(CompanyContext::class)->run($this->b, fn() => app(SourceIncidentService::class)->show($case['incident']['id']));
    }

    public function test_source_resolution_record_and_its_before_after_evidence_are_immutable(): void
    {
        $fixture = $this->postedNativeCase(); $observed = $this->observeNative($fixture, []); $case = $observed['case'];
        $result = app(SourceIncidentService::class)->resolve($case['incident']['id'], $case['incident']['version'], [...$observed['input'], 'action' => 'acknowledge_metadata'], $this->admin->id, 'source-immutable-' . Str::uuid());
        try { DB::transaction(fn() => DB::table('accounting_source_resolutions')->where('id', $result['resolution']['id'])->update(['reason' => 'Otra explicación posterior'])); $this->fail('La resolución no se sobrescribe.'); }
        catch (\Illuminate\Database\QueryException $e) { $this->assertStringContainsString('inmutable', strtolower($e->getMessage())); }
        $migration = require dirname(__DIR__) . '/Database/Migrations/2026_11_12_001400_preserve_source_resolutions.php';
        $this->expectException(\RuntimeException::class); $this->expectExceptionMessage('eliminar resoluciones'); $migration->down();
    }
}
