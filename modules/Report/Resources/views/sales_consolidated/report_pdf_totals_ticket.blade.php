<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Consolidado de ventas por producto</title>
    <style>
        @page { margin: 3mm {{ ($wide ?? false) ? '4mm' : '5mm' }}; }
        body { margin: 0; font-family: sans-serif; font-size: {{ ($wide ?? false) ? '8.5pt' : '7.5pt' }}; line-height: 1.12; overflow-wrap: break-word; }
        .title, .total { font-size: 1.25em; font-weight: bold; text-align: center; }
        .title { margin-bottom: 2mm; }
        .product, .summary { page-break-inside: avoid; padding: 1.5mm 0; border-top: 0.6pt dashed black; }
        .product strong { font-size: 1.05em; }
        .summary, .total { border-top: 1pt solid black; }
        .total { padding-top: 1.5mm; }
        table { width: 100%; border-collapse: collapse; }
        td, th { padding: 0; }
        th { padding-bottom: 1mm; }
        td:last-child { white-space: nowrap; vertical-align: bottom; }
        .quantity { display: inline-block; }
    </style>
</head>
<body>
<div class="title">Consolidado de ventas<br>por producto</div>
@include('partials.report_company_header_ticket')<br>
<strong>RIF: </strong>{{ $company->number }}<br>
@php
    $location = collect([$establishment->address, $establishment->department->description ?? '', $establishment->district->description ?? ''])
        ->reject(static fn($part) => in_array(trim((string) $part), ['', '-'], true))->implode(' - ');
@endphp
@if($location)<strong>Establecimiento: </strong>{{ $location }}<br>@endif
@include('report::sales_consolidated.filters', ['ticket'=>true])
@include('report::sales_consolidated.exact_ticket_table')
</body>
</html>
