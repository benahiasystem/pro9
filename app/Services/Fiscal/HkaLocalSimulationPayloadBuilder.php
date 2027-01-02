<?php

namespace App\Services\Fiscal;

use Illuminate\Support\Str;

/** Builds explicitly synthetic payloads for the local HKA contract harness. */
final class HkaLocalSimulationPayloadBuilder
{
    public function build(string $type, string $number, string $operationKey): array
    {
        if (!in_array($type, ['01', '02', '03', '04', '05', '06', '07'], true)) {
            FiscalAmounts::error('document_type_id', 'Tipo HKA no admitido en la simulación local.');
        }

        if ($type === '01') {
            $payload = (new HkaPayloadBuilder())->build($this->fiscalSnapshot('01', $number, $operationKey));
            $path = '/api/Emision';
        } elseif (in_array($type, ['02', '03'], true)) {
            // The commercial note builder intentionally blocks unverified provider cases.
            // This harness validates a synthetic wire payload without changing that policy.
            $payload = $this->notePayload($type, $number, $operationKey);
            $path = '/api/Emision';
        } elseif ($type === '04') {
            $payload = (new HkaDispatchPayloadBuilder())->build($this->dispatchSnapshot($number), $operationKey);
            $path = '/api/Emision';
        } elseif ($type === '07') {
            $payload = $this->arc($number, $operationKey);
            $path = '/api/EmisionARC';
        } else {
            $payload = $this->retention($type, $number, $operationKey);
            $path = '/api/Emision';
        }

        app(HkaSchemaValidator::class)->validate($payload, $path);
        return ['path' => $path, 'payload' => $payload];
    }

    private function fiscalSnapshot(string $type, string $number, string $operationKey): array
    {
        $date = now()->format('Y-m-d');
        $snapshot = [
            'document_type_id' => $type,
            'series' => 'QALOCAL',
            'number' => (int) $number,
            'date_of_issue' => $date,
            'time_of_issue' => '12:00:00',
            'currency_type_id' => 'VES',
            'exchange_rate_sale' => '1',
            'operation_key' => $operationKey,
            'establishment' => ['code' => '0001'],
            'customer' => [
                'number' => 'J-299990019',
                'name' => 'QA Cliente HKA Local',
                'address' => 'Dirección sintética de prueba',
                'country_id' => 'VE',
                'hka_identity_code' => 'J',
            ],
            'invoice' => ['operation_type_id' => '0101', 'date_of_due' => $date],
            'fiscal_data' => ['transaction_type_id' => '01'],
            'total_exportation' => '0.00',
            'total_taxed' => '100.00',
            'total_exonerated' => '0.00',
            'total_value' => '100.00',
            'total_igv' => '16.00',
            'total' => '116.00',
            'total_discount' => '0.00',
            'total_charge' => '0.00',
            'items' => [[
                'item' => [
                    'description' => 'Producto QA HKA',
                    'unit_type_id' => 'UND',
                    'hka_unit_code' => 'C62',
                    'internal_id' => 'QA-HKA-01',
                ],
                'iva_rate' => ['code' => 'G', 'percentage' => '16.00'],
                'quantity' => '1.0000',
                'unit_value' => '100.00',
                'total_value' => '100.00',
                'total_igv' => '16.00',
                'percentage_igv' => '16.00',
                'total' => '116.00',
                'total_base_igv' => '100.00',
                'total_discount' => '0.00',
                'total_charge' => '0.00',
            ]],
            'taxes' => [[
                'tax_kind' => 'IVA', 'code' => 'G', 'percentage' => '16.00',
                'base' => '100.00', 'amount' => '16.00', 'base_ves' => '100.00', 'amount_ves' => '16.00',
            ]],
            'payments' => [[
                'payment_method_snapshot' => ['hka_code' => '09'],
                'currency_type_id' => 'VES', 'original_amount' => '116.00', 'tax_amount' => '0.00',
                'exchange_rate' => '1', 'date_of_payment' => $date,
            ]],
            'currency_totals' => [
                'taxed' => '100.00', 'exempt' => '0.00', 'discount' => '0.00', 'charge' => '0.00',
                'iva' => '16.00', 'total' => '116.00',
                'tax_breakdown' => [[
                    'tax_kind' => 'IVA', 'code' => 'G', 'percentage' => '16.00',
                    'base_ves' => '100.00', 'amount_ves' => '16.00',
                ]],
            ],
            'issuer' => [
                'number' => 'J-507707555', 'name' => 'Benahia System QA', 'trade_name' => 'QA Local',
                'address' => 'Caracas de prueba', 'country_id' => 'VE', 'email' => 'qa-hka@benahia.local',
                'telephone' => '04120000000',
            ],
        ];

        return $snapshot;
    }

    private function notePayload(string $type, string $number, string $operationKey): array
    {
        $date = now()->format('d/m/Y');
        $isCredit = $type === '02';
        $transaction = $isCredit ? '03' : '02';

        return ['documentoElectronico' => [
            'encabezado' => [
                'identificacionDocumento' => [
                    'tipoDocumento' => $type, 'numeroDocumento' => $number, 'serie' => 'QALOCAL',
                    'fechaEmision' => $date, 'horaEmision' => '12:00:00 pm', 'tipoDeVenta' => 'Interna',
                    'moneda' => 'VES', 'tipoTransaccion' => $transaction,
                    'transaccionId' => HkaPayloadBuilder::transactionId($operationKey), 'sucursal' => '0001',
                    'serieFacturaAfectada' => 'QALOCAL', 'numeroFacturaAfectada' => '00000001',
                    'fechaFacturaAfectada' => $date, 'montoFacturaAfectada' => '116.00',
                    'comentarioFacturaAfectada' => 'Ajuste sintético para prueba local HKA',
                ],
                'comprador' => [
                    'tipoIdentificacion' => 'J', 'numeroIdentificacion' => 'J-299990019',
                    'razonSocial' => 'QA Cliente HKA Local', 'direccion' => 'Dirección sintética de prueba',
                    'pais' => 'VE', 'notificar' => 'No',
                ],
                'totales' => [
                    'nroItems' => '1', 'montoGravadoTotal' => '100.00', 'montoExentoTotal' => '0.00',
                    'subtotal' => '100.00', 'totalIVA' => '16.00', 'montoTotalConIVA' => '116.00',
                    'totalAPagar' => '116.00', 'totalDescuento' => '0.00', 'totalRecargos' => '0.00',
                    'totalIGTF' => '0.00', 'totalIGTF_VES' => '0.00',
                    'impuestosSubtotal' => [[
                        'codigoTotalImp' => 'G', 'alicuotaImp' => '16.00',
                        'baseImponibleImp' => '100.00', 'valorTotalImp' => '16.00',
                    ]],
                    'formasPago' => [[
                        'forma' => '99',
                        'descripcion' => $isCredit ? 'Crédito comercial por nota de crédito' : 'Crédito comercial pendiente de cobro',
                        'moneda' => 'VES', 'monto' => '116.00', 'fecha' => $date, 'tipoCambio' => '1',
                    ]],
                ],
            ],
            'detallesItems' => [[
                'numeroLinea' => '1', 'indicadorBienoServicio' => '1', 'descripcion' => 'Producto QA HKA',
                'codigoPLU' => 'QA-HKA-01', 'cantidad' => '1', 'unidadMedida' => 'C62', 'precioUnitario' => '100.0000',
                'descuentoMonto' => '0.00', 'recargoMonto' => '0.00', 'precioItem' => '100.00',
                'codigoImpuesto' => 'G', 'tasaIVA' => '16.00', 'valorIVA' => '16.00', 'valorTotalItem' => '116.00',
            ]],
        ]];
    }

    private function dispatchSnapshot(string $number): array
    {
        $date = now()->format('Y-m-d');
        $issuer = [
            'number' => 'J-507707555', 'name' => 'Benahia System QA', 'address' => 'Caracas de prueba',
            'country_id' => 'VE', 'hka_identity_code' => 'J',
        ];

        return [
            'series' => 'QALOCAL', 'number' => (int) $number, 'date_of_issue' => $date, 'time_of_issue' => '12:00:00',
            'date_of_shipping' => $date, 'establishment' => ['code' => '0001'], 'customer' => [
                'number' => 'J-299990019', 'name' => 'QA Cliente HKA Local', 'address' => 'Entrega sintética',
                'country_id' => 'VE', 'hka_identity_code' => 'J',
            ],
            'issuer' => $issuer, 'transfer_reason_type_id' => '24', 'transfer_reason_description' => 'Entrega sintética QA',
            'reason_description' => 'Entrega sintética QA', 'total_weight' => '1.00', 'unit_type_id' => 'KG',
            'transport_mode_type_id' => '02', 'origin' => ['address' => 'Origen sintético QA'],
            'delivery' => ['address' => 'Destino sintético QA'], 'dispatcher' => null, 'hka_data' => [],
            'items' => [[
                'name_product_pdf' => 'Producto QA HKA', 'quantity' => '1.0000',
                'item' => ['description' => 'Producto QA HKA', 'hka_unit_code' => 'C62', 'unit_price' => '0.00'],
            ]],
        ];
    }

    private function retention(string $type, string $number, string $operationKey): array
    {
        $date = now()->format('d/m/Y');
        $isIva = $type === '05';
        $withheld = $isIva ? '8.00' : '5.00';
        $detail = [
            'numeroLinea' => '1',
            'fechaDocumento' => '30/12/2026',
            'serieDocumento' => 'QA01',
            'tipoDocumento' => '01',
            'numeroDocumento' => '90002',
            'numeroControl' => 'QAC90002',
            'tipoTransaccion' => '01',
            'montoTotal' => '116.00',
            'montoExento' => '0.00',
            'baseImponible' => '100.00',
            'porcentaje' => '16.00',
            'porcentajeRetencion' => $isIva ? '50.00' : '5.00',
            'sustraendo' => '0.00',
            'montoIVA' => '16.00',
            'retenido' => $withheld,
            'percibido' => '0.00',
            'codigoConcepto' => '001',
            'moneda' => 'VES',
        ];

        return [
            'documentoElectronico' => [
                'encabezado' => [
                    'identificacionDocumento' => [
                        'tipoDocumento' => $type,
                        'numeroDocumento' => $number,
                        'tipoTransaccion' => '01',
                        'fechaEmision' => $date,
                        'serie' => 'QALOCAL',
                        'sucursal' => '0001',
                        'moneda' => 'VES',
                        'transaccionId' => HkaPayloadBuilder::transactionId($operationKey),
                    ],
                    'vendedor' => ['nombre' => 'QA Emisor local'],
                    'sujetoRetenido' => [
                        'tipoIdentificacion' => 'J',
                        'numeroIdentificacion' => 'J-299990019',
                        'razonSocial' => 'QA Proveedor Retenido Local',
                        'direccion' => 'Dirección sintética de prueba',
                        'pais' => 'VE',
                        'tipoPerceptor' => '01',
                    ],
                    'totalesRetencion' => [
                        'totalBaseImponible' => '100.00',
                        'numeroCompRetencion' => $number,
                        'fechaEmisionCR' => $date,
                        'totalIVA' => '16.00',
                        'totalRetenido' => $withheld,
                        'totalISRL' => $isIva ? '0.00' : $withheld,
                    ],
                ],
                'detallesRetencion' => [$detail],
            ],
        ];
    }

    private function arc(string $number, string $operationKey): array
    {
        return [
            'documentoElectronico' => [
                'encabezado' => [
                    'identificacionDocumento' => [
                        'tipoDocumento' => '07',
                        'numeroDocumento' => $number,
                        'serie' => 'QALOCAL',
                        'tipoAgente' => '01',
                        'fechaCierreEjercicio' => '31/12/2026',
                        'horaCierreEjercicio' => '11:59:59 pm',
                        'periodoRetencion' => ['desde' => '01/01/2026', 'hasta' => '31/12/2026'],
                        'observaciones' => 'Simulación HKA local con datos sintéticos.',
                        'sucursal' => '0001',
                        'moneda' => 'VES',
                        'transaccionId' => HkaPayloadBuilder::transactionId($operationKey),
                    ],
                    'beneficiario' => [
                        'tipoIdentificacion' => 'V',
                        'numeroIdentificacion' => 'V-28999003',
                        'razonSocial' => 'QA Beneficiario ARC Local',
                        'nacionalidad' => 'VE',
                        'constituidaPais' => true,
                        'domiciliadaPais' => true,
                        'direccion' => 'Dirección sintética de prueba',
                        'fechaPago' => '31/12/2026',
                    ],
                    'totalesRetencion' => [
                        'totalCantidadPagada' => '100.00',
                        'totalCantidadObjetoRet' => '100.00',
                        'totalImpuestoRetenido' => '5.00',
                        'totalObjetoRetAcumulado' => '100.00',
                        'totalImpuestoRetAcumulado' => '5.00',
                    ],
                ],
                'detallesRetencion' => [[
                    'mes' => '12',
                    'codigoRetencion' => '001',
                    'montoPagado' => '100.00',
                    'montoObjetoRet' => '100.00',
                    'porcentajeOTarifa' => '5.00',
                    'impuestoRetenido' => '5.00',
                    'objetoRetAcumulado' => '100.00',
                    'impuestoRetAcumulado' => '5.00',
                    'impuestoEnterado' => ['banco' => 'QA Banco local', 'fecha' => '31/12/2026'],
                ]],
            ],
        ];
    }
}
