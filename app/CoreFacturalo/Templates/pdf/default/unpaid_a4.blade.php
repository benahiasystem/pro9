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
<table class="full-width">
    <tr>
        @php $safePrintLogo = \App\CoreFacturalo\Helpers\Template\TemplateHelper::ticketLogoDataUri($company, null); @endphp
@if($safePrintLogo)
            <td width="20%">
                <div class="company_logo_box">
                    <img src="{{ $safePrintLogo }}" alt="{{ \App\CoreFacturalo\Helpers\CompanyDocumentDisplay::logoAlt($company) }}" class="company_logo" style="max-width: 150px;">
                </div>
            </td>
            <td width="50%" class="text-center">
                <div class="text-left">
                    @include('pdf.partials.company_document_header_names')
                    <h5>{{ 'RIF '.$company->number }}</h5>
                    <h6 style="text-transform: uppercase;">
                        {{ ($establishment->address !== '-')? $establishment->address : '' }}
                        {{ (!empty($establishment->district->description))? ', '.$establishment->district->description : '' }}
                        {{ (!empty($establishment->province->description))? ', '.$establishment->province->description : '' }}
                        {{ (!empty($establishment->department->description))? '- '.$establishment->department->description : '' }}
                    </h6>

                    @isset($establishment->trade_address)
                        <h6>{{ ($establishment->trade_address !== '-')? 'D. Comercial: '.$establishment->trade_address : '' }}</h6>
                    @endisset
                    <h6>{{ ($establishment->telephone !== '-')? 'Central telefónica: '.$establishment->telephone : '' }}</h6>

                    <h6>{{ ($establishment->email !== '-')? 'Email: '.$establishment->email : '' }}</h6>

                    @isset($establishment->web_address)
                        <h6>{{ ($establishment->web_address !== '-')? 'Web: '.$establishment->web_address : '' }}</h6>
                    @endisset

                    @isset($establishment->aditional_information)
                        <h6>{{ ($establishment->aditional_information !== '-')? $establishment->aditional_information : '' }}</h6>
                    @endisset
                </div>
            </td>
            <td width="30%" class="border-box py-4 px-2 text-center">
                <h5 class="text-center">CUENTAS POR COBRAR</h5>
                <h3 class="text-center">{{ $tittle_unpaid }}</h3>
            </td>
        @else
            <td width="50%" class="pl-1">
                <div class="text-left">
                    @include('pdf.partials.company_document_header_names')
                    <h5>{{ 'RIF '.$company->number }}</h5>
                    <h6 style="text-transform: uppercase;">
                        {{ ($establishment->address !== '-')? $establishment->address : '' }}
                        {{ (!empty($establishment->district->description))? ', '.$establishment->district->description : '' }}
                        {{ (!empty($establishment->province->description))? ', '.$establishment->province->description : '' }}
                        {{ (!empty($establishment->department->description))? '- '.$establishment->department->description : '' }}
                    </h6>

                    @isset($establishment->trade_address)
                        <h6>{{ ($establishment->trade_address !== '-')? 'D. Comercial: '.$establishment->trade_address : '' }}</h6>
                    @endisset
                    <h6>{{ ($establishment->telephone !== '-')? 'Central telefónica: '.$establishment->telephone : '' }}</h6>

                    <h6>{{ ($establishment->email !== '-')? 'Email: '.$establishment->email : '' }}</h6>

                    @isset($establishment->web_address)
                        <h6>{{ ($establishment->web_address !== '-')? 'Web: '.$establishment->web_address : '' }}</h6>
                    @endisset

                    @isset($establishment->aditional_information)
                        <h6>{{ ($establishment->aditional_information !== '-')? $establishment->aditional_information : '' }}</h6>
                    @endisset
                </div>
            </td>
            <td width="30%" class="border-box py-4 px-2 text-center">
                <h5 class="text-center">CUENTAS POR COBRAR</h5>
                <h3 class="text-center">{{ $tittle_unpaid }}</h3>
            </td>
        @endif
    </tr>
</table>
<table class="full-width mt-5">
    <tr>
        <td width="15%">Cliente:</td>
        <td width="45%">{{ $document->customer->name }}</td>
        <td width="25%">Fecha de emisión:</td>
        {{-- <td width="15%">{{ $document->date_of_issue->format('Y-m-d') }}</td> --}}
        @if($payments->count())

                @php
                    $payment = $isUnpaidInvoice ? \App\Support\Exact\Decimal::of(0) : 0;
                @endphp
                @foreach($payments as $row)
                    <td width="15%">{{ $row->date_of_payment->format('Y-m-d') }}</td>
                    @php
                        $payment = $isUnpaidInvoice ? $payment->plus(\App\Support\Exact\Decimal::readRequired($row,'payment')) : $payment + (float)$row->payment;
                    @endphp
                @endforeach
        @endif
    </tr>
    <tr>
        <td width="30%">Documento por cobrar:</td>
        <td width="45%"> {{ $tittle }}</td>
    </tr>
</table>


<table class="full-width mt-10 mb-10">
    <thead class="">
    <tr class="bg-grey">
        <th class="border-top-bottom text-center py-2" width="8%">CANT.</th>
        <th class="border-top-bottom text-center py-2" width="8%">UNIDAD</th>
        <th class="border-top-bottom text-left py-2">DESCRIPCIÓN</th>
        <th class="border-top-bottom text-left py-2">MODELO</th>
        <th class="border-top-bottom text-center py-2" width="8%">LOTE</th>
        <th class="border-top-bottom text-center py-2" width="8%">SERIE</th>
        <th class="border-top-bottom text-right py-2" width="12%">P.UNIT</th>
        <th class="border-top-bottom text-right py-2" width="8%">DTO.</th>
        <th class="border-top-bottom text-right py-2" width="12%">TOTAL</th>
    </tr>
    </thead>
    <tbody>
    @foreach($document->items as $row)
        <tr>
            <td class="text-center align-top">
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
            <td class="text-center align-top">{{ $row->item->unit_type_id }}</td>
            <td class="text-left align-top">
                @if($row->name_product_pdf)
                    {!!$row->name_product_pdf!!}
                @else
                    {!!$row->item->description!!}
                @endif

                {{-- ########## INICIO SIN DETRACCIONES E ISC --}}


                @if (!empty($row->item->presentation)) {!!$row->item->presentation->description!!} @endif



                @if($row->attributes)
                    @foreach($row->attributes as $attr)
                        <br/><span style="font-size: 9px">{!! $attr->description !!} : {{ $attr->value }}</span>
                    @endforeach
                @endif
                @if($row->discounts)
                    @foreach($isUnpaidInvoice ? \App\Support\Exact\PdfAmounts::adjustments($row, 'discounts') : $row->discounts as $dtos)
                        @if(!($dtos->from_global_distribution ?? false))
                            <br/><span style="font-size: 9px">{{ ($dtos->is_amount ?? false) ? '' : ($isUnpaidInvoice ? \App\Support\Exact\PdfAmounts::adjustmentPercent($dtos) : ($dtos->factor * 100)).'%' }} {{$dtos->description }}</span>
                        @endif
                    @endforeach
                @endif

                @if($row->charges)
                    @foreach($isUnpaidInvoice ? \App\Support\Exact\PdfAmounts::adjustments($row, 'charges') : $row->charges as $charge)
                        <br/><span style="font-size: 9px">{{ $document->currency_type->symbol}} {{ $charge->amount}} ({{ ($isUnpaidInvoice ? \App\Support\Exact\PdfAmounts::adjustmentPercent($charge) : $charge->factor * 100) }}%) {{$charge->description }}</span>
                    @endforeach
                @endif

                @if($row->item->is_set == 1)
                <br>
                @inject('itemSet', 'App\Services\ItemSetService')
                    @foreach ($itemSet->getItemsSet($row->item_id) as $item)
                        {{$item}}<br>
                    @endforeach
                @endif

                @if($document->has_prepayment)
                    <br>
                    *** Pago Anticipado ***
                @endif
            </td>
            <td class="text-left align-top">{{ $row->item->model ?? '' }}</td>
            <td class="text-center align-top">
                @inject('itemLotGroup', 'App\Services\ItemLotsGroupService')
                {{ optional($row->item)->IdLoteSelected ? $itemLotGroup->getLote($row->item->IdLoteSelected) : '' }}

            </td>
            <td class="text-center align-top">

                @isset($row->item->lots)
                    @foreach($row->item->lots as $lot)
                        @if( isset($lot->has_sale) && $lot->has_sale)
                            <span style="font-size: 9px">{{ $lot->series }}</span><br>
                        @endif
                    @endforeach
                @endisset

            </td>

            <td class="text-right align-top">{{ $row->formatPdfUnitPrice($configuration_decimal_quantity) }}</td>

            <td class="text-right align-top">
                @if($row->discounts)
                    @php $total_discount_line = \App\Support\Exact\PdfAmounts::lineDiscount($row, false); @endphp
                    {{ \App\Support\Exact\Decimal::format($total_discount_line, 2) }}
                @else
                0.00
                @endif
            </td>
            <td class="text-right align-top">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($row, 'total'), 2) }}</td>
        </tr>
        <tr>
            <td colspan="9" class="border-bottom"></td>
        </tr>
    @endforeach



    @if ($document->prepayments)
        @foreach($document->prepayments as $p)
        <tr>
            <td class="text-center align-top">1</td>
            <td class="text-center align-top">UND</td>
            <td class="text-left align-top">
                ANTICIPO: FACTURA NRO. {{$p->number}}
            </td>
            <td class="text-center align-top"></td>
            <td class="text-center align-top"></td>
            <td class="text-center align-top"></td>
            <td class="text-right align-top">-{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($p, 'total'), 2) }}</td>
            <td class="text-right align-top">0</td>
            <td class="text-right align-top">-{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($p, 'total'), 2) }}</td>
        </tr>
        <tr>
            <td colspan="9" class="border-bottom"></td>
        </tr>
        @endforeach
    @endif

        @if($document->total_exportation > 0)
            <tr>
                <td colspan="8" class="text-right font-bold">OP. EXPORTACIÓN: {{ $document->currency_type->symbol }}</td>
                <td class="text-right font-bold">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_exportation'), 2) }}</td>
            </tr>
        @endif


        @if($document->total_exonerated > 0)
            <tr>
                <td colspan="8" class="text-right font-bold">Total exento: {{ $document->currency_type->symbol }}</td>
                <td class="text-right font-bold">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_exonerated'), 2) }}</td>
            </tr>
        @endif

        @if ($document->document_type_id === '07')
            @if($document->total_taxed >= 0)
            <tr>
                <td colspan="8" class="text-right font-bold">Base imponible: {{ $document->currency_type->symbol }}</td>
                <td class="text-right font-bold">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_taxed'), 2) }}</td>
            </tr>
            @endif
        @elseif($document->total_taxed > 0)
            <tr>
                <td colspan="8" class="text-right font-bold">Base imponible: {{ $document->currency_type->symbol }}</td>
                <td class="text-right font-bold">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_taxed'), 2) }}</td>
            </tr>
        @endif


        <tr>
            {{-- ########## INICIO CAMBIO IGV A IVA --}}
            <td colspan="8" class="text-right font-bold">IVA: {{ $document->currency_type->symbol }}</td>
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
            <td colspan="8" class="text-right font-bold">{{ $labelSubtotal }}: {{ $document->currency_type->symbol }}</td>
            <td class="text-right font-bold">{{ \App\Support\Exact\Decimal::format($subtotal, 2) }}</td>
        </tr>
        @endif

        @if($document->total_discount_with_igv > 0)
            <tr>
                <td colspan="8" class="text-right font-bold">{{(($document->total_prepayment > 0) ? 'ANTICIPO':'DESCUENTO TOTAL')}}: {{ $document->currency_type->symbol }}</td>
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
                    <td colspan="8" class="text-right font-bold">CARGOS ({{$total_factor}}%): {{ $document->currency_type->symbol }}</td>
                    <td class="text-right font-bold">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_charge'), 2) }}</td>
                </tr>
            @else
                <tr>
                    <td colspan="8" class="text-right font-bold">CARGOS: {{ $document->currency_type->symbol }}</td>
                    <td class="text-right font-bold">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_charge'), 2) }}</td>
                </tr>
            @endif
        @endif


            <tr>
                <td class="text-left font-bold">Productos: {{ ($isUnpaidInvoice ? \App\Support\Exact\InvoicePdfSummary::quantities($document->items) : \App\Support\Exact\PdfQuantities::summary($document->items)) }}</td>
                <td colspan="7" class="text-right font-bold">TOTAL A PAGAR: {{ $document->currency_type->symbol }}</td>
                <td class="text-right font-bold">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total'), 2) }}</td>
            </tr>




        @if($isUnpaidInvoice ? (!$creditSettlement && $balance->isNegative()) : $balance < 0)

            <tr>
                <td colspan="8" class="text-right font-bold">VUELTO: {{ $document->currency_type->symbol }}</td>
                <td class="text-right font-bold">{{ $isUnpaidInvoice ? \App\Support\Exact\Decimal::format($balance->abs(),2,".","") : number_format(abs($balance),2, ".", "") }}</td>
            </tr>

        @endif



    </tbody>
</table>


@if($document->payment_method_type_id && $payments->count() == 0)
    <table class="full-width">
        <tr>
            <td>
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
        <tr><td><strong>SALDO:</strong> {{ $document->currency_type->symbol }} {{ $isUnpaidInvoice ? \App\Support\Exact\Decimal::format($creditSettlement['receivable'] ?? $balance, 2) : number_format($document->total - $payment, 2) }}</td>
    </tr>

</table>
@endif


</body>
</html>

{{-- ######## FIN PERSISTENCIA FISCAL VENEZUELA ######## --}}
