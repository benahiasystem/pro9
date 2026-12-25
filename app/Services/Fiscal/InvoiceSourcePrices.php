<?php

namespace App\Services\Fiscal;

use App\Services\ExchangeRates\{SalesBalance, SalesExchangeRateService};
use App\Database\IntegerTransport;
use App\Models\Tenant\{Document, Quotation, SaleNote};
use App\Services\{ExportInvoicePolicy, SalesDocumentCurrency};
use App\Services\ExchangeRates\{ExchangeRateMath, TenantExchangeRateService};
use App\Services\Payments\{ConvertedReceipt, QuotationReceiptsRequired, SaleNoteReceiptsRequired};
use App\Support\Exact\{Decimal as D, HeaderAllocation, LineCalculation};
use App\Support\Venezuela\Localization;
use Modules\Order\Models\OrderNote;
use Modules\Sale\Models\TechnicalService;

// ######## INICIO MONEDA DOCUMENTAL DE VENTAS ########
final class InvoiceSourcePrices
{
    public static function resolveOrder(array $input, array $notes): array
    {
        $requested = null;
        if (!empty($input['order_note_id'])) {
            $requested = IntegerTransport::positiveKey($input['order_note_id']);
            if ($requested === null) {
                FiscalAmounts::error('order_note_id', 'Seleccione un identificador de pedido válido.');
            }
            $input['order_note_id'] = $requested;
        }
        if (count($notes) === 1) {
            $note = SaleNote::withoutEagerLoads()->findOrFail($notes[0]);
            if ($requested !== null && (string) $requested !== (string) $note->order_note_id) {
                FiscalAmounts::error('order_note_id', 'El pedido no coincide con el origen de la nota de venta.');
            }
            if ($note->order_note_id) $input['order_note_id'] = $note->order_note_id;
        } elseif (count($notes) > 1 && $requested !== null) {
            FiscalAmounts::error('order_note_id', 'Las notas relacionadas no admiten un pedido de origen adicional.');
        }
        return $input;
    }

    public static function prepare(array $input, array $saleNotes): array
    {
        if (!$saleNotes && empty($input['quotation_id']) && empty($input['order_note_id'])
            && empty($input['technical_service_id']) && empty($input['_validated_dispatch_ids'])) {
            return [$input, null];
        }
        if (!SalesDocumentCurrency::usesBolivars()) return [$input, null];

        $sources = $saleNotes ? SaleNote::withoutEagerLoads()->whereKey($saleNotes)->orderBy('id')->lockForUpdate()->get()->all() : [];
        if (!$sources) {
            foreach (['quotation_id' => Quotation::class, 'order_note_id' => OrderNote::class,
                'technical_service_id' => TechnicalService::class] as $field => $model) {
                if (empty($input[$field])) continue;
                $id = IntegerTransport::positiveKey($input[$field]);
                if ($id === null) FiscalAmounts::error($field, 'Seleccione un documento de origen válido.');
                $sources[] = $model::withoutEagerLoads()->lockForUpdate()->findOrFail($id);
                break;
            }
        }

        $lines = collect();
        foreach ($sources as $source) {
            if ((string) $source->customer_id !== (string) ($input['customer_id'] ?? '')
                || (string) $source->establishment_id !== (string) ($input['establishment_id'] ?? '')
                || $source->currency_type_id !== 'VES') {
                FiscalAmounts::error('items', 'El origen debe corresponder al cliente, sucursal y moneda de la factura.');
            }
            $lines = $lines->concat($source->items()->withoutEagerLoads()->orderBy('id')->lockForUpdate()->get());
        }
        $linesByItem = $lines->groupBy('item_id');
        $containsUsd = false;
        $owners = [];
        foreach ($input['items'] as $position => &$row) {
            $mode = $row['source_price_mode'] ?? null;
            if ($mode !== null && !in_array($mode, ['manual', 'source'], true)) {
                FiscalAmounts::error('items.source_price_mode', 'Indique un modo de precio válido.');
            }
            if ($mode === 'manual' && empty($row['price_input'])) FiscalAmounts::error('items.price_input', 'Indique el precio manual de la partida.');
            $containsUsd = $containsUsd || ($row['price_input']['currency_type_id'] ?? null) === 'USD';
            $matches = $linesByItem->get($row['item_id'] ?? '', collect());
            $ids = array_map('strval', array_column($row['source_sale_note_items'] ?? [], 'sale_note_item_id'));
            if ($ids && $saleNotes) $matches = $matches->filter(fn ($line) => in_array((string) $line->id, $ids, true));
            if (!$saleNotes && !empty($row['source_item_id'])) {
                $matches = $matches->filter(fn ($line) => (string) $line->id === (string) $row['source_item_id']);
                if ($matches->isEmpty()) FiscalAmounts::error('items', 'La partida indicada no pertenece al documento de origen.');
            }
            if ($matches->isEmpty()) continue;
            if ($mode === 'manual') {
                continue;
            }
            $manualPrice = $row['price_input'] ?? null;
            if (($manualPrice['currency_type_id'] ?? null) === 'VES') {
                // An amount entered in Bs. after loading the original price is a new agreement.
                $submittedPrice = LineCalculation::priceInput($manualPrice['amount'] ?? null);
                if (($manualPrice['includes_iva'] ?? true) === false && ($row['affectation_igv_type_id'] ?? '') === '10') {
                    $submittedPrice = $submittedPrice->multipliedBy(D::of(1)->plus(D::of(Localization::exactTaxPercentage())->dividedBy(100)));
                }
                // A fractional input retains an explicit exact price even when its
                // twelve-place display happens to match the source price.
                $fractionalInput = is_array($manualPrice['amount'] ?? null);
                if (!$matches->contains(fn ($line) => $fractionalInput
                    ? D::readRequired($line, 'unit_price')->isEqualTo($submittedPrice)
                    : D::represent(D::readRequired($line, 'unit_price')) === D::represent($submittedPrice))) continue;
            }
            $prices = $matches->map(static function ($line) {
                return $line->calculation_snapshot['inputs']['price_input'] ?? [
                    'amount' => D::fraction(D::readRequired($line, 'unit_price')),
                    'currency_type_id' => 'VES',
                    'includes_iva' => true,
                ];
            })->uniqueStrict()->values();
            if ($prices->count() > 1 && $prices->contains('currency_type_id', 'USD')) {
                FiscalAmounts::error('items', 'Identifique las partidas de origen que tienen precios distintos.');
            }
            if ($prices->count() !== 1 || $prices->first()['currency_type_id'] !== 'USD') continue;
            $row['price_input'] = $prices->first();
            $owners[$position] = $matches->map(fn ($line) => (string)($line->sale_note_id ?? $line->quotation_id))
                ->unique()->values()->all();
            $containsUsd = $containsUsd || $row['price_input']['currency_type_id'] === 'USD';
        }
        unset($row);
        $salesOrigin = $sources && ($saleNotes || !empty($input['quotation_id']));
        $commercialEnabled = $salesOrigin && self::usesSalesRates((new Document())->getConnection());
        if (!$containsUsd && !$commercialEnabled) return [$input, null];

        $date = $input['date_of_issue'];
        // ######## INICIO TASAS COMERCIALES ########
        $received = D::of(0);
        $receipts = [];
        $document = new Document($input);
        foreach ($input['payments'] ?? [] as $payment) {
            if ($origin = ConvertedReceipt::resolve($document, $payment)) {
                $received = $received->plus(D::inputRational($payment['payment'], 'payments'));
                $owner = $origin['sale_note_id'] ?? $origin['quotation_id'] ?? null;
                if ($owner) $receipts[$owner][] = $payment;
            }
        }
        $allocations = [];
        $commercial = null;
        $settled = false;
        if ($salesOrigin) {
            $original = ExchangeRateMath::rate($sources[0]->exchange_rate_sale);
            $settled = true;
            foreach ($sources as $source) {
                $payable = $source instanceof SaleNote ? \App\Support\Exact\SaleNoteBalance::payable($source) : null;
                $allocation = new SalesBalance(D::read($source, 'total'), $original, $receipts[$source->id] ?? [], $payable);
                $allocations[$source->id] = $allocation;
                $settled = $settled && $allocation->settled();
            }
            if ($settled) {
                $commercial = ['rate'=>$original, 'date'=>$sources[0]->date_of_issue->format('Y-m-d'),
                    'source'=>'original', 'warning'=>false];
            } elseif ($commercialEnabled) {
                $commercial = app(SalesExchangeRateService::class)->resolve($date, null, false);
                if (empty($commercial['rate'])) SalesExchangeRateService::invalid('Registre una tasa temporal de ventas antes de convertir.');
            }
        }
        $rate = $commercial['rate'] ?? ExchangeRateMath::rate(app(TenantExchangeRateService::class)->exchange($date)['sale']);
        $input['exchange_rate_sale'] = $rate;
        $input['exchange_rate_date'] = $commercial['date'] ?? $date;
        $input['exchange_rate_source'] = $commercial['source'] ?? 'bcv';
        if ($commercial && !empty($input['source_price_confirmation'])) {
            SalesExchangeRateService::applyToPayments($input, $rate, $commercial['source'], $commercial['date']);
        }
        // ######## FIN TASAS COMERCIALES ########

        $export = ExportInvoicePolicy::isExport(ExportInvoicePolicy::operation($input));
        foreach ($input['items'] as $position => &$row) {
            $row['currency_type_id'] = 'VES';
            $row['exchange_rate_sale'] = $rate;
            if ($receipts && isset($owners[$position]) && !$settled) {
                $ids = $owners[$position];
                if (count($ids) !== 1) {
                    FiscalAmounts::error('items', 'Para conservar los abonos, facture las partidas de estas notas sin agrupar.');
                }
                $allocation = $allocations[$ids[0]];
                $row['price_input'] = $allocation->reprice($row['price_input'], $rate, true);
            }
            // DocumentInput transports the charge factor. Match that operand in the preview.
            foreach ($row['charges'] ?? [] as $index => $charge) {
                if (isset($charge['factor'])) unset($row['charges'][$index]['percentage']);
            }
        }
        unset($row);
        $items = collect($input['items'])->map(static function (array $row) {
            $taxed = ($row['affectation_igv_type_id'] ?? null) === '10';
            return LineCalculation::fromRecord($row, $taxed ? Localization::exactTaxPercentage() : '0');
        });
        $document = new Document($input);
        $values = ExactDocumentSummary::commercial($document, $items, $export, static function () {});
        $advance = HeaderAllocation::includesAdvance($document->discounts) ? D::of(0) : D::read($document, 'total_prepayment');
        $otherTaxes = D::sum(array_map(static function (array $tax) {
            return D::of(D::input($tax['base'] ?? null, 'taxes.base'))
                ->multipliedBy(D::input($tax['percentage'] ?? null, 'taxes.percentage'))->dividedBy(100);
        }, $input['taxes'] ?? []));
        $total = $values['total_value']->plus($values['total_igv'])->plus($otherTaxes)->minus($advance);
        // Compare receipts against the collectible amount, keeping the exact total for the signature.
        $balance = ($commercial ? D::of(D::represent($total, 2)) : $total)->minus($received);
        if ($balance->isNegative()) {
            FiscalAmounts::error('payments', 'Los abonos superan el nuevo total por Bs. '.D::format($balance->abs(), 2).'.');
        }
        $confirmation = [
            'reference'=>$commercial,
            'date' => $date,
            'rate' => $rate,
            'customer' => (string) $input['customer_id'],
            'establishment' => (string) $input['establishment_id'],
            'total' => D::fraction($total),
            'applied' => D::fraction($received),
            'items' => $items->map(function ($line) use ($input, $linesByItem) {
                $id = $line['item_id'] ?? '';
                // The service controller creates its labor item only on submission.
                if (!empty($input['technical_service_id']) && !$linesByItem->has($id)) $id = '';
                return [(string) $id, $line['calculation_snapshot']['values']];
            })->all(),
            'sources' => array_map(fn ($source) => [$source->getTable(), (string) $source->id], $sources),
            'dispatches' => $input['_validated_dispatch_ids'] ?? [],
        ];
        return [$input, [
            'rate' => $rate,
            'reference'=>$commercial,
            'source_total' => $sources ? D::format(D::sum(array_map(fn ($source) => D::read($source, 'total'), $sources)), 2) : null,
            'total' => D::represent($total, 2),
            'applied' => D::represent($received, 2),
            'balance' => D::represent($balance, 2),
            'exact_total' => D::fraction($total),
            'confirmation' => hash_hmac('sha256', json_encode($confirmation, JSON_THROW_ON_ERROR), config('app.key')),
        ]];
    }

    private static function usesSalesRates($db): bool
    {
        return $db->getSchemaBuilder()->hasTable('sales_exchange_rates')
            && ($db->table('configurations')->value('sales_rate_version') || $db->table('sales_exchange_rates')->exists()
                || (app()->bound('request') && request()->is('documents', 'documents/source-price-preview')));
    }

    public static function preview(array $input): ?array
    {
        SalesDocumentCurrency::validate($input['currency_type_id'] ?? null);
        // No BCV network request while the source documents and receipts are locked.
        $db = (new Document())->getConnection();
        if ((!empty($input['quotation_id']) || !empty($input['sale_note_id']) || !empty($input['sale_notes_relateds']))
            && self::usesSalesRates($db)) {
            app(SalesExchangeRateService::class)->warm($input['date_of_issue']);
        }
        return (new Document())->getConnection()->transaction(function () use ($input) {
            $input = PrepaymentReference::prepare($input);
            $notes = SaleNoteReceiptsRequired::lockOwners($input);
            $input = self::resolveOrder($input, $notes);
            QuotationReceiptsRequired::assertPresent($input['quotation_id'] ?? null, $input['payments'] ?? []);
            SaleNoteReceiptsRequired::assertPresent($notes, $input['payments'] ?? []);
            $input = OrderInvoiceInventory::prepare($input, false, null, count($notes) === 1 ? (int) $notes[0] : null);
            $input = DeliveryOrderInvoiceInventory::prepare($input);
            $input = SaleNoteInvoiceInventory::prepare($input, $notes);
            return self::prepare($input, $notes)[1];
        });
    }
}
// ######## FIN MONEDA DOCUMENTAL DE VENTAS ########
