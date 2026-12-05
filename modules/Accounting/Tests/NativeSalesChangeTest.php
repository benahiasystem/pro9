<?php

namespace Modules\Accounting\Tests;

use Modules\Accounting\Domain\NativeSalesChange;
use PHPUnit\Framework\TestCase;

final class NativeSalesChangeTest extends TestCase
{
    private const EXTERNAL_ID = '11111111-1111-4111-8111-111111111111';

    public function test_projects_each_issuer_independently_after_a_transfer(): void
    {
        $before = (object) ['external_id' => self::EXTERNAL_ID, 'issuer_number' => 'j.12345678.9', 'series' => 'OWN', 'total' => '9007199254740993.123456789012',
            'customer_number' => 'OMIT_CUSTOMER', 'calculation_snapshot_values' => (object) ['total' => (object) ['n' => '811', 'd' => '7']]];
        $after = (object) ['external_id' => self::EXTERNAL_ID, 'issuer_number' => 'J-99999999-9', 'series' => 'FOREIGN_SERIES', 'total' => '123456.78'];
        $generation = NativeSalesChange::generation(self::EXTERNAL_ID);

        $left = NativeSalesChange::forBook($before, $after, 'J-12345678-9', $generation);
        $this->assertSame('OWN', $left['before']['series']);
        $this->assertSame(['recorded' => '9007199254740993.123456789012', 'exact' => ['n' => '811', 'd' => '7']], $left['before']['amounts']['total']);
        $this->assertArrayNotHasKey('customer_number', $left['before']);
        $this->assertSame(['state' => 'redacted'], $left['after']);

        $right = NativeSalesChange::forBook($before, $after, 'J-99999999-9', $generation);
        $this->assertSame(['state' => 'redacted'], $right['before']);
        $this->assertSame('FOREIGN_SERIES', $right['after']['series']);
        $this->assertSame(['recorded' => '123456.78', 'exact' => null], $right['after']['amounts']['total']);
    }

    public function test_excludes_unknown_emitters_and_distinguishes_a_missing_image(): void
    {
        $generation = NativeSalesChange::generation(self::EXTERNAL_ID);
        $valid = (object) ['external_id' => self::EXTERNAL_ID, 'issuer_number' => 'J-12345678-9',
            'calculation_snapshot_values' => (object) ['total' => (object) ['n' => '3', 'd' => '0']]];
        foreach ([null, 'J/12345678/9', ['number' => 'J-12345678-9'], 123456789] as $issuer) {
            $unknown = (object) ['external_id' => self::EXTERNAL_ID, 'issuer_number' => $issuer, 'total' => '100.00'];
            $this->assertNull(NativeSalesChange::forBook(null, $unknown, 'J-12345678-9', $generation));
            $this->assertSame(['state' => 'redacted'], NativeSalesChange::forBook($valid, $unknown, 'J-12345678-9', $generation)['after']);
        }
        $this->assertNull(NativeSalesChange::forBook(null, $valid, 'INVALID', $generation));
        $this->assertNull(NativeSalesChange::forBook(null, $valid, 'J-12345678-9', str_repeat('0', 64)));
        $this->assertSame(['state' => 'absent'], NativeSalesChange::forBook(null, $valid, 'J-12345678-9', $generation)['before']);
        $this->assertSame(['recorded' => null, 'exact' => null], NativeSalesChange::forBook($valid, null, 'J-12345678-9', $generation)['before']['amounts']['total']);
        $this->assertSame(['state' => 'absent'], NativeSalesChange::forBook($valid, null, 'J-12345678-9', $generation)['after']);
    }
}
