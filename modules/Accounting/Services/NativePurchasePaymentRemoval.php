<?php

namespace Modules\Accounting\Services;

use App\Models\Tenant\{Purchase, PurchasePayment};
use Illuminate\Support\Facades\DB as Database;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Support\{ReconciliationHash, TenantDB as DB};

/** Records the documentary effect of the SAB purchase-payment removal. */
final class NativePurchasePaymentRemoval
{
    public const TABLE = 'accounting_native_purchase_payment_removals';

    public function remove(int|string $id): void
    {
        Database::connection('tenant')->transaction(function () use ($id) {
            $payment = PurchasePayment::withoutEagerLoads()->lockForUpdate()->findOrFail($id);
            $this->deleteAndKeepEvidence($payment, now('America/Caracas')->toDateString());
        });
    }

    /** Called inside the transaction that already locked the purchase before removing its children. */
    public function removePaymentsBeforeDeletingPurchase(Purchase $purchase): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('La eliminación de los pagos requiere la transacción de la compra.');
        }
        $date = now('America/Caracas')->toDateString();
        $payments = $purchase->purchase_payments()->withoutEagerLoads()->orderBy('id')->lockForUpdate()->get();
        foreach ($payments as $payment) {
            $this->deleteAndKeepEvidence($payment, $date);
        }
    }

    public function recoveryControls(string $epoch): ?array
    {
        DB::assertReadSnapshot();
        if (!DB::getSchemaBuilder()->hasTable(self::TABLE)) { return null; }

        $digest = hash_init('sha256');
        $count = 0;
        $rows = DB::table(self::TABLE . ' as removal')
            ->join('accounting_native_outbox as source', 'source.event_uuid', '=', 'removal.event_uuid')
            ->where('source.epoch', $epoch)
            ->select('removal.*', 'source.body', 'source.resource_table', 'source.action', 'source.id as capture_order')
            ->lazyById(128, 'source.id', 'capture_order');
        foreach ($rows as $row) {
            $body = json_decode($row->body, false, 512, JSON_THROW_ON_ERROR);
            if ($row->resource_table !== 'purchase_payments' || $row->action !== 'delete' ||
                !hash_equals($row->event_body_hash, ReconciliationHash::content($body)) ||
                !in_array($row->currency, ['VES', 'USD'], true)) {
                throw new ApiProblem('NATIVE_PURCHASE_REMOVAL_INTEGRITY',
                    'La evidencia recuperada del reverso documental de la compra no coincide con su captura en SAB.', 409);
            }
            hash_update($digest, ReconciliationHash::content([
                $row->event_uuid, $row->effective_date, $row->currency, $row->event_body_hash,
            ]));
            ++$count;
        }

        return $count ? ['count' => $count, 'sha256' => hash_final($digest)] : null;
    }

    private function deleteAndKeepEvidence(PurchasePayment $payment, string $date): void
    {
        $payment->delete();

        if (!DB::getSchemaBuilder()->hasTable(self::TABLE)) { return; }

        // The capture trigger locks the parent and records this deletion in the same transaction.
        $event = DB::table('accounting_native_outbox')->where('resource_table', 'purchase_payments')
            ->where('native_id', $payment->getKey())->where('action', 'delete')
            ->whereRaw("(body ->> 'treasury_xid') = pg_current_xact_id()::text")
            ->orderByDesc('id')->first(['event_uuid', 'body']);
        if (!$event) { return; }
        $body = json_decode($event->body, false, 512, JSON_THROW_ON_ERROR);
        $review = $body->purchase_reviews->before ?? null;
        if (!$review) { return; }
        $currency = DB::table('purchases')->where('id', $payment->purchase_id)
            ->where('external_id', $review->purchase_external_id)->whereNull('deleted_at')
            ->value('currency_type_id');
        if (!in_array($currency, ['VES', 'USD'], true)) { return; }

        DB::table(self::TABLE)->insert([
            'event_uuid' => $event->event_uuid,
            'effective_date' => $date,
            'currency' => $currency,
            'event_body_hash' => ReconciliationHash::content($body),
        ]);
    }
}
