@if(isset($classified['reconciliation']) && $classified['reconciliation']['origin'] !== null)
    @php($closing = $classified['reconciliation'])
    <h3 class="section">Arqueo · {{ $closing['status'] }}</h3>
    <table class="grid" style="word-wrap:break-word">
        @foreach($closing['amounts'] as $currency => $amounts)
            <tr><th colspan="2">{{ $currency }} · {{ $amounts['status'] }}</th></tr>
            @foreach(['expected'=>'Esperado','counted'=>'Contado','difference'=>'Diferencia'] as $key=>$label)
                <tr><td>{{ $label }}</td><td data-type="s" class="text-end">{{ $amounts[$key] }}</td></tr>
            @endforeach
        @endforeach
        @if($closing['origin'] === 'import')
            <tr><td colspan="2">Importación automática</td></tr>
        @endif
        @if($closing['name'])
            <tr><td colspan="2" data-type="s">Responsable: {{ $closing['name'] }}</td></tr>
        @endif
        <tr><td colspan="2">Cierre: {{ $closing['date'] }} {{ $closing['time'] }}</td></tr>
        @if($closing['reason'] !== null && $closing['reason'] !== '')
            <tr><td colspan="2" data-type="s" style="white-space:normal;word-break:break-all">Motivo: {{ $closing['reason'] }}</td></tr>
        @endif
        @if($closing['origin'] === 'manual')
            <tr><td colspan="2">El arqueo conserva los importes al cierre. El detalle de movimientos refleja las reversiones posteriores.</td></tr>
        @endif
    </table>
@endif
