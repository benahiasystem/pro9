<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Tenant\Api\V1\DirectoryController;
use App\Models\Tenant\Document;
use App\Models\Tenant\Quotation;
use App\Services\Fiscal\DocumentEditPolicy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Resolve every parent and its state before delegation to the existing SAB action. */
final class IntegrationOperation
{
    public const MONEY = 'date_of_payment payment_method_type_id expense_method_type_id payment_destination_id reference payment currency_type_id original_amount exchange_rate exchange_rate_source exchange_rate_date tendered_amount quoted_igtf_rate quoted_tax_amount financial_intermediation quoted_balance';

    public function handle(Request $request, Closure $next)
    {
        $resource = $request->route()->getAction('parent') ?? $request->segment(3);
        if ($resource === 'cash') $resource = 'cash-drawers';
        $operation = $request->route()->getAction('operation');
        $id = $request->route('id') ?? $request->route('document') ?? $request->route('cash');
        if ($operation === 'payment-alias') {
            abort_unless($request->input('document_id'),422);
            $id = $request->validate(['document_id'=>'required|integer|min:1'])['document_id'];
            $request->request->remove('document_id');
            $request->json()->remove('document_id');
            $operation = 'payment';
        }
        if ($operation === 'retention') {
            $id = $request->validate(['document_id'=>'required|integer|min:1'])['document_id'];
        }
        $db = DB::connection('tenant');
        $branch = $request->user()->establishment_id;
        abort_unless($branch,403);
        if ($id !== null) {
            [$source] = DirectoryController::source($resource, $request);
            $row = $source->where('id',$id)->first();
            abort_unless($row,404);
        }
        if ($request->is('api/v1/documents/*/fiscal/*','api/v1/documents/*/query-hka','api/v1/notes/*') && $id !== null) {
            abort_if(!$request->isMethodSafe() && !config('integration.fiscal'),403);
        }
        if ($request->isMethodSafe()) {
            return $next($request);
        }
        if ($request->is('api/v1/documents/*/fiscal/*','api/v1/notes/*','api/v1/documents/*/query-hka')) {
            abort_unless(config('integration.fiscal'),403);
        }
        if ($request->is('api/v1/notes/*')) {
            abort_unless(in_array($row->document_type_id,['07','08'],true),404);
            if ($request->route('refund')) {
                abort_unless($db->table('document_note_refunds')->where('document_id',$id)
                    ->where('id',$request->route('refund'))->exists(),404);
            }
            if ($request->route('adjustment')) {
                abort_unless($db->table('document_note_adjustments')->where('document_id',$id)
                    ->where('id',$request->route('adjustment'))->exists(),404);
            }
        }
        if ($operation === 'note') {
            abort_unless(config('integration.fiscal'),403);
            $kind = str_ends_with($request->route()->uri(), '/credit-note') ? '07' : '08';
            $request->validate(['note'=>'required|array','note_creation_key'=>'sometimes|uuid']);
            abort_unless($row->document_type_id === '01',409);
            abort_if($request->has('id') || $request->has('control_number') || $request->has('issuer')
                || $request->has('emission') || $request->has('state_type_id'),422);
            abort_if($request->has('document_type_id') && $request->input('document_type_id') !== $kind,422);
            abort_if($request->has('note.affected_document_id') && (string)$request->input('note.affected_document_id') !== (string)$id,422);
            $request->merge([
                'document_type_id'=>$kind, 'establishment_id'=>$branch,
                'note_creation_key'=>$request->input('note_creation_key',$request->header('Idempotency-Key')),
                'note'=>['affected_document_id'=>(int)$id] +
                    $request->only('note')['note'],
            ]);
            $request->attributes->set('sab.strict_input_exceptions',true);
        }
        if ($operation === 'new-document') {
            abort_if($request->hasAny(['id','control_number','issuer','state_type_id','fiscal_environment','fiscal_emission_mode','note']),422);
            abort_unless($request->input('document_type_id') === '01',422);
            $request->attributes->set('sab.strict_input_exceptions',true);
        }
        if ($operation === 'edit-document') {
            abort_if($request->hasAny(['control_number','issuer','state_type_id','fiscal_environment','fiscal_emission_mode']),422);
            abort_if($request->filled('document_type_id') && $request->input('document_type_id') !== $row->document_type_id,422);
            DocumentEditPolicy::assertEditable(Document::findOrFail($id));
            $request->attributes->set('sab.strict_input_exceptions',true);
        }
        if ($operation === 'new-document' || $operation === 'edit-document') {
            abort_unless(config('integration.fiscal'),403);
        }
        if ($operation === 'reverse') {
            $table = $request->route()->getAction('payments');
            $foreign = $request->route()->getAction('foreign');
            abort_if(array_diff(array_keys($request->all()),['reason']),422);
            $request->validate(['reason'=>'required|string|min:8|max:500']);
            return $db->transaction(function () use ($db,$request,$next,$resource,$table,$foreign,$id) {
                if (in_array($resource,['documents','sale-notes'],true)) {
                    $db->table('companies')->lockForUpdate()->first();
                }
                [$parents] = DirectoryController::source($resource,$request);
                abort_unless($parents->where('id',$id)->lockForUpdate()->first(),404);
                $payment = $db->table($table)->where($foreign,$id)
                    ->where('id',$request->route('payment'))->lockForUpdate()->first();
                abort_unless($payment,404);
                if ($resource !== 'documents') {
                    $models = [
                        'sale-notes'=>\App\Models\Tenant\SaleNotePayment::class,
                        'purchases'=>\App\Models\Tenant\PurchasePayment::class,
                        'expenses'=>\Modules\Expense\Models\ExpensePayment::class,
                    ];
                    $model = $models[$resource];
                    $destination = $db->table('global_payments')->where('payment_type',(new $model)->getMorphClass())
                        ->where('payment_id',$payment->id)->lockForUpdate()->first();
                    if ($destination?->cash_session_id) {
                        abort_unless($db->table('cash')->where('id',$destination->cash_session_id)
                            ->where('user_id',$request->user()->id)->where('state',true)->lockForUpdate()->first(),409);
                    }
                }
                $request->route()->forgetParameter('id');
                // In SAB only document receipts have a native reversal marker.
                // Preserve the original entry before the web service removes the allocation.
                $db->table('integration_payment_reversals')->insert([
                    'payment_table'=>$table, 'payment_id'=>$payment->id, 'parent_id'=>$id,
                    'user_id'=>$request->user()->id, 'reason'=>$request->input('reason'),
                    'evidence'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($payment,JSON_THROW_ON_ERROR)),
                    'created_at'=>now(),
                ]);
                $response = $next($request);
                if (!$response->isSuccessful() || ($response instanceof \Symfony\Component\HttpFoundation\JsonResponse && ($response->getData(true)['success'] ?? true) === false)) {
                    throw new \Illuminate\Http\Exceptions\HttpResponseException($response);
                }
                return $response;
            });
        }
        if ($operation === 'payment') {
            $foreign = $request->route()->getAction('foreign');
            abort_if(array_diff(array_keys($request->all()),explode(' ',self::MONEY)),422);
            if ($resource === 'expenses') abort_unless($request->has('expense_method_type_id'),422);
            abort_if($request->has('id'),422);
            foreach (['original_amount','payment','exchange_rate','quoted_tax_amount','quoted_igtf_rate','tendered_amount'] as $key) {
                if ($request->filled($key)) {
                    abort_if(!is_string($request->input($key)) && !is_int($request->input($key)),422);
                }
            }
            $this->destination($request, $request->input('payment_destination_id'));
            $request->merge([$foreign=>(int)$id]);
            if (in_array($foreign,['document_id','sale_note_id'],true)) {
                $request->merge(['operation_key'=>$request->header('Idempotency-Key')]);
            }
        }
        if ($operation === 'void' || $operation === 'status' || $operation === 'edit' || $operation === 'payment') {
            return $db->transaction(function () use ($request,$next,$resource,$id,$operation,$db) {
                if (in_array($resource, ['documents','sale-notes'], true)) {
                    $db->table('companies')->lockForUpdate()->first();
                }
                [$query] = DirectoryController::source($resource,$request);
                $current = $query->where('id',$id)->lockForUpdate()->first();
                abort_unless($current,404);
                if ($operation === 'void' && in_array($resource,['expenses','incomes'],true)) {
                    $table = $resource === 'expenses' ? 'expense_payments' : 'income_payments';
                    $key = $resource === 'expenses' ? 'expense_id' : 'income_id';
                    abort_if($db->table($table)->where($key,$id)->exists(),409,'Se requiere conciliación de los pagos antes de anular.');
                }
                abort_if(in_array((string)$current->state_type_id,['09','11'],true),409);
                if ($resource === 'quotations' && $operation !== 'payment') {
                    $quotation = Quotation::withoutEagerLoads()->findOrFail($id);
                    abort_if($quotation->isFromEcommerce() || $quotation->documents()->exists()
                        || $quotation->sale_notes()->exists() || $quotation->payments()->exists(),409);
                }
                if ($operation === 'void') {
                    abort_if((bool)$request->all(),422);
                }
                if ($operation === 'edit') {
                    $this->commercialInput($request, $current);
                    if ($resource === 'expenses') {
                        abort_if($db->table('expense_payments')->where('expense_id',$id)->exists(),409);
                        $request->merge(['state_type_id'=>$current->state_type_id, 'external_id'=>$current->external_id]);
                    }
                }
                if ($operation === 'payment' && in_array($resource,['purchases','expenses'],true)) {
                    $this->checkPayable($request,$current,$resource);
                }
                $response = $next($request);
                if ($response->getStatusCode() >= 400) {
                    throw new \Illuminate\Http\Exceptions\HttpResponseException($response);
                }
                return $response;
            });
        }
        if (in_array($operation, ['create','edit-document','new-document'], true)) {
            $this->commercialInput($request, $row ?? null);
        }
        if ($operation === 'create' && $request->has('id')) {
            abort(422);
        }
        if ($operation === 'create' && $resource === 'expenses') {
            // The native updateOrCreate action reads this offset even for a new expense.
            $request->merge(['id'=>null]);
        }
        if ($operation === 'note') {
            $request->route()->forgetParameter('id');
        }
        return $next($request);
    }

    private function validateLedgerEntry(Request $request): void
    {
        $expense = $request->is('api/v1/expenses','api/v1/expenses/*');
        $kind = $expense ? 'expense' : 'income';
        $request->validate([
            $kind.'_type_id'=>'required|integer|exists:tenant.'.$kind.'_types,id',
            $kind.'_reason_id'=>'required|integer|exists:tenant.'.$kind.'_reasons,id',
            'time_of_issue'=>'required|date_format:H:i:s',
            'exchange_rate_sale'=>['required',new \App\Rules\ExactDecimal('0',true,10,8)],
            'total'=>['required',new \App\Rules\ExactDecimal('0',true)],
            'items'=>'required|array|min:1|max:500',
            'items.*.description'=>'required|string|max:255',
            'items.*.total'=>['required',new \App\Rules\ExactDecimal('0')],
            'payments'=>($expense ? 'present' : 'required').'|array|max:100',
            'payments.*'=>'required|array',
            'payments.*.date_of_payment'=>'required|date_format:Y-m-d',
            'payments.*.payment'=>['required',new \App\Rules\ExactDecimal('0',true)],
        ] + ($expense ? [
            'supplier_id'=>['required','integer',\Illuminate\Validation\Rule::exists('tenant.persons','id')->where('type','suppliers')],
            'payments.*.expense_method_type_id'=>'required|integer|exists:tenant.expense_method_types,id',
        ] : [
            'customer'=>'required|string|max:255',
            'payments.*.payment_method_type_id'=>'required|string|size:2|exists:tenant.payment_method_types,id',
        ]));
        $detail = \App\Support\Exact\Decimal::sum(array_column($request->input('items'), 'total'));
        abort_unless($detail->isEqualTo($request->input('total')), 422, 'El total debe coincidir con las partidas.');
    }

    private function commercialInput(Request $request, ?object $parent): void
    {
        $branch = $request->user()->establishment_id;
        if ($request->is('api/v1/quotations/*')) {
            $request->validate(['payments'=>'present|array|max:100']);
        }
        if ($request->is('api/v1/expenses','api/v1/expenses/*','api/v1/incomes')) {
            $this->validateLedgerEntry($request);
        }
        $fields = 'id establishment_id document_type_id series_id series number prefix date_of_issue date_of_due due_date time_of_issue '.
            'time_of_due delivery_date supplier_id supplier_address_id customer_id customer_address_id currency_type_id '.
            'exchange_rate_sale exchange_rate_source exchange_rate_date payment_condition_id payment_method_type_id '.
            'items payments charges discounts attributes prepayments related legends terms_condition '.
            'total total_value total_discount total_charge total_prepayment total_free total_taxed total_unaffected '.
            'total_exonerated total_taxes total_igv total_igv_free total_exportation total_isc total_base_isc total_base_other_taxes total_other_taxes '.
            'observation additional_information additional_data order_note_id quotation_id purchase_order_id purchase_order '.
            'description contact telephone shipping_address seller_id date_of_delivery preserve_existing_payments '.
            'expense_type_id expense_reason_id income_type_id income_reason_id customer expense_method_type_id '.
            'payment_method_type_id payment_destination_id invoice fee fees operation_type_id user_id additional_prepayments previous_prepayment_count custom_fields_data';
        abort_if(array_diff(array_keys($request->all()),explode(' ',$fields)),422);
        abort_if($request->has('id') && (!$parent || (string)$request->input('id') !== (string)$parent->id),422);
        abort_if($request->has('user_id') && (int)$request->input('user_id') !== (int)$request->user()->id,403);
        abort_if($request->has('establishment_id') && (string)$request->input('establishment_id') !== (string)$branch,403);
        $request->validate([
            'items'=>'required|array|min:1|max:500','items.*'=>'required|array',
            'payments'=>'sometimes|array|max:100','payments.*'=>'array',
            'date_of_issue'=>'required|date_format:Y-m-d','currency_type_id'=>'required|string|exists:tenant.cat_currency_types,id',
            'seller_id'=>'nullable|integer|min:1', 'series_id'=>'nullable|integer|min:1',
        ]);
        $db = DB::connection('tenant');
        if ($request->filled('seller_id')) {
            abort_unless($db->table('users')->where('establishment_id',$branch)->where('active',true)
                ->where('id',$request->input('seller_id'))->exists(),403);
        }
        if ($request->filled('series_id')) {
            abort_unless($db->table('series')->where('establishment_id',$branch)->where('id',$request->input('series_id'))->exists(),403);
        }
        foreach (['quotation_id'=>'quotations','order_note_id'=>'order_notes','purchase_order_id'=>'purchase_orders'] as $key=>$table) {
            if ($request->filled($key)) {
                $request->validate([$key=>'integer|min:1']);
                abort_unless($db->table($table)->where('id',$request->input($key))->where('establishment_id',$branch)->exists(),404);
            }
        }
        $locations = $db->table('warehouses')->where('establishment_id',$branch)->pluck('id')->all();
        $this->destination($request, $request->input('payment_destination_id'));
        foreach ($request->input('payments',[]) as $payment) {
            abort_if(array_intersect(array_keys($payment), ['id','user_id','document_id','sale_note_id','global_payment','cash_id']),422);
            $this->destination($request, $payment['payment_destination_id'] ?? null);
        }
        foreach ($request->input('items') as $line) {
            abort_if(isset($line['warehouse_id']) && !in_array((int)$line['warehouse_id'],$locations,true),403);
        }
        $request->merge(['establishment_id'=>$branch] + ($parent ? ['id'=>$parent->id] : []));
    }

    private function destination(Request $request, $destination): void
    {
        if ($destination === null) return;
        if ($destination === 'cash') {
            abort_unless(DB::connection('tenant')->table('cash')->where('user_id',$request->user()->id)
                ->where('state',true)->exists(),409);
            return;
        }
        abort_unless(is_scalar($destination) && preg_match('/^[1-9][0-9]{0,17}$/D',(string)$destination),422);
        [$accounts] = DirectoryController::source('bank-accounts',$request);
        abort_unless($accounts->where('id',$destination)->where('status',1)->exists(),403);
    }

    private function checkPayable(Request $request, object $row, string $resource): void
    {
        $purchase = $resource === 'purchases';
        $model = $purchase ? \App\Models\Tenant\Purchase::class : \Modules\Expense\Models\Expense::class;
        $record = $model::withoutEagerLoads()->findOrFail($row->id);
        $request->validate(['payment'=>['required',new \App\Rules\ExactDecimal('0',true)]]);
        $paid = \App\Support\Exact\Decimal::sum($record->payments()->lockForUpdate()->get()
            ->map(fn ($line)=>$line->exactValue('payment')));
        $total = $purchase && $record->total_payable !== null ? $record->exactValue('total_payable') : $record->exactValue('total');
        abort_if($paid->plus($request->input('payment'))->isGreaterThan(\App\Support\Exact\Decimal::of(\App\Support\Exact\Decimal::represent($total,2))),409);
    }
}
