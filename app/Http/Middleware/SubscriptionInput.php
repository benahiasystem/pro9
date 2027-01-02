<?php

namespace App\Http\Middleware;

use App\Models\Tenant\Person;
use App\Support\Exact\Decimal;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\FullSuscription\Models\Tenant\CatPeriod;
use Modules\FullSuscription\Models\Tenant\SuscriptionPlan;
use Modules\FullSuscription\Models\Tenant\UserRelSuscriptionPlan;

final class SubscriptionInput
{
    public const PLAN_FIELDS = ['name','description','currency_type_id','payment_method_type_id','periods','quantity_period',
        'unlimited','trial_days','exchange_rate_sale','items','total','total_value','total_taxed','total_exonerated',
        'total_unaffected','total_taxes','total_igv','total_discount','total_charge','total_prepayment','total_free'];

    public const LINE_FIELDS = 'item_id,quantity,unit_value,affectation_igv_type_id,total_base_igv,percentage_igv,total_igv,total_taxes,price_type_id,unit_price,total_value,total_charge,total_discount,total,additional_information,warehouse_id,apply_in_period';
    public const SUBSCRIBER_FIELDS = ['suscription_plan_id','start_date','parent_customer_id','customer_id'];

    public function handle(Request $request, Closure $next)
    {
        return DB::connection('tenant')->transaction(function () use ($request, $next) {
            $id = $request->route('id');
            if ($request->is('api/v1/subscriptions/plans*')) {
                if ($id) {
                    SuscriptionPlan::lockForUpdate()->findOrFail($id);
                    abort_if(UserRelSuscriptionPlan::where('suscription_plan_id',$id)->exists(),409);
                }
                $this->plan($request);
            } else {
                if ($id) {
                    $subscription = UserRelSuscriptionPlan::where('user_id',$request->user()->id)
                        ->lockForUpdate()->findOrFail($id);
                    abort_unless($subscription->editable && $subscription->subscription_status === UserRelSuscriptionPlan::STATUS_PAUSED,409);
                }
                $this->subscriber($request, $subscription ?? null);
            }
            if ($id) $request->merge(['id'=>(int)$id]);
            $response = $next($request);
            if (!$response->isSuccessful()) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException($response);
            }
            // Resource transformers used by the browser can include activation links or entire Person snapshots.
            $data = json_decode($response->getContent(), true, 32, JSON_THROW_ON_ERROR);
            abort_if(($data['success'] ?? true) === false,409);
            return response()->json(['success'=>true,'data'=>['id'=>$id ?? data_get($data,'data.id') ?? $data['id'] ?? null]]);
        });
    }

    private function subscriber(Request $request, ?UserRelSuscriptionPlan $current): void
    {
        abort_if(array_diff(array_keys($request->all()), self::SUBSCRIBER_FIELDS),422);
        $data = $request->validate([
            'suscription_plan_id'=>'required|integer|min:1',
            'start_date'=>'required|date_format:Y-m-d',
            'parent_customer_id'=>'required|integer|min:1',
            'customer_id'=>'nullable|integer|min:1',
        ]);
        $plan = SuscriptionPlan::where('status',true)->lockForUpdate()->findOrFail($data['suscription_plan_id']);
        $parent = Person::whereType('customers')->whereIsEnabled()->findOrFail($data['parent_customer_id']);
        if ($current) {
            // Existing orders keep the same debtor, amounts and period.
            abort_if((int)$current->parent_customer_id !== (int)$parent->id || (int)$current->suscription_plan_id !== (int)$plan->id,409);
        }
        $customer = empty($data['customer_id']) ? $parent :
            Person::whereType('customers')->whereIsEnabled()->findOrFail($data['customer_id']);
        $project = static fn ($row) => $row->only(['id','name','number','identity_document_type_id','address','email','telephone','country_id','department_id','province_id','district_id']);
        $payload = $current ? [] : $plan->only(['currency_type_id','cat_period_id','payment_method_type_id','quantity_period','unlimited']);
        if (!$current) {
            foreach (array_keys($plan->getAttributes()) as $field) {
                if ($field === 'total' || str_starts_with($field, 'total_') || $field === 'exchange_rate_sale') {
                    $payload[$field] = $plan->getRawOriginal($field);
                }
            }
            abort_unless(Decimal::of($payload['total'])->isPositive(),422);
            $payload['items'] = $plan->items()->get()->map(fn ($line)=>array_diff_key($line->getAttributes(),array_flip(['id','suscription_plan_id','updated_at','created_at'])))->all();
            abort_unless($payload['items'], 409);
        }
        $request->replace($payload + [
            'user_id'=>$request->user()->id, 'suscription_plan_id'=>$plan->id,
            'start_date'=>$data['start_date'], 'parent_customer_id'=>$parent->id,
            'parent_customer'=>$project($parent),'customer_id'=>$customer->id,'customer'=>$project($customer),
        ]);
    }

    private function plan(Request $request): void
    {
        abort_if(array_diff(array_keys($request->all()), self::PLAN_FIELDS),422);
        $request->validate([
            'name'=>'required|string|max:150','description'=>'required|string|max:500',
            'quantity_period'=>'required|integer|min:1|max:120','periods'=>'sometimes|string|size:1',
            'trial_days'=>'sometimes|integer|min:0|max:365','unlimited'=>'sometimes|boolean',
            'currency_type_id'=>'required|string|exists:tenant.cat_currency_types,id',
            'payment_method_type_id'=>'required|exists:tenant.payment_method_types,id',
            'total'=>'required|string','items'=>'required|array|min:1|max:100',
            'items.*'=>'required|array:'.self::LINE_FIELDS,
            'items.*.item_id'=>'required|integer|min:1',
            'items.*.unit_value'=>['required','string',new \App\Rules\ExactDecimal('0')],
            'items.*.price_type_id'=>'required|string|exists:tenant.cat_price_types,id',
            'items.*.affectation_igv_type_id'=>'required|string|exists:tenant.cat_affectation_igv_types,id',
            'items.*.quantity'=>'required|string','items.*.unit_price'=>'required|string',
            'items.*.total'=>'required|string','items.*.warehouse_id'=>'sometimes|nullable|integer',
        ]);
        abort_unless(CatPeriod::where('period',$request->input('periods','Y'))->where('active',1)->exists(),422);
        $branch = $request->user()->establishment_id;
        [$available] = \App\Http\Controllers\Tenant\Api\V1\DirectoryController::source('products', $request);
        $ids = array_unique(array_column($request->input('items'),'item_id'));
        abort_unless($available->whereIn('id',$ids)->count() === count($ids),404);
        $sum = Decimal::of('0');
        foreach ($request->input('items') as $i=>$item) {
            if (isset($item['warehouse_id'])) {
                abort_unless(DB::connection('tenant')->table('warehouses')->where('establishment_id',$branch)
                    ->where('id',$item['warehouse_id'])->exists(),403);
            }
            foreach (['unit_price','quantity','total'] as $key) {
                Decimal::input($item[$key],"items.$i.$key");
            }
            abort_unless(Decimal::of($item['quantity'])->isPositive(),422);
            $sum = $sum->plus($item['total']);
        }
        abort_unless($sum->isPositive() && $sum->isEqualTo(Decimal::input($request->input('total'),'total')),422);
    }
}
