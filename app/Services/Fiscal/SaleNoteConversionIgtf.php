<?php

namespace App\Services\Fiscal;

use App\Models\Tenant\{Cash, Company, Document, PaymentMethodType, SaleNotePayment};
use App\Services\Payments\{Classification, MethodCurrency, ReceiptDestination};
use App\Support\Exact\Decimal as D;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

/** Legacy receipts only. New notes freeze the fiscal decision on the day of payment. */
final class SaleNoteConversionIgtf
{
    public static function collect(Document $invoice, array $noteIds, $confirmation): bool
    {
        if (!$noteIds) return false;

        $company = Company::firstOrFail();
        $date = $invoice->date_of_issue->format('Y-m-d');
        $issuer = FiscalProfileService::at($company, $date);
        $percentage = D::of($company->igtf_rate ?? 0);
        if (!SpecialTaxpayerPolicy::spe($issuer, $date)) return false;

        $sources = SaleNotePayment::withoutEagerLoads()->whereIn('sale_note_id', $noteIds)
            ->where('currency_type_id', 'USD')->orderBy('id')->lockForUpdate()->get();
        $bases = [];
        foreach ($sources as $source) {
            if (isset($source->calculation_snapshot['sale_note_igtf'])) continue;
            $context = $source->payment_method_snapshot ?? [];
            $kind = $context['collection_kind'] ?? data_get($source->global_payment?->report_context, 'method.collection_kind');
            $cash = $kind === 'cash' || ($kind === null && $source->global_payment?->destination_type === Cash::class);
            if (!$cash) continue;
            $principal = D::readRequired($source, 'original_amount');
            if ($principal->isPositive()) $bases[(string)$source->id] = D::represent($principal);
        }
        $base = D::sum($bases);
        if ($base->isZero()) return false;
        if (!$company->igtf_enabled || !$percentage->isPositive()) {
            FiscalAmounts::error('sale_note_igtf_confirmation', 'Configure y habilite el IGTF antes de convertir una nota con cobros sujetos.');
        }
        $amount = D::of(FiscalAmounts::paymentTax(D::represent($base), $percentage));
        if ($amount->isZero()) return false;

        $method = PaymentMethodType::where('is_active', 1)->where('collection_kind', 'cash')
            ->where('currency_type_id', 'USD')->orderBy('id')->lockForUpdate()->first();
        if (!$method) FiscalAmounts::error('sale_note_igtf_confirmation', 'Configure un método activo de efectivo USD para cobrar el IGTF.');
        MethodCurrency::assertActiveCurrencies($invoice->getConnection(), ['USD']);
        // The receipt is posted to the open cash drawer of the operator confirming the new collection.
        $cash = \App\Services\Sellnow\CashContext::current() ?? Cash::where('user_id', auth()->id())
            ->where('state', true)->lockForUpdate()->first();
        if (!$cash || !$cash->state) FiscalAmounts::error('sale_note_igtf_confirmation', 'Abra la caja para cobrar el IGTF en efectivo USD.');

        $rate = $invoice->exchange_rate_sale;
        $currency = $invoice->currency_type_id;
        $converted = D::convert($amount, 'USD', $currency, $rate);
        // The existing invoice may already carry a fractional cent from another receipt.
        $previousPayable = D::readRequired($invoice, 'total_payable');
        $newPayable = D::of(D::represent(D::readRequired($invoice, 'total')->plus($converted), 2));
        $quote = [
            'amount' => D::represent($amount, 2, true),
            'currency' => 'USD',
            'rate' => D::represent($percentage),
            'method' => $method->description,
            'invoice_amount' => D::represent($newPayable->minus($previousPayable), 2, true),
            'invoice_currency' => $currency,
        ];
        $token = hash('sha256', json_encode([
            $quote, $bases, $rate, $date, (string)$method->id, (string)$cash->id,
            (string)$invoice->customer_id, (string)$invoice->establishment_id,
        ], JSON_THROW_ON_ERROR));
        if (!is_string($confirmation) || !hash_equals($token, $confirmation)) {
            throw new HttpResponseException(new JsonResponse([
                'code' => 'SALE_NOTE_IGTF_REQUIRED',
                'message' => 'Confirme el cobro del IGTF antes de emitir la factura.',
                'collection' => $quote + ['confirmation' => $token],
            ], 409));
        }

        $fields = [
            'date_of_payment' => $date, 'payment_method_type_id' => $method->id,
            'currency_type_id' => 'USD', 'exchange_rate' => $rate,
            'exchange_rate_date' => $invoice->exchange_rate_date ?? $date,
            'exchange_rate_source' => $invoice->exchange_rate_source ?? 'manual',
            'payment_method_snapshot' => Classification::snapshot($method) + $method->only(['is_cash', 'is_credit']),
        ];
        $values = ['original_amount' => D::of(0), 'tax_amount' => $amount, 'payment' => D::of(0), 'change' => D::of(0)];
        $receipt = $invoice->payments()->create($fields + D::values($values) + [
            'igtf_status' => 'subject',
            'calculation_snapshot' => D::snapshot($values + ['total_tendered' => $amount, 'tax_base_exact' => $base]),
            'operation_key' => (string)Str::uuid(),
            'fiscal_context' => [
                'issuer' => $issuer, 'date' => $date,
                'decision' => ['igtf_status' => 'subject', 'financial_intermediation' => 'none'],
                'sale_note_igtf' => ['sources' => $bases, 'confirmation' => $token],
            ],
        ]);
        $taxValues = [
            'percentage' => $percentage, 'base' => D::convert($base, 'USD', $currency, $rate),
            'amount' => $converted, 'base_ves' => D::convert($base, 'USD', 'VES', $rate),
            'amount_ves' => D::convert($amount, 'USD', 'VES', $rate),
        ];
        $invoice->taxes()->create(D::values($taxValues) + [
            'document_payment_id' => $receipt->id, 'tax_kind' => 'IGTF', 'code' => 'IGTF',
            'calculation_snapshot' => D::snapshot($taxValues),
        ]);

        FiscalDocumentPersistence::summarize($invoice);
        $applied = D::readRequired($invoice, 'total_payable')->minus($previousPayable);
        $application = ['original_amount' => $amount, 'tax_amount' => D::of(0), 'payment' => $applied,
            'converted_principal' => $converted, 'payment_adjustment' => $applied->minus($converted)];
        $invoice->payments()->create($fields + D::values(array_intersect_key($application, $values)) + [
            'receipt_parent_id' => $receipt->id, 'operation_key' => (string)Str::uuid(),
            'calculation_snapshot' => D::snapshot($application),
        ]);
        ReceiptDestination::attach($receipt, ['payment_destination_id' => 'cash']);
        FiscalDocumentPersistence::updateSettlementState($invoice);
        return true;
    }
}
