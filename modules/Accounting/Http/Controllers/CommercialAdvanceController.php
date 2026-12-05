<?php

namespace Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Modules\Accounting\Services\{CommercialAdvanceAccounting, EntryService, OperationService};

final class CommercialAdvanceController extends Controller
{
    private function identity(string $origin, string $payment): string
    {
        return match ($origin) {
            'quotation' => 'quotation_payments:',
            'technical-service' => 'technical_service_payments:',
        } . $payment;
    }

    public function show(string $company, string $origin, string $payment, CommercialAdvanceAccounting $service): array
    {
        return ['data' => $service->preview($this->identity($origin, $payment))];
    }

    public function propose(Request $request, string $company, string $origin, string $payment, CommercialAdvanceAccounting $service): array
    {
        $input = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'source_hash' => 'required|string|regex:/^[a-f0-9]{64}$/D',
            'cash_account_id' => 'required|uuid',
            'receivable_account_id' => 'required|uuid',
            'third_party_id' => 'required|uuid',
        ])->validate();
        $identity = $this->identity($origin, $payment);
        $actor = $request->user()->id;
        return ['data' => app(OperationService::class)->execute($actor, 'commercial.advance.propose',
            $request->header('Idempotency-Key'), ['source_identity' => $identity, ...$input],
            fn() => app(EntryService::class)->resource($service->prepare($identity, $input['cash_account_id'],
                $input['receivable_account_id'], $input['third_party_id'], $actor, $input['source_hash'])))];
    }

    public function proposeNoteApplication(Request $request, string $company, string $note, int $payment): array
    {
        $input = $request->validate(['accounting_date' => 'required|date_format:Y-m-d',
            'original_amount' => 'nullable|string|regex:/^\d{1,18}(?:\.\d{1,12})?$/D',
            'gain_account_id' => 'nullable|uuid', 'loss_account_id' => 'nullable|uuid']);
        $actor = $request->user()->id;
        return ['data' => app(OperationService::class)->execute($actor, 'sale-note.advance.propose',
            $request->header('Idempotency-Key'), ['note' => $note, 'payment' => $payment, ...$input],
            fn() => app(EntryService::class)->resource(
                app(\Modules\Accounting\Services\SaleNoteAdvanceApplication::class)
                    ->prepare($note, $payment, $input['accounting_date'], $actor, $input['original_amount'] ?? null,
                        $input['gain_account_id'] ?? null, $input['loss_account_id'] ?? null)
            ))];
    }

    public function proposeDirectNoteReceipt(Request $request, string $company, string $note, int $payment): array
    {
        $input = $request->validate(['accounting_date' => 'required|date_format:Y-m-d', 'cash_account_id' => 'required|uuid',
            'gain_account_id' => 'nullable|uuid', 'loss_account_id' => 'nullable|uuid']);
        $actor = $request->user()->id;
        return ['data' => app(OperationService::class)->execute($actor, 'sale-note.receipt.propose',
            $request->header('Idempotency-Key'), ['note' => $note, 'payment' => $payment, ...$input],
            fn() => app(EntryService::class)->resource(
                app(\Modules\Accounting\Services\SaleNoteDirectReceipt::class)
                    ->prepare($note, $payment, $input['accounting_date'], $input['cash_account_id'], $actor,
                        $input['gain_account_id'] ?? null, $input['loss_account_id'] ?? null)
            ))];
    }

    public function proposeNoteReceiptTransfer(Request $request, string $company, string $receipt): array
    {
        $input = $request->validate(['invoice_id' => 'required|uuid', 'accounting_date' => 'required|date_format:Y-m-d',
            'receivable_account_id' => 'required|uuid']);
        $actor = $request->user()->id;
        return ['data' => app(OperationService::class)->execute($actor, 'sale-note.transfer.propose',
            $request->header('Idempotency-Key'), ['receipt' => $receipt, ...$input],
            fn() => app(EntryService::class)->resource(
                app(\Modules\Accounting\Services\SaleNoteReceiptTransfer::class)->prepare(
                    $receipt, $input['invoice_id'], $input['accounting_date'], $input['receivable_account_id'], $actor)
            ))];
    }
}
