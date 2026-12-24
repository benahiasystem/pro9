<!DOCTYPE html>
<html lang="es">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <meta http-equiv="Content-Type" content="application/pdf; charset=utf-8" />
        <meta http-equiv="X-UA-Compatible" content="ie=edge">
        <title>Consolidado de ventas por producto</title>
        <style>
            html {
                font-family: sans-serif;
                font-size: 12px;
            }

            table {
                width: 100%;
                border-spacing: 0;
                border: 1px solid black;
            }

            .celda {
                text-align: center;
                padding: 5px;
                border: 0.1px solid black;
            }

            .celda-item {
                text-align: left;
                padding: 5px;
                border: 0.1px solid black;
            }

            th {
                padding: 5px;
                text-align: center;
                border-color: #0088cc;
                border: 0.1px solid black;
            }

            .title {
                font-weight: bold;
                padding: 5px;
                font-size: 20px !important;
                text-decoration: underline;
            }

            p>strong {
                margin-left: 5px;
                font-size: 13px;
            }

            thead {
                font-weight: bold;
                background: #0088cc;
                color: white;
                text-align: center;
            }
            @page { size: A4 landscape; margin: 18pt; }
            .sales-report { table-layout: fixed; font-size: 9px; }
            .sales-report th, .sales-report .celda { padding: 4px 2px; overflow-wrap: break-word; }
            .sales-report th:first-child { width: 2%; }
            .sales-total { font-weight: bold; background: #e3eff9; }
            .sales-report th:last-child { white-space: nowrap; }
        </style>
    </head>
    <body>
        <div>
            <p align="center" class="title"><strong>Consolidado de ventas por producto - Totales</strong></p>
        </div>
        <div style="margin-top:20px; margin-bottom:20px;">
            <table>
                <tr>
                    <td>
                        <p>@include('partials.report_company_header')</p>
                    </td>
                    <td>
                        <p><strong>RIF: </strong>{{$company->number}}</p>
                    </td>
                </tr>
                <tr>
                    <td>
                        <p><strong>Establecimiento: </strong>{{$establishment->address}} - {{$establishment->department->description ?? ''}} - {{$establishment->district->description ?? ''}}</p>
                    </td>
                    @include('report::sales_consolidated.filters', ['ticket'=>false])
                </tr>
            </table>
        </div>
        {{-- ######## INICIO CALCULOS EXACTOS SAB ######## --}}
        @include('report::sales_consolidated.exact_table', ['detail'=>false, 'excel'=>false])
        {{-- ######## FIN CALCULOS EXACTOS SAB ######## --}}
    </body>
</html>
