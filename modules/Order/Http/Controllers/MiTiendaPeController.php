<?php


    namespace Modules\Order\Http\Controllers;


    use App\Http\Controllers\Controller;
    use App\Models\Tenant\Catalogs\CurrencyType;
    use App\Models\Tenant\Catalogs\DocumentType;
    use App\Models\Tenant\Establishment;
    use App\Models\Tenant\Series;
    use App\Services\SeriesResolver;
    use Exception;
    use Illuminate\Http\Request;
    use Maatwebsite\Excel\Excel;
    use Modules\Finance\Traits\FinanceTrait;
    use Modules\Order\Imports\MiTiendaPeImport;
    use Modules\Order\Models\ConfigurationMiTiendaPe;
    use phpDocumentor\Pipeline\Stage\Compile;

    class MiTiendaPeController extends Controller
    {
        use FinanceTrait;

        public function import(Request $request)
        {
            if ($request->hasFile('file')) {
                try {
                    $import = new MiTiendaPeImport();
                    $import->import($request->file('file'), null, Excel::XLSX);
                    $data = $import->getData();
                    $content = $import->getProcess();
                    return [
                        'success' => true,
                        'message' => __('app.actions.upload.success'),
                        'data' => $data,
                        // 'content' => $content,
                    ];
                } catch (Exception $e) {
                    return [
                        'success' => false,
                        'message' => $e->getMessage()
                    ];
                }
            }
            return [
                'success' => false,
                'message' => __('app.actions.upload.error'),
            ];
        }

        public function index()
        {
            // use App\Models\Tenant\Establishment;
            $establishments = Establishment::query()
                ->when(\App\Http\Middleware\SabPwaWeb::requested(request()),
                    fn ($query) => $query->whereKey(auth()->user()->establishment_id))
                ->get()->transform(function (Establishment $row) {
                return [
                    'id' => $row->id,
                    'name' => $row->description
                ];
            });
            return view('order::mi_tienda_pe.index', compact('establishments'));
        }

        public function store(Request $request)
        {
            $configurationMiTienda = ConfigurationMiTiendaPe::first();
            if (empty($configurationMiTienda)) {
                $configurationMiTienda = new ConfigurationMiTiendaPe();
            }
            $configurationMiTienda->fill($request->all())->push();
            return compact('configurationMiTienda');
        }

        public function getData(Request $request)
        {
            $configurationMiTienda = ConfigurationMiTiendaPe::first();
            if (empty($configurationMiTienda)) {
                $configurationMiTienda = new ConfigurationMiTiendaPe();
            }


            if (\App\Http\Middleware\SabPwaWeb::requested($request)
                && $configurationMiTienda->establishment_id !== null
                && (int) $configurationMiTienda->establishment_id !== (int) auth()->user()->establishment_id) {
                $configurationMiTienda = new ConfigurationMiTiendaPe();
            }

            $seriesInvoice = app(SeriesResolver::class)->applyContext(Series::where([
                'establishment_id' => $configurationMiTienda->establishment_id,
                'document_type_id' => '01',
            ]))->get();
            $currencys = CurrencyType::where('active', 1)->get();
            $payment_destinations = [];
            $payment_destinations_temp = $this->getPaymentDestinations()->transform(function ($row) use (&$payment_destinations) {
                if ($row['id'] !== 'cash' && (!\App\Http\Middleware\SabPwaWeb::requested(request())
                    || (int) $row['establishment_id'] === (int) auth()->user()->establishment_id)) {
                    $payment_destinations[] = $row;
                }
                return $row;
            });
            $configurationMiTienda = $configurationMiTienda->toArray() + ['establishment_id' => null];


            $data = [

                'series_order' => [],
                'series_document_ft' => $seriesInvoice,
                'payment_destinations' => $payment_destinations,
                'currency_types' => $currencys,

            ];
            return compact('configurationMiTienda', 'data');
        }

        public function tables(Request $request)
        {

            $seriesInvoice = app(SeriesResolver::class)->applyContext(Series::where([
                'establishment_id' => $request->establishment_id,
                'document_type_id' => '01',
            ]))->get();
            $currencys = CurrencyType::where('active', 1)->get();
            $payment_destinations = [];
            $payment_destinations_temp = $this->getPaymentDestinations()->transform(function ($row) use (&$payment_destinations) {
                if ($row['id'] !== 'cash' && (!\App\Http\Middleware\SabPwaWeb::requested(request())
                    || (int) $row['establishment_id'] === (int) auth()->user()->establishment_id)) {
                    $payment_destinations[] = $row;
                }
                return $row;
            });


            $data = [

                'series_order' => [],
                'series_document_ft' => $seriesInvoice,
                'payment_destinations' => $payment_destinations,
                'currency_types' => $currencys,

            ];

            return compact('data');


        }


    }
