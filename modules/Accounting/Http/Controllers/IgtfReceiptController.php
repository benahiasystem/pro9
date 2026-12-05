<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Models\SourceDocument;
use Modules\Accounting\Services\{EntryService, IgtfReceiptAccounting, NativeIgtfReceipt, OperationService};

final class IgtfReceiptController extends \App\Http\Controllers\Controller
{
    public function candidates(string $company, string $document, NativeIgtfReceipt $source): array
    {
        return ['data' => $source->candidates(SourceDocument::findOrFail($document))];
    }

    public function show(string $company, int $payment, IgtfReceiptAccounting $service): array
    {
        return ['data' => $service->preview($payment)];
    }

    public function propose(Request $request, string $company, int $payment, IgtfReceiptAccounting $service): array
    {
        $input = $request->validate([
            'entry_id' => 'nullable|uuid',
            'source_hash' => 'required|string|regex:/^[a-f0-9]{64}$/D',
            'accounting_date' => 'required|date_format:Y-m-d',
            'date_reason' => 'nullable|string|max:1000',
            'cash_account_id' => 'required|uuid',
            'tax_account_id' => 'nullable|uuid',
            'rounding_account_id' => 'nullable|uuid',
            'gain_account_id' => 'nullable|uuid',
            'loss_account_id' => 'nullable|uuid',
            'change_accounts' => 'nullable|array|max:20',
            'change_accounts.*' => 'required|uuid',
            'destination_reference' => 'required|string|min:10|max:500',
        ]);
        $version = trim((string) $request->header('If-Match'), '"');
        if ($version !== '' && !preg_match('/^[1-9][0-9]{0,9}$/D', $version)) {
            throw new ApiProblem('VERSION_REQUIRED', 'Revisa la versión actual antes de regenerar el asiento de IGTF.', 428);
        }
        $version = $version === '' ? null : (int) $version;
        $actor = $request->user()->id;
        return ['data' => app(OperationService::class)->execute($actor, 'igtf.receipt.propose',
            $request->header('Idempotency-Key'), ['payment_id' => $payment, 'version' => $version, ...$input],
            fn() => app(EntryService::class)->resource($service->prepare($payment, $input, $actor, $version)))];
    }
}
