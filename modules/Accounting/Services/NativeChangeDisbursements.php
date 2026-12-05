<?php

namespace Modules\Accounting\Services;

use App\Models\Tenant\DocumentChangeDisbursement;
use App\Support\Exact\Decimal as D;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Support\{NativePaymentMovement, TenantDB as DB};

/** Verifies the complete cash outflow recorded against a SAB receipt. */
final class NativeChangeDisbursements
{
    public function observe(object $parent, array $receipt, string $rate, bool $lock = false, bool $forReconciliation = false): array
    {
        $change = D::of($receipt['change']);
        if ($change->isZero()) { return []; }
        $reversedAt = $forReconciliation ? ($parent->reversed_at ?? null) : null;
        if (($receipt['cash_basis'] !== 'net_plus_separate_change' && !$reversedAt) ||
            !DB::getSchemaBuilder()->hasTable('document_change_disbursements')) { throw $this->inconsistent(); }
        if ($reversedAt && (substr($reversedAt, 0, 10) < $receipt['date'] ||
            empty($parent->reversed_by) || trim((string) ($parent->reversal_reason ?? '')) === '')) {
            throw $this->inconsistent();
        }
        $query = DB::table('document_change_disbursements')->where('document_payment_id', $parent->id)->orderBy('position')->limit(21);
        if ($lock) { $query->lockForUpdate(); }
        $rows = $query->get();
        $results = [];
        $total = D::of(0);
        if ($rows->count() > 20) { throw $this->inconsistent(); }
        foreach ($rows as $row) {
            $query = DB::table('global_payments')->where('payment_type', DocumentChangeDisbursement::class)
                ->where('payment_id', $row->id)->orderBy('id')->limit(2);
            if ($lock) { $query->lockForUpdate(); }
            $proof = NativePaymentMovement::inspect($query->get()->all(), 'change',
                $row->payment_method_type_id, $row->currency_type_id, $receipt['date']);
            $amount = D::readRequired($row, 'original_amount');
            $equivalent = D::readRequired($row, 'source_equivalent');
            $validReversal = $reversedAt
                ? $row->reversed_at && $row->reversed_at >= $receipt['date'] && $row->reversed_at <= $reversedAt
                : !$row->reversed_at;
            if ($proof['state'] !== 'active' || !$validReversal || $row->date_of_payment !== $receipt['date'] ||
                (int) $row->document_id !== (int) $parent->document_id ||
                !D::readRequired($row, 'exchange_rate')->isEqualTo($rate) || !$amount->isPositive() ||
                !$equivalent->isEqualTo(D::convert($amount, $row->currency_type_id, $receipt['received_currency'], $rate))) {
                throw $this->inconsistent();
            }
            $total = $total->plus($equivalent);
            $results[] = ['id' => (string) $row->id, 'date' => $row->date_of_payment, 'currency' => $row->currency_type_id,
                'amount' => D::fraction($amount), 'movement' => $proof['movement']];
            if ($reversedAt) { $results[array_key_last($results)]['reversed_on'] = substr($reversedAt, 0, 10); }
        }
        if (!$total->isEqualTo($change) &&
            (!$forReconciliation || !$this->matchesRecordedAdjustment($parent, $total, $change))) {
            throw $this->inconsistent();
        }
        return $results;
    }

    private function matchesRecordedAdjustment(object $parent, \Brick\Math\BigRational $total, \Brick\Math\BigRational $change): bool
    {
        $context = json_decode($parent->fiscal_context ?? '{}', true, 512, JSON_THROW_ON_ERROR);
        $snapshot = $context['change_disbursement']['calculation_snapshot'] ?? null;
        if (!$snapshot || !D::of(D::represent($total, 2))->isEqualTo($change)) { return false; }
        $recorded = ['calculation_snapshot' => $snapshot];
        return D::readRequired($recorded, 'change')->isEqualTo($change)
            && D::readRequired($recorded, 'source_equivalent')->isEqualTo($total)
            && D::readRequired($recorded, 'settlement_adjustment')->isEqualTo($total->minus($change));
    }

    private function inconsistent(): ApiProblem
    {
        return new ApiProblem('IGTF_SOURCE_INCONSISTENT', 'Los importes, el vuelto o los vínculos fiscales del cobro de SAB requieren revisión.', 409);
    }
}
