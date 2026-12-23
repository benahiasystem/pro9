@foreach (['trade_address' => 'D. COMERCIAL: ', 'telephone' => 'Teléfono: ', 'web_address' => 'WEB: ', 'aditional_information' => ''] as $field => $label)
    @if (filled($establishment->{$field} ?? null) && trim($establishment->{$field}) !== '-')
        <tr>
            <td class="text-center desc text-uppercase">{{ $label }}{{ $establishment->{$field} }}</td>
        </tr>
    @endif
@endforeach
