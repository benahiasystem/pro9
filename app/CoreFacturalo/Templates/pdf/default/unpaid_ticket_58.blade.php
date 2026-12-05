{{-- ######## INICIO PERSISTENCIA FISCAL VENEZUELA ######## --}}
@php
    $establishment = $document->establishment;
    $isUnpaidInvoice = $document instanceof \App\Models\Tenant\Document;
    $payments = $isUnpaidInvoice ? $document->payments->filter(fn($row)=>!$row->reversed_at) : $document->payments;
    $left = $document->series;
    $tittle = \App\Services\Fiscal\FiscalIdentity::numberFull($left, $document->number);
    $tittle_unpaid = str_pad($payments->count(), 8, '0', STR_PAD_LEFT);
    $configuration_decimal_quantity = App\CoreFacturalo\Helpers\Template\TemplateHelper::getConfigurationDecimalQuantity();
    $total_payment = $isUnpaidInvoice ? \App\Support\Exact\Decimal::sum($payments->map(fn($row)=>\App\Support\Exact\Decimal::readRequired($row,'payment'))) : $document->payments->sum('payment');
    $balance = $isUnpaidInvoice ? $document->exactBalance() : (($document->total - $total_payment) - $document->payments->sum('change'));
    $creditSettlement = $isUnpaidInvoice && $document instanceof \App\Models\Tenant\Document && $document->exists
        ? \App\Services\Fiscal\NoteRefund::invoiceSummary($document, $balance) : null;
    //dd($tittle_unpaid);
@endphp
<html>
<head>
</head>
<body>
<table class="full-width" style="font-family: helvetica">
    <tr>
        <td class="pt-2">
            @php $safePrintLogo = \App\CoreFacturalo\Helpers\Template\TemplateHelper::ticketLogoDataUri($company, null); @endphp
@if($safePrintLogo)
                <div class="text-center company_logo_box">
                    <img src="{{ $safePrintLogo }}" class="company_logo" style="max-width: 60%; margin-left: 20%;">
                </div>
            @endif
        </td>
    </tr>
    <tr>
        <td class="text-center text-uppercase">
            @include('pdf.partials.company_document_header_names_plain')<br>
            {{ 'RIF '.$company->number }}
        </td>
    </tr>
    <tr>
        <td class="desc text-uppercase">
             <br>
            {{ ($establishment->address !== '-')? $establishment->address : '' }}
            {{ (!empty($establishment->district->description))? ', '.$establishment->district->description : '' }}
            {{ (!empty($establishment->province->description))? ', '.$establishment->province->description : '' }}
            {{ (!empty($establishment->department->description))? '- '.$establishment->department->description : '' }}
        </td>
    </tr>
    <tr>
        <td class="desc text-uppercase">
            @isset($establishment->trade_address)
                {{  ($establishment->trade_address !== '-')? 'D. COMERCIAL: '.$establishment->trade_address : ''  }} <br>
            @endisset
                {{ ($establishment->telephone !== '-')? 'CENTRAL TELEFÓNICA: '.$establishment->telephone : '' }} <br>
                {{ ($establishment->email !== '-')? 'EMAIL: '.$establishment->email : '' }} <br>
            @isset($establishment->web_address)
                {{ ($establishment->web_address !== '-')? 'WEB: '.$establishment->web_address : '' }} <br>
            @endisset
            @isset($establishment->aditional_information)
                {{ ($establishment->aditional_information !== '-')? $establishment->aditional_information : '' }} <br>
            @endisset
        </td>
    </tr>
    <tr>
        <td class="text-center pt-2 border-top"><h5>CUENTAS POR COBRAR</h5></td>
    </tr>
    <tr>
        <td class="text-center pt-2 border-top"><h5>{{ $tittle_unpaid }}</h5></td>
    </tr>
</table>
<table class="full-width mt-5" style="font-family: helvetica">
    <tr>
        <td class="desc text-uppercase" colspan="2">
            Cliente: {{ $document->customer->name }} <br>
            @if($payments->count())

                    @php
                        $payment = $isUnpaidInvoice ? \App\Support\Exact\Decimal::of(0) : 0;
                    @endphp
                    @foreach($payments as $row)
                    Fecha de Emisión: {{ $row->date_of_payment->format('Y-m-d') }} <br>
                        @php
                            $payment = $isUnpaidInvoice ? $payment->plus(\App\Support\Exact\Decimal::readRequired($row,'payment')) : $payment + (float)$row->payment;
                        @endphp
                    @endforeach
            @endif
        </td>
    </tr>
    <tr>
        <td class="align-top"><p class="desc-ticket text-uppercase">Documento por cobrar:</p></td>
        <td>
            <p class="desc-ticket text-uppercase">
                {{ $tittle }}
            </p>
        </td>
    </tr>
</table>


<table class="full-width mt-10 mb-10" style="font-family: 'Courier New', Courier, monospace">
    <thead class="">
        <tr>
            <td class="border-top-bottom desc text-left"></td>
            <td class="border-top-bottom desc text-left">UdM</td>
            <td class="border-top-bottom desc text-left">DESCRIPCIÓN</td>
            <td class="border-top-bottom desc text-right" style="padding-right:5px;">P.UNIT </td>
            <td class="border-top-bottom desc text-right">TOTAL </td>
        </tr>
    </thead>
    <tbody>
    @foreach($document->items as $row)
        <tr>
            <td class="text-left desc align-top">
                @if($isUnpaidInvoice)
                    {{ \App\Support\Exact\PdfQuantities::line($row) }}
                    @else
                    @if(((int)$row->quantity != $row->quantity))
                    {{ $row->quantity }}
                @else
                    {{ number_format($row->quantity, 0) }}
                @endif
                    @endif
            </td>
            <td class="text-left desc align-top">{{ $row->item->unit_type_id }}</td>
            <td class="text-left desc align-top text-uppercase">
                @if($row->name_product_pdf)
                    {!! \App\CoreFacturalo\Helpers\Template\TemplateHelper::formatNameProductPdfForTicket($row->name_product_pdf) !!}
                @else
                    {!!$row->item->description!!}
                @endif

                {{-- ########## INICIO SIN DETRACCIONES E ISC --}}


                @if (!empty($row->item->presentation)) {!!$row->item->presentation->description!!} @endif



                @foreach($row->additional_information as $information)
                    @if ($information)
                        <br/>{{ $information }}
                    @endif
                @endforeach

                @if($row->attributes)
                    @foreach($row->attributes as $attr)
                        <br/>{!! $attr->description !!} : {{ $attr->value }}
                    @endforeach
                @endif
                @if($row->discounts)
                    @foreach($isUnpaidInvoice ? \App\Support\Exact\PdfAmounts::adjustments($row, 'discounts') : $row->discounts as $dtos)
                        @if(!($dtos->from_global_distribution ?? false))
                            <br/><small>{{ ($dtos->is_amount ?? false) ? '' : ($isUnpaidInvoice ? \App\Support\Exact\PdfAmounts::adjustmentPercent($dtos) : ($dtos->factor * 100)).'%' }} {{$dtos->description }}</small>
                        @endif
                    @endforeach
                @endif

                @if($row->charges)
                    @foreach($isUnpaidInvoice ? \App\Support\Exact\PdfAmounts::adjustments($row, 'charges') : $row->charges as $charge)
                        <br/><small>{{ $document->currency_type->symbol}} {{ $charge->amount}} ({{ ($isUnpaidInvoice ? \App\Support\Exact\PdfAmounts::adjustmentPercent($charge) : $charge->factor * 100) }}%) {{$charge->description }}</small>
                    @endforeach
                @endif

                @if($document->has_prepayment)
                    <br>
                    *** Pago Anticipado ***
                @endif
            </td>
            <td class="text-right desc align-top" style="padding-right:5px;">{{ $row->formatPdfUnitPrice() }}</td>
            <td class="text-right desc align-top">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($row, 'total'), 2) }}</td>
        </tr>
        <tr>
            <td colspan="5" class="border-bottom"></td>
        </tr>
    @endforeach



    @if ($document->prepayments)
        @foreach($document->prepayments as $p)
        <tr>
            <td class="text-left desc align-top">1</td>
            <td class="text-left desc align-top">UND</td>
            <td class="text-left desc align-top">
                ANTICIPO: FACTURA NRO. {{$p->number}}
            </td>
            <td class="text-left desc align-top"></td>
            <td class="text-left desc align-top"></td>
            <td class="text-left desc align-top"></td>
            <td class="text-left desc align-top">-{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($p, 'total'), 2) }}</td>
            <td class="text-left desc align-top">0</td>
            <td class="text-left desc align-top">-{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($p, 'total'), 2) }}</td>
        </tr>
        <tr>
            <td colspan="5" class="border-bottom"></td>
        </tr>
        @endforeach
    @endif

    @if($document->total_exportation > 0)
    <tr>
        <td colspan="3" class="desc-ticket text-uppercase">OP. EXPORTACIÓN:
            {{ $document->currency_type->symbol }}</td>
        <td colspan="2" class="text-right desc-ticket text-uppercase">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_exportation'), 2) }}</td>
    </tr>
        @endif


        @if($document->total_exonerated > 0)
            <tr>
                <td colspan="3" class="desc-ticket text-uppercase">Total exento:
                    {{ $document->currency_type->symbol }}</td>
                <td colspan="2" class="text-right desc-ticket text-uppercase">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_exonerated'), 2) }}</td>
            </tr>
        @endif
        @if($document->total_taxed > 0)
            <tr>
                <td colspan="3" class="desc-ticket text-uppercase">Base imponible:
                    {{ $document->currency_type->symbol }}</td>
                <td colspan="2" class="text-right desc-ticket text-uppercase">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_taxed'), 2) }}</td>
            </tr>
        @endif

        <tr>
            {{-- ########## INICIO CAMBIO IGV A IVA --}}
            <td colspan="3" class="desc-ticket text-uppercase">IVA:
            {{-- ######### FIN CAMBIO IGV A IVA --}}
                {{ $document->currency_type->symbol }}</td>
            <td colspan="2" class="text-right desc-ticket text-uppercase">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_igv'), 2) }}</td>
        </tr>

        {{-- ########## INICIO SIN DETRACCIONES E ISC --}}


        @if($document->subtotal > 0)
            @php
                $labelSubtotal = $document->total_discount_with_igv > 0 ? 'SUMA DE IMPORTES' : 'SUBTOTAL';
                $subtotal = $document->total_discount_with_igv > 0 ? \App\Support\Exact\PdfAmounts::read($document, 'subtotal')->plus(\App\Support\Exact\Decimal::of(\App\Support\Exact\Decimal::represent(\App\Support\Exact\PdfAmounts::read($document, 'total_discount_with_igv'), 2))) : \App\Support\Exact\PdfAmounts::read($document, 'subtotal');
            @endphp
            <tr>
                <td colspan="3" class="desc-ticket text-uppercase">{{ $labelSubtotal }}:
                    {{ $document->currency_type->symbol }}</td>
                <td colspan="2" class="text-right desc-ticket text-uppercase">{{ \App\Support\Exact\Decimal::format($subtotal, 2) }}</td>
            </tr>
        @endif

        @if($document->total_discount_with_igv > 0)
            <tr>
                <td colspan="3" class="desc-ticket text-uppercase">{{(($document->total_prepayment > 0) ? 'ANTICIPO':'DESCUENTO TOTAL')}}:
                    {{ $document->currency_type->symbol }}</td>
                <td colspan="2" class="text-right desc-ticket text-uppercase">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_discount_with_igv'), 2) }}</td>
            </tr>
        @endif

        @if($document->total_charge > 0)
            @if($document->charges)
                @php
                    if ($isUnpaidInvoice) { $total_factor = \App\Support\Exact\Decimal::represent(\App\Support\Exact\Decimal::sum(array_map([\App\Support\Exact\PdfAmounts::class, 'adjustmentPercentValue'], \App\Support\Exact\PdfAmounts::adjustments($document, 'charges')))); } else { $total_factor = 0;
                    foreach($document->charges as $charge) {
                        $total_factor = ($total_factor + $charge->factor) * 100;
                    } }
                @endphp
                <tr>
                    <td colspan="3" class="desc-ticket text-uppercase">CARGOS ({{$total_factor}}%):
                        {{ $document->currency_type->symbol }}</td>
                    <td colspan="2" class="text-right desc-ticket text-uppercase">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_charge'), 2) }}</td>
                </tr>
            @else
                <tr>
                    <td colspan="3" class="desc-ticket text-uppercase">CARGOS:
                        {{ $document->currency_type->symbol }}</td>
                    <td colspan="2" class="text-right desc-ticket text-uppercase">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_charge'), 2) }}</td>
                </tr>
            @endif
        @endif

        <tr>
            <td class="desc-ticket text-uppercase text-left">Productos: {{ ($isUnpaidInvoice ? \App\Support\Exact\InvoicePdfSummary::quantities($document->items) : \App\Support\Exact\PdfQuantities::summary($document->items)) }}</td>
            <td colspan="2" class="desc-ticket text-uppercase">TOTAL A PAGAR:
                {{ $document->currency_type->symbol }}</td>
            <td colspan="2" class="text-right desc-ticket text-uppercase">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total'), 2) }}</td>
        </tr>



        @if($isUnpaidInvoice ? (!$creditSettlement && $balance->isNegative()) : $balance < 0)
           <tr>
               <td colspan="3" class="desc-ticket text-uppercase">
                    VUELTO:
                    <span class="text-right">{{ $document->currency_type->symbol }}</span>
                </td>
               <td colspan="2" class="text-right desc-ticket text-uppercase">{{ $isUnpaidInvoice ? \App\Support\Exact\Decimal::format($balance->abs(),2,".","") : number_format(abs($balance),2, ".", "") }}</td>
           </tr>
        @endif



    </tbody>
</table>


@if($document->payment_method_type_id && $payments->count() == 0)
    <table class="full-width">
        <tr>
            <td class="desc pt-5">
                <strong>PAGO: </strong>{{ $document->payment_method_type->description }}
            </td>
        </tr>
    </table>
@endif

@if($payments->count())

<table class="full-width">
<tr>
    <td>
    <strong>PAGOS:</strong> </td></tr>
        @php
            $payment = $isUnpaidInvoice ? \App\Support\Exact\Decimal::of(0) : 0;
        @endphp
        @foreach($payments as $row)
            <tr><td>- {{ $row->date_of_payment->format('d/m/Y') }} - {{ ($isUnpaidInvoice ? \App\Services\Payments\ReceiptPresentation::method($row) : $row->payment_method_type->description) }} - {{ $row->reference ? $row->reference.' - ':'' }} {{ $document->currency_type->symbol }} {{ $isUnpaidInvoice ? \App\Support\Exact\Decimal::represent(\App\Support\Exact\Decimal::readRequired($row,'payment')) : $row->payment + $row->change }}</td></tr>
            @php
                $payment = $isUnpaidInvoice ? $payment->plus(\App\Support\Exact\Decimal::readRequired($row,'payment')) : $payment + (float)$row->payment;
            @endphp
        @endforeach
        <tr><td class="pb-10"><strong>SALDO:</strong> {{ $document->currency_type->symbol }} {{ $isUnpaidInvoice ? \App\Support\Exact\Decimal::format($creditSettlement['receivable'] ?? $balance, 2) : number_format($document->total - $payment, 2) }}</td>
    </tr>

</table>
@endif


</body>
</html>

{{-- ######## FIN PERSISTENCIA FISCAL VENEZUELA ######## --}}
