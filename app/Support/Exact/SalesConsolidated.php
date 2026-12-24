<?php

namespace App\Support\Exact;

// ######## INICIO CALCULOS EXACTOS SAB ########
/** Shared, unformatted report values. Never consult mutable catalog prices. */
final class SalesConsolidated
{
    public const AMOUNTS = ['gross_sale', 'discount', 'charge', 'net_sale', 'iva', 'other_adjustments'];
    public const METRICS = ['sold_quantity', 'returned_quantity', ...self::AMOUNTS];
    public const MONEY = ['total_sale', 'total_ves', 'total_usd', ...self::AMOUNTS];
    private const ADDITIVE = [...HeaderAllocation::FIELDS, ...self::METRICS];

    public const COMPONENT_LABELS = ['line_total'=>'Partidas', 'header_discount'=>'Descuentos de cabecera',
        'header_charge'=>'Cargos de cabecera', 'header_iva_adjustment'=>'Ajuste de IVA',
        'header_other_taxes'=>'Otros impuestos de cabecera', 'header_prepayment'=>'Anticipos'];

    /** Final presentation only; signed components add up to the represented document total. */
    public static function displayComponents(array $summary): array
    {
        $rows = [];
        foreach (self::COMPONENT_LABELS as $field=>$label) {
            $value = Decimal::readRequired($summary, $field);
            if (in_array($field, ['header_discount', 'header_prepayment'], true)) $value = $value->negated();
            $rows[] = ['id'=>$field, 'amount'=>Decimal::represent($value), 'calculation_snapshot'=>Decimal::snapshot(['amount'=>$value])];
        }
        $display = [];
        foreach (ReportProjection::money(new ReportDataset($rows), ['amount']) as $row) $display[$row['id']] = $row['display']['amount'];
        return $display;
    }

    public static function line($record, ?array $components = null): array
    {
        $data = is_array($record) ? $record : $record->getAttributes();
        $currency = $data['currency_type_id'] ?? null;
        if (!in_array($currency, ['VES', 'USD'], true)) throw new \UnexpectedValueException('Moneda ausente o inválida en el consolidado.');
        $quantity = Decimal::readRequired($record, 'quantity');
        // Una partida de ajuste tiene cantidad fiscal, pero no representa unidades vendidas.
        $type = $data['document_type_id'] ?? null;
        if ($type === '08' || ($type === '07' && array_key_exists('note_credit_type_id', $data)
            && !in_array($data['note_credit_type_id'], ['01', '07'], true))) {
            $quantity = Decimal::of(0);
        }
        if ($type === '07' && !$quantity->isZero()) {
            // Una anulación puede conservar una unidad fiscal sin devolución física.
            $snapshot = $data['calculation_snapshot'] ?? null;
            if (is_string($snapshot)) $snapshot = JsonDecimals::decode($snapshot);
            if (isset($snapshot['values']['inventory_quantity'])) {
                $quantity = Decimal::readRequired($record, 'inventory_quantity');
            }
        }
        $simple = $components === null && !array_key_exists('total_value', $data);
        $components ??= array_replace(array_fill_keys(HeaderAllocation::FIELDS, Decimal::of(0)),
            ['line_total'=>Decimal::readRequired($record, 'total'), 'report_total'=>Decimal::readRequired($record, 'total')]);
        $original = $components['report_total'];
        if ($type === '07') {
            $quantity = $quantity->negated();
            $original = $original->negated();
            $components = array_map(static fn($value)=>$value->negated(), $components);
        }
        if ($currency === 'USD') {
            $rate = $data['exchange_rate_sale'] ?? null;
            if ($rate === null || !Decimal::of($rate)->isPositive()) throw new \UnexpectedValueException('Falta la tasa histórica de la operación USD.');
            $total = Decimal::convert($original, 'USD', 'VES', $rate);
        } else $total = $original;
        $item = is_array($record) ? ($record['item'] ?? []) : $record->item;
        if (is_string($item)) $item = JsonDecimals::decode($item);
        $item = (array)$item;
        $presentation = (array)($item['presentation'] ?? []);
        $relation = !is_array($record) && $record->relationLoaded('relation_item') ? $record->relation_item : null;
        $brand = $relation && $relation->relationLoaded('brand') ? $relation->brand : null;
        $category = $relation && $relation->relationLoaded('category') ? $relation->category : null;
        $values = ['quantity'=>$quantity, 'item_quantity'=>$quantity, 'total_sale'=>$total, 'total_original'=>$original,
            'total_ves'=>$currency === 'VES' ? $original : Decimal::of(0),
            'total_usd'=>$currency === 'USD' ? $original : Decimal::of(0)];
        foreach ($components as $field=>$value) $values[$field] = Decimal::convert($value, $currency, 'VES', $data['exchange_rate_sale'] ?? null);
        $signed = static function (string $field) use ($record, $type, $currency, $data) {
            $value = Decimal::readRequired($record, $field);
            return Decimal::convert($type === '07' ? $value->negated() : $value, $currency, 'VES', $data['exchange_rate_sale'] ?? null);
        };
        $zero = Decimal::of(0);
        $values['sold_quantity'] = $quantity->isPositive() ? $quantity : $zero;
        $values['returned_quantity'] = $quantity->isNegative() ? $quantity->negated() : $zero;
        $base = $simple ? $total : $signed('total_value');
        $values['discount'] = ($simple ? $zero : $signed('total_discount'))->plus($values['header_discount']);
        $values['charge'] = ($simple ? $zero : $signed('total_charge'))->plus($values['header_charge']);
        $values['net_sale'] = $base->minus($values['header_discount'])->plus($values['header_charge']);
        $values['gross_sale'] = $values['net_sale']->plus($values['discount'])->minus($values['charge']);
        $values['iva'] = ($simple ? $zero : $signed('total_igv'))->plus($values['header_iva_adjustment']);
        // Impuestos distintos del IVA y anticipos ya están incluidos en el total documental.
        $values['other_adjustments'] = $total->minus($values['net_sale'])->minus($values['iva']);
        $customer = $data['report_customer'] ?? null;
        if (is_string($customer) && $customer !== '') $customer = JsonDecimals::decode($customer);
        return array_merge([
            'document_type_id'=>$type,
            'document_type'=>['01'=>'Factura', '07'=>'Nota de crédito', '08'=>'Nota de débito', '80'=>'Nota de venta'][$type] ?? '',
            'customer_name'=>((array)$customer)['name'] ?? '',
            'seller_name'=>$data['report_seller'] ?? '',
            'id'=>$data['id'],
            'report_key'=>($data['source_type'] ?? 'document').':'.$data['id'],
            'item_id'=>$data['item_id'],
            'item_internal_id'=>$item['internal_id'] ?? ($relation->internal_id ?? ''),
            'item_unit_type_id'=>$presentation['unit_type_id'] ?? $item['unit_type_id'] ?? ($relation->unit_type_id ?? ''),
            'item_description'=>$item['description'] ?? '',
            'brand'=>$brand ? ['id'=>$brand->id, 'name'=>$brand->name] : ['id'=>'', 'name'=>''],
            'category'=>$category->name ?? '',
            'category_name'=>$category->name ?? '',
            'series'=>$data['series'] ?? '',
            'number'=>$data['number'] ?? '',
            'date_of_issue'=>$data['date_of_issue'] ?? '',
            'currency_type_id'=>$currency,
            'report_currency_type_id'=>'VES',
            'exchange_rate_sale'=>$data['exchange_rate_sale'] ?? null,
            'currency_totals'=>[$currency=>Decimal::represent($original)],
            'calculation_snapshot'=>Decimal::snapshot($values),
        ], Decimal::values($values));
    }

    public static function summary(iterable $rows): array
    {
        $quantity = $total = Decimal::of(0);
        $products = [];
        $unit = null;
        $mixed = false;
        $components = array_fill_keys(self::ADDITIVE, Decimal::of(0));
        $currencies = ['VES'=>Decimal::of(0), 'USD'=>Decimal::of(0)];
        foreach ($rows as $row) {
            $products[$row['item_id']] = true;
            $unit ??= $row['item_unit_type_id'];
            $mixed = $mixed || $unit !== $row['item_unit_type_id'];
            $quantity = $quantity->plus(Decimal::readRequired($row, 'quantity'))->simplified();
            $total = $total->plus(Decimal::readRequired($row, 'total_sale'))->simplified();
            foreach ($components as $field=>$value) $components[$field] = $value->plus(Decimal::readRequired($row, $field))->simplified();
            foreach ($currencies as $currency=>$value) {
                if (isset($row['currency_type_id'])) {
                    if ($row['currency_type_id'] === $currency) $currencies[$currency] = $value->plus(Decimal::readRequired($row, 'total_original'))->simplified();
                } else {
                    $currencies[$currency] = $value->plus(Decimal::readRequired($row, 'total_'.strtolower($currency)))->simplified();
                }
            }
        }
        $values = ['quantity'=>$quantity, 'total_sale'=>$total, 'total_ves'=>$currencies['VES'], 'total_usd'=>$currencies['USD']] + $components;
        return array_merge(Decimal::values($values), ['product_count'=>count($products), 'mixed_units'=>$mixed, 'currency_totals'=>Decimal::values($currencies),
            'calculation_snapshot'=>Decimal::snapshot($values), 'currency_type_id'=>'VES']);
    }

    public static function group(iterable $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $key = json_encode([$row['item_id'], $row['item_unit_type_id']], JSON_THROW_ON_ERROR);
            if (!isset($groups[$key])) $groups[$key] = ['first'=>$row, 'quantity'=>Decimal::of(0), 'total_sale'=>Decimal::of(0), 'VES'=>Decimal::of(0), 'USD'=>Decimal::of(0), 'currencies'=>[]] + array_fill_keys(self::ADDITIVE, Decimal::of(0));
            $group = &$groups[$key];
            foreach (['quantity', 'total_sale'] as $field) $group[$field] = $group[$field]->plus(Decimal::readRequired($row, $field))->simplified();
            foreach (self::ADDITIVE as $field) $group[$field] = $group[$field]->plus(Decimal::readRequired($row, $field))->simplified();
            $currency = $row['currency_type_id'];
            $group['currencies'][$currency] = true;
            $group[$currency] = $group[$currency]->plus(Decimal::readRequired($row, 'total_original'))->simplified();
            unset($group);
        }
        return array_values(array_map(static function (array $group): array {
            $values = ['quantity'=>$group['quantity'], 'total_sale'=>$group['total_sale'], 'total_ves'=>$group['VES'], 'total_usd'=>$group['USD']];
            foreach (self::ADDITIVE as $field) $values[$field] = $group[$field];
            $first = $group['first'];
            unset($first['currency_type_id'], $first['total_original'], $first['item_quantity'],
                $first['document_type_id'], $first['document_type'], $first['customer_name'], $first['seller_name'],
                $first['date_of_issue'], $first['series'], $first['number'], $first['exchange_rate_sale']);
            return array_merge($first, Decimal::values($values), ['id'=>json_encode([$first['item_id'], $first['item_unit_type_id']], JSON_THROW_ON_ERROR),
                'report_key'=>'item:'.json_encode([$first['item_id'], $first['item_unit_type_id']], JSON_THROW_ON_ERROR),
                'currency_totals'=>array_intersect_key(Decimal::values(['VES'=>$group['VES'], 'USD'=>$group['USD']]), $group['currencies']), 'calculation_snapshot'=>Decimal::snapshot($values)]);
        }, $groups));
    }

    /** Group one sorted key at a time; repeated lines do not grow memory usage. */
    public static function groupedDataset(iterable $rows): ReportDataset
    {
        $key = static fn($row)=>json_encode([$row['item_id'], $row['item_unit_type_id']], JSON_THROW_ON_ERROR);
        // Compact each batch before external sorting; repeated products need very few runs.
        $partials = new ReportDataset((function () use ($rows) {
            $batch = [];
            foreach ($rows as $row) {
                $batch[] = $row;
                if (count($batch) === 500) {
                    foreach (self::group($batch) as $group) yield $group;
                    $batch = [];
                }
            }
            if ($batch) foreach (self::group($batch) as $group) yield $group;
        })());
        $sorted = $partials->sorted(static fn($a,$b)=>strcmp($key($a), $key($b)));
        $groups = new ReportDataset((function () use ($sorted, $key) {
            $currentKey = null; $first = null; $values = []; $currencies = [];
            $finish = static function ($first, $values, $currencies): array {
                return array_merge($first, Decimal::values($values), ['calculation_snapshot'=>Decimal::snapshot($values),
                    'currency_totals'=>array_intersect_key(Decimal::values(['VES'=>$values['total_ves'], 'USD'=>$values['total_usd']]), $currencies)]);
            };
            foreach ($sorted as $row) {
                $rowKey = $key($row);
                if ($currentKey !== $rowKey) {
                    if ($first !== null) yield $finish($first, $values, $currencies);
                    $first = $row; $currentKey = $rowKey;
                    $currencies = [];
                    $values = array_fill_keys(array_merge(['quantity','total_sale','total_ves','total_usd'], self::ADDITIVE), Decimal::of(0));
                }
                foreach (['quantity','total_sale'] as $field) $values[$field] = $values[$field]->plus(Decimal::readRequired($row,$field))->simplified();
                foreach (['total_ves','total_usd'] as $field) $values[$field] = $values[$field]->plus(Decimal::readRequired($row,$field))->simplified();
                foreach (self::ADDITIVE as $field) $values[$field] = $values[$field]->plus(Decimal::readRequired($row,$field))->simplified();
                foreach (array_keys($row['currency_totals']) as $currency) $currencies[$currency] = true;
            }
            if ($first !== null) yield $finish($first, $values, $currencies);
        })());

        // Los cocientes se calculan sobre grupos definitivos, nunca sobre páginas ni lotes.
        $total = $groups->sum('total_sale');
        return $groups->map(static function ($row) use ($total) {
            $quantity = Decimal::readRequired($row, 'quantity');
            $ratios = [
                'average_price'=>$quantity->isZero() ? null : Decimal::readRequired($row, 'net_sale')->dividedBy($quantity),
                'sales_share'=>$total->isZero() ? null : Decimal::readRequired($row, 'total_sale')->multipliedBy(100)->dividedBy($total),
            ];
            foreach ($ratios as $field=>$value) {
                $row[$field] = $value === null ? null : Decimal::represent($value);
                if ($value !== null) $row['calculation_snapshot']['values'][$field] = Decimal::fraction($value);
            }
            return $row;
        });
    }
}
// ######## FIN CALCULOS EXACTOS SAB ########
