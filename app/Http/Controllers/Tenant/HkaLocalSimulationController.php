<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\HkaLocalSimulation;
use App\Services\Fiscal\HkaLocalSimulationPayloadBuilder;
use App\Services\Fiscal\HkaLocalSimulator;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class HkaLocalSimulationController extends Controller
{
    public function index(Request $request)
    {
        $this->authorizeLocalHarness($request);
        $establishmentId = (int) auth()->user()->establishment_id;
        $records = HkaLocalSimulation::query()
            ->where('establishment_id', $establishmentId)
            ->latest('id')->limit(30)->get();

        return view('tenant.retentions.local_simulation', [
            'records' => $records,
            'operationKey' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorizeLocalHarness($request);
        $data = $request->validate([
            'operation_key' => ['required', 'uuid'],
            'document_type_id' => ['required', 'in:01,02,03,04,05,06,07'],
            'scenario' => ['required', 'in:confirmed,rejected,uncertain'],
        ]);

        $establishmentId = (int) auth()->user()->establishment_id;
        $existing = HkaLocalSimulation::query()
            ->where('operation_key', $data['operation_key'])
            ->where('establishment_id', $establishmentId)
            ->first();
        if ($existing) {
            if ($existing->document_type_id !== $data['document_type_id'] || $existing->scenario !== $data['scenario']) {
                throw ValidationException::withMessages(['operation_key' => 'La clave ya se usó con otros datos de prueba.']);
            }
            return redirect()->route('tenant.retentions.local-simulation')->with('simulation_id', $existing->id);
        }

        // HKA documents require a numeric number; the view labels the record as a local simulation.
        $number = now()->format('ymd').str_pad((string) hexdec(substr(hash('sha256', $data['operation_key']), 0, 8)), 10, '0', STR_PAD_LEFT);
        $built = app(HkaLocalSimulationPayloadBuilder::class)->build(
            $data['document_type_id'], $number, $data['operation_key']
        );
        $response = app(HkaLocalSimulator::class)->respond($data['scenario'], $number);
        $response['endpoint'] = $built['path'];
        $response['simulator'] = 'local-only';

        $record = HkaLocalSimulation::create([
            'operation_key' => $data['operation_key'],
            'establishment_id' => $establishmentId,
            'user_id' => (int) auth()->id(),
            'document_type_id' => $data['document_type_id'],
            'number' => $number,
            'scenario' => $data['scenario'],
            'status' => $response['status'],
            'payload' => $built['payload'],
            'response' => $response,
        ]);

        return redirect()->route('tenant.retentions.local-simulation')->with('simulation_id', $record->id);
    }

    private function authorizeLocalHarness(Request $request): void
    {
        abort_unless($request->getHost() === 'benahia.localhost', 404);
        abort_unless(auth()->user() && auth()->user()->type === 'admin', 403);
        abort_unless((int) auth()->user()->establishment_id > 0, 403);
    }
}
