{{-- ######## INICIO CALCULOS EXACTOS SAB ######## --}}
@if(count($records))
@php
    $ticketAmount = static fn($row, $field) => isset($row[$field]) || isset($row['display'][$field])
        ? \App\Support\Exact\Decimal::format($row['display'][$field] ?? \App\Support\Exact\Decimal::readRequired($row, $field), 2, ',', '.')
        : '—';
    $hasUsd = false;
@endphp
@foreach($records as $value)
    <div class="product">
        <strong>{{ $value['item_description'] }}</strong><br>
        @if($value['item_internal_id'])Cód. {{ $value['item_internal_id'] }} · @endif{{ $value['item_unit_type_id'] }}<br>
        @if($value['category_name'] || $value['brand']['name'])
            {{ $value['category_name'] }} {{ $value['brand']['name'] }}<br>
        @endif
        <span class="quantity">Vendida {{ str_replace('.', ',', $value['sold_quantity']) }}</span> ·
        <span class="quantity">Devuelta {{ str_replace('.', ',', $value['returned_quantity']) }}</span> ·
        <span class="quantity">Neta {{ str_replace('.', ',', $value['quantity']) }}</span><br>
        Promedio Bs. {{ $ticketAmount($value, 'average_price') }}<br>
        Bruta {{ $ticketAmount($value, 'gross_sale') }} · Desc. {{ $ticketAmount($value, 'discount') }}<br>
        Cargos {{ $ticketAmount($value, 'charge') }} · Ajustes {{ $ticketAmount($value, 'other_adjustments') }}<br>
        Neta sin IVA {{ $ticketAmount($value, 'net_sale') }} · IVA {{ $ticketAmount($value, 'iva') }}<br>
        Participación {{ $ticketAmount($value, 'sales_share') }} %<br>
        @foreach($reportSummary['rounding'] ?? [] as $field=>$enabled)
            {{ $field === 'rounding_net_sale' ? 'Redondeo neto' : 'Redondeo total' }} {{ $ticketAmount($value, $field) }}<br>
        @endforeach
        @if(isset($value['currency_totals']['USD']))
            @php($hasUsd = true)
            @foreach($value['currency_totals'] as $currency=>$amount)
                {{ $currency }} {{ $ticketAmount($value, 'total_'.strtolower($currency)) }}<br>
            @endforeach
        @endif
        <strong>Total Bs. {{ $ticketAmount($value, 'total_sale') }}</strong>
    </div>
@endforeach
<div class="summary">
    <strong>Productos distintos: {{ $reportSummary['product_count'] }}</strong><br>
    Venta neta sin IVA: {{ $ticketAmount($reportSummary, 'net_sale') }}<br>
    IVA: {{ $ticketAmount($reportSummary, 'iva') }}<br>
    Otros ajustes: {{ $ticketAmount($reportSummary, 'other_adjustments') }}<br>
    @if(isset($reportSummary['rounding']['rounding_total_sale']))
        Redondeo total: {{ $ticketAmount($reportSummary, 'rounding_total_sale') }}<br>
    @endif
    @if($hasUsd)
        Moneda original:<br>Bs. {{ $ticketAmount($reportSummary, 'total_ves') }}<br>USD {{ $ticketAmount($reportSummary, 'total_usd') }}<br>
    @endif
    @include('report::sales_consolidated.header_components', ['excel'=>false])
    <div class="total">TOTAL GENERAL<br>Bs. {{ $ticketAmount($reportSummary, 'total_sale') }}</div>
</div>
@else
<p>No se encontraron registros.</p>
@endif
{{-- ######## FIN CALCULOS EXACTOS SAB ######## --}}
