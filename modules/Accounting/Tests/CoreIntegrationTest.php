<?php

namespace Modules\Accounting\Tests;

use PHPUnit\Framework\TestCase;
use Illuminate\Foundation\Application;
use Illuminate\Config\Repository;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\DateFactory;
use Illuminate\Support\Str;
use App\Tenancy\Database\Connection as TenancyConnection;
use Modules\Accounting\Domain\{CompanyContext, ApiProblem, Exact};
use Modules\Accounting\Models\{Company, Account, ImportJob, JournalEntry, JournalLine, Period, ReportArtifact, ReportJob, SourceDocument, SourceVersion, ThirdParty, OpenItem, FiscalRecord};
use Modules\Accounting\Services\{CompanyService, EntryService, ImportService, RecoveryReadiness, ReportExportService, ReportService, DocumentService, TaxConfigurationService};
use Modules\Accounting\Support\{PrivateStorage, TenantDB as DB};
use App\Models\Tenant\User;
final class CoreIntegrationTest extends TestCase
{
    use ImportIntegrationAssertions;
    use RetentionIntegrationAssertions;
    use ReportIntegrationAssertions;
    use AuditIntegrationAssertions;
    use AttachmentIntegrationAssertions;
    use SourceHistoryIntegrationAssertions;
    use SourceIncidentIntegrationAssertions;
    private static Application $application;
    private static ?\Tests\Support\AccountingPostgresFixture $postgres = null;
    private User $admin;
    private Company $a;
    private Company $b;
    public function runBare(): void
    {
        // Each case owns its consistent root; setUp/tearDown keep their rollback
        // savepoint. Production reports still reject unrelated transactions.
        DB::transaction(function () {
            parent::runBare();
        });
    }
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (getenv('SAB_POSTGRES_TESTS') !== '1') {
            self::markTestSkipped('Utilice el ejecutor PostgreSQL temporal aislado.');
        }
        self::$postgres = new \Tests\Support\AccountingPostgresFixture();
        self::$application = self::$postgres->start();
        DB::table('users')->insert(['name' => 'Contador de prueba aislada', 'email' => 'contabilidad-test@example.invalid',
            'password' => password_hash('Fictitious-Accounting-Test-Only', PASSWORD_BCRYPT), 'type' => 'admin',
            'active' => true, 'locked' => false, 'api_token' => str_repeat('t', 60), 'created_at' => now(), 'updated_at' => now()]);
    }
    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        $this->admin = User::without('establishment')->where('email', 'contabilidad-test@example.invalid')->firstOrFail();
        $organization = (string) Str::uuid();
        DB::table('accounting_organizations')->insert(['id' => $organization, 'name' => 'Pruebas aisladas', 'created_at' => now(), 'updated_at' => now()]);
        $service = app(CompanyService::class);
        $this->a = $service->create(['name' => 'Empresa A de prueba', 'tax_id' => 'J-00000000-0', 'approval_mode' => 'self_control'], $organization, $this->admin->id);
        $this->b = $service->create(['name' => 'Empresa B de prueba', 'tax_id' => 'J-00000000-1', 'approval_mode' => 'self_control'], $organization, $this->admin->id);
        foreach ([$this->a, $this->b] as $co) {
            app(CompanyContext::class)->run($co, fn() => $service->defaultChart());
        }
        app(CompanyContext::class)->set($this->a);
    }
    /** Shared fictitious fixtures for suites that must exercise real root commits. */
    public function standaloneFixture(): array
    {
        $db = \Illuminate\Support\Facades\DB::connection('tenant');
        \Tests\Support\PostgresTestEnvironment::assertServer($db);
        if (!preg_match('/^sab_fiscal_test_[a-f0-9]{12}$/D', $db->getDatabaseName()) || DB::transactionLevel() !== 0) {
            throw new \RuntimeException('Solo se preparan fixtures confirmadas en la base temporal exclusiva.');
        }
        $this->setUp();
        DB::commit();
        return ['admin' => $this->admin, 'a' => $this->a, 'b' => $this->b];
    }
    public static function tearDownAfterClass(): void
    {
        try { self::$postgres?->close(); }
        finally { self::$postgres = null; parent::tearDownAfterClass(); }
    }
    protected function tearDown(): void
    {
        DB::rollBack();
        app(CompanyContext::class)->clear();
        parent::tearDown();
    }

    public function test_archive_files_reopen_from_a_restored_root_with_their_original_hashes(): void
    {
        $storage = app(PrivateStorage::class);
        $exports = app(ReportExportService::class);
        $imports = app(ImportService::class);
        $config = app('config');
        $originalRoot = $config->get('accounting.private_storage');
        $restoredBase = sys_get_temp_dir() . '/accounting-restored-' . Str::uuid();
        $files = new Filesystem();
        try {
            $this->reportPost(now()->format('Y-m-d'), '19.73');
            $report = ReportJob::findOrFail($this->captureReport('journal')['id']);
            $download = $exports->download($report->id, 'csv', $this->admin->id);
            $artifact = ReportArtifact::where('report_job_id', $report->id)->firstOrFail();
            $reportBefore = iterator_to_array($exports->read($report));
            $reportFolder = 'reports/' . $report->id;
            $this->assertSame($reportFolder . '/data.jsonl', $report->path);
            $this->assertSame($reportFolder . '/csv.bin', $artifact->path);
            $originalReportFolder = $storage->resolve($reportFolder);

            $preview = $this->importFile('entries', [$this->importLine('RF25-A', '1.1.02', '4.25', '0'), $this->importLine('RF25-A', '3.1', '0', '4.25')]);
            $import = ImportJob::findOrFail($preview['id']);
            $this->assertSame('imports/' . $import->id . '.json', $import->path);
            $originalImport = $storage->resolve($import->path);
            $rowsBefore = $imports->rows($import);

            $config->set('accounting.private_storage', $restoredBase);
            $this->assertTrue($files->copyDirectory($originalReportFolder, $storage->directory($reportFolder)));
            $storage->directory('imports');
            $this->assertTrue(copy($originalImport, $storage->resolve($import->path)));
            $this->assertSame($reportBefore, iterator_to_array($exports->read($report->fresh())));
            $downloadAfter = $exports->download($report->id, 'csv', $this->admin->id);
            $this->assertNotSame($download['path'], $downloadAfter['path']);
            $this->assertSame($artifact->sha256, hash_file('sha256', $downloadAfter['path']));
            $this->assertSame($artifact->getRawOriginal(), $artifact->fresh()->getRawOriginal());
            $this->assertSame($report->getRawOriginal(), $report->fresh()->getRawOriginal());
            $this->assertSame($rowsBefore, $imports->rows($import->fresh()));
            $this->assertSame($import->data_hash, hash_file('sha256', $storage->resolve($import->path)));
            $this->assertSame('complete', $this->importApply($preview)['status']);
            $this->assertSame($import->path, $import->fresh()->path);
        } finally {
            $config->set('accounting.private_storage', $originalRoot);
            $files->deleteDirectory($restoredBase);
        }
    }

    public function test_recovery_readiness_checks_inactive_books_and_rejects_a_stale_control_or_missing_file(): void
    {
        $oldRoot = config('accounting.private_storage');
        $root = sys_get_temp_dir() . '/accounting-recovery-' . Str::uuid();
        config(['accounting.private_storage' => $root]);
        $context = app(CompanyContext::class);
        $storage = app(PrivateStorage::class);
        $readiness = app(RecoveryReadiness::class);
        $verify = fn(?string $expected = null) => $readiness->verify('book.accounting.localhost', 'inactive', null, null, $expected);
        try {
            $this->reportPost(now()->format('Y-m-d'), '21.73');
            $report = ReportJob::findOrFail($this->captureReport('journal')['id']);
            $path = $storage->resolve($report->path);
            $baseline = $verify();
            $this->assertSame('checks_passed', $baseline['state']);
            $this->assertSame('ready', $verify($baseline['controls_sha256'])['state']);

            $context->run($this->b, function () {
                $this->reportPost(now()->format('Y-m-d'), '4.25');
                $this->b->update(['active' => false]);
            });
            $advanced = $verify();
            $stale = $verify($baseline['controls_sha256']);
            $this->assertSame('blocked', $stale['state']);
            $this->assertFalse($stale['external_controls_matched']);
            $book = collect($advanced['companies'])->firstWhere('company_id', $this->b->id);
            $this->assertFalse($book['active']);
            $this->assertSame('4.25000000', $book['journal']['debit']);

            $this->assertTrue(rename($path, $path . '.retained'));
            $missing = $verify($advanced['controls_sha256']);
            $this->assertSame('blocked', $missing['state']);
            $this->assertTrue($missing['external_controls_matched']);
            $book = collect($missing['companies'])->firstWhere('company_id', $this->a->id);
            $this->assertSame([['kind' => 'report', 'id' => $report->id, 'code' => 'REPORT_SNAPSHOT_MISSING']], $book['files']['failures']);
            $this->assertTrue(rename($path . '.retained', $path));
            $this->assertSame('ready', $verify($advanced['controls_sha256'])['state']);
        } finally {
            config(['accounting.private_storage' => $oldRoot]);
            (new Filesystem())->deleteDirectory($root);
        }
    }

    public function test_archive_files_require_the_original_company_and_reject_symlinked_legacy_directories(): void
    {
        $storage = app(PrivateStorage::class);
        $exports = app(ReportExportService::class);
        $config = app('config');
        $originalRoot = $config->get('accounting.private_storage');
        $legacyBase = sys_get_temp_dir() . '/accounting-legacy-' . Str::uuid();
        $legacyCompany = $legacyBase . '/reports/' . $this->a->organization_id . '/' . $this->a->id;
        $external = $legacyBase . '/outside';
        $files = new Filesystem();
        try {
            $this->reportPost(now()->format('Y-m-d'), '51.23');
            $saved = $this->captureReport('journal');
            $report = ReportJob::findOrFail($saved['id']);
            $source = $storage->resolve($report->path);
            $before = iterator_to_array($exports->read($report));

            $config->set('accounting.private_storage', $legacyBase);
            $files->ensureDirectoryExists($legacyCompany . '/' . $report->id, 0700);
            $legacyPath = $legacyCompany . '/' . $report->id . '/data.jsonl';
            $this->assertTrue(copy($source, $legacyPath));
            // Emulate an already conserved historical row without weakening the
            // UPDATE protection on the real ready record used by this test.
            $historical = clone $report;
            $historical->path = $legacyPath;
            $this->assertSame($before, iterator_to_array($exports->read($historical)));
            app(CompanyContext::class)->run($this->b, fn() => $this->assertNull($storage->archiveFile($historical, $report->path)));

            $this->assertTrue(rename($legacyCompany, $external));
            $this->assertTrue(symlink($external, $legacyCompany));
            try {
                iterator_to_array($exports->read($historical));
                $this->fail('Una ruta antigua no puede atravesar un enlace, incluso con los mismos bytes.');
            } catch (ApiProblem $error) {
                $this->assertSame('REPORT_SNAPSHOT_MISSING', $error->errorCode);
            }
            $this->assertSame($report->path, $report->fresh()->path);
        } finally {
            $config->set('accounting.private_storage', $originalRoot);
            if (is_link($legacyCompany)) { unlink($legacyCompany); }
            $files->deleteDirectory($legacyBase);
        }
    }

    public function test_company_exit_archive_preserves_only_owned_rows_and_verified_evidence(): void
    {
        $this->supportConfiguration();
        $config = app('config');
        $oldRoot = $config->get('accounting.private_storage');
        $exportRoot = sys_get_temp_dir() . '/accounting-company-exit-' . Str::uuid();
        $config->set('accounting.private_storage', $exportRoot);
        $context = app(CompanyContext::class);
        $result = null;
        try {
            $date = now()->format('Y-m-d');
            $foreign = $context->run($this->b, fn() => $this->reportPost($date, '520.91'));
            $foreignBytes = "Soporte exclusivo de la empresa B.\n";
            $foreignAttachment = $context->run($this->b, fn() =>
                $this->attachSupport($this->draft(), $this->supportUpload($foreignBytes))['attachment']);
            $entry = $this->reportPost($date, '34.17');
            $draft = $this->draft();
            $support = $this->supportUpload("Prueba de soporte verificado de la empresa A.\n");
            $accepted = $this->attachSupport($draft, $support)['attachment'];
            $report = app(ReportService::class)->build('journal', ['from' => $date, 'to' => $date]);
            $export = app(ReportExportService::class)->capture('journal', $report['filters'], $report['review_token'], $this->admin->id);
            app(ReportExportService::class)->download($export['id'], 'csv', $this->admin->id);
            app(\Modules\Accounting\Services\AuditService::class)->record($this->admin->id, 'fixture.export', 'company', $this->a->id,
                ['value' => 'auditado', 'api_token' => 'secreto-ficticio-no-entregable']);

            $calls = [];
            $service = app(\Modules\Accounting\Services\CompanyExitExport::class);
            $result = $service->create(function ($id, $hash, $bytes) use (&$calls) { $calls[] = [$id, $hash, $bytes]; });
            $this->assertSame([[$result['id'], $result['sha256'], $result['bytes']]], $calls);
            $this->assertSame($result['sha256'], hash_file('sha256', $result['path']));
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($result['path']));
            try {
                $manifest = json_decode($zip->getFromName('manifest.json'), true, 64, JSON_THROW_ON_ERROR);
                $this->assertSame($this->a->id, $manifest['company']['id']);
                $this->assertSame(2, $manifest['counts']['journal_entries']);
                $this->assertSame('34.17000000', $manifest['journal']['debit']);
                $this->assertSame($manifest['journal']['debit'], $manifest['journal']['credit']);
                $this->assertSame('verified', $manifest['audit']['state']);
                $this->assertCount($zip->numFiles - 1, $manifest['files']);
                foreach ($manifest['files'] as $file => $evidence) {
                    $payload = $zip->getFromName($file);
                    $this->assertSame(hash('sha256', $payload), $evidence['sha256']);
                    $this->assertSame(strlen($payload), $evidence['bytes']);
                    $this->assertStringNotContainsString($foreign->id, $payload);
                    $this->assertStringNotContainsString($foreignAttachment['id'], $payload);
                    $this->assertStringNotContainsString($foreignBytes, $payload);
                    $this->assertStringNotContainsString('secreto-ficticio-no-entregable', $payload);
                }
                $this->assertStringContainsString($entry->id, $zip->getFromName('data/journal_entries.jsonl'));
                $ownedPath = 'files/attachments/' . $accepted['id'] . '/original.bin';
                $this->assertArrayHasKey($ownedPath, $manifest['files']);
                $this->assertFalse($zip->locateName('files/attachments/' . $foreignAttachment['id'] . '/original.bin'));
                $restoration = $exportRoot . '/restored-support.bin';
                $this->assertSame($manifest['files'][$ownedPath]['bytes'], file_put_contents($restoration, $zip->getFromName($ownedPath)));
                $this->assertSame($accepted['sha256'], hash_file('sha256', $restoration));
                $this->assertArrayHasKey('files/reports/' . $export['id'] . '/csv.bin', $manifest['files']);
                $this->assertFalse($zip->locateName('data/integration_connections.jsonl'));
                $this->assertFalse($zip->locateName('data/user_security.jsonl'));
            } finally {
                $zip->close();
            }
            $path = app(PrivateStorage::class)->resolve('attachments/' . $accepted['id'] . '/original.bin');
            $this->assertTrue(unlink($path));
            try {
                $service->create(fn() => $this->fail('No debe entregarse un paquete parcial.'));
                $this->fail('Sin el soporte no se debe finalizar la exportación.');
            } catch (ApiProblem $problem) {
                $this->assertSame('ATTACHMENT_INTEGRITY', $problem->errorCode);
            }
            $this->assertSame([$result['path']], glob(app(PrivateStorage::class)->resolve('exit-exports') . '/*'));
        } finally {
            $config->set('accounting.private_storage', $oldRoot);
            (new Filesystem())->deleteDirectory($exportRoot);
        }
    }

    private function draft(): JournalEntry
    {
        $accounts = Account::get()->keyBy('code');
        return app(EntryService::class)->create(['accounting_date' => now('America/Caracas')->format('Y-m-d'), 'concept' => 'Movimiento de prueba aislada', 'lines' => [['account_id' => $accounts['1.1.02']->id, 'debit' => '100.00', 'credit' => '0.00'], ['account_id' => $accounts['3.1']->id, 'debit' => '0.00', 'credit' => '100.00']]], $this->admin->id);
    }
    private function approved(): JournalEntry
    {
        $s = app(EntryService::class);
        $e = $this->draft();
        $e = $s->transition($e->id, $e->version, $this->admin->id, 'submit');
        return $s->transition($e->id, $e->version, $this->admin->id, 'approve', 'Autocontrol explícito del caso de prueba.');
    }
    public function test_sab_web_entry_selects_only_an_authorized_linked_book(): void
    {
        $sourceId = DB::table('companies')->insertGetId(['name' => 'SAB ficticia', 'number' => $this->b->tax_id]);
        $this->b->update(['settings' => ['source_company_id' => $sourceId]]);
        $request = \Illuminate\Http\Request::create('/api/accounting/v1/companies');
        $request->setUserResolver(fn () => $this->admin);
        $request->attributes->set('accounting_web_session', true);

        $response = app(\Modules\Accounting\Http\Middleware\SessionVerification::class)->handle(
            $request,
            fn ($request) => app(\Modules\Accounting\Http\Controllers\CompanyController::class)->index($request)
        );
        self::assertCount(2, $response['data']);
        self::assertSame($this->b->id, $response['sab_company_id']);

        DB::table('accounting_memberships')->where('company_id', $this->b->id)
            ->where('user_id', $this->admin->id)->update(['active' => false]);
        $response = app(\Modules\Accounting\Http\Controllers\CompanyController::class)->index($request);
        self::assertNull($response['sab_company_id']);
        self::assertSame([$this->a->id], $response['data']->pluck('id')->all());
    }

    public function test_sab_web_entry_preserves_verification_for_writes_and_bearer_reads(): void
    {
        app()->instance('env', 'testing');
        foreach ([['POST', true], ['GET', false]] as [$method, $webSession]) {
            $request = \Illuminate\Http\Request::create('/api/accounting/v1/companies', $method);
            $request->setUserResolver(fn () => $this->admin);
            $request->headers->set('X-Accounting-Session', 'sab');
            $request->attributes->set('accounting_web_session', $webSession);

            try {
                app(\Modules\Accounting\Http\Middleware\SessionVerification::class)->handle(
                    $request, fn () => self::fail('The request still needs a verified session.')
                );
            } catch (ApiProblem $problem) {
                self::assertSame('MFA_ENROLLMENT_REQUIRED', $problem->errorCode);
            }
        }
    }

    public function test_decimal_inputs_preserve_precision_and_reject_floats(): void
    {
        $this->assertSame('0.30', Exact::total(['0.10', '0.20']));
        $this->expectException(ApiProblem::class);
        Exact::of(0.1);
    }
    public function test_administration_does_not_implicitly_authorize_posting(): void
    {
        $permissions = app(\Modules\Accounting\Domain\Permissions::class);
        $this->assertContains('users', $permissions->forMembership((object) ['role' => 'admin', 'roles' => null]));
        $this->assertNotContains('post', $permissions->forMembership((object) ['role' => 'admin', 'roles' => null]));
        $this->assertNotContains('approve', $permissions->forRole('admin'));
        $this->assertContains('post', $permissions->forMembership((object) ['role' => 'admin', 'roles' => '["admin","accountant"]']));
    }
    public function test_live_permissions_are_scoped_to_the_active_company(): void
    {
        DB::table('accounting_memberships')->where('company_id', $this->a->id)->where('user_id', $this->admin->id)->update(['roles' => json_encode(['accountant'])]);
        app(\Modules\Accounting\Domain\Permissions::class)->require($this->admin, 'post');
        app(CompanyContext::class)->set($this->b);
        $this->expectException(ApiProblem::class);
        app(\Modules\Accounting\Domain\Permissions::class)->require($this->admin, 'post');
    }
    public function test_company_scope_prevents_reading_another_book(): void
    {
        $e = $this->draft();
        app(CompanyContext::class)->set($this->b);
        $this->assertNull(JournalEntry::find($e->id));
    }
    public function test_composite_foreign_key_prevents_cross_company_account(): void
    {
        $foreign = app(CompanyContext::class)->run($this->b, fn() => Account::where('posting', true)->firstOrFail());
        $e = $this->draft();
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('accounting_journal_lines')->where('journal_entry_id', $e->id)->update(['account_id' => $foreign->id]);
    }
    public function test_posting_retries_have_a_single_effect(): void
    {
        $e = $this->approved();
        $s = app(EntryService::class);
        $one = $s->post($e->id, $e->version, $this->admin->id, 'retry-module-test-001');
        $two = $s->post($e->id, $e->version, $this->admin->id, 'retry-module-test-001');
        $this->assertSame($one['reference'], $two['reference']);
        $this->assertSame(1, JournalEntry::whereNotNull('posted_at')->count());
    }
    public function test_database_rejects_changes_to_posted_lines(): void
    {
        $e = $this->approved();
        app(EntryService::class)->post($e->id, $e->version, $this->admin->id, 'posted-immutable-001');
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('accounting_journal_lines')->where('journal_entry_id', $e->id)->update(['debit' => '200.00']);
    }
    public function test_database_rejects_moving_a_draft_line_into_a_posted_entry(): void
    {
        $posted = $this->approved();
        app(EntryService::class)->post($posted->id, $posted->version, $this->admin->id, 'posted-move-target-001');
        $draft = $this->draft();
        $line = JournalLine::where('journal_entry_id', $draft->id)->firstOrFail();
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('accounting_journal_lines')->where('id', $line->id)->update(['journal_entry_id' => $posted->id, 'position' => 99]);
    }
    public function test_database_rejects_moving_a_posted_line_to_a_draft_entry(): void
    {
        $posted = $this->approved();
        app(EntryService::class)->post($posted->id, $posted->version, $this->admin->id, 'posted-move-origin-001');
        $draft = $this->draft();
        $line = JournalLine::where('journal_entry_id', $posted->id)->firstOrFail();
        try {
            DB::transaction(fn() => DB::table('accounting_journal_lines')->where('id', $line->id)
                ->update(['journal_entry_id' => $draft->id, 'position' => 99]));
            $this->fail('El padre original contabilizado también debe proteger la partida.');
        } catch (\Illuminate\Database\QueryException $error) {
            $this->assertSame('45000', $error->errorInfo[0]);
        }
        $this->assertSame($posted->id, DB::table('accounting_journal_lines')->where('id', $line->id)->value('journal_entry_id'));
    }

    public function test_accounting_actor_references_accept_the_same_bigint_range_as_users(): void
    {
        $actor = 4294967296;
        DB::table('users')->insert(['id' => $actor, 'name' => 'Actor bigint ficticio', 'email' => 'bigint-accounting@example.invalid',
            'password' => 'test-only', 'created_at' => now(), 'updated_at' => now()]);
        $entry = app(EntryService::class)->create(['accounting_date' => now('America/Caracas')->format('Y-m-d'),
            'concept' => 'Referencia bigint aislada', 'lines' => $this->draft()->lines->map(fn($line) => [
                'account_id' => $line->account_id, 'debit' => $line->debit, 'credit' => $line->credit,
            ])->all()], $actor);
        $this->assertSame($actor, $entry->created_by);
        $this->assertSame($actor, (int) DB::table('accounting_audit_events')->where('resource_id', $entry->id)->value('user_id'));
    }
    public function test_ledger_page_balance_includes_previous_pages(): void
    {
        $s = app(EntryService::class);
        for ($i = 0; $i < 3; $i++) {
            $e = $this->approved();
            $s->post($e->id, $e->version, $this->admin->id, 'ledger-pagination-' . $i);
        }
        $report = app(ReportService::class)->build('ledger', ['account_id' => Account::where('code', '1.1.02')->firstOrFail()->id, 'per_page' => 1, 'page' => 3]);
        $this->assertCount(1, $report['rows']);
        $this->assertSame('300.00', $report['rows'][0]['balance']);
        $this->assertSame(3, $report['total']);
    }
    public function test_closed_period_cannot_receive_an_entry(): void
    {
        $e = $this->approved();
        $p = Period::findOrFail($e->period_id);
        $p->status = 'closed';
        $p->save();
        try {
            app(EntryService::class)->post($e->id, $e->version, $this->admin->id, 'closed-period-test-001');
            $this->fail('Debe rechazar el período cerrado.');
        } catch (ApiProblem $p) {
            $this->assertSame('PERIOD_CLOSED', $p->errorCode);
        }
    }
    public function test_offline_sync_receives_a_draft_as_observed_if_the_period_closed_after_preparation(): void
    {
        DB::table('accounting_memberships')
            ->where('company_id', $this->a->id)
            ->where('user_id', $this->admin->id)
            ->update(['roles' => json_encode(['admin', 'accountant'])]);
        $date = now('America/Caracas')->format('Y-m-d');
        $device = (string) Str::uuid();
        $workspace = app(\Modules\Accounting\Services\WorkspaceService::class);
        $workspace->prepare($this->admin, [
            'device_id' => $device,
            'name' => 'Equipo ficticio para el cierre durante la desconexión',
            'period' => substr($date, 0, 7),
        ]);

        $entries = app(EntryService::class);
        $period = $entries->period($date);
        $this->assertSame('open', $period->status);
        $period->update(['status' => 'closed']);

        $accounts = Account::get()->keyBy('code');
        $identity = (string) Str::uuid();
        $validatedRequest = new class extends \Illuminate\Http\Request {
            public function validate(array $rules): array
            {
                return app('validator')->make($this->all(), $rules)->validate();
            }
        };
        $request = $validatedRequest::create('/offline/sync', 'POST', [
            'device_id' => $device,
            'local_id' => $identity,
            'accounting_date' => $date,
            'concept' => 'Borrador ficticio preparado antes del cierre',
            'lines' => [
                ['account_id' => $accounts['1.1.02']->id, 'debit' => '100.00', 'credit' => '0.00'],
                ['account_id' => $accounts['3.1']->id, 'debit' => '0.00', 'credit' => '100.00'],
            ],
        ]);
        $request->headers->set('Idempotency-Key', $identity);
        $request->setUserResolver(fn () => $this->admin);

        $offline = app(\Modules\Accounting\Http\Controllers\OfflineController::class);
        $received = $offline->sync($request)['data'];
        $this->assertSame($identity, $received['local_id']);
        $this->assertSame('observed', $received['status']);
        $this->assertNull($received['reference']);
        $this->assertNull($received['posted_at']);
        $this->assertSame($received['id'], $offline->sync($request)['data']['id']);
        $this->assertSame(1, JournalEntry::where('local_id', $identity)->count());

        try {
            $entries->transition($received['id'], $received['version'], $this->admin->id, 'submit');
            $this->fail('El borrador observado requiere una fecha abierta o una reapertura autorizada.');
        } catch (ApiProblem $problem) {
            $this->assertSame('PERIOD_CLOSED', $problem->errorCode);
        }

        $next = \Carbon\CarbonImmutable::parse($date, 'America/Caracas')->startOfMonth()->addMonth();
        app(CompanyService::class)->createYear($next->year);
        $corrected = $entries->edit($received['id'], [
            ...$request->all(),
            'accounting_date' => $next->toDateString(),
        ], $received['version'], $this->admin->id);
        $this->assertSame('draft', $corrected->status);
        $review = $entries->transition($corrected->id, $corrected->version, $this->admin->id, 'submit');
        $this->assertSame('review', $review->status);
        $this->assertNull($review->posted_at);
    }
    public function test_manual_obligation_preserves_unknown_amount_and_audits_same_book_reconciliation(): void
    {
        $controller = app(\Modules\Accounting\Http\Controllers\ObligationController::class);
        $make = function (array $input, string $version) {
            $validatedRequest = new class extends \Illuminate\Http\Request {
                public function validate(array $rules): array
                {
                    return app('validator')->make($this->all(), $rules)->validate();
                }
            };
            $request = $validatedRequest::create('/obligations', 'POST', $input);
            $request->headers->set('Idempotency-Key', 'test-obligation-creation-001');
            $request->headers->set('If-Match', $version);
            $request->setUserResolver(fn () => $this->admin);
            return $request;
        };
        $input = ['name' => 'Obligación ficticia', 'kind' => 'Manual', 'source_reference' => 'Determinación externa ficticia'];
        $created = $controller->store($make($input, '1'))['data'];
        $this->assertNull($created['amount']);
        $this->assertSame('external_determination', $created['status']);
        $this->assertSame($created['id'], $controller->store($make($input, '1'))['data']['id']);
        $this->assertSame(1, \Modules\Accounting\Models\Obligation::count());

        $entry = $this->approved();
        app(EntryService::class)->post($entry->id, $entry->version, $this->admin->id, 'test-obligation-linked-entry');
        $input['account_id'] = Account::where('code', '1.1.02')->firstOrFail()->id;
        $input['journal_entry_id'] = $entry->id;
        $input['amount'] = '0';
        $determined = $controller->update($make($input, '1'), $this->a->id, $created['id'])['data'];
        $this->assertSame('determined', $determined->status);
        $this->assertSame('0.00000000', $determined->amount);
        try {
            $controller->reconcile($make(['reason' => 'Comparación del soporte ficticio.'], '1'), $this->a->id, $created['id']);
            $this->fail('Una versión desactualizada no concilia.');
        } catch (ApiProblem $problem) {
            $this->assertSame('VERSION_CONFLICT', $problem->errorCode);
        }
        $reconciled = $controller->reconcile($make(['reason' => 'Comparación del soporte ficticio.'], '2'),
            $this->a->id, $created['id'])['data'];
        $this->assertSame('reconciled', $reconciled->status);
        $this->assertSame($this->admin->id, $reconciled->reconciled_by);
        $this->assertSame(1, JournalEntry::count());

        $entries = app(EntryService::class);
        $reverse = $entries->prepareReversal($entry->id, now('America/Caracas')->format('Y-m-d'),
            'Reverso ficticio de una obligación conciliada.', $this->admin->id);
        $this->assertSame('reconciled', $reconciled->fresh()->status);
        $reverse = $entries->transition($reverse->id, $reverse->version, $this->admin->id, 'submit');
        $reverse = $entries->transition($reverse->id, $reverse->version, $this->admin->id, 'approve',
            'Autocontrol explícito para reverso ficticio.');
        $entries->post($reverse->id, $reverse->version, $this->admin->id, 'test-obligation-link-reversal');
        $reopened = $reconciled->fresh();
        $this->assertSame('determined', $reopened->status);
        $this->assertSame(4, (int) $reopened->version);
        $this->assertSame($entry->id, $reopened->journal_entry_id);
        $this->assertNull($reopened->reconciliation_reason);
        $event = DB::table('accounting_audit_events')->where('resource_id', $reopened->id)
            ->where('action', 'obligation.reconciliation_invalidated')->sole();
        $details = json_decode($event->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($reverse->id, $details['reversal_entry_id']);
        $this->assertSame('Comparación del soporte ficticio.', $details['previous_reason']);
        try {
            $controller->reconcile($make(['reason' => 'Intento ficticio con comprobante reversado.'], '4'),
                $this->a->id, $created['id']);
            $this->fail('No se puede conciliar de nuevo contra un comprobante reversado.');
        } catch (ApiProblem $problem) {
            $this->assertSame('OBLIGATION_ENTRY_INACTIVE', $problem->errorCode);
        }

        app(CompanyContext::class)->set($this->b);
        $this->assertNull(\Modules\Accounting\Models\Obligation::find($reconciled->id));
    }

    public function test_reversal_retains_original_and_cancels_ledger_effect(): void
    {
        $s = app(EntryService::class);
        $e = $this->approved();
        $s->post($e->id, $e->version, $this->admin->id, 'module-original-001');
        $r = $s->prepareReversal($e->id, now('America/Caracas')->format('Y-m-d'), 'Reverso de prueba', $this->admin->id);
        $r = $s->transition($r->id, $r->version, $this->admin->id, 'submit');
        $r = $s->transition($r->id, $r->version, $this->admin->id, 'approve', 'Autocontrol del reverso de prueba.');
        $s->post($r->id, $r->version, $this->admin->id, 'module-reversal-001');
        $report = app(ReportService::class)->build('ledger', ['account_id' => Account::where('code', '3.1')->firstOrFail()->id]);
        $this->assertSame('0.00', $report['totals']['balance']);
        $this->assertNotNull(JournalEntry::findOrFail($e->id)->posted_at);
        $this->assertSame(1, JournalEntry::whereHas('reversal', fn($query) => $query->whereNotNull('posted_at'))->count());
        app(CompanyContext::class)->set($this->b);
        $this->assertSame(0, JournalEntry::whereHas('reversal', fn($query) => $query->whereNotNull('posted_at'))->count());
    }
    public function test_stale_version_is_rejected_without_modification(): void
    {
        $e = $this->draft();
        $this->expectException(ApiProblem::class);
        app(EntryService::class)->version($e, $e->version + 1);
    }
    public function test_local_preparation_has_a_complete_configurable_range_and_fiscal_catalogs(): void
    {
        $configuration = $this->invoiceConfiguration();
        $documents = app(DocumentService::class);
        $included = $documents->create([...$configuration['input'], 'issue_date' => now()->subDays(40)->format('Y-m-d'), 'fiscal_date' => now()->subDays(40)->format('Y-m-d')], $this->admin->id);
        $documents->create([...$configuration['input'], 'number' => 'FV-FUERA', 'issue_date' => now()->subDays(150)->format('Y-m-d'), 'fiscal_date' => now()->subDays(150)->format('Y-m-d')], $this->admin->id);
        $package = app(\Modules\Accounting\Services\WorkspaceService::class)->prepare($this->admin, ['device_id' => (string) Str::uuid(), 'name' => 'Equipo ficticio del caso', 'period' => now()->format('Y-m')]);
        $this->assertSame(90, $package['scope']['maximum_days']);
        $this->assertSame(89, \Carbon\CarbonImmutable::parse($package['scope']['from'])->diffInDays($package['scope']['to']));
        $this->assertSame([$included->id], array_column($package['documents'], 'id'));
        $this->assertSame($configuration['profile']->id, $package['tax_configuration']['profiles']->first()->id);
        $this->assertArrayHasKey('trial-balance|' . now()->startOfMonth()->format('Y-m-d') . '|' . now()->endOfMonth()->format('Y-m-d'), $package['report_snapshots']);
        $this->assertArrayNotHasKey('token', $package);
        app(CompanyContext::class)->set($this->b);
        $other = app(\Modules\Accounting\Services\WorkspaceService::class)->prepare($this->admin, ['device_id' => (string) Str::uuid(), 'name' => 'Otro equipo ficticio', 'period' => now()->format('Y-m')]);
        $this->assertSame([], $other['documents']);
        $this->assertCount(0, $other['tax_configuration']['profiles']);
    }
    public function test_prepared_auxiliary_preserves_older_debt_and_partial_history_in_its_company_snapshot(): void
    {
        $fixture = $this->initialBalance();
        $this->postPrepared($fixture['entry'], 'offline-opening');
        $item = OpenItem::firstOrFail();
        $first = app(\Modules\Accounting\Services\SettlementService::class)->prepare($this->settlementInput($item, '40', 'OFFLINE-RECEIPT-1'), $this->admin->id);
        $this->postPrepared($first, 'offline-first-receipt');
        $date = now('America/Caracas')->format('Y-m-d');
        $input = ['device_id' => (string) Str::uuid(), 'name' => 'Auxiliar ficticio sin conexión', 'period' => substr($date, 0, 7), 'from' => $date, 'to' => $date];
        $workspace = app(\Modules\Accounting\Services\WorkspaceService::class);
        $package = $workspace->prepare($this->admin, $input);
        $this->assertSame([], $package['documents']);
        $this->assertTrue($package['scope']['open_items_complete']);
        $this->assertSame($package['issued_at'], $package['scope']['open_items_as_of']);
        $this->assertCount(1, $package['open_items']);
        $copy = $package['open_items'][0];
        $this->assertSame('60.000000000000', $copy['remaining_original']);
        $this->assertSame('2400.00000000', $copy['remaining_book']);
        $this->assertSame($fixture['party']->id, $copy['party']['id']);
        $this->assertSame('80.00000000', $copy['allocations'][0]['exchange_difference']);
        $this->assertSame($first->id, $copy['allocations'][0]['entry']['id']);
        $second = app(\Modules\Accounting\Services\SettlementService::class)->prepare($this->settlementInput($item->fresh(), '60', 'OFFLINE-RECEIPT-2'), $this->admin->id);
        $this->postPrepared($second, 'offline-second-receipt');
        $this->assertSame('60.000000000000', $package['open_items'][0]['remaining_original']);
        $fresh = $workspace->prepare($this->admin, $input);
        $this->assertSame('settled', $fresh['open_items'][0]['status']);
        $this->assertSame('0.000000000000', $fresh['open_items'][0]['remaining_original']);
        app(CompanyContext::class)->set($this->b);
        $other = $workspace->prepare($this->admin, $input);
        $this->assertSame([], $other['open_items']);
    }
    public function test_local_preparation_rejects_a_range_larger_than_the_company_setting(): void
    {
        $this->a->workspace_days = 7;
        $this->a->save();
        try {
            app(\Modules\Accounting\Services\WorkspaceService::class)->prepare($this->admin, ['device_id' => (string) Str::uuid(), 'name' => 'Equipo ficticio', 'period' => now()->format('Y-m'), 'from' => now()->startOfMonth()->format('Y-m-d'), 'to' => now()->endOfMonth()->format('Y-m-d')]);
            $this->fail('El equipo no puede ampliar el alcance autorizado por la empresa.');
        } catch (ApiProblem $problem) {
            $this->assertSame('WORKSPACE_DATE_RANGE', $problem->errorCode);
        }
        $this->assertSame(0, \Modules\Accounting\Models\Device::count());
    }
    public function test_approval_is_invalidated_after_editing(): void
    {
        $e = $this->approved();
        $s = app(EntryService::class);
        $d = $s->resource($e);
        $e = $s->edit($e->id, ['accounting_date' => $d['accounting_date'], 'concept' => 'Concepto revisado', 'lines' => $d['lines']], $e->version, $this->admin->id);
        $this->assertSame('draft', $e->status);
        $this->assertNull($e->approved_by);
        $this->assertNull($e->approved_version);
    }
    private function source(): SourceDocument
    {
        $date = now('America/Caracas')->format('Y-m-d');
        return SourceDocument::create(['kind' => 'sale_invoice', 'number' => 'FV-PRUEBA', 'issue_date' => $date, 'fiscal_date' => $date, 'currency' => 'VES', 'exchange_rate' => '1', 'exchange_source' => 'Prueba aislada', 'exchange_date' => $date, 'amounts' => ['total' => '100.00'], 'fiscal_amounts' => [], 'status' => 'validated']);
    }
    private function initialBalance(string $side = 'receivable'): array
    {
        $date = now('America/Caracas')->format('Y-m-d');
        $before = now('America/Caracas')->subDay()->format('Y-m-d');
        $accounts = Account::get()->keyBy('code');
        $party = ThirdParty::create(['name' => 'Tercero ficticio de apertura', 'tax_id' => 'J-11111111-1', 'kind' => 'both']);
        $receivable = $side === 'receivable';
        $document = app(DocumentService::class)->create(['kind' => $receivable ? 'sale_invoice' : 'purchase_invoice', 'number' => 'INICIAL-1', 'issue_date' => $before, 'fiscal_date' => $before, 'third_party_id' => $party->id, 'currency' => 'USD', 'exchange_rate' => '40', 'exchange_source' => 'Tasa ficticia histórica', 'exchange_date' => $before, 'amounts' => ['base' => '100', 'vat' => '0', 'other_taxes' => '0', 'total' => '100']], $this->admin->id);
        $account = $accounts[$receivable ? '1.1.03' : '2.1.01'];
        $input = ['cutoff_date' => $date, 'reason' => 'Arranque ficticio a partir del saldo conciliado.', 'evidence_reference' => 'Estado anterior ficticio verificado', 'balances' => [['account_id' => $account->id, 'debit' => $receivable ? '4000.00' : '0.00', 'credit' => $receivable ? '0.00' : '4000.00'], ['account_id' => $accounts['3.1']->id, 'debit' => $receivable ? '0.00' : '4000.00', 'credit' => $receivable ? '4000.00' : '0.00']], 'open_items' => [['account_id' => $account->id, 'third_party_id' => $party->id, 'source_document_id' => $document->id, 'reference' => 'INICIAL-1', 'issue_date' => $before, 'currency' => 'USD', 'original_amount' => '100', 'book_amount' => '4000.00', 'exchange_rate' => '40', 'exchange_date' => $before, 'exchange_source' => 'Tasa ficticia histórica', 'evidence_reference' => 'Saldo anterior ficticio conciliado']]];
        $entry = app(\Modules\Accounting\Services\OpeningService::class)->prepare($input, $this->admin->id);
        return compact('entry', 'input', 'party', 'document', 'accounts');
    }
    public function postPrepared(JournalEntry $entry, string $key): JournalEntry
    {
        $service = app(EntryService::class);
        $entry = $service->transition($entry->id, $entry->version, $this->admin->id, 'submit');
        $entry = $service->transition($entry->id, $entry->version, $this->admin->id, 'approve', 'Autocontrol explícito del caso aislado de auxiliares.');
        $service->post($entry->id, $entry->version, $this->admin->id, $key);
        return $entry->fresh();
    }
    private function settlementInput(OpenItem $item, string $original, string $reference, string $direction = 'receipt', bool $bankVes = false): array
    {
        $accounts = Account::get()->keyBy('code');
        return ['direction' => $direction, 'accounting_date' => now('America/Caracas')->format('Y-m-d'), 'reference' => $reference, 'third_party_id' => $item->third_party_id, 'cash_account_id' => $accounts['1.1.02']->id, 'currency' => $bankVes ? 'VES' : 'USD', 'amount' => $bankVes ? (string) \Brick\Math\BigDecimal::of($original)->multipliedBy('42') : $original, 'exchange_rate' => $bankVes ? '1' : '42', 'exchange_date' => now('America/Caracas')->format('Y-m-d'), 'exchange_source' => 'Medición didáctica de liquidación', 'evidence_reference' => 'Comprobante ficticio de banco', 'rate_reason' => 'Tasa histórica del caso didáctico de liquidación.', 'tax_review_reference' => 'Tributos del caso didáctico revisados por separado; sin inferir una exención.', 'gain_account_id' => $accounts['4.2']->id, 'loss_account_id' => $accounts['6.2']->id, 'applications' => [['open_item_id' => $item->id, 'original_amount' => $original, 'measurement_rate' => '42']]];
    }

    private function openingWithContraryBalance(string $side): array
    {
        $fixture = $this->initialBalance($side);
        $input = $fixture['input'];
        $input['open_items'][] = [...$input['open_items'][0], 'source_document_id' => null,
            'reference' => 'SALDO-APERTURA-1', 'nature' => $side === 'receivable' ? 'credit' : 'advance',
            'original_amount' => '60', 'book_amount' => '1800', 'exchange_rate' => '30'];
        $input['balances'][0][$side === 'receivable' ? 'debit' : 'credit'] = '2200';
        $input['balances'][1][$side === 'receivable' ? 'credit' : 'debit'] = '2200';
        $draft = app(\Modules\Accounting\Services\OpeningService::class)->prepare($input, $this->admin->id, $fixture['entry']->version);
        $opening = $this->postPrepared($draft, 'settlement-opening-opposites-' . $side);
        return [$opening, OpenItem::where('nature', 'debt')->firstOrFail(), OpenItem::where('nature', '!=', 'debt')->firstOrFail()];
    }

    public function test_settlement_compensation_consumes_both_balances_without_bank_and_reverses_at_the_cutoff(): void
    {
        $year = now('America/Caracas')->year;
        \Illuminate\Support\Facades\Date::setTestNow($year . '-03-20 10:00:00');
        try {
            [$opening, $debt, $balance] = $this->openingWithContraryBalance('receivable');
            $service = app(\Modules\Accounting\Services\SettlementService::class);
            $input = $this->settlementInput($debt, '25', 'COMP-1', 'compensation');
            unset($input['cash_account_id'], $input['amount']);
            $input['side'] = 'receivable';
            $input['applications'][] = ['open_item_id' => $balance->id, 'original_amount' => '25', 'measurement_rate' => null];
            $entry = $service->prepare($input, $this->admin->id);
            $competing = $service->prepare([...$input, 'reference' => 'COMP-2'], $this->admin->id);
            $this->assertSame('100.000000000000', $debt->fresh()->remaining_original);
            $lines = $entry->lines()->get();
            $this->assertCount(3, $lines);
            $this->assertFalse($lines->contains('account_id', Account::where('code', '1.1.02')->value('id')));
            $this->assertSame('250.00000000', $lines->firstWhere('account_id', $input['loss_account_id'])->debit);
            $posted = $this->postPrepared($entry, 'settlement-compensation-1');
            $this->assertSame('3000.00000000', $debt->fresh()->remaining_book);
            $this->assertSame('1050.00000000', $balance->fresh()->remaining_book);
            $this->assertSame(2, \Modules\Accounting\Models\SettlementAllocation::where('journal_entry_id', $posted->id)->count());
            $this->assertSame($opening->id, collect($posted->metadata['financial_effect']['allocations'])->firstWhere('open_item_id', $balance->id)['origin_entry_id']);
            $this->assertFalse(JournalEntry::forSabPaymentReconciliation()->whereKey($posted->id)->exists());
            $day = $input['accounting_date'];
            $records = app(\Modules\Accounting\Services\ReconciliationDataset::class)->capture($day, $day, ['id' => '1']);
            $this->assertFalse(collect($records)->contains(fn($record) => ($record['current']['journal_entry_id'] ?? null) === $posted->id));
            try {
                $this->postPrepared($competing, 'settlement-compensation-conflict');
                $this->fail('Los saldos anteriores ya no permiten aprobar la segunda compensación.');
            } catch (ApiProblem $error) {
                $this->assertSame('OPEN_ITEM_CHANGED', $error->errorCode);
            }
            try {
                app(EntryService::class)->prepareReversal($entry->id, $year . '-03-19', 'Reverso ficticio anticipado.', $this->admin->id);
                $this->fail('El reverso de compensación debe quedar desde la fecha de la operación.');
            } catch (ApiProblem $error) {
                $this->assertSame('SETTLEMENT_REVERSAL_DATE', $error->errorCode);
            }
            \Illuminate\Support\Facades\Date::setTestNow($year . '-03-23 10:00:00');
            $reverse = app(EntryService::class)->prepareReversal($entry->id, $year . '-03-22', 'Reverso ficticio de la compensación conciliada.', $this->admin->id);
            $this->postPrepared($reverse, 'settlement-compensation-reverse');
            $this->assertSame('4000.00000000', $debt->fresh()->remaining_book);
            $this->assertSame('1800.00000000', $balance->fresh()->remaining_book);
            $report = app(ReportService::class);
            $this->assertSame('4050.00', $report->build('open-items', ['to' => $year . '-03-21'])['totals']['book']);
            $this->assertSame('5800.00', $report->build('open-items', ['to' => $year . '-03-22'])['totals']['book']);
            $input['reference'] = 'COMP-3';
            try {
                $service->prepare($input, $this->admin->id);
                $this->fail('El saldo restaurado todavía no existía en esa fecha efectiva.');
            } catch (ApiProblem $error) {
                $this->assertSame('SETTLEMENT_BEFORE_ACTIVITY', $error->errorCode);
            }
        } finally {
            \Illuminate\Support\Facades\Date::setTestNow();
        }
    }

    /** @dataProvider openingRefundDirections */
    public function test_settlement_opening_refund_records_the_actual_bank_direction(string $side, string $direction, string $bankColumn, string $fxKey): void
    {
        [$opening, $debt, $balance] = $this->openingWithContraryBalance($side);
        $input = $this->settlementInput($balance, '25', 'DEVOLUCION-FICTICIA', $direction);
        $input['exchange_rate'] = '50';
        $service = app(\Modules\Accounting\Services\SettlementService::class);
        $earlier = now('America/Caracas')->subDay()->format('Y-m-d');
        try {
            $service->prepare([...$input, 'accounting_date' => $earlier, 'exchange_date' => $earlier], $this->admin->id);
            $this->fail('La devolución debe quedar desde la contabilización del saldo de apertura.');
        } catch (ApiProblem $error) {
            $this->assertSame('SETTLEMENT_BEFORE_ORIGIN', $error->errorCode);
        }
        $entry = $service->prepare($input, $this->admin->id);
        $lines = $entry->lines()->get()->keyBy('account_id');
        $this->assertSame('1250.00000000', $lines[$input['cash_account_id']]->{$bankColumn});
        $this->assertSame('500.00000000', $lines[$input[$fxKey]]->{$bankColumn === 'debit' ? 'credit' : 'debit'});
        $posted = $this->postPrepared($entry, 'settlement-refund-' . $side);
        $this->assertSame('35.000000000000', $balance->fresh()->remaining_original);
        $this->assertSame('1050.00000000', $balance->fresh()->remaining_book);
        $this->assertSame('100.000000000000', $debt->fresh()->remaining_original);
        $application = $posted->metadata['financial_effect']['allocations'][0];
        $this->assertSame($opening->id, $application['origin_entry_id']);
        $this->assertSame($balance->evidence_reference, $application['opening_evidence_reference']);
        $this->assertFalse(JournalEntry::forSabPaymentReconciliation()->whereKey($posted->id)->exists());
        $day = $input['accounting_date'];
        $records = app(\Modules\Accounting\Services\ReconciliationDataset::class)->capture($day, $day, ['id' => '1']);
        $record = collect($records)->firstWhere('current.journal_entry_id', $posted->id);
        $this->assertSame('accounting_refund', $record['kind']);
        $this->assertSame($bankColumn === 'debit' ? 'inflow' : 'outflow', $record['current']['cash_flow']);
        $this->assertSame(['physical_cash'], array_column($record['metrics'], 'scope'));
        $this->assertSame($direction, $record['metrics'][0]['type']);
        $this->assertSame([], $record['issues']);
    }

    public static function openingRefundDirections(): array
    {
        return [
            'cliente' => ['receivable', 'refund_receivable', 'credit', 'loss_account_id'],
            'proveedor' => ['payable', 'refund_payable', 'debit', 'gain_account_id'],
        ];
    }

    public function test_settlement_rejects_a_partial_application_that_exhausts_the_book_value(): void
    {
        $fixture = $this->initialBalance();
        $input = $fixture['input'];
        $input['open_items'][] = [...$input['open_items'][0], 'source_document_id' => null,
            'reference' => 'CREDITO-CENTIMO', 'nature' => 'credit', 'book_amount' => '0.01', 'exchange_rate' => '0.0001'];
        $input['balances'][0]['debit'] = $input['balances'][1]['credit'] = '3999.99';
        $opening = app(\Modules\Accounting\Services\OpeningService::class)->prepare($input, $this->admin->id, $fixture['entry']->version);
        $this->postPrepared($opening, 'settlement-centimo-opening');
        $balance = OpenItem::where('nature', 'credit')->firstOrFail();
        $settlement = $this->settlementInput($balance, '50', 'DEVOLUCION-CENTIMO', 'refund_receivable');
        try {
            app(\Modules\Accounting\Services\SettlementService::class)->prepare($settlement, $this->admin->id);
            $this->fail('No se puede dejar saldo original pendiente con valor contable en cero.');
        } catch (ApiProblem $error) {
            $this->assertSame('APPLICATION_PRECISION', $error->errorCode);
        }
        $this->assertSame('100.000000000000', $balance->fresh()->remaining_original);
        $this->assertSame('0.01000000', $balance->fresh()->remaining_book);
    }

    public function test_opening_and_partial_receipts_reconcile_without_repeating_historical_revenue(): void
    {
        $fixture = $this->initialBalance();
        $this->assertSame(0, OpenItem::count());
        $this->postPrepared($fixture['entry'], 'opening-ar-test');
        $item = OpenItem::firstOrFail();
        $this->assertTrue($item->is_opening);
        $this->assertSame('opening_antecedent', $fixture['document']->fresh()->status);
        $same = app(\Modules\Accounting\Services\OpeningService::class)->prepare($fixture['input'], $this->admin->id);
        $this->assertSame($fixture['entry']->id, $same->id);
        $this->assertSame(1, OpenItem::count());
        $service = app(\Modules\Accounting\Services\SettlementService::class);
        foreach ([['40', 'RC-PARCIAL', '60.000000000000', '2400.00000000'], ['60', 'RC-FINAL', '0.000000000000', '0.00000000']] as [$amount, $reference, $remaining, $book]) {
            $entry = $service->prepare($this->settlementInput($item, $amount, $reference), $this->admin->id);
            $this->postPrepared($entry, 'post-' . $reference);
            $item = $item->fresh();
            $this->assertSame($remaining, $item->remaining_original);
            $this->assertSame($book, $item->remaining_book);
        }
        $this->assertSame('settled', $item->status);
        $this->assertSame(2, \Modules\Accounting\Models\SettlementAllocation::count());
        $report = app(ReportService::class);
        $this->assertSame('0.00', $report->build('ledger', ['account_id' => $fixture['accounts']['1.1.03']->id])['totals']['balance']);
        $this->assertSame('0.00', $report->build('ledger', ['account_id' => $fixture['accounts']['4.1']->id])['totals']['balance']);
        $this->assertSame('-200.00', $report->build('ledger', ['account_id' => $fixture['accounts']['4.2']->id])['totals']['balance']);
        try {
            app(DocumentService::class)->propose($fixture['document']->id, $fixture['document']->fresh()->version, now()->format('Y-m-d'), [], $this->admin->id);
            $this->fail('No debe generar otra venta histórica.');
        } catch (ApiProblem $problem) {
            $this->assertSame('OPENING_ANTECEDENT', $problem->errorCode);
        }
    }

    public function test_native_opening_receipt_preserves_original_invoice_and_uses_the_collection_rate(): void
    {
        $fixture = $this->nativeSourceFixture((string) Str::uuid());
        $date = now('America/Caracas')->format('Y-m-d');
        $issued = now('America/Caracas')->subDay()->format('Y-m-d');
        DB::table('documents')->where('id', $fixture['id'])->update([
            'date_of_issue' => $issued, 'currency_type_id' => 'USD', 'exchange_rate_sale' => '40',
            'total' => '116', 'total_value' => '100', 'total_igv' => '16', 'total_taxes' => '16',
        ]);
        $reader = app(\Modules\Accounting\Services\SabSourceReader::class);
        \Modules\Accounting\Models\ExchangeRate::create([
            'currency' => 'USD', 'effective_date' => $date, 'value' => '50',
            'source' => 'Catálogo ficticio del día de recepción', 'reason' => 'Tercera tasa del caso de prueba',
            'created_by' => $this->admin->id,
        ]);
        $document = $reader->receive('sales', $fixture['id'], $this->admin->id)['data'];
        $this->assertSame('40.000000000000', $document->exchange_rate);
        $accounts = Account::get()->keyBy('code');
        $receivables = $accounts['1.1.03']->id;
        $openingInput = ['cutoff_date' => $date, 'reason' => 'Saldo previo de factura ficticia de SAB.',
            'evidence_reference' => 'Auxiliar anterior conciliado del caso ficticio', 'balances' => [
                ['account_id' => $receivables, 'debit' => '4640', 'credit' => '0'],
                ['account_id' => $accounts['3.1']->id, 'debit' => '0', 'credit' => '4640'],
            ], 'open_items' => [[
                'account_id' => $receivables, 'third_party_id' => $document->third_party_id,
                'source_document_id' => $document->id, 'reference' => $document->number,
                'issue_date' => $issued, 'currency' => 'USD', 'original_amount' => '116', 'book_amount' => '4640',
                'exchange_rate' => '40', 'exchange_date' => $issued, 'exchange_source' => 'Tasa histórica ficticia',
                'evidence_reference' => 'Factura anterior ficticia de SAB',
            ]]];
        $opening = app(\Modules\Accounting\Services\OpeningService::class);
        $original = $this->postPrepared($opening->prepare($openingInput, $this->admin->id), 'native-opening-usd');
        $item = OpenItem::where('source_document_id', $document->id)->sole();
        $settlements = app(\Modules\Accounting\Services\SettlementService::class);
        $receipt = $this->postPrepared($settlements->prepare(
            $this->settlementInput($item, '40', 'COBRO-PARCIAL-SAB'), $this->admin->id), 'native-opening-receipt');

        $again = $reader->receive('sales', $fixture['id'], $this->admin->id);
        $this->assertTrue($again['unchanged']);
        $this->assertSame($document->id, $again['data']->id);
        $this->assertSame('opening_antecedent', $again['data']->status);
        $this->assertSame($original->id, $opening->prepare($openingInput, $this->admin->id)->id);
        $this->assertSame(1, SourceDocument::where('source_id', $document->source_id)->count());
        $this->assertSame(1, OpenItem::where('source_document_id', $document->id)->count());
        $this->assertSame(1, ThirdParty::where('tax_id', 'J-11111111-1')->count());
        $this->assertSame('76.000000000000', $item->fresh()->remaining_original);
        $this->assertSame('3040.00000000', $item->fresh()->remaining_book);
        $this->assertSame('1680.00000000', $receipt->total_debit);
        $reports = app(ReportService::class);
        $this->assertSame('-80.00', $reports->build('ledger', ['account_id' => $accounts['4.2']->id])['totals']['balance']);
        $this->assertSame('0.00', $reports->build('ledger', ['account_id' => $accounts['4.1']->id])['totals']['balance']);
    }

    public function test_opening_mixed_natures_preserve_gross_items_a_zero_control_and_a_contrary_balance(): void
    {
        $fixture = $this->initialBalance();
        $input = $fixture['input'];
        $debt = $input['open_items'][0];
        $supplier = $fixture['accounts']['2.1.01'];
        $input['balances'][0]['debit'] = '0';
        $input['balances'][1]['credit'] = '400';
        $input['balances'][] = ['account_id' => $supplier->id, 'debit' => '400', 'credit' => '0'];
        $input['open_items'][] = [...$debt, 'source_document_id' => null, 'reference' => 'SALDO-CLIENTE-1',
            'nature' => 'credit', 'evidence_reference' => 'Conciliación ficticia saldo a favor del cliente.'];
        $input['open_items'][] = [...$debt, 'account_id' => $supplier->id, 'source_document_id' => null, 'reference' => 'ANTICIPO-PROV-1',
            'nature' => 'advance', 'original_amount' => '10', 'book_amount' => '400',
            'evidence_reference' => 'Soporte bancario ficticio del anticipo histórico.'];
        $opening = app(\Modules\Accounting\Services\OpeningService::class);
        $draft = $opening->prepare($input, $this->admin->id, $fixture['entry']->version);
        $this->assertSame(0, OpenItem::count());
        $entry = $this->postPrepared($draft, 'opening-mixed-natures');
        $this->assertSame('4400.00000000', $entry->total_debit);
        $this->assertSame($entry->total_debit, $entry->total_credit);
        $lines = $entry->lines()->whereNotNull('document_reference')->get()->keyBy('document_reference');
        $this->assertSame('4000.00000000', $lines['SALDO-CLIENTE-1']->credit);
        $this->assertSame('400.00000000', $lines['ANTICIPO-PROV-1']->debit);
        $items = OpenItem::all()->keyBy('reference');
        $this->assertSame('debt', $items['INICIAL-1']->nature);
        $this->assertSame('credit', $items['SALDO-CLIENTE-1']->nature);
        $this->assertSame('advance', $items['ANTICIPO-PROV-1']->nature);
        $this->assertSame($input['open_items'][2]['evidence_reference'], $items['ANTICIPO-PROV-1']->evidence_reference);
        $this->assertNull($items['ANTICIPO-PROV-1']->source_document_id);
        $this->assertSame($entry->id, $opening->prepare($input, $this->admin->id)->id);
        $this->assertSame(3, OpenItem::count());

        $report = app(ReportService::class)->build('open-items', ['to' => $input['cutoff_date']]);
        $this->assertSame(['book' => '8400.00', 'receivable' => '4000.00', 'payable' => '0.00', 'credits' => '4000.00', 'advances' => '400.00'], $report['totals']);
        $this->assertSame(3, count($report['currency_totals']));
        $period = Period::where('month', (int) substr($input['cutoff_date'], 5, 2))->firstOrFail();
        $review = app(\Modules\Accounting\Services\ClosingService::class)->preview($period->id);
        $controls = collect($review['auxiliaries'])->keyBy('account_id');
        $this->assertTrue(Exact::of($controls[$debt['account_id']]['auxiliary'])->isZero());
        $this->assertTrue(Exact::of($controls[$supplier->id]['auxiliary'])->isEqualTo('400'));
        $this->assertTrue(Exact::of($controls[$supplier->id]['difference'])->isZero());

        foreach (['SALDO-CLIENTE-1' => 'receipt', 'ANTICIPO-PROV-1' => 'payment'] as $reference => $direction) {
            try {
                app(\Modules\Accounting\Services\SettlementService::class)->prepare($this->settlementInput($items[$reference], '1', $reference, $direction), $this->admin->id);
                $this->fail('Una aplicación bancaria requiere una deuda.');
            } catch (ApiProblem $problem) {
                $this->assertSame('SETTLEMENT_DEBT_REQUIRED', $problem->errorCode);
            }
        }
        $reverse = app(EntryService::class)->prepareReversal($entry->id, $input['cutoff_date'], 'Reverso del corte ficticio con tres naturalezas.', $this->admin->id, 'Papel de trabajo de reverso ficticio.');
        $this->postPrepared($reverse, 'opening-mixed-natures-reversal');
        $this->assertSame(3, OpenItem::where('status', 'reversed')->count());
        $this->assertSame('0.00', app(ReportService::class)->build('open-items', ['to' => $input['cutoff_date']])['totals']['book']);
    }

    public function test_opening_requires_independent_support_for_credits_and_checks_the_total_linked_to_an_invoice(): void
    {
        $fixture = $this->initialBalance();
        $input = $fixture['input'];
        $opening = app(\Modules\Accounting\Services\OpeningService::class);
        $credit = $input;
        $credit['open_items'][0]['nature'] = 'credit';
        $duplicate = $input;
        $duplicate['open_items'][] = [...$input['open_items'][0], 'reference' => 'OTRA-REFERENCIA', 'original_amount' => '1', 'book_amount' => '40'];
        foreach ([[$credit, 'OPENING_CONTRARY_ANTECEDENT'], [$duplicate, 'INVALID_OPENING_ANTECEDENT']] as [$proposal, $expected]) {
            try {
                $opening->prepare($proposal, $this->admin->id, $fixture['entry']->version);
                $this->fail('Debe conservarse el borrador anterior.');
            } catch (ApiProblem $problem) {
                $this->assertSame($expected, $problem->errorCode);
            }
        }
        $this->assertEquals($input, $fixture['entry']->fresh()->metadata['financial_effect']['input']);
        $this->assertSame(0, OpenItem::count());
    }
    public function test_a_payable_can_be_paid_in_ves_with_an_explicit_exchange_loss(): void
    {
        $fixture = $this->initialBalance('payable');
        $this->postPrepared($fixture['entry'], 'opening-ap-test');
        $item = OpenItem::firstOrFail();
        $entry = app(\Modules\Accounting\Services\SettlementService::class)->prepare($this->settlementInput($item, '100', 'PAGO-1', 'payment', true), $this->admin->id);
        $this->postPrepared($entry, 'payment-ap-test');
        $this->assertSame('settled', $item->fresh()->status);
        $report = app(ReportService::class);
        $this->assertSame('200.00', $report->build('ledger', ['account_id' => $fixture['accounts']['6.2']->id])['totals']['balance']);
        $this->assertSame('0.00', $report->build('ledger', ['account_id' => $fixture['accounts']['2.1.01']->id])['totals']['balance']);
        $this->assertSame('0.00', $report->build('ledger', ['account_id' => $fixture['accounts']['5.1']->id])['totals']['balance']);
    }
    public function test_a_later_settlement_cannot_use_a_stale_approved_open_balance(): void
    {
        $fixture = $this->initialBalance();
        $this->postPrepared($fixture['entry'], 'opening-stale-test');
        $item = OpenItem::firstOrFail();
        $service = app(\Modules\Accounting\Services\SettlementService::class);
        $first = $service->prepare($this->settlementInput($item, '60', 'RC-PRIMERO'), $this->admin->id);
        $second = $service->prepare($this->settlementInput($item, '60', 'RC-SEGUNDO'), $this->admin->id);
        $entries = app(EntryService::class);
        $second = $entries->transition($second->id, $second->version, $this->admin->id, 'submit');
        $second = $entries->transition($second->id, $second->version, $this->admin->id, 'approve', 'Autocontrol antes del cambio de saldo.');
        $this->postPrepared($first, 'post-first-stale-test');
        try {
            $entries->post($second->id, $second->version, $this->admin->id, 'post-second-stale-test');
            $this->fail('El saldo aprobado ya cambió.');
        } catch (ApiProblem $problem) {
            $this->assertSame('OPEN_ITEM_CHANGED', $problem->errorCode);
        }
        $this->assertNull($second->fresh()->posted_at);
        $this->assertSame('40.000000000000', $item->fresh()->remaining_original);
        $this->assertSame(1, \Modules\Accounting\Models\SettlementAllocation::count());
    }
    public function test_reversing_a_receipt_restores_the_original_and_book_balances(): void
    {
        $fixture = $this->initialBalance();
        $this->postPrepared($fixture['entry'], 'opening-receipt-reversal');
        $item = OpenItem::firstOrFail();
        $receipt = app(\Modules\Accounting\Services\SettlementService::class)->prepare($this->settlementInput($item, '40', 'RC-REVERSAR'), $this->admin->id);
        $receipt = $this->postPrepared($receipt, 'receipt-to-reverse');
        $reverse = app(EntryService::class)->prepareReversal($receipt->id, now()->format('Y-m-d'), 'Reverso ficticio del cobro para corregir su soporte.', $this->admin->id);
        $this->postPrepared($reverse, 'reverse-receipt-test');
        $this->assertSame('100.000000000000', $item->fresh()->remaining_original);
        $this->assertSame('4000.00000000', $item->fresh()->remaining_book);
        $this->assertSame('reversed', \Modules\Accounting\Models\Settlement::where('journal_entry_id', $receipt->id)->firstOrFail()->status);
        $this->assertNotNull(\Modules\Accounting\Models\SettlementAllocation::firstOrFail()->reversal_entry_id);
    }
    public function test_a_balanced_but_reduced_reversal_cannot_cancel_a_full_open_item(): void
    {
        $fixture = $this->initialBalance();
        $original = $this->postPrepared($fixture['entry'], 'opening-reversal-integrity');
        $entries = app(EntryService::class);
        $reverse = $entries->prepareReversal($original->id, now()->format('Y-m-d'), 'Reverso ficticio que debe conservar sus importes.', $this->admin->id, 'Papel de trabajo de corrección ficticio.');
        $data = $entries->resource($reverse);
        foreach ($data['lines'] as &$line) {
            $line['debit'] = (string) \Brick\Math\BigDecimal::of($line['debit'])->dividedBy('2');
            $line['credit'] = (string) \Brick\Math\BigDecimal::of($line['credit'])->dividedBy('2');
            if ($line['original_amount'] !== null) {
                $line['original_amount'] = (string) \Brick\Math\BigDecimal::of($line['original_amount'])->dividedBy('2');
            }
        }
        unset($line);
        $reverse = $entries->edit($reverse->id, $data, $reverse->version, $this->admin->id);
        try {
            $entries->transition($reverse->id, $reverse->version, $this->admin->id, 'submit');
            $this->fail('El reverso reducido no coincide con su efecto.');
        } catch (ApiProblem $problem) {
            $this->assertSame('REVERSAL_LINES_CHANGED', $problem->errorCode);
        }
        $this->assertSame('100.000000000000', OpenItem::firstOrFail()->remaining_original);
    }
    public function test_opening_income_balances_do_not_become_new_period_revenue(): void
    {
        $accounts = Account::get()->keyBy('code');
        $input = ['cutoff_date' => now()->format('Y-m-d'), 'reason' => 'Migración ficticia de saldos acumulados anteriores.', 'evidence_reference' => 'Balance anterior ficticio', 'balances' => [['account_id' => $accounts['1.1.02']->id, 'debit' => '100.00', 'credit' => '0.00'], ['account_id' => $accounts['4.1']->id, 'debit' => '0.00', 'credit' => '100.00']], 'open_items' => []];
        $entry = app(\Modules\Accounting\Services\OpeningService::class)->prepare($input, $this->admin->id);
        $this->postPrepared($entry, 'opening-income-test');
        $report = app(ReportService::class);
        $this->assertSame('0.00', $report->build('income-statement')['totals']['result']);
        $this->assertSame('100.00', $report->build('income-statement')['totals']['opening_carry_forward']);
        $this->assertSame('0.00', $report->build('balance-sheet')['totals']['difference']);
        $reverse = app(EntryService::class)->prepareReversal($entry->id, now()->format('Y-m-d'), 'Reverso ficticio de los saldos iniciales de resultados.', $this->admin->id, 'Detalle ficticio del corte a reversar.');
        $this->postPrepared($reverse, 'reverse-opening-income-test');
        $this->assertSame('0.00', $report->build('income-statement')['totals']['result']);
        $this->assertSame('0.00', $report->build('income-statement')['totals']['opening_carry_forward']);
    }
    public function test_opening_correction_moves_cutoff_after_a_dated_reversal_and_keeps_both_postings(): void
    {
        $year = now('America/Caracas')->year;
        \Illuminate\Support\Facades\Date::setTestNow($year . '-03-10 10:00:00');
        try {
            $fixture = $this->initialBalance();
        } finally {
            \Illuminate\Support\Facades\Date::setTestNow();
        }
        $entry = $this->postPrepared($fixture['entry'], 'opening-correction-origin');
        $entries = app(EntryService::class);
        $opening = app(\Modules\Accounting\Services\OpeningService::class);
        $cutoff = $year . '-04-01';
        $reverse = $entries->prepareReversal($entry->id, $cutoff, 'El nuevo corte empieza en abril, después del reverso.', $this->admin->id, 'Papel de trabajo revisado de migración.');
        $reverse = $this->postPrepared($reverse, 'opening-correction-reversal');
        $input = [...$fixture['input'], 'replaces_entry_id' => $entry->id, 'reason' => 'Nueva apertura con evidencia del corte corregido.',
            'evidence_reference' => 'Control del nuevo corte de migración.'];
        try {
            $opening->prepare($input, $this->admin->id);
            $this->fail('La apertura no puede superponerse con la original.');
        } catch (ApiProblem $problem) {
            $this->assertSame('OPENING_REPLACEMENT_DATE', $problem->errorCode);
        }
        $report = app(ReportService::class);
        $range = ['from' => $year . '-03-01', 'to' => $year . '-03-31'];
        $this->assertSame($entry->id, $report->build('documents', $range)['rows'][0]['entry_id']);
        $this->assertSame([], $report->build('documents', [...$range, 'to' => $cutoff])['rows']);
        $corrected = $opening->prepare([...$input, 'cutoff_date' => $cutoff], $this->admin->id);
        $link = $corrected->metadata['financial_effect']['correction'];
        $this->assertSame($entry->id, $link['original_entry_id']);
        $this->assertSame($reverse->id, $link['reversal_entry_id']);
        $this->assertSame($fixture['input']['cutoff_date'], $this->a->fresh()->migration_date);
        $corrected = $this->postPrepared($corrected, 'opening-correction-new');
        $this->assertSame($cutoff, $this->a->fresh()->migration_date);
        $this->assertSame($corrected->id, $report->build('documents', [...$range, 'to' => $cutoff])['rows'][0]['entry_id']);
        $this->assertSame(3, JournalEntry::whereNotNull('posted_at')->count());
        $this->assertSame(1, OpenItem::where('status', 'open')->count());
        $this->assertSame('4000.00', $report->build('open-items', ['to' => $cutoff])['totals']['book']);
        $this->assertSame('4000.00000000', $entry->fresh()->total_debit);
    }

    public function test_earlier_opening_correction_returns_a_reclassified_antecedent_to_review(): void
    {
        $fixture = $this->initialBalance();
        $entry = $this->postPrepared($fixture['entry'], 'opening-earlier-origin');
        $day = $fixture['input']['cutoff_date'];
        $earlier = $fixture['input']['open_items'][0]['issue_date'];
        $entries = app(EntryService::class);
        try {
            $entries->prepareReversal($entry->id, $earlier, 'Una fecha anterior no puede anular la apertura.', $this->admin->id);
            $this->fail('No se anticipa el efecto del reverso.');
        } catch (ApiProblem $problem) {
            $this->assertSame('OPENING_REVERSAL_DATE', $problem->errorCode);
        }
        try {
            $entries->prepareReversal($entry->id, $day, 'Corrección del inicio sin referencia de soporte.', $this->admin->id);
            $this->fail('La corrección debe documentarse antes de reservar un reverso.');
        } catch (ApiProblem $problem) {
            $this->assertSame('OPENING_REVERSAL_EVIDENCE', $problem->errorCode);
            $this->assertFalse(JournalEntry::where('reversal_of', $entry->id)->exists());
        }
        $reverse = $entries->prepareReversal($entry->id, $day, 'Corrección documentada del inicio del libro.', $this->admin->id,
            'Comprobante ficticio de reverso para corregir el corte.');
        $this->postPrepared($reverse, 'opening-earlier-reverse');
        $document = $fixture['document']->fresh();
        $this->assertSame('opening_antecedent', $document->status);
        $input = [...$fixture['input'], 'replaces_entry_id' => $entry->id, 'cutoff_date' => $earlier,
            'balances' => [['account_id' => $fixture['accounts']['1.1.02']->id, 'debit' => '20', 'credit' => '0'],
                ['account_id' => $fixture['accounts']['3.1']->id, 'debit' => '0', 'credit' => '20']], 'open_items' => []];
        $replacement = app(\Modules\Accounting\Services\OpeningService::class)->prepare($input, $this->admin->id);
        $this->assertSame([$document->id => $document->version], $replacement->metadata['financial_effect']['correction']['documents_to_review']);
        $this->postPrepared($replacement, 'opening-earlier-new');
        $document->refresh();
        $this->assertSame('draft', $document->status);
        $this->assertNull($document->metadata['validation'] ?? null);
        $this->assertTrue(OpenItem::where('source_document_id', $document->id)->where('status', 'reversed')->exists());
        try {
            app(DocumentService::class)->propose($document->id, $document->version, $day, [], $this->admin->id);
            $this->fail('El documento debe revisarse antes de preparar efectos.');
        } catch (ApiProblem $problem) {
            $this->assertSame('DOCUMENT_VALIDATION_REQUIRED', $problem->errorCode);
        }
    }

    public function test_opening_reversal_accepts_more_than_one_thousand_partidas_without_documents(): void
    {
        $fixture = $this->initialBalance();
        $input = $fixture['input'];
        $input['balances'][0]['debit'] = '1001';
        $input['balances'][1]['credit'] = '1001';
        $item = [...$input['open_items'][0], 'source_document_id' => null, 'currency' => 'VES',
            'original_amount' => '1', 'book_amount' => '1', 'exchange_rate' => '1'];
        $input['open_items'] = array_map(fn($number) => [...$item, 'reference' => 'SALDO-' . $number], range(1, 1001));
        $draft = app(\Modules\Accounting\Services\OpeningService::class)->prepare($input, $this->admin->id, $fixture['entry']->version);
        $start = $this->postPrepared($draft, 'opening-many-partidas');
        $reverse = app(EntryService::class)->prepareReversal($start->id, $input['cutoff_date'],
            'Corrige una apertura de más de mil partidas.', $this->admin->id, 'Control conciliado ficticio de saldos iniciales.');
        $this->postPrepared($reverse, 'opening-many-partidas-reversal');
        $this->assertSame(1001, OpenItem::where('status', 'reversed')->count());
    }

    public function test_a_changed_opening_antecedent_requires_a_new_review(): void
    {
        $fixture = $this->initialBalance();
        $document = $fixture['document'];
        $document->version++;
        $document->save();
        try {
            app(EntryService::class)->transition($fixture['entry']->id, $fixture['entry']->version, $this->admin->id, 'submit');
            $this->fail('El antecedente cambió después de preparar la apertura.');
        } catch (ApiProblem $problem) {
            $this->assertSame('OPENING_ANTECEDENT_CHANGED', $problem->errorCode);
        }
        $this->assertSame(0, OpenItem::count());
    }
    public function test_a_historical_invoice_can_receive_fiscal_review_without_a_second_sale(): void
    {
        $fixture = $this->initialBalance();
        $this->postPrepared($fixture['entry'], 'opening-fiscal-review');
        app(TaxConfigurationService::class)->addProfile(['profile' => 'ordinary', 'effective_from' => $fixture['input']['open_items'][0]['issue_date'], 'source_reference' => 'Configuración fiscal ficticia del caso de pruebas.', 'details' => ['input_tax_treatment' => 'deductible', 'spe' => false]], $this->admin->id);
        $document = $fixture['document']->fresh();
        $service = app(DocumentService::class);
        $support = ['rate_evidence_reference' => 'Medición histórica ficticia respaldada.', 'rate_reason' => 'Tasa didáctica histórica del saldo inicial.', 'tax_explanation' => 'Supuesto ficticio de revisión fiscal independiente; no configura una exención real.'];
        $document = $service->validate($document->id, $document->version, [...$support, 'fiscal_date' => $fixture['input']['cutoff_date']], $this->admin->id);
        $this->assertSame('opening_antecedent', $document->status);
        $this->assertSame(1, FiscalRecord::where('status', 'validated')->count());
        $service->validate($document->id, $document->version, [...$support, 'fiscal_date' => $document->issue_date->format('Y-m-d')], $this->admin->id);
        $this->assertSame(['superseded', 'opening_antecedent'], FiscalRecord::orderBy('version')->pluck('status')->all());
        $this->assertSame(1, JournalEntry::whereNotNull('posted_at')->count());
    }
    public function test_a_manual_invoice_linked_to_a_posted_opening_keeps_its_identity(): void
    {
        $fixture = $this->initialBalance();
        $this->postPrepared($fixture['entry'], 'opening-document-immutable');
        $document = $fixture['document']->fresh();
        try {
            app(DocumentService::class)->edit($document->id, [], $document->version, $this->admin->id);
            $this->fail('El antecedente ya respalda una partida contabilizada.');
        } catch (ApiProblem $problem) {
            $this->assertSame('OPENING_SOURCE_IMMUTABLE', $problem->errorCode);
        }
        $this->assertSame(1, $document->fresh()->source_revision);
    }
    public function invoiceConfiguration(): array
    {
        $service = app(TaxConfigurationService::class);
        $year = now('America/Caracas')->format('Y');
        $profile = $service->addProfile(['profile' => 'ordinary', 'effective_from' => $year . '-01-01', 'source_reference' => 'Supuesto didáctico aislado; no configura una norma real.', 'details' => ['input_tax_treatment' => 'deductible', 'spe' => false]], $this->admin->id);
        $rule = $service->createRule(['code' => 'IVA-FICTICIO', 'name' => 'IVA de caso didáctico', 'tax' => 'IVA', 'scenario' => 'invoice', 'rate_percent' => '16.00', 'effective_from' => $year . '-01-01', 'source_reference' => 'Caso de prueba ficticio, no alícuota predeterminada del producto.'], $this->admin->id);
        $rule = $service->approveRule($rule->id, $rule->version, $this->admin->id);
        $party = ThirdParty::create(['tax_id' => 'J-11111111-1', 'name' => 'Contraparte ficticia', 'kind' => 'both']);
        $date = now('America/Caracas')->format('Y-m-d');
        return ['profile' => $profile, 'rule' => $rule, 'party' => $party, 'input' => ['kind' => 'sale_invoice', 'number' => 'FV-000001', 'issue_date' => $date, 'fiscal_date' => $date, 'third_party_id' => $party->id, 'currency' => 'VES', 'exchange_rate' => '1', 'exchange_source' => 'Moneda del libro', 'exchange_date' => $date, 'amounts' => ['base' => '1000.00', 'vat' => '160.00', 'other_taxes' => '0.00', 'total' => '1160.00'], 'tax_components' => [['tax' => 'IVA', 'rule_id' => $rule->id, 'base' => '1000.00', 'amount' => '160.00']]]];
    }
    public function invoiceAccounts(): array
    {
        return ['counterparty' => Account::where('code', '1.1.03')->firstOrFail()->id, 'base' => Account::where('code', '4.1')->firstOrFail()->id, 'vat' => Account::where('code', '2.1.02')->firstOrFail()->id, 'rounding' => Account::where('code', '6.4')->firstOrFail()->id];
    }
    public function test_manual_invoice_preserves_tax_snapshot_and_creates_one_receivable(): void
    {
        $configuration = $this->invoiceConfiguration();
        $service = app(DocumentService::class);
        $entryService = app(EntryService::class);
        $document = $service->create($configuration['input'], $this->admin->id);
        $document = $service->validate($document->id, $document->version, [], $this->admin->id);
        $entry = $service->propose($document->id, $document->version, now('America/Caracas')->format('Y-m-d'), $this->invoiceAccounts(), $this->admin->id);
        $this->assertSame('1160.00000000', $entry->total_debit);
        $this->assertSame($entry->total_debit, $entry->total_credit);
        $this->assertSame($configuration['profile']->id, $entry->rule_snapshot['profile']['id']);
        $entry = $entryService->transition($entry->id, $entry->version, $this->admin->id, 'submit');
        $entry = $entryService->transition($entry->id, $entry->version, $this->admin->id, 'approve', 'Autocontrol explícito del caso de factura ficticia.');
        $entryService->post($entry->id, $entry->version, $this->admin->id, 'posted-document-test');
        $this->assertSame('posted', SourceDocument::findOrFail($document->id)->status);
        $this->assertSame('1160.000000000000', OpenItem::where('source_document_id', $document->id)->firstOrFail()->remaining_original);
        $this->assertSame(1, FiscalRecord::where('source_document_id', $document->id)->where('status', 'validated')->count());
    }
    public function test_duplicate_invoice_number_is_detected_before_it_is_posted(): void
    {
        $configuration = $this->invoiceConfiguration();
        $service = app(DocumentService::class);
        $service->create($configuration['input'], $this->admin->id);
        $input = $configuration['input'];
        $input['number'] = '  fv-1 ';
        try {
            $service->create($input, $this->admin->id);
            $this->fail('Debe detectar la identidad repetida.');
        } catch (ApiProblem $problem) {
            $this->assertSame('POSSIBLE_DUPLICATE_DOCUMENT', $problem->errorCode);
        }
        $this->assertSame(1, SourceDocument::count());
    }
    public function test_editing_a_balanced_proposal_cannot_change_the_invoice_receivable(): void
    {
        $configuration = $this->invoiceConfiguration();
        $documents = app(DocumentService::class);
        $entries = app(EntryService::class);
        $document = $documents->create($configuration['input'], $this->admin->id);
        $document = $documents->validate($document->id, $document->version, [], $this->admin->id);
        $entry = $documents->propose($document->id, $document->version, now('America/Caracas')->format('Y-m-d'), $this->invoiceAccounts(), $this->admin->id);
        $data = $entries->resource($entry);
        $data['lines'][0]['debit'] = '1150.00';
        $data['lines'][1]['credit'] = '990.00';
        $entry = $entries->edit($entry->id, $data, $entry->version, $this->admin->id);
        try {
            $entries->transition($entry->id, $entry->version, $this->admin->id, 'submit');
            $this->fail('Una propuesta balanceada no puede alterar el auxiliar de la factura.');
        } catch (ApiProblem $problem) {
            $this->assertSame('INVOICE_AUXILIARY_MISMATCH', $problem->errorCode);
        }
        $this->assertSame(0, OpenItem::count());
    }
    public function test_fiscal_export_keeps_formal_and_ordinary_books_and_their_cotejo_separate(): void
    {
        $fixture = $this->nativeSourceFixture();
        $documents = app(DocumentService::class);
        $native = $fixture['document'];
        $date = $fixture['config']['input']['fiscal_date'];
        $native = $documents->validate($native->id, $native->version,
            ['source_confirmed' => true, 'tax_components' => $fixture['config']['input']['tax_components']], $this->admin->id);
        $ordinaryEntry = $this->postPrepared(
            $documents->propose($native->id, $native->version, $date, $this->invoiceAccounts(), $this->admin->id),
            'fiscal-csv-ordinary');
        $controller = app(\Modules\Accounting\Http\Controllers\FiscalRegisterController::class);
        $writer = app(\Modules\Accounting\Services\FiscalRegisterCsv::class);
        $filters = ['from' => $date, 'to' => $date, 'side' => 'sales'];
        $export = function () use ($controller, $writer, $filters) {
            $request = \Illuminate\Http\Request::create('/tax/registers', 'GET', $filters);
            $register = $controller->index($request)['data'];
            $download = \Illuminate\Http\Request::create('/tax/registers/export', 'GET',
                [...$filters, 'review_token' => $register['review_token']]);
            $download->setUserResolver(fn() => $this->admin);
            $response = $controller->export($download, $writer);
            $csv = $response->getContent();
            $this->assertSame(hash('sha256', $csv), $response->headers->get('X-Accounting-Artifact-SHA256'));
            return [$register['sections'], $csv, $register['review_token']];
        };

        [$ordinary, $ordinaryCsv, $ordinaryToken] = $export();
        $this->assertSame(['ordinary'], array_column($ordinary, 'profile'));
        $this->assertSame($ordinaryEntry->id, $ordinary[0]['rows'][0]['ledger']['entries'][0]['entry_id']);
        $this->assertStringContainsString('IVA por alícuota', $ordinaryCsv);
        $this->assertStringContainsString('Cotejo contable', $ordinaryCsv);

        $period = ['from' => $date, 'to' => $date];
        $reports = app(ReportService::class);
        $trial = $reports->build('trial-balance', $period);
        $journal = $reports->build('journal', $period);
        $this->assertSame('1160.00', $ordinary[0]['totals']['total']);
        $this->assertSame('160.00', $ordinary[0]['totals']['vat']);
        $this->assertSame('1160.00', $journal['totals']['debit']);
        $this->assertSame('1160.00', $journal['totals']['credit']);

        $futureDate = (new \DateTimeImmutable($date))->modify('+1 year')->format('Y-m-d');
        $taxConfiguration = app(TaxConfigurationService::class);
        $futureRule = $taxConfiguration->createRule([
            'code' => 'IVA-FUTURO-LIBRO', 'name' => 'Regla futura del caso ficticio', 'tax' => 'IVA',
            'scenario' => 'invoice', 'rate_percent' => '17.00', 'effective_from' => $futureDate,
            'source_reference' => 'Cambio ficticio de prueba, sin vigencia tributaria real.',
        ], $this->admin->id);
        $taxConfiguration->approveRule($futureRule->id, $futureRule->version, $this->admin->id);
        $taxConfiguration->addProfile(['profile' => 'formal', 'effective_from' => $futureDate,
            'source_reference' => 'Perfil ficticio futuro para comprobar el corte histórico.',
            'details' => ['input_tax_treatment' => 'cost', 'spe' => false]], $this->admin->id);

        $this->assertSame([$ordinary, $ordinaryCsv, $ordinaryToken], $export());
        $trialAfter = $reports->build('trial-balance', $period);
        $this->assertSame($trial['totals'], $trialAfter['totals']);
        $this->assertSame($trial['rows'], $trialAfter['rows']);

        app(CompanyContext::class)->run($this->b, function () use ($date, $fixture, $documents, $export, $ordinaryEntry, $native, $controller, $writer, $filters, $ordinaryToken) {
            app(TaxConfigurationService::class)->addProfile(['profile' => 'formal',
                'effective_from' => substr($date, 0, 4) . '-01-01', 'source_reference' => 'Perfil formal en un caso ficticio.',
                'details' => ['input_tax_treatment' => 'cost', 'spe' => false]], $this->admin->id);
            $party = ThirdParty::create(['tax_id' => 'J-11111111-1', 'name' => 'Cliente del libro formal', 'kind' => 'customer']);
            $document = $documents->create([...$fixture['config']['input'], 'number' => $native->number,
                'third_party_id' => $party->id, 'amounts' => ['base' => '85', 'vat' => '0', 'other_taxes' => '0', 'total' => '85'],
                'tax_components' => []], $this->admin->id);
            $document = $documents->validate($document->id, $document->version, [], $this->admin->id);
            $entry = $this->postPrepared(
                $documents->propose($document->id, $document->version, $date, $this->invoiceAccounts(), $this->admin->id),
                'fiscal-csv-formal');
            [$formal, $formalCsv] = $export();
            $this->assertSame(['formal'], array_column($formal, 'profile'));
            $this->assertSame('85.00', $formal[0]['totals']['total']);
            $this->assertSame([$document->id], array_column($formal[0]['rows'], 'document_id'));
            $this->assertSame($entry->id, $formal[0]['rows'][0]['ledger']['entries'][0]['entry_id']);
            $this->assertNotSame($ordinaryEntry->id, $entry->id);
            $this->assertStringContainsString('Venta diaria', $formalCsv);
            $this->assertStringContainsString('Cotejo contable', $formalCsv);
            $this->assertStringNotContainsString('IVA por alícuota', $formalCsv);
            $this->assertStringNotContainsString('1160.00', $formalCsv);
            $request = \Illuminate\Http\Request::create('/tax/registers/export', 'GET',
                [...$filters, 'review_token' => $ordinaryToken]);
            $request->setUserResolver(fn() => $this->admin);
            try {
                $controller->export($request, $writer);
                $this->fail('La huella de otro libro no puede confirmar la descarga fiscal.');
            } catch (ApiProblem $problem) {
                $this->assertSame('FISCAL_REGISTER_CHANGED', $problem->errorCode);
            }
        });
    }

    public function test_a_fiscal_record_keeps_the_original_identity_after_the_party_changes(): void
    {
        $configuration = $this->invoiceConfiguration();
        $documents = app(DocumentService::class);
        $document = $documents->create($configuration['input'], $this->admin->id);
        $documents->validate($document->id, $document->version, [], $this->admin->id);
        $configuration['party']->name = 'Nombre actualizado después de la validación';
        $configuration['party']->save();
        $record = FiscalRecord::where('source_document_id', $document->id)->firstOrFail();
        $this->assertSame('Contraparte ficticia', $record->rule_snapshot['document']['party']['name']);
        $this->assertSame('FV-000001', $record->rule_snapshot['document']['number']);
    }
    public function test_revalidation_revokes_approval_and_regeneration_keeps_the_prior_evidence(): void
    {
        $configuration = $this->invoiceConfiguration();
        $documents = app(DocumentService::class);
        $entries = app(EntryService::class);
        $document = $documents->create($configuration['input'], $this->admin->id);
        $document = $documents->validate($document->id, $document->version, [], $this->admin->id);
        $entry = $documents->propose($document->id, $document->version, now('America/Caracas')->format('Y-m-d'), $this->invoiceAccounts(), $this->admin->id);
        $entry = $entries->transition($entry->id, $entry->version, $this->admin->id, 'submit');
        $entry = $entries->transition($entry->id, $entry->version, $this->admin->id, 'approve', 'Autocontrol del caso de regeneración.');
        $document = $documents->validate($document->id, $document->fresh()->version, ['tax_explanation' => 'Aclaración posterior de la clasificación del caso.'], $this->admin->id);
        $this->assertNull($entry->fresh()->approved_version);
        $this->assertSame('observed', $entry->fresh()->status);
        try {
            $documents->propose($document->id, $document->version, now('America/Caracas')->format('Y-m-d'), $this->invoiceAccounts(), $this->admin->id);
            $this->fail('No debe descartar silenciosamente la propuesta anterior.');
        } catch (ApiProblem $problem) {
            $this->assertSame('PROPOSAL_REPLACEMENT_REQUIRED', $problem->errorCode);
        }
        $replacement = $documents->propose($document->id, $document->version, now('America/Caracas')->format('Y-m-d'), $this->invoiceAccounts(), $this->admin->id, ['replace_existing' => true, 'reason' => 'Regeneración explícita por aclaración de la revisión fiscal.']);
        $this->assertSame($entry->id, $replacement->id);
        $this->assertSame('draft', $replacement->status);
        $this->assertEquals($document->metadata['validation'], $replacement->rule_snapshot);
        $this->assertSame(1, FiscalRecord::where('status', 'validated')->count());
        $this->assertSame(1, FiscalRecord::where('status', 'superseded')->count());
        $this->assertSame(1, \Modules\Accounting\Models\AuditEvent::where('action', 'entry.proposal_regenerated')->count());
    }
    public function test_a_later_editor_cannot_approve_their_own_preparation_in_separate_mode(): void
    {
        $this->a->approval_mode = 'separate';
        $this->a->save();
        $editor = DB::table('users')->insertGetId(['name' => 'Editor ficticio', 'email' => Str::uuid() . '@example.invalid', 'password' => password_hash('Prueba aislada', PASSWORD_BCRYPT), 'created_at' => now(), 'updated_at' => now()]);
        $entries = app(EntryService::class);
        $entry = $this->draft();
        $entry = $entries->edit($entry->id, $entries->resource($entry), $entry->version, $editor);
        $entry = $entries->transition($entry->id, $entry->version, $editor, 'submit');
        try {
            $entries->transition($entry->id, $entry->version, $editor, 'approve', 'La versión fue preparada por este editor.');
            $this->fail('La separación debe considerar al último preparador.');
        } catch (ApiProblem $problem) {
            $this->assertSame('SEPARATE_APPROVAL_REQUIRED', $problem->errorCode);
        }
        $this->assertSame('review', $entry->fresh()->status);
    }
    public function test_a_sales_note_cannot_be_applied_to_a_purchase_invoice(): void
    {
        $configuration = $this->invoiceConfiguration();
        $documents = app(DocumentService::class);
        $invoice = $documents->create([...$configuration['input'], 'kind' => 'purchase_invoice'], $this->admin->id);
        $note = $documents->create([...$configuration['input'], 'kind' => 'sale_credit_note', 'number' => 'NC-1', 'related_document_id' => $invoice->id], $this->admin->id);
        try {
            $documents->validate($note->id, $note->version, [], $this->admin->id);
            $this->fail('Debe respetar el tipo de factura afectada.');
        } catch (ApiProblem $problem) {
            $this->assertSame('RELATED_DOCUMENT_REQUIRED', $problem->errorCode);
        }
    }
    /** @dataProvider documentNoteTypes */
    public function test_document_note_posts_and_reverses_its_invoice_effect(string $side, string $operation): void
    {
        $setup = $this->invoiceConfiguration();
        $purchase = $side === 'purchase';
        $credit = $operation === 'credit';
        $input = [...$setup['input'], 'kind' => $side . '_invoice'];
        $accounts = $this->invoiceAccounts();
        if ($purchase) {
            $chart = Account::get()->keyBy('code');
            $accounts = [...$accounts, 'counterparty' => $chart['2.1.01']->id, 'base' => $chart['5.1']->id, 'vat' => $chart['1.1.04']->id];
        }
        $documents = app(DocumentService::class);
        $invoice = $documents->create($input, $this->admin->id);
        $invoice = $documents->validate($invoice->id, $invoice->version, [], $this->admin->id);
        $date = $input['issue_date'];
        $original = $this->postPrepared($documents->propose($invoice->id, $invoice->version, $date, $accounts, $this->admin->id), 'note-test-invoice');
        $debt = OpenItem::where('source_document_id', $invoice->id)->firstOrFail();
        $note = $documents->create([...$input, 'kind' => $side . '_' . $operation . '_note', 'number' => 'NOTA-1',
            'related_document_id' => $invoice->id, 'amounts' => ['base' => '100', 'vat' => '16', 'total' => '116'],
            'tax_components' => [['tax' => 'IVA', 'rule_id' => $setup['rule']->id, 'base' => '100', 'amount' => '16']]], $this->admin->id);
        $note = $documents->validate($note->id, $note->version, [], $this->admin->id);
        $draft = $documents->propose($note->id, $note->version, $date, $accounts, $this->admin->id);
        $this->assertSame($invoice->id, $draft->metadata['financial_effect']['invoice_id']);
        $this->assertSame('1160.000000000000', $debt->fresh()->remaining_original);
        $posted = $this->postPrepared($draft, 'note-test-note');
        $this->assertFiscalNoteTotal($note, $credit ? '-116' : '116');
        $direction = $credit === $purchase ? 'debit' : 'credit';
        $this->assertSame('116.00000000', $posted->lines()->where('account_id', $accounts['counterparty'])->firstOrFail()->{$direction});
        $this->assertSame($credit ? '1044.000000000000' : '1160.000000000000', $debt->fresh()->remaining_original);
        if (!$credit) {
            $addition = OpenItem::where('source_document_id', $note->id)->firstOrFail();
            $this->assertSame('116.000000000000', $addition->remaining_original);
            $this->assertSame($posted->id, $addition->origin_entry_id);
        }
        $this->assertFalse(JournalEntry::forSabPaymentReconciliation()->whereKey($posted->id)->exists());
        $entries = app(EntryService::class);
        try {
            $entries->prepareReversal($original->id, $date, 'Se requiere resolver la nota antes de corregir.', $this->admin->id);
            $this->fail('La factura conserva efectos de nota dependientes.');
        } catch (ApiProblem $error) {
            $this->assertSame('INVOICE_HAS_POSTED_NOTES', $error->errorCode);
        }
        $reversal = $entries->prepareReversal($posted->id, $date, 'Reverso ficticio de la nota contabilizada.', $this->admin->id);
        $this->postPrepared($reversal, 'note-test-reverse');
        $this->assertSame('1160.000000000000', $debt->fresh()->remaining_original);
        $this->assertSame(1, OpenItem::where('status', 'open')->count());
    }

    public static function documentNoteTypes(): array
    {
        return [
            'crédito de venta' => ['sale', 'credit'], 'débito de venta' => ['sale', 'debit'],
            'crédito de compra' => ['purchase', 'credit'], 'débito de compra' => ['purchase', 'debit'],
        ];
    }

    public function test_document_credit_note_preserves_foreign_exchange_and_credit_after_collection(): void
    {
        $setup = $this->invoiceConfiguration();
        $support = ['rate_reason' => 'Liquidación simulada con su tasa histórica documentada.'];
        $input = [...$setup['input'], 'currency' => 'USD', 'exchange_rate' => '40', 'exchange_source' => 'Fuente ficticia de tasa',
            'rate_evidence_reference' => 'Soporte de medición ficticia del día.'];
        $accounts = $this->invoiceAccounts();
        $documents = app(DocumentService::class);
        $invoice = $documents->create($input, $this->admin->id);
        $invoice = $documents->validate($invoice->id, $invoice->version, $support, $this->admin->id);
        $date = $input['issue_date'];
        $this->postPrepared($documents->propose($invoice->id, $invoice->version, $date, $accounts, $this->admin->id), 'note-fx-invoice');
        $debt = OpenItem::where('source_document_id', $invoice->id)->firstOrFail();
        $payment = app(\Modules\Accounting\Services\SettlementService::class)->prepare($this->settlementInput($debt, '1100', 'COBRO-NOTA'), $this->admin->id);
        $this->postPrepared($payment, 'note-fx-receipt');
        $note = $documents->create([...$input, 'kind' => 'sale_credit_note', 'number' => 'NOTA-FX', 'exchange_rate' => '45',
            'related_document_id' => $invoice->id, 'amounts' => ['base' => '100', 'vat' => '16', 'total' => '116'],
            'tax_components' => [['tax' => 'IVA', 'rule_id' => $setup['rule']->id, 'base' => '100', 'amount' => '16']]], $this->admin->id);
        $note = $documents->validate($note->id, $note->version, $support, $this->admin->id);
        $posted = $this->postPrepared($documents->propose($note->id, $note->version, $date, $accounts, $this->admin->id), 'note-fx-credit');
        $this->assertFiscalNoteTotal($note, '-5220');
        $credit = OpenItem::where('source_document_id', $note->id)->firstOrFail();
        $this->assertSame('settled', $debt->fresh()->status);
        $this->assertSame('credit', $credit->nature);
        $this->assertSame('56.000000000000', $credit->remaining_original);
        $this->assertSame('2520.00000000', $credit->remaining_book);
        $gain = Account::where('auxiliary', 'exchange_gain')->firstOrFail();
        $this->assertSame('300.00000000', $posted->lines()->where('account_id', $gain->id)->firstOrFail()->credit);
    }

    private function assertFiscalNoteTotal(SourceDocument $note, string $total): void
    {
        $record = FiscalRecord::where('source_document_id', $note->id)->where('status', 'validated')->firstOrFail();
        $evidence = app(\Modules\Accounting\Services\FiscalRegisterLedger::class)->evidence([[
            'id' => $record->id,
            'document_id' => $note->id,
            'status' => $record->status,
            'kind' => $note->kind,
            'number' => $note->number,
            'rule_snapshot' => $record->rule_snapshot,
            ...$record->projectedAmounts(),
        ]])[$record->id];
        $this->assertTrue(\Brick\Math\BigDecimal::of($total)->isEqualTo($record->projectedAmounts()['amounts_ves_exact']['total']));
        $comparison = $evidence['entries'][0]['amount_comparison'];
        $this->assertSame('matched', $comparison['status'], json_encode($comparison));
        $this->assertTrue(\Brick\Math\BigDecimal::of($total)->isEqualTo($comparison['fields']['total']['posted_ves']));
        $this->assertSame('snapshot_linked', $evidence['status']);
    }

    public function test_native_sales_note_rechecks_the_affected_invoice_before_posting(): void
    {
        $fixture = $this->nativeSourceFixture();
        $documents = app(DocumentService::class);
        $reader = app(\Modules\Accounting\Services\SabSourceReader::class);
        $invoice = $fixture['document'];
        $vat = fn(string $base, string $amount) => ['tax' => 'IVA', 'rule_id' => $fixture['config']['rule']->id, 'base' => $base, 'amount' => $amount];
        $invoice = $documents->validate($invoice->id, $invoice->version,
            ['source_confirmed' => true, 'tax_components' => [$vat('1000', '160')]], $this->admin->id);
        $date = $invoice->issue_date->format('Y-m-d');
        $this->postPrepared($documents->propose($invoice->id, $invoice->version, $date, $this->invoiceAccounts(), $this->admin->id), 'native-invoice-for-note');
        $native = (array) DB::table('documents')->where('id', $fixture['id'])->first();
        unset($native['id']);
        $noteId = DB::table('documents')->insertGetId([...$native, 'number' => $native['number'] + 1,
            'document_type_id' => '07', 'total' => '116', 'total_value' => '100', 'total_igv' => '16', 'total_taxes' => '16']);
        DB::table('notes')->insert(['document_id' => $noteId, 'affected_document_id' => $fixture['id']]);
        $note = $reader->receive('sales', $noteId, $this->admin->id)['data'];
        $note = $documents->validate($note->id, $note->version,
            ['source_confirmed' => true, 'related_document_id' => $invoice->id, 'tax_components' => [$vat('100', '16')]], $this->admin->id);
        $this->assertSame((string) $fixture['id'], $note->metadata['validation']['note_relation']['native_invoice_id']);
        $entry = $documents->propose($note->id, $note->version, $date, $this->invoiceAccounts(), $this->admin->id);
        $entries = app(EntryService::class);
        $entry = $entries->transition($entry->id, $entry->version, $this->admin->id, 'submit');
        $entry = $entries->transition($entry->id, $entry->version, $this->admin->id, 'approve', 'Autocontrol explícito para la nota ficticia en SAB.');
        DB::table('notes')->where('document_id', $noteId)->update(['note_type' => 'debit']);
        try {
            $entries->post($entry->id, $entry->version, $this->admin->id, 'native-note-reject-type');
            $this->fail('El tipo de la fila de SAB debe coincidir con el documento recibido.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NOTE_NATIVE_TYPE_CHANGED', $problem->errorCode);
        }
        DB::table('notes')->where('document_id', $noteId)->update(['note_type' => 'credit', 'affected_document_id' => $noteId]);
        try {
            $entries->post($entry->id, $entry->version, $this->admin->id, 'native-note-reject-drift');
            $this->fail('El cambio de la factura afectada invalida la preparación aprobada.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NOTE_NATIVE_RELATION_CHANGED', $problem->errorCode);
        }
        $this->assertNull($entry->fresh()->posted_at);
        $this->assertSame('1160.000000000000', OpenItem::where('source_document_id', $invoice->id)->firstOrFail()->remaining_original);
        $taxId = DB::table('documents')->insertGetId([...$native, 'number' => $native['number'] + 2,
            'document_type_id' => '08', 'total' => '116', 'total_value' => '100', 'total_igv' => '16', 'total_taxes' => '16']);
        DB::table('notes')->insert(['document_id' => $taxId, 'affected_document_id' => $fixture['id'],
            'note_type' => 'debit', 'note_debit_type_id' => 'IGTF']);
        $taxNote = $reader->receive('sales', $taxId, $this->admin->id)['data'];
        $taxNote = $documents->validate($taxNote->id, $taxNote->version,
            ['source_confirmed' => true, 'related_document_id' => $invoice->id, 'tax_components' => [$vat('100', '16')]], $this->admin->id);
        $this->assertSame('igtf', $taxNote->metadata['validation']['note_relation']['native_purpose']);
        try {
            $documents->propose($taxNote->id, $taxNote->version, $date, $this->invoiceAccounts(), $this->admin->id);
            $this->fail('Una nota de IGTF no debe crear otra deuda comercial.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NOTE_TAX_EFFECT_REQUIRED', $problem->errorCode);
        }
        $this->assertFalse(JournalEntry::where('source_document_id', $taxNote->id)->exists());
    }

    public function test_document_note_and_invoice_reversal_follow_the_effective_date_of_prior_reversals(): void
    {
        $year = now('America/Caracas')->year;
        \Illuminate\Support\Facades\Date::setTestNow($year . '-03-10 10:00:00');
        try {
            $setup = $this->invoiceConfiguration();
            $input = $setup['input'];
            $accounts = $this->invoiceAccounts();
            $documents = app(DocumentService::class);
            $entries = app(EntryService::class);
            $invoice = $documents->create($input, $this->admin->id);
            $invoice = $documents->validate($invoice->id, $invoice->version, [], $this->admin->id);
            $original = $this->postPrepared($documents->propose($invoice->id, $invoice->version, $input['issue_date'], $accounts, $this->admin->id), 'note-date-invoice');
            $noteInput = [...$input, 'related_document_id' => $invoice->id, 'amounts' => ['base' => '100', 'vat' => '16', 'total' => '116'],
                'tax_components' => [['tax' => 'IVA', 'rule_id' => $setup['rule']->id, 'base' => '100', 'amount' => '16']]];
            $debit = $documents->create([...$noteInput, 'kind' => 'sale_debit_note', 'number' => 'ND-FECHA'], $this->admin->id);
            $debit = $documents->validate($debit->id, $debit->version, [], $this->admin->id);
            $posted = $this->postPrepared($documents->propose($debit->id, $debit->version, $input['issue_date'], $accounts, $this->admin->id), 'note-date-debit');
            \Illuminate\Support\Facades\Date::setTestNow($year . '-03-25 10:00:00');
            $reverse = $entries->prepareReversal($posted->id, $year . '-03-25', 'Reverso de nota de la prueba contable.', $this->admin->id);
            $this->postPrepared($reverse, 'note-date-reverse');
            $totals = app(ReportService::class)->build('open-items', ['to' => $year . '-03-24']);
            $this->assertSame('1276.00', $totals['totals']['receivable']);
            try {
                $entries->prepareReversal($original->id, $year . '-03-24', 'El reverso previo dejaría una nota vigente.', $this->admin->id);
                $this->fail('La factura no puede reversarse antes del reverso de su nota.');
            } catch (ApiProblem $problem) {
                $this->assertSame('INVOICE_HAS_POSTED_NOTES', $problem->errorCode);
            }
            $credit = $documents->create([...$noteInput, 'kind' => 'sale_credit_note', 'number' => 'NC-FECHA'], $this->admin->id);
            $credit = $documents->validate($credit->id, $credit->version, [], $this->admin->id);
            try {
                $documents->propose($credit->id, $credit->version, $year . '-03-24', $accounts, $this->admin->id);
                $this->fail('El nuevo efecto respeta las fechas de las notas y sus reversos.');
            } catch (ApiProblem $problem) {
                $this->assertSame('NOTE_BEFORE_ACTIVITY', $problem->errorCode);
            }
        } finally {
            \Illuminate\Support\Facades\Date::setTestNow();
        }
    }
    public function test_future_tax_rule_cannot_validate_a_current_document(): void
    {
        $configuration = $this->invoiceConfiguration();
        $service = app(TaxConfigurationService::class);
        $future = $service->createRule(['code' => 'IVA-FUTURO', 'name' => 'Supuesto futuro ficticio', 'tax' => 'IVA', 'scenario' => 'invoice', 'rate_percent' => '16.00', 'effective_from' => now()->addYear()->format('Y-m-d'), 'source_reference' => 'Caso futuro de pruebas aisladas.'], $this->admin->id);
        $future = $service->approveRule($future->id, $future->version, $this->admin->id);
        $input = $configuration['input'];
        $input['tax_components'][0]['rule_id'] = $future->id;
        $document = app(DocumentService::class)->create($input, $this->admin->id);
        try {
            app(DocumentService::class)->validate($document->id, $document->version, [], $this->admin->id);
            $this->fail('La regla no tiene vigencia actual.');
        } catch (ApiProblem $problem) {
            $this->assertSame('RULE_NOT_EFFECTIVE', $problem->errorCode);
        }
        $this->assertSame(0, FiscalRecord::count());
    }
    public function test_future_profile_does_not_rewrite_a_validated_document(): void
    {
        $configuration = $this->invoiceConfiguration();
        $service = app(DocumentService::class);
        $document = $service->create($configuration['input'], $this->admin->id);
        $document = $service->validate($document->id, $document->version, [], $this->admin->id);
        app(TaxConfigurationService::class)->addProfile(['profile' => 'formal', 'effective_from' => now()->addYear()->startOfYear()->format('Y-m-d'), 'source_reference' => 'Notificación ficticia futura de pruebas.', 'details' => ['input_tax_treatment' => 'cost', 'spe' => false]], $this->admin->id);
        $this->assertSame('ordinary', $document->fresh()->metadata['validation']['profile']['profile']);
        $this->assertSame($configuration['profile']->id, $document->fresh()->metadata['validation']['profile']['id']);
    }
    public function test_global_zero_igtf_rule_requires_explicit_conditions(): void
    {
        $service = app(TaxConfigurationService::class);
        $rule = $service->createRule(['code' => 'IGTF-CERO', 'name' => 'Regla insuficiente de prueba', 'tax' => 'IGTF', 'scenario' => 'general', 'rate_percent' => '0.00', 'effective_from' => now()->startOfYear()->format('Y-m-d'), 'source_reference' => 'Caso de rechazo, no configuración tributaria.'], $this->admin->id);
        try {
            $service->approveRule($rule->id, $rule->version, $this->admin->id);
            $this->fail('Debe delimitar el supuesto.');
        } catch (ApiProblem $problem) {
            $this->assertSame('CONDITIONAL_IGTF_REQUIRED', $problem->errorCode);
        }
    }
    public function test_changed_source_blocks_posting_of_an_approved_version(): void
    {
        $configuration = $this->invoiceConfiguration();
        $documents = app(DocumentService::class);
        $source = $documents->create($configuration['input'], $this->admin->id);
        $source = $documents->validate($source->id, $source->version, [], $this->admin->id);
        $s = app(EntryService::class);
        $e = $documents->propose($source->id, $source->version, now('America/Caracas')->format('Y-m-d'), $this->invoiceAccounts(), $this->admin->id);
        $e = $s->transition($e->id, $e->version, $this->admin->id, 'submit');
        $e = $s->transition($e->id, $e->version, $this->admin->id, 'approve', 'Autocontrol del caso de prueba.');
        $source->source_revision = 2;
        $source->status = 'changed';
        $source->save();
        try {
            $s->post($e->id, $e->version, $this->admin->id, 'source-revalidation-test');
            $this->fail('Debe exigir validar la nueva versión de origen.');
        } catch (ApiProblem $problem) {
            $this->assertSame('SOURCE_REVALIDATION_REQUIRED', $problem->errorCode);
            $this->assertNull(JournalEntry::findOrFail($e->id)->posted_at);
        }
    }
    public function test_source_evidence_cannot_be_rewritten(): void
    {
        $source = $this->source();
        $version = SourceVersion::create(['source_document_id' => $source->id, 'revision' => 1, 'snapshot' => ['total' => '100.00'], 'hash' => hash('sha256', '100.00')]);
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('accounting_source_versions')->where('id', $version->id)->update(['snapshot' => json_encode(['total' => '1.00'])]);
    }
    public function test_foreign_currency_conversion_must_match_the_book(): void
    {
        $e = $this->draft();
        JournalLine::where('journal_entry_id', $e->id)->update(['original_currency' => 'USD', 'original_amount' => '1.00', 'exchange_rate' => '99.00']);
        try {
            app(EntryService::class)->transition($e->id, $e->version, $this->admin->id, 'submit');
            $this->fail('Debe detectar la conversión inconsistente.');
        } catch (ApiProblem $problem) {
            $this->assertSame('CONVERSION_MISMATCH', $problem->errorCode);
        }
    }
    private function allowConflictEditing(): void
    {
        DB::table('accounting_memberships')->where('company_id', $this->a->id)->where('user_id', $this->admin->id)->update(['roles' => json_encode(['accountant'])]);
    }
    public function test_operation_receipts_preserve_decimal_text_and_scope(): void
    {
        $service = app(\Modules\Accounting\Services\OperationService::class);
        $payload = ['amount' => '9007199254740993.120000000001'];
        $service->execute($this->admin->id, 'offline.sync', 'receipt-decimal-001', $payload, fn() => ['amount' => $payload['amount']]);
        $receipt = $service->status($this->admin->id, 'offline.sync', 'receipt-decimal-001');
        $this->assertSame('confirmed', $receipt['status']);
        $this->assertSame($payload, $receipt['request']);
        $this->assertSame($payload, $receipt['result']);
        $this->assertSame('not_found', $service->status($this->admin->id + 1000, 'offline.sync', 'receipt-decimal-001')['status']);
        app(CompanyContext::class)->set($this->b);
        $this->assertSame('not_found', $service->status($this->admin->id, 'offline.sync', 'receipt-decimal-001')['status']);
    }
    public function test_cancelled_identity_rejects_a_late_execution(): void
    {
        $service = app(\Modules\Accounting\Services\OperationService::class);
        $one = $service->cancel($this->admin->id, 'offline.sync', 'cancel-before-send-001', 'Se revisará otra versión antes de enviar.');
        $two = $service->cancel($this->admin->id, 'offline.sync', 'cancel-before-send-001', 'Segundo intento de la misma cancelación.');
        $this->assertSame('cancelled', $one['status']);
        $this->assertSame($one, $two);
        $this->assertSame(1, DB::table('accounting_audit_events')->where('company_id', $this->a->id)->where('action', 'operation.cancelled')->count());
        try {
            $service->execute($this->admin->id, 'offline.sync', 'cancel-before-send-001', ['amount' => '1.00'], function () { $this->fail('Un envío cancelado no debe ejecutarse.'); });
            $this->fail('Se esperaba una identidad cancelada.');
        } catch (ApiProblem $problem) {
            $this->assertSame('OPERATION_CANCELLED', $problem->errorCode);
        }
    }
    public function test_cancelling_an_already_confirmed_operation_returns_its_receipt(): void
    {
        $service = app(\Modules\Accounting\Services\OperationService::class);
        $result = $service->execute($this->admin->id, 'offline.sync', 'confirmed-before-cancel-001', ['amount' => '0.30'], fn() => ['id' => 'fictitious-result']);
        $receipt = $service->cancel($this->admin->id, 'offline.sync', 'confirmed-before-cancel-001', 'El cliente perdió la respuesta del envío.');
        $this->assertSame('confirmed', $receipt['status']);
        $this->assertSame($result, $receipt['result']);
        $this->assertSame(0, DB::table('accounting_audit_events')->where('company_id', $this->a->id)->where('action', 'operation.cancelled')->count());
    }
    public function test_legacy_operation_hashes_continue_to_replay(): void
    {
        $payload = ['amount' => '0.100000000000', 'version' => 1];
        \Modules\Accounting\Models\OperationResult::create(['user_id' => $this->admin->id, 'action' => 'offline.sync', 'operation_key' => 'legacy-replay-001', 'state' => 'confirmed', 'content_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), 'result' => ['legacy' => true]]);
        $result = app(\Modules\Accounting\Services\OperationService::class)->execute($this->admin->id, 'offline.sync', 'legacy-replay-001', $payload, function () { $this->fail('Una confirmación anterior no debe ejecutarse de nuevo.'); });
        $this->assertSame(['legacy' => true], $result);
    }
    public function test_operation_cancellation_cannot_be_reopened_in_the_database(): void
    {
        app(\Modules\Accounting\Services\OperationService::class)->cancel($this->admin->id, 'offline.sync', 'immutable-cancel-001', 'Conservar la decisión y bloquear el envío anterior.');
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('accounting_operation_results')->where('company_id', $this->a->id)->where('operation_key', 'immutable-cancel-001')->update(['state' => 'pending']);
    }
    public function test_a_local_identity_cannot_create_two_journal_entries(): void
    {
        $source = $this->draft();
        $service = app(EntryService::class);
        $data = ['accounting_date' => $source->accounting_date->format('Y-m-d'), 'concept' => 'Identidad local de prueba', 'local_id' => (string) Str::uuid(), 'lines' => $service->resource($source)['lines']];
        $first = $service->create($data, $this->admin->id);
        try {
            $service->create($data, $this->admin->id);
            $this->fail('Una identidad local repetida debe exigir comparación.');
        } catch (ApiProblem $problem) {
            $this->assertSame('LOCAL_ENTRY_EXISTS', $problem->errorCode);
            $this->assertSame($first->id, $problem->details['current']['id']);
        }
        $this->assertSame(1, JournalEntry::where('local_id', $data['local_id'])->count());
    }
    public function test_entry_conflict_resolution_keeps_alternatives_and_invalidates_approval(): void
    {
        $this->allowConflictEditing();
        $entry = $this->approved();
        $original = app(EntryService::class)->resource($entry);
        $local = ['accounting_date' => $entry->accounting_date->format('Y-m-d'), 'concept' => 'Versión local revisada expresamente', 'lines' => $original['lines']];
        $local['lines'][0]['debit'] = '9007199254740993.12';
        $local['lines'][1]['credit'] = '9007199254740993.12';
        $input = ['base_version' => 1, 'decision' => 'apply_local', 'reason' => 'El contador contrastó los soportes de ambas versiones.', 'local' => $local];
        $service = app(\Modules\Accounting\Services\ConflictService::class);
        $result = $service->entry($this->admin->id, $entry->id, $entry->version, $input, 'entry-resolution-001');
        $replay = $service->entry($this->admin->id, $entry->id, $entry->version, $input, 'entry-resolution-001');
        $this->assertEquals($result, $replay);
        $this->assertSame($result['entity']['total_debit'], $replay['entity']['total_debit']);
        $this->assertSame('draft', $result['entity']['status']);
        $this->assertNull($result['entity']['approved_by']);
        $this->assertSame($entry->version + 1, $result['entity']['version']);
        $this->assertSame('9007199254740993.12000000', $result['entity']['total_debit']);
        $audit = json_decode(DB::table('accounting_audit_events')->where('id', $result['resolution']['id'])->value('payload'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('100.00000000', $audit['server_before']['total_debit']);
        $this->assertSame('9007199254740993.12', $audit['local_reported']['lines'][0]['debit']);
        $this->assertSame('9007199254740993.12000000', $audit['server_after']['total_debit']);
        $this->assertSame(1, DB::table('accounting_audit_events')->where('company_id', $this->a->id)->where('action', 'entry.conflict_resolved')->count());
    }
    public function test_resolution_does_not_overwrite_a_new_change_after_comparison(): void
    {
        $this->allowConflictEditing();
        $entry = $this->draft();
        $service = app(EntryService::class);
        $local = ['accounting_date' => $entry->accounting_date->format('Y-m-d'), 'concept' => 'Alternativa local conservada', 'lines' => $service->resource($entry)['lines']];
        $remote = $service->edit($entry->id, [...$local, 'concept' => 'Cambio remoto posterior'], 1, $this->admin->id);
        try {
            app(\Modules\Accounting\Services\ConflictService::class)->entry($this->admin->id, $entry->id, 1, ['base_version' => 1, 'decision' => 'apply_local', 'reason' => 'Decisión basada en una versión que ya cambió.', 'local' => $local], 'stale-resolution-001');
            $this->fail('Una decisión desactualizada debe rechazarse.');
        } catch (ApiProblem $problem) {
            $this->assertSame('VERSION_CONFLICT', $problem->errorCode);
            $this->assertSame(412, $problem->status);
        }
        $this->assertSame('Cambio remoto posterior', JournalEntry::findOrFail($entry->id)->concept);
        $this->assertSame($remote->version, JournalEntry::findOrFail($entry->id)->version);
        $this->assertSame(0, \Modules\Accounting\Models\OperationResult::where('operation_key', 'stale-resolution-001')->count());
    }
    public function test_read_only_user_can_preserve_the_server_version_without_editing_a_posted_entry(): void
    {
        $entry = $this->approved();
        app(EntryService::class)->post($entry->id, $entry->version, $this->admin->id, 'posted-before-resolution-001');
        $entry = $entry->fresh();
        DB::table('accounting_memberships')->where('company_id', $this->a->id)->where('user_id', $this->admin->id)->update(['roles' => json_encode(['viewer'])]);
        $result = app(\Modules\Accounting\Services\ConflictService::class)->entry($this->admin->id, $entry->id, $entry->version, ['base_version' => 1, 'decision' => 'keep_server', 'reason' => 'Se conserva el asiento ya contabilizado en SAB.', 'local' => ['concept' => 'Captura incompleta', 'lines' => []]], 'keep-posted-version-001');
        $this->assertSame($entry->version, $result['entity']['version']);
        $this->assertNotNull($result['entity']['posted_at']);
        $this->assertSame('keep_server', $result['resolution']['decision']);
    }
    public function test_document_resolution_preserves_twelve_decimal_places(): void
    {
        $this->allowConflictEditing();
        $date = now('America/Caracas')->format('Y-m-d');
        $input = ['kind' => 'sale_invoice', 'number' => 'DOC-ORIGINAL', 'issue_date' => $date, 'fiscal_date' => $date, 'currency' => 'VES', 'exchange_rate' => '1', 'exchange_date' => $date, 'amounts' => ['base' => '100', 'vat' => '0', 'other_taxes' => '0', 'total' => '100']];
        $service = app(DocumentService::class);
        $document = $service->create($input, $this->admin->id);
        $document = $service->edit($document->id, [...$input, 'number' => 'DOC-REMOTO'], 1, $this->admin->id);
        $local = [...$input, 'number' => 'DOC-LOCAL', 'amounts' => ['base' => '9007199254740993.120000000001', 'vat' => '0', 'other_taxes' => '0', 'total' => '9007199254740993.120000000001']];
        $result = app(\Modules\Accounting\Services\ConflictService::class)->document($this->admin->id, $document->id, 2, ['base_version' => 1, 'decision' => 'apply_local', 'reason' => 'Se contrastó la captura local con el soporte manual.', 'local' => $local], 'document-resolution-001');
        $this->assertSame(3, $result['entity']['version']);
        $this->assertSame('DOC-LOCAL', $result['entity']['number']);
        $this->assertSame('9007199254740993.120000000001', $result['entity']['amounts']['total']);
        $this->assertSame(3, SourceVersion::where('source_document_id', $document->id)->count());
    }

    private function localSelectionPacket(string $clientId): array
    {
        $selected = (string) Str::uuid();
        $other = (string) Str::uuid();
        $decision = (string) Str::uuid();
        $result = (string) Str::uuid();
        return ['schema' => 1, 'tip_id' => $decision, 'draft_id' => $result, 'decisions' => [[
            'id' => $decision, 'kind' => 'entry', 'client_id' => $clientId, 'selected_id' => $selected, 'result_id' => $result,
            'reason' => 'El contador revisó ambas alternativas locales antes de enviar.', 'reported_at' => now()->toIso8601String(), 'previous_ids' => [],
            'variants' => [
                ['id' => $selected, 'revision' => 2, 'base_version' => null, 'server_id' => null, 'entry' => ['concept' => 'Alternativa elegida', 'lines' => [['debit' => '9007199254740993.12345678', 'credit' => '0']]]],
                ['id' => $other, 'revision' => 1, 'base_version' => null, 'server_id' => null, 'entry' => ['concept' => 'Alternativa conservada', 'lines' => [['debit' => '0.100000000000', 'credit' => '0']]]],
            ],
        ]]];
    }
    public function test_local_selection_audit_preserves_reported_alternatives_without_moving_balances(): void
    {
        $entry = $this->draft();
        $client = (string) Str::uuid();
        $service = app(\Modules\Accounting\Services\LocalSelectionService::class);
        $packet = $service->validate($this->localSelectionPacket($client), 'entry', $client);
        $first = $service->record($this->admin->id, $packet, 'entry', $entry->id);
        $again = $service->record($this->admin->id, $service->validate($packet, 'entry', $client), 'entry', $entry->id);
        $this->assertEquals($first, $again);
        $this->assertSame(1, DB::table('accounting_audit_events')->where('action', 'offline.alternative_selected')->where('company_id', $this->a->id)->count());
        $payload = json_decode(DB::table('accounting_audit_events')->where('id', $first[0]['audit_id'])->value('payload'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('client_reported', $payload['evidence_origin']);
        $this->assertSame('9007199254740993.12345678', $payload['reported_decision']['variants'][0]['entry']['lines'][0]['debit']);
        $this->assertSame('0.100000000000', $payload['reported_decision']['variants'][1]['entry']['lines'][0]['debit']);
        $this->assertSame('100.00000000', $entry->fresh()->total_debit);
        $this->assertSame('draft', $entry->fresh()->status);
    }
    public function test_local_selection_identity_cannot_be_reused_for_changed_evidence_or_another_entry(): void
    {
        $one = $this->draft();
        $two = $this->draft();
        $client = (string) Str::uuid();
        $service = app(\Modules\Accounting\Services\LocalSelectionService::class);
        $packet = $service->validate($this->localSelectionPacket($client), 'entry', $client);
        $service->record($this->admin->id, $packet, 'entry', $one->id);
        foreach (['changed', 'other_entry'] as $scenario) {
            $copy = $packet;
            if ($scenario === 'changed') {
                $copy['decisions'][0]['reason'] = 'Un motivo modificado con la misma identidad no reemplaza la evidencia.';
            }
            try {
                $service->record($this->admin->id, $copy, 'entry', $scenario === 'changed' ? $one->id : $two->id);
                $this->fail('La decisión anterior no debe reemplazarse ni aplicarse a otra identidad.');
            } catch (ApiProblem $problem) {
                $this->assertSame('IDEMPOTENCY_CONFLICT', $problem->errorCode);
            }
        }
    }
    public function test_local_selection_rejects_missing_or_circular_history_and_mixed_lineages(): void
    {
        $client = (string) Str::uuid();
        $service = app(\Modules\Accounting\Services\LocalSelectionService::class);
        foreach (['missing', 'cycle', 'lineage', 'selected', 'tip'] as $scenario) {
            $packet = $this->localSelectionPacket($client);
            $packet['decisions'][0]['previous_ids'] = match ($scenario) { 'missing' => [(string) Str::uuid()], 'cycle' => [$packet['tip_id']], default => [] };
            if ($scenario === 'lineage') $packet['decisions'][0]['client_id'] = (string) Str::uuid();
            if ($scenario === 'selected') $packet['decisions'][0]['selected_id'] = (string) Str::uuid();
            if ($scenario === 'tip') $packet['draft_id'] = (string) Str::uuid();
            try {
                $service->validate($packet, 'entry', $client);
                $this->fail('Un historial incompleto debe impedir la selección.');
            } catch (ApiProblem $problem) {
                $this->assertContains($problem->errorCode, ['INVALID_LOCAL_SELECTION_HISTORY', 'LOCAL_SELECTION_SCOPE', 'INVALID_LOCAL_SELECTION']);
            }
        }
    }
    public function test_a_chain_of_offline_selections_is_audited_in_dependency_order(): void
    {
        $client = (string) Str::uuid();
        $one = $this->localSelectionPacket($client);
        $two = $this->localSelectionPacket($client);
        $two['decisions'][0]['previous_ids'] = [$one['tip_id']];
        $two['decisions'][] = $one['decisions'][0];
        $service = app(\Modules\Accounting\Services\LocalSelectionService::class);
        $packet = $service->validate($two, 'entry', $client);
        $this->assertSame($one['tip_id'], $packet['decisions'][0]['id']);
        $this->assertSame($two['tip_id'], $packet['decisions'][1]['id']);
        $entry = $this->draft();
        $this->assertCount(2, $service->record($this->admin->id, $packet, 'entry', $entry->id));
    }
    public function test_explicit_server_comparison_preserves_local_selection_history(): void
    {
        $this->allowConflictEditing();
        $entry = $this->draft();
        $client = (string) Str::uuid();
        $local = ['accounting_date' => $entry->accounting_date->format('Y-m-d'), 'concept' => 'Alternativa elegida y editada después', 'local_id' => $client,
            'lines' => app(EntryService::class)->resource($entry)['lines'], 'local_selection' => $this->localSelectionPacket($client)];
        $result = app(\Modules\Accounting\Services\ConflictService::class)->entry($this->admin->id, $entry->id, $entry->version,
            ['base_version' => 1, 'decision' => 'apply_local', 'reason' => 'Revisión expresa de la alternativa local y la versión actual.', 'local' => $local], 'selection-comparison-001');
        $this->assertSame(2, $result['entity']['version']);
        $this->assertSame('draft', $result['entity']['status']);
        $this->assertSame(1, DB::table('accounting_audit_events')->where('company_id', $this->a->id)->where('action', 'offline.alternative_selected')->count());
    }

    private function seedPeriodWorkpaper(Period $period): void
    {
        PeriodWorkpaperFixture::seed($period, $this->admin->id);
    }

    private function closeInput(array $preview): array
    {
        return ['review_token' => $preview['review_token'], 'reason' => 'Cierre ficticio con papeles de trabajo revisados.', 'attestations' => array_fill_keys(\Modules\Accounting\Services\ClosingService::ATTESTATIONS, 'Papel de trabajo ficticio conciliado y revisado.'), 'exceptions' => array_fill_keys(array_keys($preview['pending']), 'Pendiente ficticio identificado y con tratamiento documentado.')];
    }

    private function januaryEntry(): JournalEntry
    {
        $accounts = Account::get()->keyBy('code');
        return app(EntryService::class)->create(['accounting_date' => now()->year . '-01-15', 'concept' => 'Movimiento ficticio para revisión de cierre', 'lines' => [['account_id' => $accounts['1.1.02']->id, 'debit' => '100.25', 'credit' => '0'], ['account_id' => $accounts['3.1']->id, 'debit' => '0', 'credit' => '100.25']]], $this->admin->id);
    }

    public function test_monthly_close_preserves_reports_and_replays_the_same_operation(): void
    {
        $entry = $this->postPrepared($this->januaryEntry(), 'close-january-post');
        $service = app(\Modules\Accounting\Services\ClosingService::class);
        $period = Period::where('month', 1)->firstOrFail();
        $this->seedPeriodWorkpaper($period);
        $preview = $service->preview($period->id);
        $this->assertSame([], $preview['blockers']);
        $this->assertTrue(\Brick\Math\BigDecimal::of($preview['trial']['totals']['debit'])->isEqualTo('100.25'));
        $input = $this->closeInput($preview);
        $closed = $service->close($period->id, 1, $input, $this->admin->id, 'monthly-close-001');
        $this->assertSame('closed', $closed['period']['status']);
        $this->assertSame(2, $closed['period']['version']);
        $this->assertEquals($closed, $service->close($period->id, 1, $input, $this->admin->id, 'monthly-close-001'));
        $snapshot = $service->snapshot($period->id, $closed['review_id']);
        $this->assertSame($closed['snapshot_sha256'], $snapshot['snapshot_sha256']);
        $this->assertSame('100.25', $snapshot['snapshot']['reports']['trial-balance']['totals']['debit']);
        $this->assertCount(1, $service->history($period->id));
        $entry->refresh();
        $this->assertSame('posted', $entry->status);
        $this->assertSame('100.25000000', $entry->total_debit);
    }

    public function test_monthly_close_rechecks_changes_after_the_review(): void
    {
        $service = app(\Modules\Accounting\Services\ClosingService::class);
        $period = Period::where('month', 1)->firstOrFail();
        $preview = $service->preview($period->id);
        $this->januaryEntry();
        try {
            $service->close($period->id, 1, $this->closeInput($preview), $this->admin->id, 'monthly-stale-001');
            $this->fail('El cierre no puede utilizar una revisión anterior a nuevos pendientes.');
        } catch (ApiProblem $problem) {
            $this->assertSame('CLOSE_REVIEW_CHANGED', $problem->errorCode);
        }
        $this->assertSame('open', $period->fresh()->status);
        $this->assertCount(0, $service->history($period->id));
    }

    public function test_monthly_close_requires_reconciliations_and_pending_explanations(): void
    {
        $this->januaryEntry();
        $service = app(\Modules\Accounting\Services\ClosingService::class);
        $period = Period::where('month', 1)->firstOrFail();
        $preview = $service->preview($period->id);
        $input = $this->closeInput($preview);
        $input['attestations']['cash_bank_reconciliation'] = ' ';
        try {
            $service->close($period->id, 1, $input, $this->admin->id, 'monthly-notes-001');
            $this->fail('Debe exigir la conciliación de cajas y bancos.');
        } catch (ApiProblem $problem) {
            $this->assertSame('CLOSE_ATTESTATION_REQUIRED', $problem->errorCode);
        }
        $input = $this->closeInput($preview);
        $input['exceptions'] = [];
        try {
            $service->close($period->id, 1, $input, $this->admin->id, 'monthly-notes-002');
            $this->fail('Debe exigir una explicación de los borradores pendientes.');
        } catch (ApiProblem $problem) {
            $this->assertSame('CLOSE_EXCEPTION_REQUIRED', $problem->errorCode);
        }
        try {
            $service->close($period->id, 1, $this->closeInput($preview), $this->admin->id, 'monthly-no-workpaper');
            $this->fail('El cierre debe exigir el archivo de conciliación.');
        } catch (ApiProblem $problem) {
            $this->assertSame('CLOSE_WORKPAPER_REQUIRED', $problem->errorCode);
        }
        $this->assertSame('open', $period->fresh()->status);
        $this->assertCount(0, $service->history($period->id));
    }

    public function test_approved_pending_entries_block_a_close_until_posted_or_observed(): void
    {
        $entries = app(EntryService::class);
        $entry = $this->januaryEntry();
        $entry = $entries->transition($entry->id, $entry->version, $this->admin->id, 'submit');
        $entry = $entries->transition($entry->id, $entry->version, $this->admin->id, 'approve', 'Autocontrol ficticio del comprobante aprobado.');
        $service = app(\Modules\Accounting\Services\ClosingService::class);
        $period = Period::where('month', 1)->firstOrFail();
        $preview = $service->preview($period->id);
        $this->assertContains('APPROVED_ENTRIES_PENDING', array_column($preview['blockers'], 'code'));
        try {
            $service->close($period->id, 1, $this->closeInput($preview), $this->admin->id, 'monthly-approved-001');
            $this->fail('Un aprobado pendiente no se omite justificándolo.');
        } catch (ApiProblem $problem) {
            $this->assertSame('CLOSE_BLOCKED', $problem->errorCode);
        }
        $entries->post($entry->id, $entry->version, $this->admin->id, 'monthly-approved-post');
        $this->assertSame([], $service->preview($period->id)['blockers']);
    }

    public function test_reopening_invalidates_later_closes_and_preserves_the_original_snapshots(): void
    {
        $service = app(\Modules\Accounting\Services\ClosingService::class);
        $january = Period::where('month', 1)->firstOrFail();
        $february = Period::where('month', 2)->firstOrFail();
        $this->seedPeriodWorkpaper($january);
        $this->seedPeriodWorkpaper($february);
        $closed = $service->close($january->id, 1, $this->closeInput($service->preview($january->id)), $this->admin->id, 'cascade-january-001');
        $service->close($february->id, 1, $this->closeInput($service->preview($february->id)), $this->admin->id, 'cascade-february-001');
        $review = $service->reopening($january->id);
        $this->assertCount(2, $review['affected_periods']);
        $result = $service->reopen($january->id, 2, ['review_token' => $review['review_token'], 'reason' => 'Reapertura ficticia para corregir un papel de trabajo.'], $this->admin->id, 'cascade-reopen-001');
        $this->assertCount(2, $result['periods']);
        $this->assertSame(['open', 'open'], array_column($result['periods'], 'status'));
        $this->assertSame([3, 3], array_column($result['periods'], 'version'));
        $this->assertCount(2, $service->history($january->id));
        $this->assertCount(2, $service->history($february->id));
        $this->assertSame($closed['snapshot_sha256'], $service->snapshot($january->id, $closed['review_id'])['snapshot_sha256']);
        $report = app(ReportService::class)->build('trial-balance', ['from' => now()->year . '-01-01', 'to' => now()->year . '-02-28']);
        $this->assertSame([3, 3], array_column($report['period_versions'], 'version'));
    }

    public function test_a_close_revision_cannot_be_rewritten_or_deleted_in_postgresql(): void
    {
        $service = app(\Modules\Accounting\Services\ClosingService::class);
        $period = Period::where('month', 1)->firstOrFail();
        $this->seedPeriodWorkpaper($period);
        $closed = $service->close($period->id, 1, $this->closeInput($service->preview($period->id)), $this->admin->id, 'immutable-close-001');
        foreach (['update', 'delete'] as $action) {
            try {
                $query = DB::table('accounting_period_reviews')->where('id', $closed['review_id']);
                DB::transaction(fn() => $action === 'update' ? $query->update(['reason' => 'Cambio no autorizado']) : $query->delete());
                $this->fail('La revisión conservada no permite ' . $action . '.');
            } catch (\Illuminate\Database\QueryException $error) {
                $this->assertSame('45000', $error->errorInfo[0]);
            }
        }
        $this->assertSame(1, DB::table('accounting_period_reviews')->where('id', $closed['review_id'])->count());
    }

    public function test_close_reconstructs_auxiliaries_at_the_cutoff_instead_of_using_current_balances(): void
    {
        try {
            \Illuminate\Support\Facades\Date::setTestNow(now()->year . '-01-15 10:00:00');
            $fixture = $this->initialBalance();
            $this->postPrepared($fixture['entry'], 'close-aux-opening');
        } finally {
            \Illuminate\Support\Facades\Date::setTestNow();
        }
        $item = OpenItem::firstOrFail();
        $input = $this->settlementInput($item, '40', 'COBRO-CIERRE-1');
        $input['accounting_date'] = now()->year . '-02-05';
        $input['exchange_date'] = $input['accounting_date'];
        $entry = app(\Modules\Accounting\Services\SettlementService::class)->prepare($input, $this->admin->id);
        $entry = $this->postPrepared($entry, 'close-aux-receipt');
        $reverse = app(EntryService::class)->prepareReversal($entry->id, now()->year . '-03-05', 'Reverso ficticio posterior al corte de febrero.', $this->admin->id);
        $this->postPrepared($reverse, 'close-aux-reversal');
        $service = app(\Modules\Accounting\Services\ClosingService::class);
        foreach ([1 => '4000', 2 => '2400', 3 => '4000'] as $month => $expected) {
            $review = $service->preview(Period::where('month', $month)->firstOrFail()->id);
            $control = collect($review['auxiliaries'])->firstWhere('account_id', $item->account_id);
            $this->assertTrue(\Brick\Math\BigDecimal::of($control['auxiliary'])->isEqualTo($expected));
            $this->assertTrue(\Brick\Math\BigDecimal::of($control['difference'])->isZero());
        }
    }

    public function test_a_period_review_cannot_be_read_from_another_company(): void
    {
        $service = app(\Modules\Accounting\Services\ClosingService::class);
        $period = Period::where('month', 1)->firstOrFail();
        $this->seedPeriodWorkpaper($period);
        $closed = $service->close($period->id, 1, $this->closeInput($service->preview($period->id)), $this->admin->id, 'scope-close-001');
        app(CompanyContext::class)->set($this->b);
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $service->snapshot($period->id, $closed['review_id']);
    }

    public function test_monthly_close_blocks_an_exact_difference_that_displays_as_zero_cents(): void
    {
        $entry = $this->januaryEntry();
        $credit = $entry->lines()->where('credit', '>', '0')->firstOrFail();
        $credit->credit = '100.24999999';
        $credit->save();
        $entry->total_credit = '100.24999999';
        $entry->posted_at = now();
        $entry->status = 'posted';
        $entry->save();
        $service = app(\Modules\Accounting\Services\ClosingService::class);
        $preview = $service->preview(Period::where('month', 1)->firstOrFail()->id);
        $this->assertTrue(\Brick\Math\BigDecimal::of($preview['trial']['totals']['balance'])->isEqualTo('0.00000001'));
        $this->assertSame('0.00', $preview['reports']['trial-balance']['totals']['balance']);
        $this->assertContains('UNBALANCED_LEDGER', array_column($preview['blockers'], 'code'));
    }

    private function annualFixture(bool $debt = false, bool $activity = true, ?int $yearOverride = null, bool $decemberWorkpaper = true): array
    {
        $year = $yearOverride ?? (now()->year - 1);
        app(CompanyService::class)->createYear($year);
        $accounts = Account::get()->keyBy('code');
        if ($debt) {
            $party = ThirdParty::create(['name' => 'Cliente ficticio del cierre anual', 'tax_id' => 'J-11111111-1', 'kind' => 'customer']);
            $opening = app(\Modules\Accounting\Services\OpeningService::class)->prepare(['cutoff_date' => $year . '-01-01', 'reason' => 'Saldo inicial ficticio del cierre anual con moneda histórica.', 'evidence_reference' => 'Papel de trabajo ficticio de arranque',
                'balances' => [['account_id' => $accounts['1.1.03']->id, 'debit' => '4000.00', 'credit' => '0'], ['account_id' => $accounts['3.1']->id, 'debit' => '0', 'credit' => '4000.00']],
                'open_items' => [['account_id' => $accounts['1.1.03']->id, 'third_party_id' => $party->id, 'reference' => 'DEUDA-ANUAL-1', 'issue_date' => ($year - 1) . '-12-31', 'currency' => 'USD', 'original_amount' => '100', 'book_amount' => '4000.00', 'exchange_rate' => '40', 'exchange_date' => ($year - 1) . '-12-31', 'exchange_source' => 'Tasa histórica ficticia de arranque', 'evidence_reference' => 'Saldo ficticio verificado']]], $this->admin->id);
            $this->postPrepared($opening, 'annual-fixture-opening-' . $year);
        }
        foreach ($activity ? [['01-15', '4.1', '500.00', false], ['02-15', '6.1', '200.00', true]] : [] as [$date, $code, $amount, $expense]) {
            $entry = app(EntryService::class)->create(['accounting_date' => $year . '-' . $date, 'concept' => 'Operación ficticia del ejercicio para cierre anual', 'lines' => [
                ['account_id' => $accounts['1.1.02']->id, 'debit' => $expense ? '0' : $amount, 'credit' => $expense ? $amount : '0'],
                ['account_id' => $accounts[$code]->id, 'debit' => $expense ? $amount : '0', 'credit' => $expense ? '0' : $amount],
            ]], $this->admin->id);
            $this->postPrepared($entry, 'annual-fixture-' . $year . '-' . $code);
        }
        $monthly = app(\Modules\Accounting\Services\ClosingService::class);
        for ($month = 1; $month < 12; $month++) {
            $period = Period::where('year', $year)->where('month', $month)->firstOrFail();
            $this->seedPeriodWorkpaper($period);
            $monthly->close($period->id, $period->version, $this->closeInput($monthly->preview($period->id)), $this->admin->id, 'annual-month-' . $year . '-' . $month);
        }
        if ($decemberWorkpaper) {
            $this->seedPeriodWorkpaper(Period::where('year', $year)->where('month', 12)->firstOrFail());
        }
        return ['year' => $year, 'accounts' => $accounts];
    }

    public function test_annual_close_requires_the_december_workpaper(): void
    {
        $fixture = $this->annualFixture(decemberWorkpaper: false);
        $service = app(\Modules\Accounting\Services\YearClosingService::class);
        $screen = $service->screen($fixture['year']);
        $basis = $screen['preview'];
        $this->assertContains('CLOSE_WORKPAPER_REQUIRED', array_column($basis['review']['blockers'], 'code'));
        $this->assertSame([], $basis['review']['cash_bank_workpaper']['items']);
        $input = [...$this->closeInput($basis['review']), 'basis_hash' => $basis['basis_hash'],
            'result_account_id' => $fixture['accounts']['3.3']->id];
        try {
            $service->prepare($fixture['year'], $screen['fiscal_year']['version'], $input, $this->admin->id, 'annual-no-december-workpaper');
            $this->fail('El cierre anual exige el papel de trabajo de diciembre.');
        } catch (ApiProblem $problem) {
            $this->assertSame('YEAR_CLOSING_BLOCKED', $problem->errorCode);
        }
    }

    private function annualPrepared(array $fixture): array
    {
        $service = app(\Modules\Accounting\Services\YearClosingService::class);
        $screen = $service->screen($fixture['year']);
        $basis = $screen['preview'];
        $this->assertSame([], $basis['review']['blockers']);
        $input = [...$this->closeInput($basis['review']), 'basis_hash' => $basis['basis_hash'], 'result_account_id' => $fixture['accounts']['3.3']->id];
        unset($input['review_token']);
        return $service->prepare($fixture['year'], $screen['fiscal_year']['version'], $input, $this->admin->id, 'annual-prepare-fixture-' . $fixture['year']);
    }

    private function approveAnnual(array $closing, bool $reopening = false, ?int $reviewer = null): array
    {
        $entries = $reopening ? $closing['reopening_review']['entries'] : $closing['entries'];
        foreach ($entries as $entry) {
            $service = app(EntryService::class);
            $entity = JournalEntry::findOrFail($entry['id']);
            if (in_array($entity->status, ['draft', 'observed'], true)) {
                $entity = $service->transition($entry['id'], $entry['version'], $this->admin->id, 'submit');
            }
            $service->transition($entity->id, $entity->version, $reviewer ?? $this->admin->id, 'approve', 'Revisión expresa del conjunto anual ficticio y sus soportes.');
        }
        return app(\Modules\Accounting\Services\YearClosingService::class)->show($closing['id']);
    }

    public function test_annual_close_transfers_profit_and_balances_without_repeating_debts_or_next_year_activity(): void
    {
        $fixture = $this->annualFixture(true);
        $accounts = $fixture['accounts'];
        $next = app(EntryService::class)->create(['accounting_date' => ($fixture['year'] + 1) . '-01-10', 'concept' => 'Ingreso nuevo ficticio del siguiente ejercicio', 'lines' => [
            ['account_id' => $accounts['1.1.02']->id, 'debit' => '10.00', 'credit' => '0'], ['account_id' => $accounts['4.1']->id, 'debit' => '0', 'credit' => '10.00'],
        ]], $this->admin->id);
        $this->postPrepared($next, 'annual-next-year-income');
        $originalItem = OpenItem::firstOrFail()->toArray();
        $prepared = $this->annualPrepared($fixture);
        $this->assertCount(3, $prepared['entries']);
        $this->assertTrue(\Brick\Math\BigDecimal::of($prepared['proposal']['result'])->isEqualTo('300'));
        $this->assertSame('500.00000000', $prepared['entries']['result']['total_debit']);
        $this->assertSame('4300.00000000', $prepared['entries']['opening']['total_debit']);
        $approved = $this->approveAnnual($prepared);
        $this->assertTrue($approved['can_post']);
        $service = app(\Modules\Accounting\Services\YearClosingService::class);
        $posted = $service->post($approved['id'], $approved['version'], $approved['review_token'], $this->admin->id, 'annual-complete-001');
        $this->assertSame('posted', $posted['status']);
        $this->assertEquals($posted, $service->post($approved['id'], $approved['version'], $approved['review_token'], $this->admin->id, 'annual-complete-001'));
        $this->assertSame('closed', \Modules\Accounting\Models\FiscalYear::where('year', $fixture['year'])->firstOrFail()->status);
        $this->assertSame($originalItem, OpenItem::firstOrFail()->toArray());
        $this->assertSame(1, OpenItem::count());
        $reports = app(ReportService::class);
        $oldTo = $fixture['year'] . '-12-31';
        $old = $reports->build('trial-balance', ['from' => $fixture['year'] . '-01-01', 'to' => $oldTo]);
        foreach ($old['rows'] as $row) {
            $this->assertSame('0.00', $row['balance']);
        }
        $financial = $reports->build('balance-sheet', ['from' => $fixture['year'] . '-01-01', 'to' => $oldTo]);
        $this->assertSame('4300.00', $financial['totals']['assets']);
        $this->assertSame('4300.00', $financial['totals']['equity']);
        $this->assertSame('0.00', $financial['totals']['difference']);
        $nextYear = $reports->build('balance-sheet', ['from' => ($fixture['year'] + 1) . '-01-01', 'to' => ($fixture['year'] + 1) . '-01-31']);
        $this->assertSame('4310.00', $nextYear['totals']['assets']);
        $this->assertSame('4300.00', $nextYear['totals']['equity']);
        $this->assertSame('10.00', $nextYear['totals']['unclosed_result']);
        $this->assertSame('0.00', $nextYear['totals']['difference']);
        $income = $reports->build('income-statement', ['from' => ($fixture['year'] + 1) . '-01-01', 'to' => ($fixture['year'] + 1) . '-12-31']);
        $this->assertSame('10.00', $income['totals']['result']);
        $this->assertSame('0.00', $income['totals']['opening_carry_forward']);
        $period = Period::where('year', $fixture['year'])->where('month', 12)->firstOrFail();
        $saved = app(\Modules\Accounting\Services\ClosingService::class)->snapshot($period->id, $period->close_snapshot['review_id']);
        $this->assertCount(1, $saved['snapshot']['cash_bank_workpaper']['items']);
        $this->assertSame('300.00', $saved['snapshot']['reports']['income-statement']['totals']['result']);
        $this->assertSame('4300.00', $saved['snapshot']['reports']['balance-sheet']['totals']['assets']);
    }

    public function test_annual_entries_cannot_be_edited_or_posted_individually(): void
    {
        $fixture = $this->annualFixture();
        $prepared = $this->annualPrepared($fixture);
        $december = Period::where('year', $fixture['year'])->where('month', 12)->firstOrFail();
        $monthly = app(\Modules\Accounting\Services\ClosingService::class)->preview($december->id);
        $this->assertContains('ANNUAL_CLOSING_ACTIVE', array_column($monthly['blockers'], 'code'));
        $entry = JournalEntry::findOrFail($prepared['entries']['result']['id']);
        try {
            app(EntryService::class)->edit($entry->id, app(EntryService::class)->resource($entry), $entry->version, $this->admin->id);
            $this->fail('Los comprobantes controlados no se editan separadamente.');
        } catch (ApiProblem $error) {
            $this->assertSame('YEAR_CLOSING_CONTROLLED', $error->errorCode);
        }
        $approved = $this->approveAnnual($prepared);
        $entry = $approved['entries']['opening'];
        try {
            app(EntryService::class)->post($entry['id'], $entry['version'], $this->admin->id, 'annual-single-forbidden');
            $this->fail('La apertura no se puede contabilizar por separado.');
        } catch (ApiProblem $error) {
            $this->assertSame('YEAR_CLOSING_BATCH_REQUIRED', $error->errorCode);
        }
        $this->assertNull(JournalEntry::findOrFail($entry['id'])->posted_at);
        $this->assertSame('prepared', \Modules\Accounting\Models\YearClosing::findOrFail($prepared['id'])->status);
    }

    public function test_annual_posting_rolls_back_every_entry_sequence_and_year_if_the_opening_fails(): void
    {
        $fixture = $this->annualFixture(true);
        $approved = $this->approveAnnual($this->annualPrepared($fixture));
        $sequences = DB::table('accounting_journal_sequences')->where('company_id', $this->a->id)->orderBy('year')->get()->toArray();
        $event = 'eloquent.updating: ' . JournalEntry::class;
        $dispatcher = self::$application->make('events');
        $previous = $dispatcher->getRawListeners()[$event] ?? [];
        $dispatcher->listen($event, function ($entry) {
            if ($entry->effect_type === 'annual_opening' && $entry->posted_at) {
                throw new \RuntimeException('Fallo ficticio de la apertura durante la transacción anual.');
            }
        });
        try {
            app(\Modules\Accounting\Services\YearClosingService::class)->post($approved['id'], $approved['version'], $approved['review_token'], $this->admin->id, 'annual-rollback-001');
            $this->fail('El fallo de la última fase debe cancelar todo el conjunto.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Fallo ficticio de la apertura durante la transacción anual.', $error->getMessage());
        } finally {
            $dispatcher->forget($event);
            foreach ($previous as $listener) {
                $dispatcher->listen($event, $listener);
            }
        }
        $this->assertEquals($sequences, DB::table('accounting_journal_sequences')->where('company_id', $this->a->id)->orderBy('year')->get()->toArray());
        foreach ($approved['entries'] as $entry) {
            $this->assertNull(JournalEntry::findOrFail($entry['id'])->posted_at);
            $this->assertSame('approved', JournalEntry::findOrFail($entry['id'])->status);
        }
        $this->assertSame('prepared', \Modules\Accounting\Models\YearClosing::findOrFail($approved['id'])->status);
        $this->assertSame('open', Period::where('year', $fixture['year'])->where('month', 12)->firstOrFail()->status);
        $this->assertSame('open', \Modules\Accounting\Models\FiscalYear::where('year', $fixture['year'])->firstOrFail()->status);
        $this->assertSame('4000.00000000', OpenItem::firstOrFail()->remaining_book);
    }

    public function test_a_changed_december_workpaper_rolls_back_annual_posting(): void
    {
        $fixture = $this->annualFixture();
        $approved = $this->approveAnnual($this->annualPrepared($fixture));
        $period = Period::where('year', $fixture['year'])->where('month', 12)->firstOrFail();
        $paper = \Modules\Accounting\Models\Attachment::where('resource_type', 'period')
            ->where('resource_id', $period->id)->sole();
        $file = app(PrivateStorage::class)->resolve($paper->path);
        $original = file_get_contents($file);
        $this->assertIsString($original);
        $this->assertSame(strlen($original), file_put_contents($file, str_repeat('X', strlen($original))));
        $service = app(\Modules\Accounting\Services\YearClosingService::class);
        try {
            $service->post($approved['id'], $approved['version'], $approved['review_token'],
                $this->admin->id, 'annual-damaged-workpaper');
            $this->fail('El cierre anual debe rechazar el papel de trabajo alterado.');
        } catch (ApiProblem $error) {
            $this->assertSame('ATTACHMENT_INTEGRITY', $error->errorCode);
        } finally {
            file_put_contents($file, $original);
        }

        $this->assertSame('open', $period->fresh()->status);
        $this->assertCount(0, app(\Modules\Accounting\Services\ClosingService::class)->history($period->id));
        $this->assertSame('prepared', $service->show($approved['id'])['status']);
        foreach ($approved['entries'] as $entry) {
            $this->assertNull(JournalEntry::findOrFail($entry['id'])->posted_at);
        }
    }

    public function test_annual_review_changes_require_withdrawing_the_old_proposal_without_deleting_it(): void
    {
        $fixture = $this->annualFixture();
        $prepared = $this->approveAnnual($this->annualPrepared($fixture));
        $accounts = $fixture['accounts'];
        $adjustment = app(EntryService::class)->create(['accounting_date' => $fixture['year'] . '-12-15', 'concept' => 'Ajuste ficticio posterior a preparar el cierre anual', 'lines' => [
            ['account_id' => $accounts['6.1']->id, 'debit' => '25.00', 'credit' => '0'], ['account_id' => $accounts['1.1.02']->id, 'debit' => '0', 'credit' => '25.00'],
        ]], $this->admin->id);
        $this->postPrepared($adjustment, 'annual-later-adjustment');
        $service = app(\Modules\Accounting\Services\YearClosingService::class);
        $changed = $service->show($prepared['id']);
        $this->assertFalse($changed['basis_matches']);
        $this->assertFalse($changed['can_post']);
        try {
            $service->post($prepared['id'], $prepared['version'], $prepared['review_token'], $this->admin->id, 'annual-stale-001');
            $this->fail('La revisión anterior a un ajuste no puede contabilizarse.');
        } catch (ApiProblem $error) {
            $this->assertSame('YEAR_CLOSING_REVIEW_CHANGED', $error->errorCode);
        }
        $withdrawn = $service->cancel($prepared['id'], $prepared['version'], 'Retiro ficticio para incorporar el ajuste posterior al cierre propuesto.', $this->admin->id, 'annual-withdraw-001');
        $this->assertSame('cancelled', $withdrawn['status']);
        $this->assertCount(3, $withdrawn['entries']);
        foreach ($withdrawn['entries'] as $entry) {
            $this->assertSame('withdrawn', $entry['status']);
            $this->assertNull($entry['posted_at']);
        }
        $screen = $service->screen($fixture['year']);
        $this->assertSame(0, $screen['preview']['review']['pending']['pending_entries']['count']);
        $this->assertTrue(\Brick\Math\BigDecimal::of($screen['preview']['proposal']['result'])->isEqualTo('275'));
    }

    public function test_annual_reopening_uses_approved_reversals_and_keeps_original_entries_and_debts(): void
    {
        $fixture = $this->annualFixture(true);
        $service = app(\Modules\Accounting\Services\YearClosingService::class);
        $approved = $this->approveAnnual($this->annualPrepared($fixture));
        $posted = $service->post($approved['id'], $approved['version'], $approved['review_token'], $this->admin->id, 'annual-to-reopen-001');
        $item = OpenItem::firstOrFail()->toArray();
        $prepared = $service->prepareReopening($posted['id'], $posted['version'], 'Reapertura ficticia para revisar un ajuste del ejercicio anterior.', $this->admin->id, 'annual-reopen-prepare-001');
        $this->assertFalse($prepared['can_reopen']);
        $approvedReopening = $this->approveAnnual($prepared, true);
        $this->assertTrue($approvedReopening['can_reopen']);
        $reopened = $service->reopen($prepared['id'], $approvedReopening['version'], $approvedReopening['review_token'], $this->admin->id, 'annual-reopen-001');
        $this->assertSame('reopened', $reopened['status']);
        $this->assertEquals($reopened, $service->reopen($prepared['id'], $approvedReopening['version'], $approvedReopening['review_token'], $this->admin->id, 'annual-reopen-001'));
        $this->assertSame($item, OpenItem::firstOrFail()->toArray());
        $this->assertSame(0, Period::where('year', $fixture['year'])->where('status', 'closed')->count());
        foreach ($reopened['entries'] as $entry) {
            $this->assertNotNull(JournalEntry::findOrFail($entry['id'])->posted_at);
            $this->assertSame(1, JournalEntry::where('reversal_of', $entry['id'])->whereNotNull('posted_at')->count());
        }
        $next = app(ReportService::class)->build('balance-sheet', ['from' => ($fixture['year'] + 1) . '-01-01', 'to' => ($fixture['year'] + 1) . '-01-31']);
        $this->assertSame('4300.00', $next['totals']['assets']);
        $this->assertSame('4000.00', $next['totals']['equity']);
        $this->assertSame('300.00', $next['totals']['unclosed_result']);
        $this->assertSame('0.00', $next['totals']['difference']);
    }

    public function test_year_closing_proposals_are_immutable_and_scoped_to_their_company(): void
    {
        $fixture = $this->annualFixture();
        $prepared = $this->annualPrepared($fixture);
        try {
            DB::transaction(fn() => DB::table('accounting_year_closings')->where('id', $prepared['id'])->update(['proposal' => json_encode(['changed' => true])]));
            $this->fail('La propuesta anual no se reescribe.');
        } catch (\Illuminate\Database\QueryException $error) {
            $this->assertSame('45000', $error->errorInfo[0]);
        }
        app(CompanyContext::class)->set($this->b);
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        app(\Modules\Accounting\Services\YearClosingService::class)->show($prepared['id']);
    }

    public function test_postgresql_annual_guards_compare_json_values_and_preserve_null_and_state_rules(): void
    {
        $prepared = $this->annualPrepared($this->annualFixture());
        $query = fn() => DB::table('accounting_year_closings')->where('id', $prepared['id']);
        $basis = $query()->value('basis');
        // Same JSON values, different object key order/whitespace: no rewrite of evidence.
        $query()->update(['basis' => DB::raw('(SELECT json_object_agg(j.key,j.value ORDER BY j.key DESC) FROM json_each(accounting_year_closings.basis) AS j)')]);
        $this->assertEquals(
            json_decode($basis, true, 512, JSON_THROW_ON_ERROR),
            json_decode($query()->value('basis'), true, 512, JSON_THROW_ON_ERROR));
        $query()->update(['posted_snapshot' => '{"first":1,"second":2}']);
        $query()->update(['posted_snapshot' => '{ "second": 2.0, "first": 1.0 }']);
        foreach ([['posted_snapshot' => null], ['status' => 'posted'], ['basis' => '{"altered":true}']] as $change) {
            try {
                DB::transaction(fn() => $query()->update($change));
                $this->fail('La equivalencia JSON no permite borrar evidencia ni saltar estados.');
            } catch (\Illuminate\Database\QueryException $error) {
                $this->assertSame('45000', $error->errorInfo[0]);
            }
        }
        $query()->update(['status' => 'cancelled']);
        $this->assertSame('cancelled', $query()->value('status'));
    }

    public function test_annual_approval_keeps_separate_preparer_and_reviewer(): void
    {
        $fixture = $this->annualFixture();
        $this->a->approval_mode = 'separate';
        $this->a->save();
        $prepared = $this->annualPrepared($fixture);
        $entries = app(EntryService::class);
        $entry = $prepared['entries']['result'];
        $entry = $entries->transition($entry['id'], $entry['version'], $this->admin->id, 'submit');
        try {
            $entries->transition($entry->id, $entry->version, $this->admin->id, 'approve', 'Intento ficticio de aprobación por quien preparó el conjunto.');
            $this->fail('El preparador no sustituye al aprobador independiente.');
        } catch (ApiProblem $error) {
            $this->assertSame('SEPARATE_APPROVAL_REQUIRED', $error->errorCode);
        }
        $reviewer = DB::table('users')->insertGetId(['name' => 'Revisor anual ficticio', 'email' => Str::uuid() . '@example.invalid', 'password' => password_hash('Fictitious-Annual-Review-Only', PASSWORD_BCRYPT), 'created_at' => now(), 'updated_at' => now()]);
        $approved = $this->approveAnnual(app(\Modules\Accounting\Services\YearClosingService::class)->show($prepared['id']), false, $reviewer);
        $this->assertTrue($approved['can_post']);
        foreach ($approved['entries'] as $entry) {
            $this->assertSame($reviewer, $entry['approved_by']);
            $this->assertSame($this->admin->id, $entry['created_by']);
        }
    }

    public function test_annual_loss_is_transferred_with_the_correct_sign(): void
    {
        $fixture = $this->annualFixture();
        $accounts = $fixture['accounts'];
        foreach ([['3.1', '1000.00', false], ['6.1', '350.00', true]] as [$code, $amount, $expense]) {
            $entry = app(EntryService::class)->create(['accounting_date' => $fixture['year'] . '-12-20', 'concept' => 'Movimiento ficticio del caso anual con pérdida', 'lines' => [
                ['account_id' => $accounts['1.1.02']->id, 'debit' => $expense ? '0' : $amount, 'credit' => $expense ? $amount : '0'],
                ['account_id' => $accounts[$code]->id, 'debit' => $expense ? $amount : '0', 'credit' => $expense ? '0' : $amount],
            ]], $this->admin->id);
            $this->postPrepared($entry, 'annual-loss-' . $code);
        }
        $approved = $this->approveAnnual($this->annualPrepared($fixture));
        $this->assertTrue(\Brick\Math\BigDecimal::of($approved['proposal']['result'])->isEqualTo('-50'));
        app(\Modules\Accounting\Services\YearClosingService::class)->post($approved['id'], $approved['version'], $approved['review_token'], $this->admin->id, 'annual-loss-post');
        $balance = app(ReportService::class)->build('balance-sheet', ['from' => ($fixture['year'] + 1) . '-01-01', 'to' => ($fixture['year'] + 1) . '-01-31']);
        $this->assertSame('950.00', $balance['totals']['assets']);
        $this->assertSame('950.00', $balance['totals']['equity']);
        $this->assertSame('0.00', $balance['totals']['difference']);
    }

    public function test_empty_annual_close_does_not_invent_zero_value_entries(): void
    {
        $fixture = $this->annualFixture(false, false);
        $prepared = $this->annualPrepared($fixture);
        $this->assertCount(0, $prepared['entries']);
        $this->assertTrue($prepared['can_post']);
        $service = app(\Modules\Accounting\Services\YearClosingService::class);
        $posted = $service->post($prepared['id'], $prepared['version'], $prepared['review_token'], $this->admin->id, 'annual-empty-post');
        $this->assertSame('posted', $posted['status']);
        $this->assertSame(0, JournalEntry::count());
        $reopening = $service->prepareReopening($posted['id'], $posted['version'], 'Reapertura ficticia del ejercicio sin movimientos contables.', $this->admin->id, 'annual-empty-reopening');
        $this->assertTrue($reopening['can_reopen']);
        $reopened = $service->reopen($reopening['id'], $reopening['version'], $reopening['review_token'], $this->admin->id, 'annual-empty-reopen');
        $this->assertSame('reopened', $reopened['status']);
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_annual_opening_preserves_cost_centers_and_third_party_dimensions(): void
    {
        $fixture = $this->annualFixture(true);
        $accounts = $fixture['accounts'];
        $center = \Modules\Accounting\Models\CostCenter::create(['code' => 'ANUAL', 'name' => 'Centro ficticio del cierre anual']);
        $entry = app(EntryService::class)->create(['accounting_date' => $fixture['year'] . '-12-15', 'concept' => 'Ingreso ficticio con centro de costo para traslado anual', 'lines' => [
            ['account_id' => $accounts['1.1.02']->id, 'cost_center_id' => $center->id, 'debit' => '100.00', 'credit' => '0'],
            ['account_id' => $accounts['4.1']->id, 'cost_center_id' => $center->id, 'debit' => '0', 'credit' => '100.00'],
        ]], $this->admin->id);
        $this->postPrepared($entry, 'annual-dimensions-entry');
        $prepared = $this->annualPrepared($fixture);
        $carry = collect($prepared['proposal']['phases']['opening']['lines']);
        $centerLine = $carry->firstWhere('cost_center_id', $center->id);
        $this->assertSame($accounts['1.1.02']->id, $centerLine['account_id']);
        $this->assertSame('100.00000000', $centerLine['debit']);
        $partyLine = $carry->firstWhere('account_id', $accounts['1.1.03']->id);
        $this->assertSame(OpenItem::firstOrFail()->third_party_id, $partyLine['third_party_id']);
        $this->assertSame('4000.00000000', $partyLine['debit']);
        $approved = $this->approveAnnual($prepared);
        $posted = app(\Modules\Accounting\Services\YearClosingService::class)->post($approved['id'], $approved['version'], $approved['review_token'], $this->admin->id, 'annual-dimensions-post');
        $this->assertSame('posted', $posted['status']);
        $this->assertSame(1, OpenItem::count());
        $this->assertSame('100.000000000000', OpenItem::firstOrFail()->remaining_original);
    }

    public function test_two_closed_years_reopen_from_latest_to_oldest_without_repeating_their_balances(): void
    {
        $service = app(\Modules\Accounting\Services\YearClosingService::class);
        $olderFixture = $this->annualFixture(false, true, now()->year - 2);
        $older = $this->approveAnnual($this->annualPrepared($olderFixture));
        $older = $service->post($older['id'], $older['version'], $older['review_token'], $this->admin->id, 'annual-chain-older-post');
        $newerFixture = $this->annualFixture();
        $newer = $this->approveAnnual($this->annualPrepared($newerFixture));
        $this->assertSame('600.00000000', $newer['proposal']['phases']['opening']['total_debit']);
        $newer = $service->post($newer['id'], $newer['version'], $newer['review_token'], $this->admin->id, 'annual-chain-newer-post');
        try {
            $service->prepareReopening($older['id'], $older['version'], 'Intento ficticio de reabrir antes del ejercicio posterior cerrado.', $this->admin->id, 'annual-chain-blocked');
            $this->fail('Se debe reabrir primero el ejercicio más reciente.');
        } catch (ApiProblem $error) {
            $this->assertSame('LATER_YEAR_CLOSED', $error->errorCode);
        }
        $this->assertSame(0, JournalEntry::whereIn('reversal_of', array_column($older['entries'], 'id'))->count());
        foreach ([$newer, $older] as $record) {
            $prepared = $service->prepareReopening($record['id'], $record['version'], 'Reapertura ficticia de la cadena anual en el orden autorizado.', $this->admin->id, 'annual-chain-prepare-' . $record['id']);
            $approved = $this->approveAnnual($prepared, true);
            $reopened = $service->reopen($approved['id'], $approved['version'], $approved['review_token'], $this->admin->id, 'annual-chain-reopen-' . $record['id']);
            $this->assertSame('reopened', $reopened['status']);
            $this->assertSame($record['posted_snapshot_sha256'], $reopened['posted_snapshot_sha256']);
        }
        $this->assertSame('open', \Modules\Accounting\Models\FiscalYear::where('year', $olderFixture['year'])->firstOrFail()->status);
        $this->assertSame('open', \Modules\Accounting\Models\FiscalYear::where('year', $newerFixture['year'])->firstOrFail()->status);
        $balance = app(ReportService::class)->build('balance-sheet', ['from' => now()->year . '-01-01', 'to' => now()->year . '-01-31']);
        $this->assertSame('600.00', $balance['totals']['assets']);
        $this->assertSame('600.00', $balance['totals']['unclosed_result']);
        $this->assertSame('0.00', $balance['totals']['equity']);
        $this->assertSame('0.00', $balance['totals']['difference']);
    }
}
