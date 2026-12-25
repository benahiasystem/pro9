<?php
// ######## INICIO TASAS COMERCIALES ########
namespace App\Services\ExchangeRates;

use App\Support\Exact\Decimal as D;
use App\Support\Exact\LineCalculation;
use Brick\Math\BigRational;

/** Only the unpaid fraction of a USD price follows the new commercial rate. */
final class SalesBalance
{
    private BigRational $paid;
    private BigRational $covered;
    private BigRational $total;

    public function __construct($total, public readonly string $originalRate, array $receipts, private ?BigRational $payable = null)
    {
        $this->total = D::of($total);
        $this->paid = $this->covered = D::of(0);
        foreach ($receipts as $receipt) {
            $principal = D::inputRational($receipt['payment'], 'payments');
            $rate = ExchangeRateMath::rate($receipt['exchange_rate'] ?? $originalRate);
            $this->paid = $this->paid->plus($principal);
            // The VES equivalent may already have been rounded to cents.
            $covered = ($receipt['currency_type_id'] ?? null) === 'USD' && isset($receipt['original_amount'])
                ? D::inputRational($receipt['original_amount'], 'payments.original_amount')
                : $principal->dividedBy($rate);
            $this->covered = $this->covered->plus($covered);
        }
    }

    public function settled(): bool
    {
        return $this->paid->isPositive() && $this->paid->isEqualTo($this->payable ?? D::of(D::represent($this->total, 2)));
    }

    public function reprice(array $price, string $current, bool $mixed = false): array
    {
        if (!$this->paid->isPositive() || $price['currency_type_id'] !== 'USD') return $price;
        if ($this->settled()) {
            if (!$mixed) return $price;
            $amount = LineCalculation::priceInput($price['amount'])->multipliedBy($this->originalRate);
            return ['currency_type_id'=>'VES', 'includes_iva'=>$price['includes_iva'] ?? true,
                'amount'=>D::fraction($amount), 'sales_balance'=>['original_usd'=>$price['amount'],
                    'paid_ves'=>D::fraction($amount), 'pending_usd'=>D::fraction(D::of(0)), 'rate'=>$this->originalRate]];
        }
        if (!$this->total->isPositive()) SalesExchangeRateService::invalid('Total de origen inválido.');
        $usd = $this->total->dividedBy($this->originalRate);
        $remaining = $usd->minus($this->covered);
        if ($remaining->isNegative()) SalesExchangeRateService::invalid('Los abonos superan el saldo en dólares.');
        $share = LineCalculation::priceInput($price['amount'])->dividedBy($usd);
        $paid = $share->multipliedBy($this->paid);
        $pending = $share->multipliedBy($remaining);
        return [
            'currency_type_id'=>'VES', 'includes_iva'=>$price['includes_iva'] ?? true,
            'amount'=>D::fraction($paid->plus($pending->multipliedBy($current))),
            'sales_balance'=>['original_usd'=>$price['amount'], 'paid_ves'=>D::fraction($paid),
                'pending_usd'=>D::fraction($pending), 'rate'=>$current],
        ];
    }
}
// ######## FIN TASAS COMERCIALES ########
