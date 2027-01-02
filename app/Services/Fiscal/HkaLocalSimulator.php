<?php

namespace App\Services\Fiscal;

/** Simulates provider outcomes without creating an HTTP client or making network calls. */
final class HkaLocalSimulator
{
    public function respond(string $scenario, string $number): array
    {
        return match ($scenario) {
            'confirmed' => [
                'status' => 'confirmed',
                'code' => 'QA-LOCAL-OK',
                'control_number' => 'SIM-'.$number,
                'message' => 'Respuesta sintética: documento confirmado por el simulador local.',
            ],
            'rejected' => [
                'status' => 'rejected',
                'code' => 'QA-LOCAL-REJECTED',
                'control_number' => null,
                'message' => 'Respuesta sintética: documento rechazado por el simulador local.',
            ],
            'uncertain' => [
                'status' => 'uncertain',
                'code' => 'QA-LOCAL-UNCERTAIN',
                'control_number' => null,
                'message' => 'Respuesta sintética incierta. No hubo solicitud externa ni emisión fiscal.',
            ],
            default => FiscalAmounts::error('scenario', 'Escenario de simulación no admitido.'),
        };
    }
}
