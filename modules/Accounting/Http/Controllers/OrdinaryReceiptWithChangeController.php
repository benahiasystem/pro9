<?php

namespace Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Services\{EntryService, NativeOrdinaryReceiptWithChange, OperationService};

final class OrdinaryReceiptWithChangeController extends Controller
{
    public function show(string $company, int $payment, NativeOrdinaryReceiptWithChange $source): array
    {
        return ['data' => $source->preview($payment)];
    }

    public function propose(Request $request, string $company, int $payment, NativeOrdinaryReceiptWithChange $service): array
    {
        $input = $request->validate([
            'entry_id' => 'nullable|uuid',
            'source_hash' => 'required|string|regex:/^[a-f0-9]{64}$/D',
            'accounting_date' => 'required|date_format:Y-m-d',
            'date_reason' => 'nullable|string|max:1000',
            'cash_account_id' => 'required|uuid',
            'rounding_account_id' => 'nullable|uuid',
            'gain_account_id' => 'nullable|uuid',
            'loss_account_id' => 'nullable|uuid',
            'change_accounts' => 'required|array|min:1|max:20',
            'change_accounts.*' => 'required|uuid',
            'destination_reference' => 'required|string|min:10|max:500',
        ]);
        $header = trim((string) $request->header('If-Match'), '"');
        if ($header !== '' && !preg_match('/^[1-9][0-9]{0,9}$/D', $header)) {
            throw new ApiProblem('VERSION_REQUIRED', 'Revisa la versión actual antes de regenerar el asiento.', 428);
        }
        $version = $header === '' ? null : (int) $header;
        $actor = $request->user()->id;
        return ['data' => app(OperationService::class)->execute($actor, 'ordinary.receipt.change.propose',
            $request->header('Idempotency-Key'), ['payment_id' => $payment, 'version' => $version, ...$input],
            fn() => app(EntryService::class)->resource($service->prepare($payment, $input, $actor, $version)))];
    }
}
