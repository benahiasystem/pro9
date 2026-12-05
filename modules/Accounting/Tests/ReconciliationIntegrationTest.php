<?php

namespace Modules\Accounting\Tests;

use PHPUnit\Framework\TestCase;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Support\TenantDB as DB;

/** Real root transactions, distinct from the rollback/savepoint core tests. */
final class ReconciliationIntegrationTest extends TestCase
{
    use ReconciliationIntegrationAssertions;
    use ReconciliationTaskIntegrationAssertions;
    use PaymentMatchIntegrationAssertions;
    use IgtfReceiptIntegrationAssertions;
    use ReceiptRefundIntegrationAssertions;
    use ReconciliationScheduleIntegrationAssertions;
    use ReconciliationScheduleGrantIntegrationAssertions;
    use ReconciliationScheduleExecutionIntegrationAssertions;
    use ReconciliationScheduleProcessIntegrationAssertions;
    use NativeAttributionIntegrationAssertions;
    use PurchaseClaimIntegrationAssertions;
    use NativePurchaseReviewContextIntegrationAssertions;
    use NativeChangeStreamIntegrationAssertions;
    use NativeSalesHistoryIntegrationAssertions;
    use NativePurchaseHistoryIntegrationAssertions;
    use NativePurchasePaymentEvidenceIntegrationAssertions;
    use NativeSalesBaselineIntegrationAssertions;
    use NativeSalesReplayIntegrationAssertions;
    use NativeSalesCascadePaymentIntegrationAssertions;
    use NativePaymentContextIntegrationAssertions;
    use NativeSalesPaymentBaselineIntegrationAssertions;
    use NativeSalesPaymentReplayIntegrationAssertions;
    private CoreIntegrationTest $fixtures;
    private $admin;
    private $a;
    private $b;
    private static string $originalTimezone;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass(); self::$originalTimezone = date_default_timezone_get();
    }

    protected function setUp(): void
    {
        parent::setUp();
        CoreIntegrationTest::setUpBeforeClass();
        \Illuminate\Database\Eloquent\Model::clearBootedModels();
        $this->fixtures = new CoreIntegrationTest('test_fixture_factory');
        $state = $this->fixtures->standaloneFixture();
        $this->admin = $state['admin']; $this->a = $state['a']; $this->b = $state['b'];
    }

    protected function tearDown(): void
    {
        try {
            \Illuminate\Support\Facades\Date::setTestNow();
            CoreIntegrationTest::tearDownAfterClass();
        } finally {
            parent::tearDown();
        }
    }

    public static function tearDownAfterClass(): void
    {
        date_default_timezone_set(self::$originalTimezone);
        parent::tearDownAfterClass();
    }

    private function nativeSourceFixture(?string $externalId = null): array { return $this->fixtures->nativeSourceFixture($externalId); }
    private function invoiceAccounts(): array { return $this->fixtures->invoiceAccounts(); }
    private function postPrepared(JournalEntry $entry, string $key): JournalEntry { return $this->fixtures->postPrepared($entry, $key); }
}
