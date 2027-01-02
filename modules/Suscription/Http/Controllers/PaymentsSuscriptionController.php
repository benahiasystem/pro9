<?php

    namespace Modules\Suscription\Http\Controllers;

    use App\Http\Controllers\SearchCustomerController;
    use Carbon\Carbon;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\DB;
    use Modules\Suscription\Http\Requests\PaymentsSuscriptionRequest;
    use Modules\Suscription\Http\Resources\UserRelSuscriptionPlansCollection;
    use Modules\Suscription\Http\Resources\UserRelSuscriptionPlansResource;
    use Modules\Suscription\Models\Tenant\CatPeriod;
    use Modules\Suscription\Models\Tenant\SuscriptionPlan;
    use Modules\Suscription\Models\Tenant\UserRelSuscriptionPlan;
    use Modules\Suscription\Services\SubscriptionSaleNoteController;

    class PaymentsSuscriptionController extends SuscriptionController
    {
        public function Columns()
        {
            return [
                'cat_period_id' => 'Periodos',
                'name' => 'Nombre',
                'description' => 'Descripción',
            ];

        }

        public function Record(Request $request)
        {

            return new UserRelSuscriptionPlansResource(
                UserRelSuscriptionPlan::query()
                    ->whereNull('subscription_status')
                    ->findOrFail($request->person)
            );
        }

        public function Records(Request $request)
        {
            // The school module shares the legacy pivot table with recurring
            // service subscriptions. Service rows always have a status; school
            // enrollments leave it null. Keep each module's UI on its own rows.
            $records = UserRelSuscriptionPlan::query()->whereNull('subscription_status');
            $request->validate([
                'column' => 'nullable|string|in:cat_period_id,name,description',
                'value' => 'nullable|string|max:255',
            ]);
            if ($request->filled('column') && $request->filled('value')) {
                $column = $request->input('column');
                $pattern = '%'.$request->input('value').'%';
                if ($column === 'cat_period_id') {
                    $records->where($column, 'like', $pattern);
                } else {
                    $records->whereHas('suscription_plan', fn ($plan) => $plan->where($column, 'like', $pattern));
                }
            }
            /** @var \Illuminate\Database\Query\Builder $records */
            // $records->orderBy('name');
            // ->where('type', $type)
            return new UserRelSuscriptionPlansCollection($records->paginate(config('tenant.items_per_page')));
        }

        public function Tables()
        {

            $customers = SearchCustomerController::getSuscriptionCustomers();
            $periods = CatPeriod::where('active', 1)->get();
            $startDate = Carbon::createFromFormat('Y-m-d', '2022-01-01')->format('Y-m-d');
            $plans = SuscriptionPlan::where('id', '!=', 0)
                ->get()
                ->transform(function ($row) {
                    return $row->getCollectionData();
                });

            return compact(
                'periods',
                'customers',
                'startDate',
                'plans'

            );

        }

        /**
         * Remove the specified resource from storage.
         *
         * @param int $id
         *
         * @return \Illuminate\Contracts\View\Factory|\Illuminate\Foundation\Application|\Illuminate\Http\Response|\Illuminate\View\View
         */
        public function destroy($id)
        {

            $record = UserRelSuscriptionPlan::query()
                ->whereNull('subscription_status')
                ->findOrFail($id);
            $record->delete();

            return [
                'success' => true,
                'message' => 'Matrícula eliminada con éxito'
            ];

        }


        /**
         * Show the form for editing the specified resource.
         *
         * @param int $id
         *
         * @return \Illuminate\Contracts\View\Factory|\Illuminate\Foundation\Application|\Illuminate\Http\Response|\Illuminate\View\View
         */
        public function edit($id)
        {
            return view('suscription::edit');
        }

        /**
         * Display a listing of the resource.
         *
         * @return \Illuminate\Contracts\View\Factory|\Illuminate\Foundation\Application|\Illuminate\Http\Response|\Illuminate\View\View
         */
        public function index()
        {
            return view('suscription::payments.index');
        }

        /**
         * Show the specified resource.
         *
         * @param int $id
         *
         * @return \Illuminate\Contracts\View\Factory|\Illuminate\Foundation\Application|\Illuminate\Http\Response|\Illuminate\View\View
         */
        public function show($id)
        {
            return view('suscription::show');
        }

        public function searchCustomer(Request $request)
        {
            $customers = SearchCustomerController::getSuscriptionCustomers($request);

            return ['customers' => $customers];

        }

        /**
         * Update the specified resource in storage.
         *
         * @param PaymentsSuscriptionRequest $request
         * @param int                        $id
         *
         * @return \Illuminate\Contracts\View\Factory|\Illuminate\Foundation\Application|\Illuminate\Http\Response|\Illuminate\View\View
         */
        public function update(PaymentsSuscriptionRequest $request, $id)
        {
            //
        }

        /**
         * Store a newly created resource in storage.
         *
         * @param PaymentsSuscriptionRequest $request
         *
         * @return \Modules\Suscription\Http\Resources\UserRelSuscriptionPlansResource
         */
        public function store(PaymentsSuscriptionRequest $request)
        {
            $noteController = app(SubscriptionSaleNoteController::class);
            try {
                return DB::connection('tenant')->transaction(function () use ($request, $noteController) {
                    try {
                        $id = $request->input('id');
                        $plan = $id
                            ? UserRelSuscriptionPlan::query()
                                ->whereNull('subscription_status')
                                ->lockForUpdate()
                                ->findOrFail($id)
                            : new UserRelSuscriptionPlan();
                        $hasNotes = $plan->exists && (trim((string) $plan->sale_notes) !== ''
                            || \App\Models\Tenant\SaleNote::where('user_rel_suscription_plan_id', $plan->id)->exists());
                        $plan->fill($request->except(['id', 'sale_notes']));
                        if (!$plan->exists) {
                            $suscriptionPlan = SuscriptionPlan::with('items')->find($request->input('suscription_plan_id'));
                            if ($suscriptionPlan && $suscriptionPlan->items->isEmpty()) {
                                foreach ([
                                    'total_charge', 'total_discount', 'total_exportation', 'total_free',
                                    'total_taxed', 'total_unaffected', 'total_exonerated', 'total_igv',
                                    'total_igv_free', 'total_base_other_taxes', 'total_other_taxes',
                                    'total_taxes', 'total_value', 'total',
                                ] as $totalField) {
                                    $plan->{$totalField} = 0;
                                }
                            }
                        }
                        $plan->push();
                        $plan->refresh();
                        $salesNotes = $hasNotes ? null : UserRelSuscriptionPlan::setSaleNote($plan, $noteController);
                        if (!empty($salesNotes)) {
                            $plan->sale_notes = implode(',', $salesNotes);
                            $plan->push();
                        }
                        return new UserRelSuscriptionPlansResource($plan);
                    } catch (\Throwable $error) {
                        $noteController->restoreFiles();
                        throw $error;
                    }
                });
            } catch (\Throwable $error) {
                $noteController->restoreFiles();
                throw $error;
            }

        }


    }
