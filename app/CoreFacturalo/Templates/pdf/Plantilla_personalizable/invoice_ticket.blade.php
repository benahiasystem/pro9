{{-- ######## INICIO PERSISTENCIA FISCAL VENEZUELA ######## --}}
{{-- ######## INICIO MIGRACIÓN MONEDA VENEZUELA ######## --}}
@php
    $ticketInvoice = $ticketInvoice ?? false;
    $ticketFiscal = $ticketFiscal ?? null;
    use Modules\Template\Helpers\TemplatePdf;

    $establishment = $document->establishment;
    $customer = $document->customer;
    $invoice = $document->invoice;
    //$path_style = app_path('CoreFacturalo'.DIRECTORY_SEPARATOR.'Templates'.DIRECTORY_SEPARATOR.'pdf'.DIRECTORY_SEPARATOR.'style.css');
    /* ######## INICIO NUMERACIÓN FISCAL VENEZUELA ######## */
$document_number = $document->number_full;
/* ######## FIN NUMERACIÓN FISCAL VENEZUELA ######## */

    // $accounts = \App\Models\Tenant\BankAccount::where('show_in_documents', true)->get();
    $accounts = (new TemplatePdf)->getBankAccountsForPdf($document->establishment_id);

    $document_base = ($document->note) ? $document->note : null;
    $payments = $document->payments->filter(fn ($payment) => !data_get($payment, 'reversed_at'));

    if($document_base) {
        /* ######## INICIO NUMERACIÓN FISCAL VENEZUELA ######## */
$affected_document_number = $document_base->affected_document ? $document_base->affected_document->number_full : \App\Services\Fiscal\FiscalIdentity::numberFull($document_base->data_affected_document->series ?? '', $document_base->data_affected_document->number);
/* ######## FIN NUMERACIÓN FISCAL VENEZUELA ######## */

    } else {
        $affected_document_number = null;
    }
    $document->load('reference_guides');

    $ticketLogo = \App\CoreFacturalo\Helpers\Template\TemplateHelper::ticketLogoDataUri($company, $establishment);

    $configurationInPdf= App\CoreFacturalo\Helpers\Template\TemplateHelper::getConfigurationInPdf();

    extract(\App\CoreFacturalo\Helpers\Template\TemplateHelper::getPersonalizableTicketShowColumns($document->establishment_id));

    $person_type = $document->person?->person_type;

@endphp
<html>
<head>
    {{--<title>{{ $document_number }}</title>--}}
    {{--<link href="{{ $path_style }}" rel="stylesheet" />--}}
</head>
<body class="ticket">

@if($ticketLogo)
    <div class="text-center company_logo_box pt-5">
        <img
            src="{{ $ticketLogo }}"
            alt="{{ \App\CoreFacturalo\Helpers\CompanyDocumentDisplay::logoAlt($company) }}" class="company_logo_ticket contain">
    </div>
    {{--@else--}}
    {{--<div class="text-center company_logo_box pt-5">--}}
    {{--<img src="{{ asset('logo/logo.jpg') }}" class="company_logo_ticket contain">--}}
    {{--</div>--}}
@endif

{{-- ######## INICIO IDENTIDAD DE FACTURA 80 MM ######## --}}
@include('pdf.partials.invoice_ticket_58_demo')
{{-- ######## FIN IDENTIDAD DE FACTURA 80 MM ######## --}}

@if($document->state_type->id == '11')
    <div class="company_logo_box" style="position: absolute; text-align: center; top:500px">
        <img
{{-- ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE --}}
            src="data:{{mime_content_type(tenant_public_path("status_images".DIRECTORY_SEPARATOR."anulado.png"))}};base64, {{base64_encode(file_get_contents(tenant_public_path("status_images".DIRECTORY_SEPARATOR."anulado.png")))}}"
{{-- ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE --}}
            alt="anulado" class="" style="opacity: 0.6;">
    </div>
@endif
@if($document->state_type->id == '09')
    <div style="position: absolute; width: 100%; text-align: center; top:30%; left: 0; right: 0; margin: auto;">
        <img
{{-- ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE --}}
            src="data:{{mime_content_type(tenant_public_path("status_images".DIRECTORY_SEPARATOR."rechazado.png"))}};base64, {{base64_encode(file_get_contents(tenant_public_path("status_images".DIRECTORY_SEPARATOR."rechazado.png")))}}"
{{-- ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE --}}
            alt="rechazado" class="" style="opacity: 0.6; width: 50%;">
    </div>
@endif
@if(isset($configuration['is_preview']) && $configuration['is_preview'])
    <div style="position: absolute; width: 100%; text-align: center; top:30%; left: 0; right: 0; margin: auto;">
        <img
{{-- ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE --}}
            src="data:{{mime_content_type(tenant_public_path("status_images".DIRECTORY_SEPARATOR."vista_previa.png"))}};base64, {{base64_encode(file_get_contents(tenant_public_path("status_images".DIRECTORY_SEPARATOR."vista_previa.png")))}}"
{{-- ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE --}}
            alt="vista previa" class="" style="opacity: 0.6; width: 50%;">
    </div>
@endif
<table class="full-width invoice-header-80">
    <tr>
        <td class="text-center">@include('pdf.partials.company_document_header_names')</td>
    </tr>
    {{--<tr>
        <td class="text-center"><h5>{{ $company->trade_name }}</h5></td>
    </tr>--}}
    <tr>
        <td class="text-center"><h5>{{ $ticketInvoice ? 'R.I.F. '.\App\Services\Fiscal\InvoicePaperPdfData::rif((string) $company->number) : 'RIF '.$company->number }}</h5></td>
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
        <td class="text-center ">{{ ($establishment->telephone !== '-') ? ($ticketInvoice ? 'Teléfono: ' : 'Central telefónica: ').$establishment->telephone : '' }}</td>
    </tr>
    {{-- ######## INICIO CORREO EN TICKET DE FACTURA ######## --}}
    @if(!$ticketInvoice)
    <tr>
        <td class="text-center">{{ ($establishment->email !== '-')? 'Email: '.$establishment->email : '' }}</td>
    </tr>
    @endif
    {{-- ######## FIN CORREO EN TICKET DE FACTURA ######## --}}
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
    @if(!$ticketInvoice)
    <tr>
        <td class="text-center pt-3 border-top"><h3>{{ 'R.I.F. '.$company->number }}</h3></td>
    </tr>
    @endif
    <tr>
        <td class="text-center"><h4>{{ $document->document_type->description }}</h4></td>
    </tr>
    <tr>
        <td class="text-center pb-3 border-bottom">@if($ticketInvoice) @include('pdf.partials.invoice_ticket_58_identity') @else <h3>{{ $document_number }}</h3> @endif</td>
    </tr>
</table>
<table class="full-width invoice-customer-80">
    {{-- ######## INICIO ORDEN DE DATOS DE FACTURA ######## --}}
    @if($ticketInvoice)
    <tr>
        <td class="align-top"><p class="desc">Cliente:</p></td>
        <td><p class="desc">{{ $customer->name }}</p></td>
    </tr>
    <tr>
        <td><p class="desc">{{ $customer->identity_document_type->description }}:</p></td>
        <td><p class="desc">{{ format_identity_document($customer->identity_document_type_id ?? null, $customer->number) }}</p></td>
    </tr>
    <tr>
        <td width="" class="pt-3"><p class="desc">F. Emisión:</p></td>
        <td width="" class="pt-3"><p class="desc">{{ $document->date_of_issue->format('Y-m-d') }}</p></td>
    </tr>
    <tr>
        <td width=""><p class="desc">H. Emisión:</p></td>
        <td width=""><p class="desc">{{ $document->time_of_issue }}</p></td>
    </tr>
    @isset($invoice->date_of_due)
        <tr>
            <td><p class="desc">F. Vencimiento:</p></td>
            <td><p class="desc">{{ $invoice->date_of_due->format('Y-m-d') }}</p></td>
        </tr>
    @endisset

    @else
    <tr>
        <td width="" class="pt-3"><p class="desc">F. Emisión:</p></td>
        <td width="" class="pt-3"><p class="desc">{{ $document->date_of_issue->format('Y-m-d') }}</p></td>
    </tr>
    <tr>
        <td width=""><p class="desc">H. Emisión:</p></td>
        <td width=""><p class="desc">{{ $document->time_of_issue }}</p></td>
    </tr>
    @isset($invoice->date_of_due)
        <tr>
            <td><p class="desc">F. Vencimiento:</p></td>
            <td><p class="desc">{{ $invoice->date_of_due->format('Y-m-d') }}</p></td>
        </tr>
    @endisset

    <tr>
        <td class="align-top"><p class="desc">Cliente:</p></td>
        <td><p class="desc">{{ $customer->name }}</p></td>
    </tr>
    <tr>
        <td><p class="desc">{{ $customer->identity_document_type->description }}:</p></td>
        <td><p class="desc">{{ format_identity_document($customer->identity_document_type_id ?? null, $customer->number) }}</p></td>
    </tr>
    @endif
    {{-- ######## FIN ORDEN DE DATOS DE FACTURA ######## --}}
    @if ($customer->address !== '')
        <tr>
            <td class="align-top"><p class="desc">Dirección:</p></td>
            <td>
                <p class="desc">
                    {{ $customer->address }}
                    {{ (!empty($customer->district->description))? ', '.$customer->district->description : '' }}
                    {{ (!empty($customer->province->description))? ', '.$customer->province->description : '' }}
                    {{ (!empty($customer->department->description))? '- '.$customer->department->description : '' }}
                </p>
            </td>
        </tr>
    @endif
    @if ($document->consigned_id)
    @php
        $consigned = App\Models\Tenant\Consigned::where('id',$document->consigned_id)->first();
        $district = App\Models\Tenant\Catalogs\District::where('id', $document->consigned_ubigeo)->first();
        $consigned_phone = App\Models\Tenant\PersonAddress::where('person_id', $document->customer_id)
            ->where('address', $document->consigned_address)
            ->where('consigned_id', $document->consigned_id)
            ->first();

        if($district){
            $department = $district->province->department;
            $province = $district->province;
        }
    @endphp
    <tr>
        <td class="align-top"><p class="desc">Consignado:</p></td>
        <td>
            <p class="desc">
                {{ $consigned->number }} -
                {{ $consigned->name }} -
                {{ ($consigned_phone->phone)? $consigned_phone->phone : ' ' }} -
                {{ $document->consigned_address }}
                {{($district) ? ' , '.$district->description.' , '.$province->description.' , '.$department->description: ' '}}
            </p>
        </td>
    </tr>
@endif


    @if ($document->reference_data)
        <tr>
            <td class="align-top"><p class="desc">D. Referencia:</p></td>
            <td>
                <p class="desc">
                    {{ $document->reference_data }}
                </p>
            </td>
        </tr>
    @endif

    @if ($document->isPointSystem())
        <tr>
            <td><p class="desc">P. Acumulados:</p></td>
            <td><p class="desc">{{ $document->person->accumulated_points }}</p></td>
        </tr>
        <tr>
            <td><p class="desc">Puntos por la compra:</p></td>
            <td><p class="desc">{{ $document->getPointsBySale() }}</p></td>
        </tr>
    @endif






    @if ($document->prepayments)
        @foreach($document->prepayments as $p)
            <tr>
                <td><p class="desc">Anticipo :</p></td>
                <td><p class="desc">{{$p->number}}</p></td>
            </tr>
        @endforeach
    @endif
    @if ($document->purchase_order)
        <tr>
            <td><p class="desc">Orden de Compra:</p></td>
            <td><p class="desc">{{ $document->purchase_order }}</p></td>
        </tr>
    @endif
    @if ($document->quotation_id)
        <tr>
            <td><p class="desc">Cotización:</p></td>
            <td><p class="desc">{{ $document->quotation->identifier }}</p></td>
        </tr>
    @endif
    @isset($document->quotation->delivery_date)
        <tr>
            <td><p class="desc">F. Entrega</p></td>
            <td>
                <p class="desc">{{ $document->date_of_issue->addDays($document->quotation->delivery_date)->format('d-m-Y') }}</p>
            </td>
        </tr>
    @endisset
    @isset($document->quotation->sale_opportunity)
        <tr>
            <td><p class="desc">O. Venta</p></td>
            <td><p class="desc">{{ $document->quotation->sale_opportunity->number_full}}</p></td>
        </tr>
    @endisset
    @if ($document->plate_number !== null)
    <tr>
        <td ><p class="desc">N° Placa:</p></td>
        <td ><p class="desc">{{ $document->plate_number }}</p></td>
    </tr>
    @endif
</table>

@if ($document->guides)
    {{--<strong>Órdenes de entrega:</strong>--}}
    <table>
        @foreach($document->guides as $guide)
            <tr>
                @if(isset($guide->document_type_description))
                    <td class="desc">{{ $guide->document_type_description }}</td>
                @else
                    <td class="desc">{{ $guide->document_type_id }}</td>
                @endif
                <td class="desc">:</td>
                <td class="desc">{{ $guide->number }}</td>
            </tr>
        @endforeach
    </table>
@endif


@if ($document->transport)
    <p class="desc"><strong>Transporte de pasajeros</strong></p>

    @php
        $transport = $document->transport;
        $origin_district_id = (array)$transport->origin_district_id;
        $destinatation_district_id = (array)$transport->destinatation_district_id;
        $origin_district = Modules\Order\Services\AddressFullService::getDescription($origin_district_id[2]);
        $destinatation_district = Modules\Order\Services\AddressFullService::getDescription($destinatation_district_id[2]);
    @endphp


    <table class="full-width mt-3">
        <tr>
            <td><p class="desc">{{ $transport->identity_document_type->description }}:</p></td>
            <td><p class="desc">{{ $transport->number_identity_document }}</p></td>
        </tr>
        <tr>
            <td><p class="desc">Nombre:</p></td>
            <td><p class="desc">{{ $transport->passenger_fullname }}</p></td>
        </tr>


        <tr>
            <td><p class="desc">N° Asiento:</p></td>
            <td><p class="desc">{{ $transport->seat_number }}</p></td>
        </tr>
        <tr>
            <td><p class="desc">M. Pasajero:</p></td>
            <td><p class="desc">{{ $transport->passenger_manifest }}</p></td>
        </tr>

        <tr>
            <td><p class="desc">F. Inicio:</p></td>
            <td><p class="desc">{{ $transport->start_date }}</p></td>
        </tr>
        <tr>
            <td><p class="desc">H. Inicio:</p></td>
            <td><p class="desc">{{ $transport->start_time }}</p></td>
        </tr>


        <tr>
            <td><p class="desc">U. Origen:</p></td>
            <td><p class="desc">{{ $origin_district }}</p></td>
        </tr>
        <tr>
            <td><p class="desc">D. Origen:</p></td>
            <td><p class="desc">{{ $transport->origin_address }}</p></td>
        </tr>

        <tr>
            <td><p class="desc">U. Destino:</p></td>
            <td><p class="desc">{{ $destinatation_district }}</p></td>
        </tr>
        <tr>
            <td><p class="desc">D. Destino:</p></td>
            <td><p class="desc">{{ $transport->destinatation_address }}</p></td>
        </tr>

    </table>
@endif


@if ($document->dispatch)
    <br/>
    <strong>Órdenes de entrega</strong>
    <table>
        <tr>
            <td>{{ $document->dispatch->number_full }}</td>
        </tr>
    </table>

@elseif (count($document->reference_guides) > 0)
    <br/>
    <strong>Órdenes de entrega</strong>
    <table>
        @foreach($document->reference_guides as $guide)
            <tr>
                <td>{{ $guide->series }}</td>
                <td>-</td>
                <td>{{ $guide->number }}</td>
            </tr>
        @endforeach
    </table>
@endif

@if(!is_null($document_base))
    <table>
        <tr>
            <td class="desc">Documento Afectado:</td>
            <td class="desc">{{ $affected_document_number }}</td>
        </tr>
        <tr>
            <td class="desc">Tipo de nota:</td>
            <td class="desc">{{ ($document_base->note_type === 'credit')?$document_base->note_credit_type->description:$document_base->note_debit_type->description}}</td>
        </tr>
        <tr>
            <td class="align-top desc">Descripción:</td>
            <td class="text-left desc">{{ $document_base->note_description }}</td>
        </tr>
    </table>
@endif

<table class="full-width mt-10 mb-10">
    <thead class="">
    {{-- ######## INICIO DISEÑO PERSONALIZABLE DE FACTURA 80 MM ######## --}}
    @if((string) ($document->document_type_id ?? '') === '01')
    <tr><th colspan="{{ max(1, $colspan_label) }}" class="border-top-bottom desc-9 text-left">DESCRIPCIÓN</th><th class="border-top-bottom desc-9 text-right">IMPORTE</th></tr>
    @else
    <tr>
        @if($show_codigo) <th class="border-top-bottom desc-9 text-left">COD.</th> @endif
        @if($show_cantidad) <th class="border-top-bottom desc-9 text-left">CANT.</th> @endif
        @if($show_unidad) <th class="border-top-bottom desc-9 text-left">U.</th> @endif
        @if($show_descripcion) <th class="border-top-bottom desc-9 text-left">DESCRIPCIÓN</th> @endif
        @if($show_precio_unitario) <th class="border-top-bottom desc-9 text-right" style="padding-right: 6px;">P.U</th> @endif
        @if($show_descuento) <th class="border-top-bottom desc-9 text-right" style="padding-right: 6px;">DTO.</th> @endif
        @if($show_total) <th class="border-top-bottom desc-9 text-right">TOTAL</th> @endif
    </tr>
    @endif
    </thead>
    <tbody>
    @php
        $split = \App\Support\Exact\PdfInvoiceGroups::split($document);
        $fusionados = $split['grouped'];
        $no_fusionados = $split['individual'];
        $hay_fusionados = $fusionados->isNotEmpty();
        $cantidad_fusionada = \App\Support\Exact\Decimal::sum($fusionados->map(fn ($item) => \App\Support\Exact\Decimal::read($item, 'quantity')));
        $total_fusionado = \App\Support\Exact\Decimal::sum($fusionados->map(fn ($item) => \App\Support\Exact\Decimal::read($item, 'total')));
    @endphp
    @if($hay_fusionados)
        @if((string) ($document->document_type_id ?? '') === '01')
        <tr><td colspan="{{ $colspan_total }}" class="text-left desc-9">@if($show_codigo) 001 @endif @if($show_descripcion) Por consumo @endif</td></tr>
        <tr><td colspan="{{ max(1, $colspan_label) }}" class="text-left desc-9">@if($show_cantidad) {{ \App\Support\Exact\Decimal::represent($cantidad_fusionada) }} @endif @if($show_unidad) UND @endif @if($show_precio_unitario) x <span data-pdf-unit-price @if(\App\Support\Exact\PdfPrice::roundingChangesLine($cantidad_fusionada->isZero() ? 0 : $total_fusionado->dividedBy($cantidad_fusionada),$cantidad_fusionada,\App\Models\Tenant\Configuration::getDataDecimalQuantity())) data-pdf-group-rounded @endif>{{ \App\Support\Exact\PdfPrice::configured($cantidad_fusionada->isZero() ? 0 : $total_fusionado->dividedBy($cantidad_fusionada)) }}</span> @endif</td>
            <td class="text-right desc-9">@if($show_descuento) DTO. 0.00 @endif @if($show_total) {{ \App\Support\Exact\Decimal::format($total_fusionado) }} @endif</td></tr>
        @else
        @if($show_cantidad && strlen(\App\Support\Exact\Decimal::represent($cantidad_fusionada)) > 7)
            <tr><td colspan="{{ $colspan_total }}" class="text-left desc-9">Cantidad: {{ \App\Support\Exact\Decimal::represent($cantidad_fusionada) }}</td></tr>
        @endif
        <tr>
        @if($show_codigo) <td class="text-center desc-9 align-top font-bold">001</td> @endif
        @if($show_cantidad) <td class="text-center">{{ strlen(\App\Support\Exact\Decimal::represent($cantidad_fusionada)) > 7 ? '' : \App\Support\Exact\Decimal::represent($cantidad_fusionada) }}</td> @endif
        @if($show_unidad) <td class="text-center desc-9 align-top">UND</td> @endif
        @if($show_descripcion) <td class="text-left desc-9 align-top font-bold">Por consumo</td> @endif
        @if($show_precio_unitario) <td class="text-right"><span data-pdf-unit-price @if(\App\Support\Exact\PdfPrice::roundingChangesLine($cantidad_fusionada->isZero() ? 0 : $total_fusionado->dividedBy($cantidad_fusionada),$cantidad_fusionada,\App\Models\Tenant\Configuration::getDataDecimalQuantity())) data-pdf-group-rounded @endif>{{ \App\Support\Exact\PdfPrice::configured($cantidad_fusionada->isZero() ? 0 : $total_fusionado->dividedBy($cantidad_fusionada)) }}</span></td> @endif
        @if($show_descuento) <td class="text-right">0.00</td> @endif
        @if($show_total) <td class="text-right">{{ \App\Support\Exact\Decimal::format($total_fusionado) }}</td> @endif
    </tr>
    @endif
    <tr><td colspan="{{ $colspan_total }}" class="border-bottom"></td></tr>
    @endif
        @foreach($no_fusionados as $row)
            @php $item_quantity = \App\Support\Exact\InvoicePdfSummary::quantity($row); @endphp
            @if((string) ($document->document_type_id ?? '') !== '01' && $show_cantidad && strlen($item_quantity) > 7)
                <tr><td colspan="{{ $colspan_total }}" class="text-left desc-9">Cantidad: {{ $item_quantity }}</td></tr>
            @endif
            <tr>
                @if((string) ($document->document_type_id ?? '') !== '01' && $show_codigo) <td class="text-center desc-9 align-top font-bold">{{ $row->item->internal_id }}</td> @endif
                @if((string) ($document->document_type_id ?? '') !== '01' && $show_cantidad)
                <td class="text-center desc-9 align-top font-bold">
                    {{ strlen($item_quantity) > 7 ? '' : $item_quantity }}
                </td>
                @endif
                @if((string) ($document->document_type_id ?? '') !== '01' && $show_unidad) <td class="text-center desc-9 align-top">{{ $row->item->unit_type_id }}</td> @endif
                @if($show_descripcion || (string) ($document->document_type_id ?? '') === '01')
                <td @if((string) ($document->document_type_id ?? '') === '01') colspan="{{ $colspan_total }}" @endif class="text-left desc-9 align-top font-bold">
                    @if((string) ($document->document_type_id ?? '') === '01' && $show_codigo && !empty($row->item->internal_id) && (!$show_descripcion || mb_strpos(strip_tags((string) ($row->name_product_pdf ?: $row->item->description)), (string) $row->item->internal_id) === false)) {{ $row->item->internal_id }} @endif
                    @if(!$show_descripcion)
                    @elseif($row->name_product_pdf)
                        {!! \App\CoreFacturalo\Helpers\Template\TemplateHelper::formatNameProductPdfForTicket($row->name_product_pdf) !!}
                    @else
                        {!!$row->item->description!!}
                    @endif

                    @if($show_descripcion)
                    {{-- ########## INICIO SIN DETRACCIONES E ISC --}}


                    @if (!empty($row->item->presentation)) {!!$row->item->presentation->description!!} @endif



                    @if($showColumns['marca'] && !empty($row->m_item->brand->name))
                        <br/><span style="font-size: 7px; font-weight: normal;">Marca: {{ $row->m_item->brand->name }}</span>
                    @endif
                    @if($showColumns['modelo'] && !empty($row->item->model))
                        <br/><span style="font-size: 7px; font-weight: normal;">Modelo: {{ $row->item->model }}</span>
                    @endif

                    @foreach($row->additional_information as $information)
                        @if ($information)
                            <br/>{{ $information }}
                        @endif
                    @endforeach

                    @if($row->attributes)
                        @foreach($row->attributes as $attr)
                            @if(!in_array(strtoupper(trim($attr->description)), [
                                'PLACA',
                                'NRO PLACA',
                                'NUMERO DE PLACA',
                                'NÚMERO DE PLACA',
                                'N° PLACA',
                                'NUMERO PLACA',
                                'NRO DE PLACA'
                            ]))
                                <br/>{!! $attr->description !!} : {{ $attr->value }}
                            @endif
                        @endforeach
                    @endif
                    @if($show_descuento && $row->discounts)
                        @foreach(\App\Support\Exact\PdfAmounts::adjustments($row, 'discounts') as $dtos)
                            @if(!($dtos->from_global_distribution ?? false))
                                <br/><small>{{ ($dtos->is_amount ?? false) ? '' : \App\Support\Exact\PdfAmounts::adjustmentPercent($dtos).'%' }} {{$dtos->description }}</small>
                            @endif
                        @endforeach
                    @endif

                    @if($row->charges)
                        @foreach(\App\Support\Exact\PdfAmounts::adjustments($row, 'charges') as $charge)
                            <br/><small>{{ $document->currency_type->symbol}} {{ \App\Support\Exact\Decimal::represent(\App\Support\Exact\Decimal::of($charge->amount_exact ?? $charge->amount_without_rounded ?? $charge->amount ?? 0)) }}
                                ({{ \App\Support\Exact\PdfAmounts::adjustmentPercent($charge) }}%) {{$charge->description }}</small>
                        @endforeach
                    @endif

                    @if($row->item->is_set == 1)
                        <br>
                        @inject('itemSet', 'App\Services\ItemSetService')
                        @foreach ($itemSet->getItemsSet($row->item_id) as $item)
                            {{$item}}<br>
                        @endforeach
                    @endif

                    @if($row->item->used_points_for_exchange ?? false)
                        <br>
                        <small>*** Canjeado por {{$row->item->used_points_for_exchange}} puntos ***</small>
                    @endif

                    @if($document->has_prepayment)
                        <br>
                        *** Pago Anticipado ***
                    @endif
                    @inject('itemLotGroup', 'App\Services\ItemLotsGroupService')
                    @php
                        $lot = optional($row->item)->IdLoteSelected ? $itemLotGroup->getLote($row->item->IdLoteSelected) : '';
                        $date_due = optional($row->item)->IdLoteSelected ? $itemLotGroup->getInvoiceLotDateOfDue($row->item->IdLoteSelected) : '';
                    @endphp
                    @if($showColumns['lote'] || $showColumns['fecha_vencimiento'])
                        @if($lot && $showColumns['lote'])
                            <small style="display:block; font-weight: normal; font-size: 7px;">
                                Lote: {{ ltrim($lot, '/') }}
                            </small>
                        @endif
                        @if($showColumns['fecha_vencimiento'] && ($date_due != '' || $row->relation_item->date_of_due))
                            <small style="display:block; font-weight: normal; font-size: 7px;">
                                FV: @if($date_due != '') {{ ltrim($date_due, '/') }} @else {{ $row->relation_item->date_of_due->format('y-m-d') }} @endif
                            </small>
                        @endif
                    @endif
                    @if($showColumns['serie'])
                    <small style="display:block; font-weight: normal; font-size: 7px;">
                        @isset($row->item->lots)
                            @foreach($row->item->lots as $lot)
                                @if( isset($lot->has_sale) && $lot->has_sale)
                                    <span> Serie: {{ $lot->series }}</span><br>
                                @endif
                            @endforeach
                        @endisset
                    </small>
                    @endif
                @endif
                </td>
                @endif
                @if((string) ($document->document_type_id ?? '') !== '01' && $show_precio_unitario) <td class="text-right desc-9 align-top" style="padding-right: 6px;"><span data-pdf-unit-price>{{ $row->formatPdfUnitPrice() }}</span></td> @endif
                @if((string) ($document->document_type_id ?? '') !== '01' && $show_descuento)
                <td class="text-right desc-9 align-top" style="padding-right: 6px;">
                    @if($row->discounts)
                        @php $total_discount_line = \App\Support\Exact\PdfAmounts::lineDiscount($row, false); @endphp
                        {{ \App\Support\Exact\Decimal::format($total_discount_line, 2) }}
                    @else
                        0.00
                    @endif
                </td>
                @endif
                @if((string) ($document->document_type_id ?? '') !== '01' && $show_total) <td class="text-right desc-9 align-top font-bold">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($row, 'total'), 2) }}</td> @endif
            </tr>
            @if((string) ($document->document_type_id ?? '') === '01')
            <tr><td colspan="{{ max(1, $colspan_label) }}" class="text-left desc-9">@if($show_cantidad) {{ $item_quantity }} @endif @if($show_unidad) {{ $row->item->unit_type_id }} @endif @if($show_precio_unitario) x <span data-pdf-unit-price>{{ $row->formatPdfUnitPrice() }}</span> @endif</td>
                <td class="text-right desc-9">@if($show_descuento) DTO. {{ $row->discounts ? \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::lineDiscount($row, false), 2) : '0.00' }} @endif @if($show_total) {{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($row, 'total'), 2) }} @endif</td></tr>
            @endif
            <tr>
                <td colspan="{{ $colspan_total }}" class="border-bottom"></td>
            </tr>
        @endforeach
    {{-- ######## FIN DISEÑO PERSONALIZABLE DE FACTURA 80 MM ######## --}}

    @if ($document->prepayments)
        @foreach($document->prepayments as $p)
            <tr>
                @if($show_codigo) <td class="text-center desc-9 align-top"></td> @endif
                @if($show_cantidad) <td class="text-center desc-9 align-top">1</td> @endif
                @if($show_unidad) <td class="text-center desc-9 align-top">UND</td> @endif
                @if($show_descripcion)
                <td class="text-left desc-9 align-top">
                    ANTICIPO: FACTURA NRO. {{$p->number}}
                </td>
                @endif
                @if($show_precio_unitario) <td class="text-right desc-9 align-top">-{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($p, 'total'), 2) }}</td> @endif
                @if($show_descuento) <td class="text-right desc-9 align-top">0.00</td> @endif
                @if($show_total) <td class="text-right desc-9 align-top">-{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($p, 'total'), 2) }}</td> @endif
            </tr>
            <tr>
                <td colspan="{{ $colspan_total }}" class="border-bottom"></td>
            </tr>
        @endforeach
    @endif

    @if(\App\Support\Exact\PdfAmounts::read($document, 'total_exportation')->isPositive())
        <tr>
            <td colspan="{{ $colspan_label }}" class="text-right font-bold desc">OP.
                EXPORTACIÓN: {{ $document->currency_type->symbol }}</td>
            <td class="text-right font-bold desc">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_exportation'), 2) }}</td>
        </tr>
    @endif


    @if(\App\Support\Exact\PdfAmounts::read($document, 'total_exonerated')->isPositive())
        <tr>
            <td colspan="{{ $colspan_label }}" class="text-right font-bold desc">Total exento: {{ $document->currency_type->symbol }}</td>
            <td class="text-right font-bold desc">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_exonerated'), 2) }}</td>
        </tr>
    @endif

    @if ($document->document_type_id === '07')
        @if(!\App\Support\Exact\PdfAmounts::read($document, 'total_taxed')->isNegative())
            <tr>
                <td colspan="{{ $colspan_label }}" class="text-right font-bold desc">Base imponible: {{ $document->currency_type->symbol }}</td>
                <td class="text-right font-bold desc">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_taxed'), 2) }}</td>
            </tr>
        @endif
    @elseif(\App\Support\Exact\PdfAmounts::read($document, 'total_taxed')->isPositive())
        <tr>
            <td colspan="{{ $colspan_label }}" class="text-right font-bold desc">Base imponible: {{ $document->currency_type->symbol }}</td>
            <td class="text-right font-bold desc">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_taxed'), 2) }}</td>
        </tr>
    @endif


    <tr>
        {{-- ########## INICIO CAMBIO IGV A IVA --}}
        <td colspan="{{ $colspan_label }}" class="text-right font-bold desc">IVA: {{ $document->currency_type->symbol }}</td>
        {{-- ######### FIN CAMBIO IGV A IVA --}}
        <td class="text-right font-bold desc">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_igv'), 2) }}</td>
    </tr>

    {{-- ########## INICIO SIN DETRACCIONES E ISC --}}


    @php
        // ######## INICIO TOTALES FISCALES DEL TICKET ########
        $specialTicketTotals = $ticketInvoice && \App\Services\Fiscal\HkaDomesticInvoicePolicy::applies($document)
            ? \App\Support\Exact\InvoicePdfSummary::ticketTotals($document, true) : null;
        $invoiceDiscountWithIgv = $specialTicketTotals['discount'] ?? \App\Support\Exact\PdfAmounts::read($document, 'total_discount_with_igv');
        // ######## FIN TOTALES FISCALES DEL TICKET ########
    @endphp
    @if(\App\Support\Exact\PdfAmounts::read($document, 'subtotal')->isPositive())
        @php
            $labelSubtotal = $invoiceDiscountWithIgv->isPositive() ? 'SUMA DE IMPORTES' : 'SUBTOTAL';
            $subtotal = $specialTicketTotals['subtotal'] ?? ($invoiceDiscountWithIgv->isPositive() ? \App\Support\Exact\PdfAmounts::read($document, 'subtotal')->plus($invoiceDiscountWithIgv) : \App\Support\Exact\PdfAmounts::read($document, 'subtotal'));
        @endphp
        <tr>
            <td colspan="{{ $colspan_label }}" class="text-right font-bold desc">{{ $labelSubtotal }}: {{ $document->currency_type->symbol }}</td>
            <td class="text-right font-bold desc">{{ \App\Support\Exact\Decimal::format($subtotal, 2) }}</td>
        </tr>
    @endif

    @if($invoiceDiscountWithIgv->isPositive())
        <tr>
            <td colspan="{{ $colspan_label }}" class="text-right font-bold desc">DESCUENTO
                TOTAL: {{ $document->currency_type->symbol }}</td>
            <td class="text-right font-bold desc">{{ \App\Support\Exact\Decimal::format($invoiceDiscountWithIgv, 2) }}</td>
        </tr>
    @endif

    @if($document->total_charge > 0)
        @if($document->charges)
            @php
                $total_factor = \App\Support\Exact\Decimal::of(0);
            foreach (\App\Support\Exact\PdfAmounts::adjustments($document, 'charges') as $charge) {
                $total_factor = $total_factor->plus(\App\Support\Exact\PdfAmounts::adjustmentPercentValue($charge));
            }
            $total_factor = \App\Support\Exact\Decimal::represent($total_factor);
            @endphp
            <tr>
                <td colspan="{{ $colspan_label }}" class="text-right font-bold desc">CARGOS ({{$total_factor}}
                    %): {{ $document->currency_type->symbol }}</td>
                <td class="text-right font-bold desc">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_charge'), 2) }}</td>
            </tr>
        @else
            <tr>
                <td colspan="{{ $colspan_label }}" class="text-right font-bold desc">CARGOS: {{ $document->currency_type->symbol }}</td>
                <td class="text-right font-bold desc">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total_charge'), 2) }}</td>
            </tr>
        @endif
    @endif
    @if($ticketInvoice)
        @include('pdf.partials.invoice_ticket_igtf', ['labelSpan'=>$colspan_label, 'amountSpan'=>1, 'labelClass'=>'text-right desc', 'amountClass'=>'text-right desc'])
    @endif

    <tr>
        <td colspan="{{ $colspan_label }}" class="text-right font-bold desc">TOTAL A PAGAR: {{ $document->currency_type->symbol }}</td>
        <td class="text-right font-bold desc">{{ \App\Support\Exact\Decimal::format(\App\Support\Exact\PdfAmounts::read($document, 'total'), 2) }}</td>
    </tr>


    @if($show_nro_producto)
        <tr>
            <td colspan="{{ $colspan_total }}" class="text-left font-bold desc">N° DE PRODUCTOS: {{ $document->items->count() }}</td>
        </tr>
    @endif

    @if($show_tipo_persona && $person_type && $person_type->enabled_description_person_type)
        <tr>
            <td colspan="{{ $colspan_total }}" class="text-left desc">
                <span class="font-bold">{{ $person_type->description }}:</span> {{ $person_type->description_person_type }}
            </td>
        </tr>
    @endif
    </tbody>
</table>
<table class="full-width">
    @foreach(array_reverse((array) $document->legends) as $row)
        <tr>
            @if ($row->code == "1000")
                <td class="desc pt-3" colspan="2">Son: <span class="font-bold">{{ $row->value }} {{ $document->currency_type->description }}</span></td>
            @else
                <td class="desc pt-3" colspan="2">{{$row->code}}: {{ $row->value }}</td>
            @endif
        </tr>
    @endforeach
    <tr>
        <td class="text-left pt-1 align-top">
            <!-- HKA_TICKET_QR -->
        </td>
        <td class="align-top">
            @foreach($document->additional_information as $information)
                @if ($information)
                    @if ($loop->first)
                        <strong>Información adicional</strong>
                    @endif
                    <p class="desc">{{ $information }}</p>
                @endif
            @endforeach

            @if(isset($configurationInPdf) && $configurationInPdf->show_bank_accounts_in_pdf)
                @if(((string) $document->document_type->id === '01'))
                    @foreach($accounts as $account)
                        <p class="desc">
                            <small>
                                <span class="font-bold desc">{{$account->bank->description}}</span> {{$account->currency_type->description}}
                                <span class="font-bold desc">N°:</span> {{$account->number}}
                            </small>
                        </p>
                    @endforeach
                @endif
            @endif


            {{-- ######## INICIO PAGOS DE FACTURA 80 MM ######## --}}
            @if($ticketInvoice)
        </td>
    </tr>
    <tr><td colspan="2" class="text-left align-top">
            @endif
            {{-- ######## FIN PAGOS DE FACTURA 80 MM ######## --}}
            @php
                $paymentCondition = \App\CoreFacturalo\Helpers\Template\TemplateHelper::getDocumentPaymentCondition($document);
            @endphp
            {{-- Condicion de pago  Crédito / Contado --}}
            <p class="desc pt-5">
                <strong>CONDICIÓN DE PAGO: {{ $paymentCondition }} </strong>
            </p>

            @if($document->payment_method_type_id && $payments->isEmpty())
                <p class="desc pt-5">
                    <strong>MÉTODO DE PAGO: </strong>{{ $document->payment_method_type->description }}
                </p>
            @endif

            @if (in_array((string) $document->payment_condition_id, ['01', '02', '03'], true))

                @if($payments->count())
                        <p class="desc pt-5">
                            <strong>PAGOS:</strong>
                        </p>
                    @foreach($payments as $row)
                        <p>
                            <span class="desc">&#8226; {{-- ######## INICIO MONEDA DEL MEDIO DE COBRO ######## --}}@include('pdf.partials.invoice_receipt', ['row' => $row, 'document' => $document]){{-- ######## FIN MONEDA DEL MEDIO DE COBRO ######## --}}</span>
                        </p>
                    @endforeach
                @endif
            @endif
                @if (in_array((string) $document->payment_condition_id, ['02', '03'], true))
                @foreach($document->fee as $key => $quote)
                    <p class="desc pt-5">
                        <span class="desc">&#8226; {{ (empty($quote->getStringPaymentMethodType()) ? 'Cuota #'.( $key + 1) : $quote->getStringPaymentMethodType()) }} / Fecha: {{ $quote->date->format('d-m-Y') }} / Monto: {{ $quote->currency_type->symbol }}{{ $quote->amount }}</span>
                    </p>
                @endforeach
            @endif
            @if(isset($configurationInPdf) && $configurationInPdf->show_seller_in_pdf)
            <tr>
                <td class="desc">
                    <strong>Vendedor:</strong>
                </td>
            </tr>
            <tr>
                @if ($document->seller)
                    <td class="desc">{{ $document->seller->name }}</td>
                @else
                    <td class="desc">{{ $document->user->name }}</td>
                @endif
            </tr>
            @endif

        </td>
    </tr>
</table>
<table class="full-width">
@if ($document->terms_condition)
        <tr>
            <td class="desc">
                <br>
                <h6 style="font-size: 9px; font-weight: bold;">Términos y condiciones del servicio</h6>
                <div style="font-size: 9px;">
                    {!! $document->terms_condition !!}
                </div>
            </td>
        </tr>
    @endif
    </tr>
</table>
{{-- ######## INICIO REPRESENTACIÓN FINAL DE FACTURA TICKET ######## --}}
{!! view()->file(app_path('CoreFacturalo/Templates/pdf/default/partials/footer.blade.php'), ['document' => $document, 'suppressInvoiceTicketRepresentation' => $ticketInvoice])->render() !!}
{{-- ######## FIN REPRESENTACIÓN FINAL DE FACTURA TICKET ######## --}}
</body>
</html>
{{-- ######## FIN MIGRACIÓN MONEDA VENEZUELA ######## --}}

{{-- ######## FIN PERSISTENCIA FISCAL VENEZUELA ######## --}}
