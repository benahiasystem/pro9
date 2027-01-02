<?php

namespace App\Http\Controllers\Tenant\Api\V1;

use App\Support\Exact\Decimal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\FullSuscription\Models\Tenant\SuscriptionOrder;
use Modules\FullSuscription\Models\Tenant\SuscriptionPlan;
use Modules\FullSuscription\Models\Tenant\UserRelSuscriptionPlan;

/** The commercial subscription belongs to the branch's operator, never the system licence. */
final class SubscriptionController extends Endpoint
{
    private function order(Request $request, int $id): SuscriptionOrder
    {
        $actor = $request->user();
        return SuscriptionOrder::where('type',SuscriptionOrder::TYPE_SUSCRIPTION_ORDER)->whereHas('suscription', fn ($s) => $s->whereNotNull('subscription_status')->where('user_id',$actor->id))
            ->lockForUpdate()->findOrFail($id);
    }

    public function planStatus(Request $request, int $id): array
    {
        $this->input($request, ['status'=>'required|boolean']);
        return DB::connection('tenant')->transaction(function () use ($request,$id) {
            $plan = SuscriptionPlan::lockForUpdate()->findOrFail($id);
            $plan->status = $request->boolean('status');
            $plan->save();
            return ['success'=>true,'data'=>['id'=>$plan->id,'status'=>$plan->status]];
        });
    }

    public function removePlan(Request $request, int $id): array
    {
        $this->input($request, []);
        return DB::connection('tenant')->transaction(function () use ($id) {
            $plan = SuscriptionPlan::lockForUpdate()->findOrFail($id);
            abort_if(UserRelSuscriptionPlan::where('suscription_plan_id',$id)->exists(),409);
            $plan->items()->delete();
            $plan->delete();
            return ['success'=>true];
        });
    }

    public function state(Request $request, int $id): array
    {
        if ($request->isMethod('DELETE')) {
            $this->input($request,[]);
            $request->merge(['status'=>'canceled']);
        }
        $this->input($request, ['status'=>'required|in:authorized,paused,canceled,finished']);
        return DB::connection('tenant')->transaction(function () use ($request,$id) {
            $subscription = UserRelSuscriptionPlan::where('user_id',$request->user()->id)
                ->whereNotNull('subscription_status')->lockForUpdate()->findOrFail($id);
            $current = $subscription->subscription_status;
            // PostgreSQL stores cancelled, while the v1 contract accepts canceled.
            $target = $request->input('status') === 'canceled' ? 'cancelled' : $request->input('status');
            if ($current !== $target) {
                abort_unless(in_array($current, [
                    UserRelSuscriptionPlan::STATUS_AUTHORIZED, UserRelSuscriptionPlan::STATUS_PAUSED,
                ],true),409);
                if ($target === UserRelSuscriptionPlan::STATUS_AUTHORIZED) {
                    abort_unless(SuscriptionPlan::whereKey($subscription->suscription_plan_id)->where('status',true)->exists(),409);
                }
                $subscription->subscription_status = $target;
                $subscription->save();
            }
            return ['success'=>true,'data'=>['id'=>$subscription->id,'status'=>$request->input('status')]];
        });
    }

    public function settle(Request $request, int $id): array
    {
        $pay = str_ends_with($request->route()->uri(), '/pay');
        $data = $this->input($request, $pay ? ['amount'=>'required|string|max:40'] : []);
        return DB::connection('tenant')->transaction(function () use ($request, $id, $pay, $data) {
            $order = $this->order($request,$id);
            abort_unless($order->status === SuscriptionOrder::STATUS_PENDING && !$order->documentable_id,409);
            if ($pay) {
                // Only SAB may calculate and issue the receipt. Never force a paid status after failed generation.
                abort_unless(config('integration.fiscal'),403);
                $amount = Decimal::input($data['amount'],'amount');
                abort_unless(Decimal::of($amount)->isPositive() && Decimal::read($order,'amount')->isEqualTo($amount),422);
                $result = $order->generate();
                abort_unless(($result['success'] ?? false) && $order->refresh()->documentable_id,409);
                $order->status = SuscriptionOrder::STATUS_PAID;
                $order->date_of_payment = now();
            } else {
                $order->status = SuscriptionOrder::STATUS_REJECTED;
                $order->count_rejected_payments++;
            }
            $order->save();
            return ['success'=>true,'data'=>['id'=>$order->id,'status'=>$order->status,'document_id'=>$order->documentable_id]];
        });
    }

    public function receipt(Request $request, int $id): array
    {
        $this->input($request, []);
        abort_unless(config('integration.fiscal'),403);
        return DB::connection('tenant')->transaction(function () use ($request,$id) {
            $order = $this->order($request,$id);
            abort_unless($order->status === SuscriptionOrder::STATUS_PAID,409);
            if ($order->documentable_id) {
                abort_unless($order->documentable_type === (new \App\Models\Tenant\Document())->getMorphClass()
                    && \App\Models\Tenant\Document::whereKey($order->documentable_id)
                        ->where('establishment_id',$request->user()->establishment_id)->exists(),404);
            }
            $result = $order->generate();
            abort_unless(($result['success'] ?? false) && $order->refresh()->documentable_id,409);
            return ['success'=>true,'data'=>['id'=>$order->id,'document_id'=>$order->documentable_id]];
        });
    }

    public function statistics(Request $request): array
    {
        $this->input($request,[]);
        [$orders] = DirectoryController::source('subscriptions/orders',$request);
        $rows = $orders->select('status')->selectRaw('count(*) as quantity, count(documentable_id) as issued')
            ->groupBy('status')->orderBy('status')->get();
        return ['success'=>true,'data'=>$rows];
    }

    public function notify(Request $request, ?int $id = null)
    {
        $rules = ['medium'=>'required|in:email'];
        if (!$id) $rules += ['ids'=>'required|array|min:1|max:20','ids.*'=>'required|distinct|integer|min:1'];
        $data = $this->input($request,$rules);
        $ids = $id ? [$id] : $data['ids'];
        abort_unless(config('integration.notifications'),403);
        $orders = SuscriptionOrder::where('type',SuscriptionOrder::TYPE_SUSCRIPTION_ORDER)->whereHas('suscription', fn ($s) => $s->whereNotNull('subscription_status')->where('user_id',$request->user()->id))
            ->where('status', SuscriptionOrder::STATUS_PENDING)->whereIn('id',$ids)->orderBy('id')->get();
        abort_unless($orders->count() === count($ids),404);
        foreach ($orders as $order) {
            $email = \App\Models\Tenant\Person::whereKey($order->suscription->parent_customer_id)->value('email');
            abort_unless(filter_var($email,FILTER_VALIDATE_EMAIL),422,'El suscriptor requiere correo válido.');
        }
        $sent = [];
        foreach ($orders as $index=>$order) {
            try {
                $order->notification(['email']);
                $sent[] = $order->id;
            } catch (\Throwable $error) {
                // Delivery may precede the local notification counter. Replay this result until reconciled.
                return response()->json([
                    'success'=>false, 'code'=>'DELIVERY_UNCERTAIN',
                    'data'=>['sent'=>$sent, 'uncertain'=>$order->id, 'pending'=>$orders->slice($index + 1)->modelKeys()],
                ],409);
            }
        }
        return ['success'=>true,'data'=>['ids'=>$orders->modelKeys()]];
    }
}
