<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Services\{PurchaseClaimDecisionService, PurchaseClaimReviewService};

final class PurchaseClaimReviewController extends \App\Http\Controllers\Controller
{
    public function preview(Request $r, string $company, int $native, PurchaseClaimReviewService $service): array { return ['data' => $service->preview($native, $r->user()->id)]; }
    public function show(Request $r, string $company, string $id, PurchaseClaimReviewService $service): array { return ['data' => $service->show($id, $r->user()->id)]; }
    public function store(Request $r, string $company, int $native, PurchaseClaimReviewService $service): array
    {
        $input = $r->validate(['observation_hash' => 'required|string|size:64', 'reason' => 'required|string|min:10|max:2000', 'consent' => 'required|boolean']);
        return ['data' => $service->create($r, $native, $this->version($r), $input, $r->header('Idempotency-Key'))];
    }

    public function decisions(Request $r, string $company, int $native, PurchaseClaimDecisionService $service): array
    {
        return ['data' => $service->view($native, $r->user()->id)];
    }

    public function decide(Request $r, string $company, int $native, string $action, PurchaseClaimDecisionService $service): array
    {
        $input = $r->validate([
            'case_id' => 'required|uuid',
            'case_version' => 'required|integer|min:1|max:4294967295',
            'support_id' => 'required|uuid',
            'observation_hash' => 'required|string|size:64',
            'replaces_id' => 'nullable|uuid',
            'reason' => 'required|string|min:10|max:2000',
            'consent' => 'required|boolean',
        ]);
        return ['data' => $service->decide($r, $native, $this->version($r), $action, $input, $r->header('Idempotency-Key'))];
    }

    private function version(Request $r): int
    {
        $version = trim((string) $r->header('If-Match'), '"');
        if (!preg_match('/^[1-9][0-9]{0,9}$/D', $version)) { throw new ApiProblem('VERSION_REQUIRED', 'Consulta la versión de la revisión antes de continuar.', 428); }
        return (int) $version;
    }
}
