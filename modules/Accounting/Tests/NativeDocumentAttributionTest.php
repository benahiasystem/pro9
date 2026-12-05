<?php

namespace Modules\Accounting\Tests;

use Modules\Accounting\Domain\NativeDocumentAttribution as Attribution;
use Modules\Accounting\Support\NativeSourceObservation as Observation;
use PHPUnit\Framework\TestCase;

final class NativeDocumentAttributionTest extends TestCase
{
    public function test_only_the_historical_issuer_can_match_a_sales_book(): void
    {
        $row = (object) ['issuer' => '{"number":"j-12345678-9","password":"NEVER_COPY","name":"Un nombre distinto"}', 'customer' => '{"number":"J-99999999-9"}'];
        $evidence = Attribution::observe('sales', $row, 'J.12345678.9');
        $this->assertTrue(Attribution::matched($evidence)); $this->assertSame('J123456789', $evidence['native']['canonical_tax_id']);
        $this->assertStringNotContainsString('NEVER_COPY', json_encode($evidence));
        $foreign = Attribution::observe('sales', $row, 'J-99999999-9');
        $this->assertFalse(Attribution::matched($foreign)); $this->assertSame('native_mismatch', $foreign['assessment']['state']);
    }

    public function test_missing_and_invalid_identity_never_match_even_if_empty_or_similarly_malformed(): void
    {
        foreach ([null, '{}', '[]', '"J-12345678-9"', '{"number":123456789}', '{"number":"////"}', '{"number":"J/12345678/9"}', '{"number":true}', '{broken'] as $raw) {
            $evidence = Attribution::observe('sales', (object) ['issuer' => $raw], 'J-12345678-9');
            $this->assertSame('unverifiable', $evidence['assessment']['state']); $this->assertTrue(Attribution::verifiedShape($evidence)); $this->assertFalse(Attribution::matched($evidence));
        }
        $this->assertFalse(Attribution::matched(Attribution::observe('sales', (object) ['issuer' => '{"number":"J-12345678-9"}'], 'invalid')));
        $this->assertFalse(Attribution::matched(Attribution::observe('sales', (object) ['issuer' => json_encode(['number' => "\0J-12345678-9"])] , 'J-12345678-9')));
    }

    public function test_supplier_and_incidental_issuer_fields_do_not_fabricate_a_purchase_buyer(): void
    {
        $row = (object) ['supplier' => '{"number":"J-12345678-9"}', 'issuer' => '{"number":"J-12345678-9"}', 'company_id' => 1, 'establishment_id' => 1];
        $evidence = Attribution::observe('purchases', $row, 'J-12345678-9');
        $this->assertTrue(Attribution::verifiedShape($evidence)); $this->assertFalse(Attribution::matched($evidence));
        $this->assertSame('buyer', $evidence['native']['role']); $this->assertSame('not_recorded', $evidence['native']['state']); $this->assertNull($evidence['native']['tax_id']);
    }

    public function test_forged_assessment_or_future_format_is_not_native_proof(): void
    {
        $evidence = Attribution::observe('purchases', (object) [], 'J-12345678-9'); $evidence['assessment']['state'] = 'native_match';
        $this->assertFalse(Attribution::matched($evidence));
        $evidence = Attribution::observe('sales', (object) ['issuer' => '{"number":"J-12345678-9"}'], 'J-12345678-9'); $evidence['format'] = 'future';
        $this->assertFalse(Attribution::verifiedShape($evidence));
    }

    public function test_observation_identity_includes_attribution_without_changing_the_commercial_hash(): void
    {
        $commercial = ['source_kind' => 'sales', 'source_id' => 'documents:7', 'amounts' => ['total' => '9007199254740993.123456789012'], 'hash' => str_repeat('a', 64)];
        $first = Observation::seal($commercial, Attribution::observe('sales', (object) ['issuer' => '{"number":"J-12345678-9"}'], 'J-12345678-9'));
        $next = Observation::seal($commercial, Attribution::observe('sales', (object) ['issuer' => '{"number":"J-99999999-9"}'], 'J-12345678-9'));
        $this->assertSame($commercial['hash'], $first['hash']); $this->assertSame($first['hash'], $next['hash']);
        $this->assertTrue(Observation::verified($first)); $this->assertTrue(Observation::same($first, Observation::seal($commercial, $first['source_attribution'])));
        $this->assertFalse(Observation::same($first, $next)); $this->assertFalse(Observation::same($commercial, $first));
        $first['source_attribution']['native']['tax_id'] = 'J-99999999-9'; $this->assertFalse(Observation::verified($first));
    }
}
