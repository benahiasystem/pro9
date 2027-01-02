<?php

namespace Tests\Unit;

use App\Services\Fiscal\HkaLocalSimulationPayloadBuilder;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class HkaLocalSimulationPayloadBuilderTest extends TestCase
{
    /** @dataProvider documentTypes */
    public function test_synthetic_payload_matches_the_local_contract(string $type, string $endpoint): void
    {
        try {
            $result = app(HkaLocalSimulationPayloadBuilder::class)->build(
                $type,
                '30122026',
                'c6f1a4cb-2e58-4f0e-a9f4-4b0b38d2f96c'
            );
        } catch (ValidationException $exception) {
            self::fail(json_encode($exception->errors(), JSON_UNESCAPED_UNICODE));
        }

        self::assertSame($endpoint, $result['path']);
        $document = $result['payload']['documentoElectronico'];
        $identification = $document['encabezado']['identificacionDocumento'];
        self::assertSame($type, $identification['tipoDocumento']);
        self::assertSame('30122026', $identification['numeroDocumento']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $identification['transaccionId']);
        $expectedTransactions = ['01' => '01', '02' => '03', '03' => '02'];
        if (isset($expectedTransactions[$type])) {
            self::assertSame($expectedTransactions[$type], $result['payload']['documentoElectronico']['encabezado']['identificacionDocumento']['tipoTransaccion']);
        }
        if (in_array($type, ['02', '03'], true)) {
            self::assertSame('99', $document['encabezado']['totales']['formasPago'][0]['forma']);
            self::assertStringContainsString('Crédito comercial', $document['encabezado']['totales']['formasPago'][0]['descripcion']);
            self::assertSame('00000001', $identification['numeroFacturaAfectada']);
        }
        $details = in_array($type, ['05', '06', '07'], true) ? 'detallesRetencion' : 'detallesItems';
        self::assertNotEmpty($document[$details]);
        if ($type === '06') {
            self::assertSame('16.00', $document['detallesRetencion'][0]['porcentaje']);
            self::assertSame('5.00', $document['detallesRetencion'][0]['porcentajeRetencion']);
            self::assertSame('16.00', $document['encabezado']['totalesRetencion']['totalIVA']);
        }
    }

    public static function documentTypes(): array
    {
        return [
            'invoice' => ['01', '/api/Emision'],
            'credit note' => ['02', '/api/Emision'],
            'debit note' => ['03', '/api/Emision'],
            'dispatch guide' => ['04', '/api/Emision'],
            'IVA withholding' => ['05', '/api/Emision'],
            'ISLR withholding' => ['06', '/api/Emision'],
            'annual retention certificate' => ['07', '/api/EmisionARC'],
        ];
    }
}
