<?php

namespace App\Http\Controllers\Tenant\Api\V1;

use App\Models\Tenant\Cash;
use App\Services\Payments\CashLedger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class InquiryController extends Endpoint
{
    use \Modules\Finance\Traits\FinanceTrait;

    public function company(Request $request): array
    {
        $this->input($request, []);
        $company = DB::connection('tenant')->table('companies')->orderBy('id')->first([
            'id','identity_document_type_id','number','name','trade_name','igtf_enabled','igtf_rate',
        ]);
        abort_unless($company,404);
        return ['success'=>true,'data'=>$company];
    }

    public function report(Request $request): array
    {
        $type = $request->segment(4);
        $resource = $type === 'items' ? 'documents' : $type;
        [$query,$fields] = DirectoryController::source($resource,$request);
        $query->whereBetween('date_of_issue',[$request->input('date_start'),$request->input('date_end')]);
        if ($type === 'items') {
            $query = DB::connection('tenant')->table('document_items')->whereIn('document_id',$query->select('id'));
            $fields = ['id','document_id','item_id','quantity','unit_price','total'];
        }
        return $this->page($request,$query,$fields,['date_start'=>'required|date','date_end'=>'required|date']);
    }

    public function paymentMethods(Request $request): array
    {
        [$methods, $columns] = DirectoryController::source('catalogs/payment-method-types', $request);
        return [
            'payment_method_type'=>$methods->orderBy('id')->get($columns),
            'payment_destinations'=>$this->destinations($request)['data'],
        ];
    }

    public function destinations(Request $request): array
    {
        $this->input($request, []);
        [$accounts] = DirectoryController::source('bank-accounts', $request);
        $allowed = $accounts->where('status', 1)->pluck('id');
        $destinations = $this->getPaymentDestinations()->filter(fn ($row) =>
            $row['id'] === 'cash' || $allowed->containsStrict($row['id'])
        );
        return ['success'=>true,'data'=>$destinations->values()];
    }

    public function reorder(Request $request)
    {
        $this->input($request, [
            'labels'=>'required|array|min:1|max:500',
            'labels.*'=>'array:id,position',
            'labels.*.id'=>'required|integer|distinct|exists:tenant.price_labels,id',
            'labels.*.position'=>'required|integer|distinct|min:1|max:500',
        ]);
        return DB::connection('tenant')->transaction(function () use ($request) {
            $ids = DB::connection('tenant')->table('price_labels')->orderBy('id')->lockForUpdate()->pluck('id')->all();
            abort_if(array_diff($ids,array_column($request->input('labels'),'id')),409);
            return app(\App\Http\Controllers\Tenant\PriceLabelController::class)->updateOrder($request);
        });
    }

    public function cash(Request $request): array
    {
        $types = ['summary','reconciliation','balances'];
        $actor = $request->user();
        if ($request->is('api/v1/cash-settings')) {
            $key = 'available_cash_report_seller';
            $this->input($request,$request->isMethodSafe() ? [] : [$key=>'required|boolean']);
            $settings = DB::connection('tenant')->transaction(function () use ($request,$key) {
                $query = \App\Models\Tenant\Configuration::query();
                if (!$request->isMethodSafe()) $query->lockForUpdate();
                $config = $query->firstOrFail();
                if (!$request->isMethodSafe()) {
                    $config->{$key} = $request->boolean($key);
                    $config->save();
                }
                return $config->only([$key,'separate_cash_transactions','order_cash_income']);
            });
            return ['success'=>true,'data'=>$settings + [
                'currencies'=>array_keys(\Modules\Report\Services\DocumentCurrencyTotals::empty()),'user_id'=>$actor->id,'establishment_id'=>$actor->establishment_id,
                'open_cash_id'=>Cash::where('user_id',$actor->id)->where('state',true)->value('id'),
            ]];
        }
        if ($request->is('api/v1/cash-reports/catalog')) {
            $this->input($request,[]);
            return ['success'=>true,'data'=>$types];
        }
        $query = Cash::withoutEagerLoads()->where('user_id',$actor->id);
        if ($request->is('api/v1/cash-reports/daily')) {
            $this->input($request,['date'=>'required|date_format:Y-m-d']);
            $sessions = $query->whereDate('date_opening',$request->input('date'))->orderBy('id')->limit(101)->get();
            abort_if($sessions->count()>100,413);
            return ['success'=>true,'data'=>$sessions->map(fn ($cash)=>$this->summary($cash,'summary'))];
        }
        $this->input($request,[]);
        $type = $request->route('type');
        abort_unless(in_array($type,$types,true),404);
        return ['success'=>true,'data'=>$this->summary($query->findOrFail($request->route('cash')),$type)];
    }

    private function summary(Cash $cash, string $type): array
    {
        $report = CashLedger::report($cash);
        $data = ['id'=>$cash->id, 'date_opening'=>$cash->date_opening, 'state'=>$cash->state];
        if ($type !== 'reconciliation') $data['balances_by_currency'] = $report['balances_by_currency'];
        if ($type !== 'balances') $data['reconciliation'] = $report['reconciliation'];
        return $data;
    }
}
