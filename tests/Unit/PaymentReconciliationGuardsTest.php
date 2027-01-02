<?php

namespace Tests\Unit;

use App\Models\Tenant\Document;
use App\Services\Payments\TechnicalServiceReconciliation;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Payment\Http\Controllers\PaymentLinkController;
use Tests\Support\SeriesDatabaseTestCase;

final class PaymentReconciliationGuardsTest extends SeriesDatabaseTestCase
{
    public function test_reversed_reconciliation_is_visible_even_when_active_payments_exclude_it(): void
    {
        $this->createTable('document_payments', 'id INTEGER PRIMARY KEY, document_id INTEGER, reversed_at TEXT, payment_method_snapshot TEXT');
        $invoice = new Document();
        $invoice->id = 151;
        $check = new \ReflectionMethod(TechnicalServiceReconciliation::class, 'hasReversedAllocation');
        $receipt = json_encode(['receipt_origin' => ['reconciled_by' => 1]]);
        $this->db->table('document_payments')->insert([
            ['document_id' => 152, 'reversed_at' => '2026-12-31', 'payment_method_snapshot' => $receipt],
            ['document_id' => 151, 'reversed_at' => '2026-12-31', 'payment_method_snapshot' => '{}'],
            ['document_id' => 151, 'reversed_at' => null, 'payment_method_snapshot' => $receipt],
        ]);
        self::assertFalse($check->invoke(null, $invoice));
        $invoice->payments()->update(['reversed_at' => '2027-01-01']);
        self::assertFalse($invoice->payments()->exists());
        self::assertTrue($check->invoke(null, $invoice));
    }

    private function createLinkTables(): void
    {
        $this->createTable('payment_links', 'id INTEGER PRIMARY KEY, status TEXT, paid_at TEXT, updated_at TEXT');
        $this->createTable('payment_link_payments', 'id INTEGER PRIMARY KEY, payment_link_id INTEGER, status TEXT');
    }

    public function test_paid_link_cannot_be_confirmed_twice_or_deleted(): void
    {
        $this->createLinkTables();
        $this->createTable('transactions', 'id INTEGER PRIMARY KEY, payment_link_id INTEGER');
        $this->db->table('payment_links')->insert(['id' => 5, 'status' => 'paid']);
        $controller = new PaymentLinkController();
        $response = $controller->confirmPayment(Request::create('/', 'POST', ['id' => 5]));
        self::assertFalse($response['success']);
        self::assertFalse($controller->destroy(5)['success']);
        self::assertTrue($this->db->table('payment_links')->where('id', 5)->exists());
    }

    public function test_empty_link_stays_pending_after_admin_confirmation(): void
    {
        $this->createLinkTables();
        $this->db->table('payment_links')->insert(['id' => 5, 'status' => 'pending']);
        try {
            (new PaymentLinkController())->confirmPayment(Request::create('/', 'POST', ['id' => 5]));
            self::fail('Se aceptó una confirmación sin abonos.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('payments', $e->errors());
        }
        self::assertSame('pending', $this->db->table('payment_links')->where('id', 5)->value('status'));
        self::assertSame(0, $this->db->transactionLevel());
    }
}
