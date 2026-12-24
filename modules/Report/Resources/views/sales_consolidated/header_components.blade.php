{{-- ######## INICIO CALCULOS EXACTOS SAB ######## --}}
@php($componentDisplay = \App\Support\Exact\SalesConsolidated::displayComponents($reportSummary))
<table style="width:100%;margin-top:8px">
    <thead><tr><th colspan="2">Composición del total documental (Bs.)</th></tr></thead>
    <tbody>
    @foreach(\App\Support\Exact\SalesConsolidated::COMPONENT_LABELS as $field=>$label)
        @if($field === 'line_total' || !\App\Support\Exact\Decimal::readRequired($reportSummary, $field)->isZero())
        <tr><td>{{ $label }}</td><td data-type="s" style="text-align:right">
            {{ $excel ? $componentDisplay[$field] : \App\Support\Exact\Decimal::format($componentDisplay[$field], 2, ',', '.') }}
        </td></tr>
        @endif
    @endforeach
    </tbody>
</table>
{{-- ######## FIN CALCULOS EXACTOS SAB ######## --}}
