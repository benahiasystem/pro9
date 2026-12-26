@if(count($records))
@php
    $quantityStyle = static fn($value) => !$excel && strlen($value) > 11 ? 'font-size:7px' : '';
    $amounts = ['gross_sale'=>'Venta bruta', 'discount'=>'Descuentos', 'charge'=>'Cargos'];
    if (!empty($reportSummary['rounding']['rounding_net_sale'])) $amounts['rounding_net_sale'] = 'Redondeo neto';
    $amounts += ['net_sale'=>'Venta neta sin IVA', 'iva'=>'IVA', 'other_adjustments'=>'Otros ajustes'];
    if (!empty($reportSummary['rounding']['rounding_total_sale'])) $amounts['rounding_total_sale'] = 'Redondeo total';
    $amounts['total_sale'] = 'Total (Bs.)';
    $amount = static function ($row, $field) use ($excel) {
        if (!isset($row['display'][$field]) && !isset($row[$field])) return '—';
        $value = $row['display'][$field] ?? \App\Support\Exact\Decimal::readRequired($row, $field);
        return $excel ? \App\Support\Exact\Decimal::represent($value, 2, true)
            : \App\Support\Exact\Decimal::format($value, 2, ',', '.');
    };
    $currencies = \App\Services\SalesDocumentCurrency::usesBolivars() && \App\Support\Exact\Decimal::readRequired($reportSummary, 'total_usd')->isZero()
        ? ['VES'] : ['VES', 'USD'];
@endphp
<table class="sales-report">
    <thead><tr>
        <th>#</th>
        @if($detail)<th>Documento</th>@endif
        @if($excel)
            <th>Código interno</th><th>Producto</th><th>Unidad</th><th>Categoría</th><th>Marca</th>
            @if($detail)<th>Fecha</th><th>Tipo</th><th>Cliente</th><th>Vendedor</th>@endif
        @else
            <th style="width:17%">Producto / Código / Unidad<br>Categoría / Marca</th>
            @if($detail)<th style="width:14%">Cliente / Vendedor</th>@endif
        @endif
        @unless($detail)<th>Vendida</th><th>Devuelta</th>@endunless
        <th>Cantidad neta</th>
        @unless($detail)<th>Precio promedio</th>@endunless
        @foreach($amounts as $label)<th>{{ $label }}</th>@endforeach
        @unless($detail)<th>Participación (%)</th>@endunless
        @if($excel)
            @foreach($currencies as $currency)<th>Original ({{ $currency }})</th>@endforeach
        @else
            <th style="width:9%">Moneda original</th>
        @endif
    </tr></thead>
    <tbody>
    @foreach($records as $value)
        <tr>
            <td class="celda">{{ $loop->iteration }}</td>
            @if($detail)
                <td class="celda" data-type="s">@unless($excel){{ $value['date_of_issue'] }}<br>{{ $value['document_type'] }}<br>@endunless{{ \App\Services\Fiscal\FiscalIdentity::numberFull($value['series'], $value['number']) }}</td>
            @endif
            @if($excel)
                @foreach(['item_internal_id','item_description','item_unit_type_id','category_name'] as $key)
                    <td data-type="s">{{ $value[$key] }}</td>
                @endforeach
                <td data-type="s">{{ $value['brand']['name'] }}</td>
                @if($detail)
                    @foreach(['date_of_issue','document_type','customer_name','seller_name'] as $key)
                        <td data-type="s">{{ $value[$key] }}</td>
                    @endforeach
                @endif
            @else
                <td class="celda" style="text-align:left">
                    <strong>{{ $value['item_description'] }}</strong><br>
                    {{ $value['item_internal_id'] }} · {{ $value['item_unit_type_id'] }}<br>
                    {{ $value['category_name'] ?: '—' }} / {{ $value['brand']['name'] ?: '—' }}
                </td>
                @if($detail)<td class="celda">{{ $value['customer_name'] ?: '—' }}<br>{{ $value['seller_name'] ?: '—' }}</td>@endif
            @endif
            @unless($detail)
                <td class="celda" data-type="s" style="{{ $quantityStyle($value['sold_quantity']) }}">{{ $excel ? $value['sold_quantity'] : str_replace('.', ',', $value['sold_quantity']) }}</td>
                <td class="celda" data-type="s" style="{{ $quantityStyle($value['returned_quantity']) }}">{{ $excel ? $value['returned_quantity'] : str_replace('.', ',', $value['returned_quantity']) }}</td>
            @endunless
            <td class="celda" data-type="s" style="{{ $quantityStyle($value['quantity']) }}">{{ $excel ? $value['quantity'] : str_replace('.', ',', $value['quantity']) }}</td>
            @unless($detail)<td class="celda" data-type="s">{{ $amount($value, 'average_price') }}</td>@endunless
            @foreach($amounts as $field=>$label)<td class="celda" data-type="s">{{ $amount($value, $field) }}</td>@endforeach
            @unless($detail)<td class="celda" data-type="s">{{ $amount($value, 'sales_share') }}</td>@endunless
            @if($excel)
                @foreach($currencies as $currency)
                    <td data-type="s">{{ isset($value['currency_totals'][$currency]) ? $amount($value, 'total_'.strtolower($currency)) : '' }}</td>
                @endforeach
            @else
                <td class="celda">
                    @foreach($value['currency_totals'] as $currency=>$original)
                        {{ $currency }} {{ $amount($value, 'total_'.strtolower($currency)) }}<br>
                    @endforeach
                </td>
            @endif
        </tr>
    @endforeach
        <tr class="sales-total">
            <td class="celda" colspan="{{ $excel ? ($detail ? 11 : 6) : ($detail ? 4 : 2) }}">Total</td>
            @foreach($detail ? ['quantity'] : ['sold_quantity','returned_quantity','quantity'] as $field)
                <td class="celda" data-type="s" style="{{ $quantityStyle($reportSummary[$field]) }}">{{ $reportSummary['mixed_units'] ? '—' : ($excel ? $reportSummary[$field] : str_replace('.', ',', $reportSummary[$field])) }}</td>
            @endforeach
            @unless($detail)<td></td>@endunless
            @foreach($amounts as $field=>$label)<td class="celda" data-type="s">{{ $amount($reportSummary, $field) }}</td>@endforeach
            @unless($detail)<td></td>@endunless
            @if($excel)
                @foreach($currencies as $currency)<td data-type="s">{{ $amount($reportSummary, 'total_'.strtolower($currency)) }}</td>@endforeach
            @else
                <td class="celda">@foreach($currencies as $currency){{ $currency }} {{ $amount($reportSummary, 'total_'.strtolower($currency)) }}<br>@endforeach</td>
            @endif
        </tr>
    </tbody>
</table>
<p>Productos distintos: {{ $reportSummary['product_count'] }} · Importes en Bs. · Los otros ajustes incluyen impuestos distintos del IVA y anticipos descontados.</p>
@include('report::sales_consolidated.header_components')
@else
<p>No se encontraron registros.</p>
@endif
