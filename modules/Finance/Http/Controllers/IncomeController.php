<?php
// ######## INICIO MODALIDAD DE EMISIÓN FISCAL ########

namespace Modules\Finance\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use App\Http\Middleware\SabPwaIncome;
use App\Http\Middleware\SabPwaWeb;
use Modules\Finance\Models\Income;
use Modules\Finance\Models\IncomeReason;
use Modules\Finance\Models\IncomePayment;
use Modules\Finance\Models\IncomeType;
use Modules\Finance\Models\IncomeMethodType;
use Modules\Finance\Models\IncomeItem;
use Modules\Finance\Http\Resources\IncomeCollection;
use Modules\Finance\Http\Resources\IncomeResource;
use Modules\Finance\Http\Requests\IncomeRequest;
use Illuminate\Support\Str;
use App\Models\Tenant\Person;
use App\Models\Tenant\PaymentMethodType;
use App\Models\Tenant\Catalogs\CurrencyType;
use App\CoreFacturalo\Requests\Inputs\Common\PersonInput;
use App\Models\Tenant\Establishment;
use Illuminate\Support\Facades\DB;
use App\Models\Tenant\Company;
use Modules\Finance\Traits\FinanceTrait; 
use App\CoreFacturalo\Helpers\Functions\GeneralPdfHelper;
use App\CoreFacturalo\Helpers\Storage\StorageDocument;
use Exception;


class IncomeController extends Controller
{

    use FinanceTrait, StorageDocument;

    public function index()
    {
        return view('finance::income.index');
    }


    public function create()
    {
        return view('finance::income.form');
    }

    public function columns()
    {
        return [
            'number' => 'Número',
            'date_of_issue' => 'Fecha de emisión',
        ];
    }


    public function records(Request $request)
    {
        $request->mergeIfMissing(['column' => 'number']);
        $request->validate(['column' => 'required|in:number,date_of_issue', 'value' => 'nullable|string|max:80']);
        if (SabPwaWeb::requested($request)) {
            $records = SabPwaIncome::visible($request)->with(['income_type','income_reason'])
                ->where($request->column, 'like', "%{$request->value}%")->latest();
            return new IncomeCollection($records->paginate(config('tenant.items_per_page')));
        }
        $records = Income::where($request->column, 'like', "%{$request->value}%")
                            ->whereTypeUser()
                            ->latest();

        return new IncomeCollection($records->paginate(config('tenant.items_per_page')));
    }

    public function tables()
    {
        $establishment = Establishment::where('id', auth()->user()->establishment_id)->first();
        $currency_types = CurrencyType::whereActive()->get();
        $income_types = IncomeType::get();
        $payment_method_types = PaymentMethodType::getActiveReceiptMethods();
        $income_reasons = IncomeReason::all();
        $payment_destinations = $this->getPaymentDestinations();

        return compact('establishment','currency_types', 'income_types', 'payment_method_types', 'income_reasons', 'payment_destinations');
    }



    public function record($id)
    {
        if (SabPwaWeb::requested(request())) {
            $income = SabPwaIncome::visible(request())->with(['items', 'payments.global_payment'])->findOrFail($id);
            $data = $income->only(['id', 'number', 'external_id', 'currency_type_id', 'total', 'customer']);
            $data['items'] = $income->items->map->only(['description', 'total']);
            $data['payments'] = $income->payments->map(fn ($payment) => [
                'payment' => $payment->payment, 'currency_type_id' => $payment->currency_type_id,
                'cash' => $payment->global_payment?->destination_type === \App\Models\Tenant\Cash::class
                    && $payment->global_payment->user_id === auth()->id(),
            ]);
            return ['data' => $data];
        }
        $record = new IncomeResource(Income::findOrFail($id));

        return $record;
    }

    public function store(IncomeRequest $request)
    {

        $pwa = SabPwaWeb::requested($request);
        $income = DB::connection('tenant')->transaction(function () use ($request, $pwa) {
            if ($pwa) {
                $user = $request->user('web');
                \App\Models\Tenant\Cash::where('user_id', $user->id)->where('state', true)->lockForUpdate()->firstOrFail();
                Company::active()->lockForUpdate()->firstOrFail();
            }
            $data = self::merge_inputs($request);
            $doc = Income::create($data);

            foreach ($data['items'] as $row)
            {
                $doc->items()->create($row);
            }

            $appliedTotal = \App\Support\Exact\Decimal::of(0);
            foreach ($data['payments'] as $row)
            {
                // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
                $amounts = \App\Services\Payments\ReceiptAmounts::forMethod($row['payment_method_type_id'] ?? null, $doc->currency_type_id, $doc->exchange_rate_sale, $row);
                $record_payment = $doc->payments()->make(array_replace($row, $amounts));
                $record_payment->calculation_snapshot = $amounts['calculation_snapshot'];
                $record_payment->save();
                $appliedTotal = $appliedTotal->plus(\App\Support\Exact\Decimal::readRequired($record_payment, 'payment'));
                // ######## FIN MONEDA DEL MEDIO DE COBRO ########
                $this->createGlobalPayment($record_payment, $row);
            }
            if (!$appliedTotal->isEqualTo(\App\Support\Exact\Decimal::represent($doc->exactValue('total'), 2))) {
                \App\Services\Payments\Classification::error('payments', 'Los importes aplicados deben coincidir con el total del ingreso.');
            }

            $this->setFilename($doc);
            $this->createPdf($doc);

            return $doc;
        });

        return [
            'success' => true,
            'data' => [
                'id' => $income->id,
            ],
        ];
    }

        
    /**
     * 
     * Imprimir ingreso
     *
     * @param  string $external_id
     * @param  string $format
     * @return mixed
     */
    public function toPrint($external_id, $format = 'a4') 
    {
        if (SabPwaWeb::requested(request())) {
            $income = SabPwaIncome::visible(request())->with(['items', 'payments'])->where('external_id', $external_id)->firstOrFail();
            return response(GeneralPdfHelper::getBasicPdf('income', $income, 'a4'), 200,
                ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="Ingreso.pdf"']);
        }
        $record = Income::where('external_id', $external_id)->first();

        if (!$record) throw new Exception("El código {$external_id} es inválido, no se encontro el registro relacionado");

        // si no tienen nombre de archivo, se regulariza
        if(!$record->filename) $this->setFilename($record);

        $this->createPdf($record, $format, $record->filename);

        return GeneralPdfHelper::getPreviewTempPdf('income', $this->getStorage($record->filename, 'income'));
    }

    
    /**
     * 
     * Asignar nombre de archivo
     *
     * @param  Income $income
     * @return void
     */
    private function setFilename(Income $income)
    {
        $income->filename = GeneralPdfHelper::getNumberIdFilename($income->id, $income->number);
        $income->save();
    }

        
    /**
     * 
     * Crear pdf para ingresos
     *
     * @param  Income $income
     * @param  string $format_pdf
     * @return void
     */
    public function createPdf(Income $income, $format_pdf = 'a4') 
    {
        $file_content = GeneralPdfHelper::getBasicPdf('income', $income, $format_pdf);

        $this->uploadStorage($income->filename, $file_content, 'income');
    }


    public static function merge_inputs($inputs)
    {

        $company = Company::active();

        $values = [
            'user_id' => auth()->id(),
            'number' => $inputs['id'] ? $inputs['number'] : self::newNumber($company->fiscal_environment),
            'state_type_id' => '05',
            'fiscal_environment' => $company->fiscal_environment,
            'external_id' => Str::uuid()->toString(),
        ];

        $inputs->merge($values);

        return $inputs->all();
    }

    private static function newNumber($fiscal_environment){

        $number = Income::select('number')
                            ->where('fiscal_environment', $fiscal_environment)
                            ->max('number');

        return ($number) ? (int)$number+1 : 1;

    }

    public function table($table)
    {
        switch ($table) {
            case 'suppliers':

                $suppliers = Person::whereType('suppliers')->orderBy('name')->get()->transform(function($row) {
                    return [
                        'id' => $row->id,
                        'description' => $row->number.' - '.$row->name,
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

    public function voided($id)
    {

        $income = Income::findOrFail($id);
        $income->state_type_id = 11;
        $income->save();

        return [
            'success' => true, 
            'message' => 'Ingreso anulado exitosamente',
        ];
    }


}
// ######## FIN MODALIDAD DE EMISIÓN FISCAL ########
