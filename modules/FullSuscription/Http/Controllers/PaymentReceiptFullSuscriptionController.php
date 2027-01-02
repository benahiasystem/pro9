<?php

    namespace Modules\FullSuscription\Http\Controllers;

    use App\Models\Tenant\Catalogs\AffectationIgvType;
    use App\Models\Tenant\Catalogs\Country;
    use App\Models\Tenant\Catalogs\CurrencyType;
    use App\Models\Tenant\Catalogs\Department;
    use App\Models\Tenant\Catalogs\District;
    use App\Models\Tenant\Catalogs\IdentityDocumentType;
    use App\Models\Tenant\Catalogs\Province;
    use App\Models\Tenant\Catalogs\UnitType;
    use App\Models\Tenant\Company;
    use App\Models\Tenant\Configuration;
    use App\Models\Tenant\Item;
    use App\Models\Tenant\PaymentMethodType;
    use App\Models\Tenant\PersonType;
    use Carbon\Carbon;
    use Illuminate\Contracts\View\Factory;
    use Illuminate\Database\Eloquent\Builder;
    use Illuminate\Foundation\Application;
    use Illuminate\Http\Request;
    use Illuminate\Http\Response;
    use Illuminate\View\View;
use Modules\FullSuscription\Http\Resources\SuscriptionOrderCollection;
use Modules\FullSuscription\Http\Resources\SuscriptionPlansCollection;
    use Modules\FullSuscription\Models\Tenant\SuscriptionOrder;
    use Modules\FullSuscription\Models\Tenant\SuscriptionPlan;

    class PaymentReceiptFullSuscriptionController extends FullSuscriptionController
    {
        public function Columns(): array
        {
            return [
                'number'        => 'Número',
                'date_of_issue' => 'Fecha de emisión',
                'name'          => 'Cliente',
                'amount'        => 'Total',
            ];
        }

        public function pendingRecords()
        {
            $orders = SuscriptionOrder::where('type', SuscriptionOrder::TYPE_SUSCRIPTION_ORDER)
                ->whereIn('status', ['pending', 'rejected', 'expired'])
                ->latest('date_of_issue');

            return new SuscriptionOrderCollection($orders->paginate(config('tenant.items_per_page')));
        }

        public function Records(Request $request)
        {
            $orders = SuscriptionOrder::query();
            $orders->where('type', SuscriptionOrder::TYPE_SUSCRIPTION_ORDER);

            $column = $request->input('column');
            $value = $request->input('value');
            if (is_string($column) && array_key_exists($column, $this->Columns()) && is_scalar($value)) {
                $search = trim((string) $value);
                if ($search !== '') {
                    if ($column === 'number') {
                        $orders->where('number', 'like', "%$search%");
                    } elseif ($column === 'name') {
                        $orders->whereHas('suscription', function ($query) use ($search) {
                            $query->where('parent_customer->name', 'like', "%$search%");
                        });
                    } elseif ($column === 'date_of_issue') {
                        try {
                            $date = Carbon::createFromFormat('Y-m-d', $search);
                            if ($date && (int) $date->format('Y') > 0 && $date->format('Y-m-d') === $search) {
                                $orders->whereDate('date_of_issue', $search);
                            } else {
                                $orders->whereRaw('1 = 0');
                            }
                        } catch (\Throwable $exception) {
                            $orders->whereRaw('1 = 0');
                        }
                    } elseif ($column === 'amount') {
                        $normalizedAmount = str_replace(',', '.', $search);
                        if (preg_match('/^-?\d+(?:\.\d+)?$/', $normalizedAmount)) {
                            $orders->where('amount', $normalizedAmount);
                        } else {
                            $orders->whereRaw('1 = 0');
                        }
                    }
                }
            }

            $orderStatus = $request->input('order_status');
            if (in_array($orderStatus, [
                SuscriptionOrder::STATUS_PENDING,
                SuscriptionOrder::STATUS_PAID,
                SuscriptionOrder::STATUS_REJECTED,
                SuscriptionOrder::STATUS_EXPIRED,
                SuscriptionOrder::STATUS_CANCELED,
            ], true)) {
                $orders->where('status', $orderStatus);
            }

            return new SuscriptionOrderCollection($orders->latest('date_of_issue')->orderByDesc('id')->paginate(config('tenant.items_per_page')));
        }

        public function statistics()
        {
            // ######## INICIO RESUMEN DE ORDENES ########
            // El estado de una orden no acredita un cobro y la orden no guarda moneda.
            $query = SuscriptionOrder::where('type', SuscriptionOrder::TYPE_SUSCRIPTION_ORDER)->selectRaw("
                COUNT(*) as total_orders,
                COUNT(CASE WHEN status = 'paid' THEN 1 END) as total_approved,
                COUNT(CASE WHEN status IN ('canceled', 'rejected') THEN 1 END) as total_rejected,
                COUNT(CASE WHEN status = 'pending' THEN 1 END) as total_pending
            ")->first();
            $query->setAttribute('total_collected', null);
            // ######## FIN RESUMEN DE ORDENES ########

            return response()->json([
                'success'    => true,
                'statistics' => $query,
            ]);
        }

        public function generate($id)
        {
            $order    = SuscriptionOrder::findOrFail($id);
            $response = $order->generate();

            return response()->json([
                'success' => $response['success'],
                'message' => $response['message'],
            ]);
        }
        public function Tables()
        {

            $countries = Country::whereActive()->orderByDescription()->get();
            $departments = Department::whereActive()->orderByDescription()->get();
            $provinces = Province::whereActive()->orderByDescription()->get();
            $districts = District::whereActive()->orderByDescription()->get();
            $identity_document_types = IdentityDocumentType::whereActive()->get();
            $person_types = PersonType::get();
            $locations = $this->getLocationCascade();
            // $configuration = Configuration::first();
            // $api_service_token = $configuration->token_apiruc == 'false' ? config('configuration.api_service_token') : $configuration->token_apiruc;
            $api_service_token = Configuration::getApiServiceToken();

            $unit_types = UnitType::whereActive()->orderByDescription()->get();
            $currency_types = CurrencyType::whereActive()->orderByDescription()->get();
            $affectation_igv_types = AffectationIgvType::whereActive()->get();

            // ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
            $payments_credit = PaymentMethodType::getActiveCreditMethods();
            // ######## FIN CLASIFICACION DE COBROS Y CAJA ########
            $startDate = Carbon::createFromFormat('Y-m-d', '2022-01-01')->format('Y-m-d');

            return compact('unit_types',
                'currency_types',
                'affectation_igv_types',
                'startDate',
                'countries',
                'departments',
                'provinces',
                'districts',
                'identity_document_types',
                'locations',
                'person_types',
                'payments_credit',
                'api_service_token');
        }

        /**
         * Devuelve un array para Privincia, distrito
         *
         * @return array
         */
        public function getLocationCascade()
        {
            $locations = [];
            $departments = Department::where('active', true)->get();
            foreach ($departments as $department) {
                $children_provinces = [];
                foreach ($department->provinces as $province) {
                    $children_districts = [];
                    foreach ($province->districts as $district) {
                        $children_districts[] = [
                            'value' => $district->id,
                            // ######## INICIO CAMBIO GEOPOLITICO VENEZUELA
                            'label' => $district->description
                            // ######## FIN CAMBIO GEOPOLITICO VENEZUELA
                        ];
                    }
                    $children_provinces[] = [
                        'value' => $province->id,
                        'label' => $province->description,
                        'children' => $children_districts
                    ];
                }
                $locations[] = [
                    'value' => $department->id,
                    'label' => $department->description,
                    'children' => $children_provinces
                ];
            }

            return $locations;
        }

        /**
         * Show the form for creating a new resource.
         *
         * @return Factory|Application|Response|View
         */
        public function create()
        {
            return view('full_suscription::create');
        }

        /**
         * Remove the specified resource from storage.
         *
         * @param int $id
         *
         * @return Factory|Application|Response|View
         */
        public function destroy($id)
        {

            $record = SuscriptionPlan::findOrFail($id);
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
         * @return Factory|Application|Response|View
         */
        public function edit($id)
        {
            return view('full_suscription::edit');
        }

        /**
         * @param Request $request
         *
         * @return Builder
         */
        public function getServiceRecords(Request $request)
        {

            $records = Item::whereTypeUser()->whereNotIsSet()->whereService();
            switch ($request->column) {
                case 'brand':
                    $records->whereHas('brand', function ($q) use ($request) {
                        $q->where('name', 'like', "%{$request->value}%");
                    });
                    break;
                case 'active':
                    $records->whereIsActive();
                    break;

                case 'inactive':
                    $records->whereIsNotActive();
                    break;

                default:
                    if ($request->has('column')) {
                        $filter = 'id';
                        if ($request->column != 'index') $filter = $request->column;
                        $records->where($filter, 'like', "%{$request->value}%");
                    }
                    break;
            }
            $filter = 'description';

            if ($request->has('column') && $request->column != 'index') {
                $filter = $request->column;

            }
            return $records->orderBy($filter);

        }

        /**
         * Display a listing of the resource.
         *
         * @return Factory|Application|Response|View
         */
        public function index()
        {
            $company = Company::select('fiscal_environment')->first();
            $company_environment = $company->fiscal_environment;

            return view('full_suscription::payment_receipt.index', compact('company_environment'));
        }

        /**
         * Display a listing of the resource.
         *
         * @return Factory|Application|Response|View
         */
        public function payments_index()
        {
            return view('subscription::payments.index');
        }

        public function plansColumns()
        {
            return [
                'cat_period_id' => 'Periodos',
                'name' => 'Descripción',
                'description' => 'Nombre',
            ];

        }

        public function plansRecord(Request $request)
        {

            $record = new SuscriptionPlansCollection(SuscriptionPlan::findOrFail($request->person));
            return $record;
        }

        public function plansRecords(Request $request)
        {
            $records = SuscriptionPlan::where($request->column, 'like', "%{$request->value}%")
                ->orderBy('name');

            return new SuscriptionPlansCollection($records->paginate(config('tenant.items_per_page')));
        }

        /**
         * Display a listing of the resource.
         *
         * @return Factory|Application|Response|View
         */
        public function plans_index()
        {
            return view('full_suscription::plans.index');
        }

        /**
         * Show the specified resource.
         *
         * @param int $id
         *
         * @return Factory|Application|Response|View
         */
        public function show($id)
        {
            return view('full_suscription::show');
        }


    }
