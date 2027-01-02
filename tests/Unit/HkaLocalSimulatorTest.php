<?php

namespace Tests\Unit;

use App\Services\Fiscal\HkaLocalSimulator;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class HkaLocalSimulatorTest extends TestCase
{
    public function test_it_returns_only_synthetic_provider_outcomes(): void
    {
        $simulator = new HkaLocalSimulator();

        $confirmed = $simulator->respond('confirmed', '261230123');
        $this->assertSame('confirmed', $confirmed['status']);
        $this->assertSame('SIM-261230123', $confirmed['control_number']);
        $this->assertSame('rejected', $simulator->respond('rejected', '261230124')['status']);
        $uncertain = $simulator->respond('uncertain', '261230125');
        $this->assertSame('uncertain', $uncertain['status']);
        $this->assertNull($uncertain['control_number']);
        $this->assertStringContainsString('No hubo solicitud externa', $uncertain['message']);
    }

    public function test_it_rejects_unknown_scenarios(): void
    {
        $this->expectException(ValidationException::class);
        (new HkaLocalSimulator())->respond('sent-to-provider', '261230123');
    }
}
