<!DOCTYPE html>
<html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <meta http-equiv="Content-Type" content="application/pdf; charset=utf-8" />
        <meta http-equiv="X-UA-Compatible" content="ie=edge">
        <title>Ventas por producto</title>
        <style>
        </style>
    </head>
    <body>
        <div>
            <p align="center" class="title"><strong>Consolidado de ventas por producto - Totales</strong></p>
        </div>
        <div style="margin-top:20px; margin-bottom:20px;">
            <table>
                <tr>
                    <td data-type="s">
                        <p>@include('partials.report_company_header')</p>
                    </td>
                    <td data-type="s">
                        <p><strong>RIF: </strong>{{$company->number}}</p>
                    </td>
                </tr>
                <tr>
                    <td data-type="s">
                        <p><strong>Establecimiento: </strong>{{$establishment->address}} - {{$establishment->department->description ?? ''}} - {{$establishment->district->description ?? ''}}</p>
                    </td>
                    @include('report::sales_consolidated.filters', ['ticket'=>false])
                </tr>
            </table>
        </div>
        {{-- ######## INICIO CALCULOS EXACTOS SAB ######## --}}
        @include('report::sales_consolidated.exact_table', ['detail'=>false, 'excel'=>true])
        {{-- ######## FIN CALCULOS EXACTOS SAB ######## --}}
    </body>
</html>
