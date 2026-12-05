<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Models\SourceDocument;
use Modules\Accounting\Services\{EntryService, IgtfReceiptAccounting, NativeReceiptRefund, OperationService, ReceiptRefundAccounting};


final class ReceiptRefundController extends \App\Http\Controllers\Controller
{
    public function candidates(string $company, string $document, NativeReceiptRefund $source): array
    {
        return $source->candidates(SourceDocument::findOrFail($document)) ?: ['data' => [], 'current_page' => 1, 'last_page' => 1];
    }

    public function show(string $company, int $refund, ReceiptRefundAccounting $service): array
    {
        return ['data' => $service->preview($refund)];
    }

    public function previewIgtfDraft(Request $request, string $company, int $refund): array
    {
        $input = $request->validate(['cash_account_id' => 'required|uuid', 'difference_account_id' => 'nullable|uuid',
            'unremitted_evidence' => 'required|string|min:10|max:500', 'destination_reference' => 'required|string|min:10|max:500']);
        return ['data' => app(IgtfReceiptAccounting::class)->refundEntryPlan($refund, $input)];
    }

    public function prepareIgtfDraft(Request $request, string $company, int $refund, IgtfReceiptAccounting $service): array
    {
        $input = $request->validate([
            'cash_account_id' => 'required|uuid', 'difference_account_id' => 'nullable|uuid',
            'unremitted_evidence' => 'required|string|min:10|max:500', 'destination_reference' => 'required|string|min:10|max:500',
            'accounting_date' => 'required|date_format:Y-m-d', 'source_hash' => 'required|string|regex:/^[a-f0-9]{64}$/D',
        ]);
        $actor = $request->user()->id;
        return ['data' => app(OperationService::class)->execute($actor, 'igtf.refund.prepare',
            $request->header('Idempotency-Key'), ['refund_id' => $refund, ...$input],
            fn() => app(EntryService::class)->resource($service->prepareRefundEntry($refund, $input, $actor)))];
    }

    public function propose(Request $request, string $company, int $refund, ReceiptRefundAccounting $service): array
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
            'destination_reference' => 'required|string|min:10|max:500',
        ]);
        $header = trim((string) $request->header('If-Match'), '"');
        if ($header !== '' && !preg_match('/^[1-9][0-9]{0,9}$/D', $header)) {
            throw new ApiProblem('VERSION_REQUIRED', 'Revisa la versión actual antes de regenerar la devolución.', 428);
        }
        $version = $header === '' ? null : (int) $header;
        $actor = $request->user()->id;
        return ['data' => app(OperationService::class)->execute($actor, 'receipt.refund.propose',
            $request->header('Idempotency-Key'), ['refund_id' => $refund, 'version' => $version, ...$input],
            fn() => app(EntryService::class)->resource($service->prepare($refund, $input, $actor, $version)))];
    }
}
