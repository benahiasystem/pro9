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
@php $safePrintLogo = \App\CoreFacturalo\Helpers\Template\TemplateHelper::ticketLogoDataUri($company, null); @endphp
@if($safePrintLogo)
<div class="text-center company_logo_box pt-5">
    <img src="{{ $safePrintLogo }}" alt="{{ \App\CoreFacturalo\Helpers\CompanyDocumentDisplay::logoAlt($company) }}" class="company_logo_ticket contain">
</div>
{{--@else--}}
{{--<div class="text-center company_logo_box pt-5">--}}
    {{--<img src="{{ asset('logo/logo.jpg') }}" class="company_logo_ticket contain">--}}
{{--</div>--}}
@endif
<table class="full-width">
    <tr>
        <td class="text-center">@include('pdf.partials.company_document_header_names')</td>
    </tr>
    <tr>
        <td class="text-center"><h5>{{ 'RIF '.$company->number }}</h5></td>
    </tr>
    <tr>
        <td class="text-center" style="text-transform: uppercase;">
            {{ ($establishment->address !== '-')? $establishment->address : '' }}
            {{ (!empty($establishment->district->description))? ', '.$establishment->district->description : '' }}
            {{ (!empty($establishment->province->description))? ', '.$establishment->province->description : '' }}
            {{ (!empty($establishment->department->description))? '- '.$establishment->department->description : '' }}
        </td>
    </tr>
    @isset($establishment->trade_address)
    <tr>
        <td class="text-center ">{{  ($establishment->trade_address !== '-')? 'D. Comercial: '.$establishment->trade_address : ''  }}</td>
    </tr>
    @endisset
    <tr>
        <td class="text-center ">{{ ($establishment->telephone !== '-')? 'Central telefónica: '.$establishment->telephone : '' }}</td>
    </tr>
    <tr>
        <td class="text-center">{{ ($establishment->email !== '-')? 'Email: '.$establishment->email : '' }}</td>
    </tr>
    @isset($establishment->web_address)
        <tr>
            <td class="text-center">{{ ($establishment->web_address !== '-')? 'Web: '.$establishment->web_address : '' }}</td>
        </tr>
    @endisset

    @isset($establishment->aditional_information)
        <tr>
            <td class="text-center pb-3">{{ ($establishment->aditional_information !== '-')? $establishment->aditional_information : '' }}</td>
        </tr>
    @endisset
    <tr>
        <td class="text-center pt-3 border-top"><h4>CUENTAS POR COBRAR</h4></td>
    </tr>
    <tr>
        <td class="text-center pb-3 border-bottom"><h3>{{ $tittle_unpaid }}</h3></td>
    </tr>
</table>
<table class="full-width mt-5">
    <tr>
        <td class="align-top"><p class="desc">Cliente:</p></td>
        <td><p class="desc">{{ $document->customer->name }}</p></td>
    </tr>
    <tr >
        <td width="" class="pt-3"><p class="desc">F. Emisión:</p></td>
        @if($payments->count())

                @php
                    $payment = $isUnpaidInvoice ? \App\Support\Exact\Decimal::of(0) : 0;
                @endphp
                @foreach($payments as $row)
                <td width="" class="pt-3"><p class="desc">{{ $row->date_of_payment->format('Y-m-d') }}</p></td>
                    @php
                        $payment = $isUnpaidInvoice ? $payment->plus(\App\Support\Exact\Decimal::readRequired($row,'payment')) : $payment + (float)$row->payment;
                    @endphp
                @endforeach
        @endif
    </tr>

    <tr>
        <td class="pt-3"><p class="desc">Documento por cobrar:</p></td>
        <td class="pt-3"><p class="desc"> {{ $tittle }}</p></td>
    </tr>
</table>


<table class="full-width w-100 mt-10 mb-10">
    <thead class="">
        <tr>
            <th class="border-top-bottom desc text-center" >CANT.</th>
            <th class="border-top-bottom desc text-center" >UNIDAD</th>
            <th class="border-top-bottom desc text-center" >DESCRIPCIÓN</th>
            <th class="border-top-bottom desc text-center" >P.UNIT</th>
            <th class="border-top-bottom desc text-center" >TOTAL</th>
        </tr>
    </thead>
    <tbody>
    @foreach($document->items as $row)
    <tr>
        <td class="text-center desc-9 align-top font-bold">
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
        <td class="text-center desc-9 align-top">{{ $row->item->unit_type_id }}</td>
        <td class="text-left desc-9 align-top font-bold">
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

            @if($row->item->is_set == 1)

             <br>
             @inject('itemSet', 'App\Services\ItemSetService')
             @foreach ($itemSet->getItemsSet($row->item_id) as $item)
                 {{$item}}<br>
             @endforeach
             {{-- {{join( "-", $itemSet->getItemsSet($row->item_id) )}} --}}
            @endif

            @if($document->has_prepayment)
                <br>
                *** Pago Anticipado ***
            @endif
        </td>
        <td class="text-right desc-9 align-top">{{ $row->formatPdfUnitPrice() }}</td>
        <td class="text-right desc-9 align-top font-bold">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($row, 'total'), 2) }}</td>
    </tr>
    <tr>
        <td colspan="5" class="border-bottom"></td>
    </tr>
    @endforeach



    @if ($document->prepayments)
        @foreach($document->prepayments as $p)
        <tr>
            <td class="text-centerdesc-9 align-top">1</td>
            <td class="text-centerdesc-9 align-top">UND</td>
            <td class="text-leftdesc-9 align-top">
                ANTICIPO: FACTURA NRO. {{$p->number}}
            </td>
            <td class="text-centerdesc-9 align-top"></td>
            <td class="text-centerdesc-9 align-top"></td>
            <td class="text-centerdesc-9 align-top"></td>
            <td class="text-rightdesc-9 align-top">-{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($p, 'total'), 2) }}</td>
            <td class="text-rightdesc-9 align-top">0</td>
            <td class="text-rightdesc-9 align-top">-{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($p, 'total'), 2) }}</td>
        </tr>
        <tr>
            <td colspan="5" class="border-bottom"></td>
        </tr>
        @endforeach
    @endif

        @if($document->total_exportation > 0)
            <tr>
                <td colspan="4" class="text-right font-bold desc">OP. EXPORTACIÓN: {{ $document->currency_type->symbol }}</td>
                <td class="text-right font-bold">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_exportation'), 2) }}</td>
            </tr>
        @endif


        @if($document->total_exonerated > 0)
            <tr>
                <td colspan="4" class="text-right font-bold desc">Total exento: {{ $document->currency_type->symbol }}</td>
                <td class="text-right font-bold">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_exonerated'), 2) }}</td>
            </tr>
        @endif

        @if ($document->document_type_id === '07')
            @if($document->total_taxed >= 0)
            <tr>
                <td colspan="4" class="text-right font-bold desc">Base imponible: {{ $document->currency_type->symbol }}</td>
                <td class="text-right font-bold">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_taxed'), 2) }}</td>
            </tr>
            @endif
        @elseif($document->total_taxed > 0)
            <tr>
                <td colspan="4" class="text-right font-bold desc">Base imponible: {{ $document->currency_type->symbol }}</td>
                <td class="text-right font-bold">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_taxed'), 2) }}</td>
            </tr>
        @endif


        <tr>
            {{-- ########## INICIO CAMBIO IGV A IVA --}}
            <td colspan="4" class="text-right font-bold desc">IVA: {{ $document->currency_type->symbol }}</td>
            {{-- ######### FIN CAMBIO IGV A IVA --}}
            <td class="text-right font-bold">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_igv'), 2) }}</td>
        </tr>

        {{-- ########## INICIO SIN DETRACCIONES E ISC --}}


        @if($document->subtotal > 0)
            @php
                $labelSubtotal = $document->total_discount_with_igv > 0 ? 'SUMA DE IMPORTES' : 'SUBTOTAL';
                $subtotal = $document->total_discount_with_igv > 0 ? \App\Support\Exact\PdfAmounts::read($document, 'subtotal')->plus(\App\Support\Exact\Decimal::of(\App\Support\Exact\Decimal::represent(\App\Support\Exact\PdfAmounts::read($document, 'total_discount_with_igv'), 2))) : \App\Support\Exact\PdfAmounts::read($document, 'subtotal');
            @endphp
        <tr>
            <td colspan="4" class="text-right font-bold desc">{{ $labelSubtotal }}: {{ $document->currency_type->symbol }}</td>
            <td class="text-right font-bold">{{ \App\Support\Exact\Decimal::format($subtotal, 2) }}</td>
        </tr>
        @endif

        @if($document->total_discount_with_igv > 0)
            <tr>
                <td colspan="4" class="text-right font-bold desc">{{(($document->total_prepayment > 0) ? 'ANTICIPO':'DESCUENTO TOTAL')}}: {{ $document->currency_type->symbol }}</td>
                <td class="text-right font-bold">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_discount_with_igv'), 2) }}</td>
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
                    <td colspan="4" class="text-right font-bold desc">CARGOS ({{$total_factor}}%): {{ $document->currency_type->symbol }}</td>
                    <td class="text-right font-bold">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_charge'), 2) }}</td>
                </tr>
            @else
                <tr>
                    <td colspan="4" class="text-right font-bold desc">CARGOS: {{ $document->currency_type->symbol }}</td>
                    <td class="text-right font-bold">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_charge'), 2) }}</td>
                </tr>
            @endif
        @endif


            <tr>
                <td class="text-left font-bold desc">Productos: {{ ($isUnpaidInvoice ? \App\Support\Exact\InvoicePdfSummary::quantities($document->items) : \App\Support\Exact\PdfQuantities::summary($document->items)) }}</td>
                <td colspan="3" class="text-right font-bold desc">TOTAL A PAGAR: {{ $document->currency_type->symbol }}</td>
                <td class="text-right font-bold">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total'), 2) }}</td>
            </tr>




        @if($isUnpaidInvoice ? (!$creditSettlement && $balance->isNegative()) : $balance < 0)

            <tr>
                <td colspan="4" class="text-right font-bold desc">VUELTO: {{ $document->currency_type->symbol }}</td>
                <td class="text-right font-bold">{{ $isUnpaidInvoice ? \App\Support\Exact\Decimal::format($balance->abs(),2,".","") : number_format(abs($balance),2, ".", "") }}</td>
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
