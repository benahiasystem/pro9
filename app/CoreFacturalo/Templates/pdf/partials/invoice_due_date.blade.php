@if(in_array((string) $document->payment_condition_id, ['02', '03'], true) && isset($document->invoice->date_of_due))
<tr>
    <td>FECHA VENC.</td>
    <td width="8px">:</td>
    <td colspan="{{ $dateColumns ?? 1 }}">{{ $document->invoice->date_of_due->format('Y-m-d') }}</td>
</tr>
@endif
