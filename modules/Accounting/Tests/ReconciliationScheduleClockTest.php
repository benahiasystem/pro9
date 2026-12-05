<?php

namespace Modules\Accounting\Tests;

use DateTimeImmutable;
use Modules\Accounting\Support\ReconciliationScheduleClock as Clock;
use PHPUnit\Framework\TestCase;

final class ReconciliationScheduleClockTest extends TestCase
{
    public function test_lease_storage_is_absolute_utc_even_when_sab_or_a_worker_uses_another_timezone(): void
    {
        $before = date_default_timezone_get();
        try {
            date_default_timezone_set('Asia/Tokyo');
            $this->assertSame('2026-11-17 07:00:00', Clock::raw(new DateTimeImmutable('2026-11-17T03:00:00-04:00')));
            $this->assertSame('2026-11-17T07:00:00+00:00', Clock::iso('2026-11-17 07:00:00'));
            $this->assertSame('UTC', Clock::parse('2026-11-17 07:00:00')->getTimezone()->getName());
        } finally { date_default_timezone_set($before); }
    }

    public function test_partial_or_normalized_invalid_clock_values_cannot_extend_a_lease(): void
    {
        foreach (['2026-02-31 07:00:00', '2026-11-17 24:00:00', '2026-11-17', '2026-11-17 07:00:00+04:00'] as $raw) {
            try { Clock::parse($raw); $this->fail('La hora inválida no se transforma en otro vencimiento.'); }
            catch (\InvalidArgumentException $error) { $this->assertStringContainsString('UTC completo', $error->getMessage()); }
        }
    }
}
