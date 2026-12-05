<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Services\{ReconciliationTaskService, SecurityService};

final class ReconciliationTaskController extends \App\Http\Controllers\Controller
{
    public function show(Request $r, string $company, string $id, ReconciliationTaskService $service): array { return ['data' => $service->show($id)]; }

    private function mutate(Request $r, string $id, string $action, ReconciliationTaskService $service): array
    {
        app(SecurityService::class)->requireVerified($r);
        $rules = ['manifest_hash' => 'required|string|size:64|regex:/^[a-f0-9]+$/', 'evidence_hash' => 'required|string|size:64|regex:/^[a-f0-9]+$/', 'reason' => 'required|string|min:10|max:2000'];
        $rules += $action === 'review' ? ['classification' => 'required|in:investigating,pending_action,explained_exception'] : ['review_id' => 'required|uuid', 'confirmation_run_id' => 'required|uuid', 'confirmation_manifest_hash' => 'required|string|size:64|regex:/^[a-f0-9]+$/'];
        $input = $r->validate($rules); $version = trim((string) $r->header('If-Match'), '"');
        if (!preg_match('/^[1-9][0-9]{0,8}$/D', $version)) { throw new ApiProblem('VERSION_REQUIRED', 'Consulta la versión de la tarea antes de documentar una decisión.', 428); }
        return ['data' => $service->decide($id, (int) $version, $action, $input, $r->user()->id, $r->header('Idempotency-Key'))];
    }

    public function review(Request $r, string $company, string $id, ReconciliationTaskService $service): array { return $this->mutate($r, $id, 'review', $service); }
    public function confirm(Request $r, string $company, string $id, ReconciliationTaskService $service): array { return $this->mutate($r, $id, 'confirm', $service); }
}
