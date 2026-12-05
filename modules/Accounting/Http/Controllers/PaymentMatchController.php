<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Services\{PaymentMatchService, SecurityService};

final class PaymentMatchController extends \App\Http\Controllers\Controller
{
    public function show(Request $r, string $company, string $kind, int $id, string $purpose, PaymentMatchService $service): array
    {
        $input = $r->validate(['page' => 'nullable|integer|min:1|max:100000']);
        return ['data' => $service->view($kind, $id, $purpose, (int) ($input['page'] ?? 1))];
    }

    public function decide(Request $r, string $company, string $kind, int $id, string $purpose, string $action, PaymentMatchService $service): array
    {
        app(SecurityService::class)->requireVerified($r);
        $rules = ['source_hash' => 'required|string|size:64|regex:/^[a-f0-9]+$/', 'ledger_hash' => 'required|string|size:64|regex:/^[a-f0-9]+$/', 'ledger_id' => 'required|uuid', 'ledger_version' => 'required|integer|min:1', 'amount' => 'required|array:n,d', 'amount.n' => 'required|string|regex:/^[1-9][0-9]{0,127}$/', 'amount.d' => 'required|string|regex:/^[1-9][0-9]{0,127}$/', 'reason' => 'required|string|min:10|max:2000', 'date_difference_reason' => 'nullable|string|min:10|max:2000', 'link_id' => $action === 'unlink' ? 'required|uuid' : 'prohibited', 'destination_attestation' => $purpose === 'cash' ? 'required|array:confirmed,source_type,source_id,ledger_account_id,reference' : 'prohibited'];
        if ($purpose === 'cash') { $rules += ['destination_attestation.confirmed' => 'required|accepted', 'destination_attestation.source_type' => 'required|string|max:100', 'destination_attestation.source_id' => 'required|string|regex:/^[1-9][0-9]{0,19}$/', 'destination_attestation.ledger_account_id' => 'required|uuid', 'destination_attestation.reference' => 'required|string|min:10|max:500']; }
        $input = $r->validate($rules);
        $version = trim((string) $r->header('If-Match'), '"');
        if (!preg_match('/^[1-9][0-9]{0,8}$/D', $version)) { throw new ApiProblem('VERSION_REQUIRED', 'Consulta la versión de las reservas antes de asociar o desvincular.', 428); }
        return ['data' => $service->decide($kind, $id, $purpose, (int) $version, $action, $input, $r->user()->id, $r->header('Idempotency-Key'))];
    }
}
