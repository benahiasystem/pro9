<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Http\{Request, Response};
use Modules\Accounting\Services\{ReconciliationService, RetentionCutCsv, VatAnnexCsv};
use Modules\Accounting\Support\TenantDB as DB;

final class ReconciliationController extends \App\Http\Controllers\Controller
{
    public function index(Request $r, ReconciliationService $service): array
    {
        return $service->listing($r->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d', 'page' => 'nullable|integer|min:1|max:100000']));
    }

    public function capture(Request $r, ReconciliationService $service): array
    {
        $input = $r->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d', 'source_company_id' => 'required|integer|min:1',
            'fiscal_boundary_hash' => 'nullable|string|regex:/^[a-f0-9]{64}$/D']);
        return ['data' => $service->capture($input, $r->user()->id, $r->header('Idempotency-Key'))];
    }

    public function show(Request $r, string $company, string $id, ReconciliationService $service): array
    {
        $input = $r->validate(['page' => 'nullable|integer|min:1|max:50']);
        return ['data' => $service->show($id, (int) ($input['page'] ?? 1))];
    }
    public function retentionAnnex(string $company, string $id, ReconciliationService $service, RetentionCutCsv $csv): Response
    {
        $content = DB::readSnapshot(fn() => $csv->write($service->evidence($id)));
        return $this->annexResponse($content, 'anexo-retenciones-' . $id);
    }

    public function vatAnnex(string $company, string $id, ReconciliationService $service, VatAnnexCsv $csv): Response
    {
        $content = DB::readSnapshot(fn() => $csv->write($service->evidence($id)));
        return $this->annexResponse($content, 'anexo-iva-' . $id);
    }

    public function vatComparison(string $company, string $id, ReconciliationService $service, VatAnnexCsv $csv): Response
    {
        $content = DB::readSnapshot(fn() => $csv->writeComparison($service->evidence($id)));
        return $this->annexResponse($content, 'cotejo-iva-' . $id);
    }

    private function annexResponse(string $content, string $filename): Response
    {
        return new Response($content, 200, ['Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
            'X-Accounting-Artifact-SHA256' => hash('sha256', $content),
            'Content-Disposition' => 'attachment; filename="' . $filename . '.csv"']);
    }
}
