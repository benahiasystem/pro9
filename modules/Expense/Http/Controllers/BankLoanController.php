<?php
// ######## INICIO MODALIDAD DE EMISIÓN FISCAL ########

    namespace Modules\Expense\Http\Controllers;

    use App\CoreFacturalo\Requests\Inputs\Common\BankInput;
    use App\Http\Middleware\SabPwaBankLoans;
    use App\Http\Middleware\SabPwaWeb;
    use App\Models\Tenant\Bank;
    use App\Models\Tenant\BankAccount;
    use App\Models\Tenant\Catalogs\CurrencyType;
    use App\Models\Tenant\Company;
    use App\Models\Tenant\Establishment;
    use App\Models\Tenant\Person;
    use Carbon\Carbon;
    use Illuminate\Contracts\View\Factory;
    use Illuminate\Database\Query\Builder;
    use Illuminate\Foundation\Application;
    use Illuminate\Http\Request;
    use Illuminate\Http\Response;
    use Illuminate\Routing\Controller;
    use Illuminate\Support\Collection;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Str;
    use Illuminate\View\View;
    use Modules\Expense\Exports\ExpenseExport;
    use Modules\Expense\Http\Requests\BankLoanRequest;
    use Modules\Expense\Http\Resources\BankLoanCollection;
    use Modules\Expense\Http\Resources\BankLoanResource;
    use Modules\Expense\Models\BankLoan;
    use Modules\Expense\Models\BankLoanReason;
    use Modules\Expense\Models\BankLoanType;
    use Modules\Expense\Models\ExpenseMethodType;
    use Modules\Finance\Traits\FinanceTrait;
    use Symfony\Component\HttpFoundation\BinaryFileResponse;
    use Throwable;

    /**
     * Class BankLoanController
     *
     * @mixin Controller
     * @package Modules\Expense\Http\Controllers
     */
    class BankLoanController extends Controller
    {
        use FinanceTrait;

        /**
         * @return Factory|Application|View
         */
        public function index()
        {
            return view('expense::bank_loans.index');
        }

        /**
         * @param null $id
         *
         * @return Factory|Application|View
         */
        public function create($id = null)
        {
            return view('expense::bank_loans.form', compact('id'));
        }

        /**
         * @return string[]
         */
        public function columns()
        {
            return [
                'date_of_issue' => 'Fecha de emisión',
                'number' => 'Número',
            ];
        }

        /**
         * @param Request $request
         *
         * @return BankLoanCollection
         */
        public function records(Request $request)
        {
            $request->validate(['column' => 'required|in:number,date_of_issue', 'value' => 'nullable|string|max:75']);
            if (SabPwaWeb::requested($request)) {
                $records = SabPwaBankLoans::records($request)->select(['id', 'date_of_issue', 'number', 'bank', 'currency_type_id',
                    'state_type_id', 'total', 'created_at', 'updated_at'])
                    ->where($request->column, 'like', "%{$request->value}%")->latest();
                return new BankLoanCollection($records->paginate(config('tenant.items_per_page')));
            }
            $records = BankLoan::
            where($request->column, 'like', "%{$request->value}%")
                ->whereTypeUser()
                ->latest();
            return new BankLoanCollection($records->paginate(config('tenant.items_per_page')));
        }

        /**
         * @return array
         */
        public function tables()
        {
            if (SabPwaWeb::requested(request())) {
                $branch = auth()->user()->establishment_id;
                abort_unless($branch, 403);
                $accounts = SabPwaBankLoans::accounts($branch)->with('bank')->get();
                $methods = $accounts->map(fn ($row) => [
                    'id' => $row->id, 'currency_type_id' => $row->currency_type_id,
                    'description' => $row->bank->description.' - '.$row->currency_type_id.' - '.$row->description,
                ]);
                return [
                    'accounts' => $accounts->map(fn ($row) => $row->only(['id', 'bank_id', 'currency_type_id', 'description'])),
                    'banks' => $accounts->pluck('bank')->unique('id')->values()->map->only(['id', 'description']),
                    'establishment' => Establishment::withMyEstablishment()->firstOrFail()->only(['id', 'description']),
                    'currency_types' => CurrencyType::whereActive()->whereIn('id', $accounts->pluck('currency_type_id'))->get(),
                    'bank_loan_types' => BankLoanType::all(), 'bank_loan_reasons' => BankLoanReason::all(),
                    'bank_loan_method_types' => $methods, 'payment_destinations' => $methods,
                ];
            }
            /** @var Collection $currenys */
            $currenys = collect([]);
            $allAccounts = collect([]);
            $banks = Bank::where('active', 1)
                ->whereHas('bank_accounts')
                ->get()
                ->transform(function (Bank $row) use (&$currenys,&$allAccounts) {
                    $data = $row->toArray();
                    $accounts = $row->bank_accounts;

                    $data['accounts'] = $accounts;
                    /** @var Collection $col */
                    $currency_types = $accounts->pluck('currency_type_id');
                    $data['currency_types'] = $currency_types;
                    $temp = [];
                    /** @var BankAccount $bank_accounts */
                    foreach ($accounts as $bank_accounts) {
                        $currenys->push($bank_accounts->currency_type_id);
                        $allAccounts->push($bank_accounts);
                        // $temp[] = $currency;
                    }

                    // $data['description'] .= " - " . implode(' - ', $temp);
                    return $data;
                });
            $establishment = Establishment::WithMyEstablishment()->first();
            $currency_types = CurrencyType::whereActive()->whereIn('id', $currenys)->get();
            $bank_loan_types = BankLoanType::get();
            $bank_loan_method_types = ExpenseMethodType::all(); // Por hacer
            $bank_loan_reasons = BankLoanReason::all();
            $payment_destinations = $this->getBankAccounts();
            $bank_loan_method_types = $payment_destinations;
            $accounts = $allAccounts;
            return compact(
                'accounts',
                'establishment',
                'currency_types',
                'banks',
                'bank_loan_types',
                'bank_loan_method_types',
                'bank_loan_reasons',
                'payment_destinations');
        }

        /**
         * @param $table
         *
         * @return Person[]|array|\Illuminate\Database\Eloquent\Builder[]|\Illuminate\Database\Eloquent\Collection|Builder[]|Collection
         */
        public function table($table)
        {
            switch ($table) {
                case 'banks':
                    return Bank::where('active',1)->orderBy('description')->get()->transform(function (Bank $row){
                        return $row->toArray();
                });
                    break;
                case 'suppliers':
                    $suppliers = Person::whereType('suppliers')->orderBy('name')->get()->transform(function ($row) {
                        return [
                            'id' => $row->id,
                            'description' => $row->number . ' - ' . $row->name,
                            'name' => $row->name,
                            'number' => $row->number,
                            'identity_document_type_id' => $row->identity_document_type_id,
                            'identity_document_type_code' => $row->identity_document_type->code
                        ];
                    });
                    return $suppliers;
                    break;
                default:
                    return [];
                    break;
            }
        }

        /**
         * @param $id
         *
         * @return BankLoanResource
         */
        public function record($id)
        {
            if (SabPwaWeb::requested(request())) {
                $loan = SabPwaBankLoans::records(request())->with(['fee', 'items'])->findOrFail($id);
                $data = $loan->only(['id', 'number', 'currency_type_id', 'total', 'total_interest', 'total_ingress']);
                $data['fee'] = $loan->fee->map->only(['date', 'amount', 'currency_type_id']);
                $data['items'] = $loan->items->map->only(['description', 'total', 'total_ingress', 'total_interest']);
                return ['data' => $data];
            }
            $record = new BankLoanResource(BankLoan::findOrFail($id));
            return $record;
        }

        /**
         * @param BankLoanRequest $request
         *
         * @return array
         * @throws Throwable
         */
        public function store(BankLoanRequest $request)
        {
             // dd($request->all());
            $data = self::merge_inputs($request);


            $loan = DB::connection('tenant')->transaction(function () use ($data) {
                // $doc = BankLoan::create($data);
                $doc = SabPwaWeb::requested(request()) ? BankLoan::create($data)
                    : BankLoan::updateOrCreate(['id' => $data['id']], $data);
                $doc->items()->delete();
                foreach ($data['items'] as $row) {
                    $doc->items()->create($row);
                }
                $this->deleteAllPayments($doc->payments);
                foreach ($data['payments'] as $row) {
                    if (isset($row['payment_method_type_id'])) {
                        \App\Models\Tenant\PaymentMethodType::assertActiveForPayment($row['payment_method_type_id']);
                    }
                    $record_payment = $doc->payments()->create($row);

                    if (isset($row['bank_loan_method_type_id']) && $row['bank_loan_method_type_id'] == 1) {
                        $row['payment_destination_id'] = 'cash';
                    }
                    $this->createGlobalPayment($record_payment, $row);
                }
                // The edit form sends the complete installment schedule. Replace
                // its rows atomically so saving a loan does not duplicate fees.
                $doc->fee()->delete();
                foreach($data['fee'] as $row){
                    $row['data'] = $row['date'] ?? $doc->date_of_issue;
                    $row['currency_type_id'] = $row['currency_type_id'] ?? $doc->currency_type_id;
                    $doc->fee()->create($row);
                }
                return $doc;
            });
            return [
                'success' => true,
                'data' => [
                    'id' => $loan->id,
                ],
            ];
        }

        /**
         * @param $inputs
         *
         * @return mixed
         */
        public static function merge_inputs(BankLoanRequest $inputs)
        {
            $company = Company::active();
            $bank = $inputs->bank_id;
            if($inputs->has('bank_account_id') && $bank=== null){
                $bankAccount = BankAccount::find($inputs->bank_account_id);
                $bank = $bankAccount->bank_id;
            }
            $values = [
                'user_id' => auth()->id(),
                'state_type_id' => $inputs['id'] ? $inputs['state_type_id'] : '05',
                'fiscal_environment' => $company->fiscal_environment,
                'external_id' => $inputs['id'] ? $inputs['external_id'] : Str::uuid()->toString(),
                'bank' => BankInput::set($bank),
                'bank_id'=>$bank
            ];
            $inputs->merge($values);
            return $inputs->all();
        }

        /**
         * @param $record
         *
         * @return array
         */
        public function voided($record)
        {
            try {
                $expense = BankLoan::findOrFail($record);
                $expense->state_type_id = 11;
                $expense->save();
                return [
                    'success' => true,
                    'data' => [
                        'id' => $expense->id,
                    ],
                    'message' => 'Credito bancario anulado exitosamente',
                ];
            } catch (\Exception $e) {
                return [
                    'success' => false,
                    'data' => [
                        'id' => $record,
                    ],
                    'message' => 'Falló al anular',
                ];
            }
        }

        /**
         * @param Request $request
         *
         * @return Response|BinaryFileResponse
         */
        public function excel(Request $request)
        {
            $records = BankLoan::where($request->column, 'like', "%{$request->value}%")
                ->whereTypeUser()
                ->latest()
                ->get();
            // dd($records);
            $establishment = auth()->user()->establishment;
            $balance = new ExpenseExport();
            $balance
                ->records($records)
                ->establishment($establishment);
            // return $balance->View();
            return $balance->download('Expense_' . Carbon::now() . '.xlsx');
        }
    }
// ######## FIN MODALIDAD DE EMISIÓN FISCAL ########
