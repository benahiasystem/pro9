<?php

namespace App\Http\Controllers\Tenant\Api\V1;

use App\Http\Controllers\Tenant\QuotationController;
use App\Models\Tenant\Document;
use App\Services\Fiscal\DocumentEmissionView;
use App\Services\Fiscal\FiscalNote;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CommercialController extends Endpoint
{
    public function notes(Request $request, int $id): array
    {
        $this->input($request, []);
        return ['success'=>true,'data'=>FiscalNote::context(Document::findOrFail($id))];
    }

    public function emission(Request $request, int $id): array
    {
        $this->input($request, []);
        $status = DocumentEmissionView::forDocument(Document::findOrFail($id));
        return ['success'=>true,'data'=>array_intersect_key((array)$status, array_flip([
            'status','mode','environment','control_number','document_type_id','can_send','can_query','can_edit',
        ]))];
    }

    public function quotationState(Request $request, int $id)
    {
        $data = $this->input($request, ['state_type_id'=>'required|string|in:01,03,05,07,09,11,13']);
        if ($data['state_type_id'] === '11') {
            return app(QuotationController::class)->anular($id);
        }
        abort_unless(DB::connection('tenant')->table('state_types')->where('id',$data['state_type_id'])->exists(),422);
        return app(QuotationController::class)->updateStateType($data['state_type_id'],$id);
    }

    public const COLUMNS = [
            'document_payments'=>'id document_id date_of_payment payment_method_type_id currency_type_id original_amount payment exchange_rate reversed_at',
            'sale_note_payments'=>'id sale_note_id date_of_payment payment_method_type_id currency_type_id original_amount payment exchange_rate',
            'purchase_payments'=>'id purchase_id date_of_payment payment_method_type_id payment',
            'expense_payments'=>'id expense_id date_of_payment expense_method_type_id payment',
            'income_payments'=>'id income_id date_of_payment payment_method_type_id currency_type_id payment exchange_rate',
        ];

    public function receipts(Request $request, int $id): array
    {
        $table = $request->route()->getAction('payments');
        $query = DB::connection('tenant')->table($table)->where($request->route()->getAction('foreign'),$id);
        return $this->page($request, $query, explode(' ', self::COLUMNS[$table]));
    }
}
