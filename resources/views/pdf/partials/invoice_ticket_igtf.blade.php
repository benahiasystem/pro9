{{-- ######## INICIO IGTF EN TOTALES DEL TICKET ######## --}}
@foreach(\App\Services\Fiscal\InvoicePaperPdfData::taxes($document, collect($document->taxes ?? [])->where('tax_kind', 'IGTF')) as $ticketTax)
    <tr data-ticket-inline-igtf>
        <td colspan="{{ $labelSpan }}" class="{{ $labelClass }}">IGTF {{ $ticketTax['percentage'] }}%: {{ $document->currency_type->symbol }}</td>
        <td colspan="{{ $amountSpan ?? 1 }}" class="{{ $amountClass }}">{{ $ticketTax['amount'] }}</td>
    </tr>
@endforeach
{{-- ######## FIN IGTF EN TOTALES DEL TICKET ######## --}}
