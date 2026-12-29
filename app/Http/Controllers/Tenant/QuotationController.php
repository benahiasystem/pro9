<?php

namespace App\Http\Controllers\Tenant;

use App\CoreFacturalo\Helpers\Storage\StorageDocument;
use App\CoreFacturalo\Requests\Inputs\Common\EstablishmentInput;
use App\CoreFacturalo\Requests\Inputs\Common\PersonInput;
use App\CoreFacturalo\Template;
use App\Http\Controllers\Controller;
use App\Http\Controllers\SearchItemController;
use App\Http\Requests\Tenant\QuotationRequest;
use App\Http\Resources\Tenant\QuotationCollection;
use App\Http\Resources\Tenant\QuotationResource;
use App\Mail\Tenant\QuotationEmail;
use App\Models\Tenant\Catalogs\AffectationIgvType;
use App\Models\Tenant\Catalogs\AttributeType;
use App\Models\Tenant\Catalogs\ChargeDiscountType;
use App\Models\Tenant\Catalogs\CurrencyType;
use App\Models\Tenant\Catalogs\DocumentType;
use App\Models\Tenant\Catalogs\OperationType;
use App\Models\Tenant\Catalogs\PriceType;
use App\Models\Tenant\Company;
use App\Models\Tenant\Configuration;
use App\Models\Tenant\Establishment;
use App\Models\Tenant\Item;
use App\Models\Tenant\PaymentMethodType;
use App\Models\Tenant\Person;
use App\Models\Tenant\Quotation;
use App\Models\Tenant\Series;
use App\Services\SeriesResolver;
use App\Models\Tenant\StateType;
use App\Models\Tenant\User;
use App\Models\Tenant\Warehouse;
use App\Traits\OfflineTrait;
use Exception;
use Illuminate\Http\Request;
use App\Http\Middleware\{SabPwaWeb, SabPwaQuotations};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Modules\Finance\Traits\FinanceTrait;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\HTMLParserMode;
use App\Support\Pdf\Mpdf;
use Modules\Inventory\Models\Warehouse as ModuleWarehouse;


class QuotationController extends Controller
{

    use FinanceTrait;
    use OfflineTrait;
    use StorageDocument;

    protected $quotation;
    protected $company;

    public function index()
    {
        $company = Company::select('fiscal_environment')->first();
        $company_environment = $company->fiscal_environment;
        $generate_order_note_from_quotation = Configuration::getRecordIndividualColumn('generate_order_note_from_quotation');

        return view('tenant.quotations.index', compact('company_environment', 'generate_order_note_from_quotation'));
    }


    public function create($id = null, $type = null)
    {
        $resourceId = null;
        $saleOpportunityId = null;

        if ($id && is_numeric($id)) {
            if ($type === 'sale_opportunity') {
                $saleOpportunityId = (int) $id;
            } else {
                // Siempre asignar el id de edición; el endpoint record valida existencia.
                // (Antes Quotation::find podía dejar resourceId null y el form abría vacío como "nueva".)
                $resourceId = (int) $id;
            }
        }

        return view('tenant.quotations.form', compact('saleOpportunityId', 'resourceId'));
    }

    public function edit($id)
    {
        $resourceId = $id;
        return view('tenant.quotations.form_edit', compact('resourceId'));
    }

    public function columns()
    {
        return [
            'customer' => 'Cliente',
            'date_of_issue' => 'Fecha de emisión',
            'delivery_date' => 'Fecha de entrega',
            'user_name' => 'Registrado por',
            'seller_name' => 'Vendedor',
            'referential_information' => 'Inf.Referencial',
            'number' => 'Número',
            'observations' => 'Observaciones',
        ];
    }

    public function filter()
    {
        // Mismos estados editables/filtrables que oportunidades de venta (patrón del sistema)
        $state_types = StateType::whereIn('id', ['01', '05', '09', '11'])->get();

        return compact('state_types');
    }

    public function records(Request $request)
    {
        // dd($request->all());
        $records = $this->getRecords($request);

        return new QuotationCollection($records->paginate(config('tenant.items_per_page')));
    }

    private function getRecords($request)
    {
        $column = $request->input('column');
        $value = $request->input('value');
        $query = SabPwaWeb::requested($request) ? SabPwaQuotations::visible($request) : Quotation::query();

        $form = json_decode($request->form ?: '{}');
        // Vista unificada por defecto: empresa + tienda virtual (distinción vía source / badges)
        $source = $form->source ?? 'all';

        if ($source === 'ecommerce') {
            $query->whereSourceEcommerce();
        } elseif ($source === 'admin') {
            $query->whereSourceAdmin();
        }
        // source === 'all' → sin filtro de origen

        if ($column === 'user_name') {
            $query->whereHas('user', function ($q) use ($value) {
                $q->where('name', 'like', "%{$value}%");
            })
                ->whereTypeUser();
        } else if ($column === 'customer') {
            $query->whereHas('person', function ($q) use ($value) {
                $q->where('name', 'like', "%{$value}%")
                    ->orWhere('number', 'like', "%{$value}%");
            })
                ->whereTypeUser();

        } else if ($column === 'seller_name') {
            $query->whereHas('seller', function ($q) use ($value) {
                $q->where('name', 'like', "%{$value}%");
            });
        } else if ($column === 'observations') {
            if (!is_null($value) && $value !== '') {
                $query->where('description', 'like', "%{$value}%");
            }
        } else if ($column === 'number') {
            if (!is_null($value) && $value !== '') {
                $query->where(function ($q) use ($value) {
                    $q->where('id', $value)
                        ->orWhere('number', $value);
                });
            }
        } else {
            $query->where($column, 'like', "%{$value}%")
                ->whereTypeUser();
        }

        $records = $query->latest();

        if (! empty($form->date_start) && ! empty($form->date_end)) {
            $records = $records->whereBetween('date_of_issue', [$form->date_start, $form->date_end]);
        }

        $state_type_id = $form->state_type_id ?? null;
        if ($state_type_id) $records->where('state_type_id', $state_type_id);

        return $records;
    }

    public function searchCustomers(Request $request)
    {

        $customers = SabPwaWeb::requested($request) ? SabPwaQuotations::customers()
            : Person::whereType('customers')->whereIsEnabled();
        $customers->orderBy('name');
        if ($request->has('customer_id')) {
            $customers->where('id', $request->customer_id);
        } else {
            $customers->where(fn ($q) => $q->where('number', 'like', "%{$request->input}%")
                ->orWhere('name', 'like', "%{$request->input}%"));
        }
        $customers = $customers->get()->transform(function ($row) {
            /** @var Person $row */
            return $row->getCollectionData();
            /* Se ha movido al modelo */
            return [
                'id' => $row->id,
                'description' => $row->number . ' - ' . $row->name,
                'name' => $row->name,
                'number' => $row->number,
                'identity_document_type_id' => $row->identity_document_type_id,
                'identity_document_type_code' => $row->identity_document_type->code,
                'addresses' => $row->addresses,
                'address' => $row->address,
            ];
        });
        return compact('customers');
    }


    public function tables()
    {

        $customers = $this->table('customers');
        $establishments = Establishment::where('id', auth()->user()->establishment_id)->get();
        $currency_types = CurrencyType::whereActive()->get();
        // $document_types_invoice = DocumentType::whereIn('id', ['01', '03'])->get();
        $discount_types = ChargeDiscountType::whereType('discount')->whereLevel('item')->get();
        $charge_types = ChargeDiscountType::whereType('charge')->whereLevel('item')->get();
        $company = Company::active();
        if (SabPwaWeb::requested(request())) {
            $company = $company->only(['id', 'name', 'number', 'logo', 'logo_dark', 'trade_name']);
        }
        $document_type_03_filter = config('tenant.document_type_03_filter');
        $payment_method_types = PaymentMethodType::active()->orderBy('id', 'desc')->get();
        $payment_destinations = $this->getPaymentDestinations();
        $configuration = Configuration::select('destination_sale')->first();
        $enabled_discount_global = Configuration::isGlobalDiscountEnabled();
        // ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES
        $global_discount_types = ChargeDiscountType::getGlobalDiscounts();
        // ######### FIN CAMBIO CATÁLOGOS DE NOMBRES
        /*
        carlomagno83/facturadorpro4#233

        $sellers = User::without(['establishment'])
            ->whereIn('type', ['seller'])
            ->orWhere('id', auth()->user()->id)
            ->get();
        */
        $sellers = User::GetSellers(false)->get()
            ->each(fn (User $seller) => $seller->makeHidden(['api_token', 'password']));
        if (SabPwaWeb::requested(request())) {
            $sellers = $sellers->where('establishment_id', auth()->user()->establishment_id)
                ->map(fn (User $seller) => $seller->only(['id', 'name']))->values();
        }
        $seller_id = auth()->user()->id;

        return compact('customers','enabled_discount_global' ,'establishments','global_discount_types',  'currency_types', 'discount_types', 'charge_types', 'configuration',
            'company', 'document_type_03_filter', 'payment_method_types', 'payment_destinations', 'sellers', 'seller_id');

    }


    public function option_tables()
    {
        $establishment = Establishment::where('id', auth()->user()->establishment_id)->first();
        // Series filtradas por contexto (oculta dedicadas / restringe al grupo activo). Ver SeriesResolver.
        $series = app(SeriesResolver::class)
            ->applyContext(Series::where('establishment_id', $establishment->id))
            ->get();
        // ########## INICIO CAMBIO SOLO FACTURAS Y NOTAS DE VENTA
        $document_types_invoice = DocumentType::whereIn('id', ['01'])->get();
        // ######### FIN CAMBIO SOLO FACTURAS Y NOTAS DE VENTA
        // $payment_method_types = PaymentMethodType::all();
        $payment_method_types = PaymentMethodType::getPaymentMethodTypes();
        $payment_destinations = $this->getPaymentDestinations();
        // $sellers = User::GetSellers(true)->get();
        $sellers = User::where('establishment_id', auth()->user()->establishment_id)->whereIn('type', ['seller', 'admin'])->orWhere('id', auth()->user()->id)->get()
            ->each(fn (User $seller) => $seller->makeHidden(['api_token', 'password']));
        if (SabPwaWeb::requested(request())) {
            $sellers = $sellers->where('establishment_id', auth()->user()->establishment_id)
                ->map(fn (User $seller) => $seller->only(['id', 'name']))->values();
        }

        return compact('series', 'document_types_invoice', 'payment_method_types', 'payment_destinations', 'sellers');
    }

    public function item_tables()
    {
        // $items = $this->table('items');
        $items = SearchItemController::getItemsToQuotation();
        $categories = [];
        $affectation_igv_types = AffectationIgvType::whereActive()->get();
        $price_types = PriceType::whereActive()->get();
        $discount_types = ChargeDiscountType::whereType('discount')->whereLevel('item')->get();
        $charge_types = ChargeDiscountType::whereType('charge')->whereLevel('item')->get();
        $attribute_types = AttributeType::whereActive()->orderByDescription()->get();
        $is_client = $this->getIsClient();
        $operation_types = OperationType::whereActive()->get();

        return compact(
            'items',
            'categories',
            'operation_types',
            'affectation_igv_types',
            'price_types',
            'discount_types',
            'charge_types',
            'attribute_types',
            'is_client'
        );
    }

    public function record($id)
    {
        $record = new QuotationResource(Quotation::findOrFail($id));

        return $record;
    }

    public function record2($id)
    {
        $record = new QuotationResource(Quotation::findOrFail($id));

        return $record;
    }


    public function getFullDescription($row)
    {

        $desc = ($row->internal_id) ? $row->internal_id . ' - ' . $row->description : $row->description;
        $category = ($row->category) ? " - {$row->category->name}" : "";
        $brand = ($row->brand) ? " - {$row->brand->name}" : "";

        $desc = "{$desc} {$category} {$brand}";

        return $desc;
    }

    public function store(QuotationRequest $request)
    {
        DB::connection('tenant')->transaction(function () use ($request) {

            $data = $this->mergeData($request);
            $data['terms_condition'] = $this->getTermsCondition();

            $rates = app(\App\Services\ExchangeRates\SalesExchangeRateService::class);
            $claim = $rates->apply($data, true);
            $this->quotation = Quotation::create($data);
            $rates->link($this->quotation, $claim);

            // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
            if ($data['items']) {
                \App\Support\Exact\CommercialCalculation::defer($this->quotation, function () use ($data) {
                    foreach ($data['items'] as $row) $this->quotation->items()->create($row);
                });
            }
            // ######## FIN MONEDA DEL MEDIO DE COBRO ########

            $this->savePayments($this->quotation, $data['payments']);

            $this->setFilename();
            $this->createPdf($this->quotation, "a4", $this->quotation->filename);

        });

        return [
            'success' => true,
            'data' => [
                'id' => $this->quotation->id,
                'number_full' => $this->quotation->number_full,
            ],
        ];
    }

    public function update(QuotationRequest $request)
    {

        DB::connection('tenant')->transaction(function () use ($request) {
            // $data = $this->mergeData($request);
            // return $request['id'];
            $configuration = Configuration::select('terms_condition')->first();
            $request['terms_condition'] = $this->getTermsCondition();

            // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
            $pwa = SabPwaWeb::requested($request);
            $query = $pwa ? SabPwaQuotations::visible($request) : Quotation::withoutEagerLoads();
            $this->quotation = $query->lockForUpdate()->findOrFail($request['id']);
            if ($pwa) {
                abort_if($this->quotation->state_type_id === '11' || $this->quotation->isFromEcommerce()
                    || $this->quotation->documents()->exists() || $this->quotation->sale_notes()->exists()
                    || $this->quotation->payments()->exists(), 409);
            }
            $previousCurrency = $this->quotation->currency_type_id;
            // ######## FIN MONEDA DEL MEDIO DE COBRO ########
            if ($this->quotation->sales_rate_claim_id) {
                $request->merge(['exchange_rate_sale'=>$this->quotation->exchange_rate_sale]);
            }
            $this->quotation->fill($request->all());
            $this->quotation->customer = PersonInput::set($request['customer_id'], isset($request['customer_address_id']) ? $request['customer_address_id'] : null);
            $this->syncExistingPayments($this->quotation, $request['payments'], $previousCurrency, $request['items'], $request->boolean('preserve_existing_payments'));

            $this->setFilename();
        });

        return [
            'success' => true,
            'data' => [
                'id' => $this->quotation->id,
            ],
        ];

    }

    public function getTermsCondition()
    {

        $configuration = Configuration::select('terms_condition')->first();

        if ($configuration) {
            return $configuration->terms_condition;
        }

        return null;

    }


    public function duplicate(Request $request)
    {
        // ######## INICIO CALCULOS EXACTOS SAB ########
        $rates = app(\App\Services\ExchangeRates\SalesExchangeRateService::class);
        $reference = $rates->reserveDuplicate(Quotation::withoutEagerLoads()->findOrFail($request->id));
        DB::connection('tenant')->transaction(function () use ($request, $rates, $reference) {
            $obj = Quotation::withoutEagerLoads()->lockForUpdate()->findOrFail($request->id);
            $this->quotation = $obj->replicate(['sales_rate_claim_id']);
            $rates->applyDuplicate($this->quotation, $reference);
            $this->quotation->external_id = Str::uuid()->toString();
            $this->quotation->state_type_id = '01';
            $this->quotation->prepayments = [];
            $this->quotation->total_prepayment = '0';
            $this->quotation->discounts = array_values(array_filter((array) ($obj->discounts ?? []),
                fn ($row) => !in_array(data_get($row, 'discount_type_id'), ['04','05'], true)));
            $this->quotation->save();

            \App\Support\Exact\CommercialCalculation::defer($this->quotation, function () use ($obj, $rates, $reference) {
                foreach ($obj->items()->withoutEagerLoads()->lockForUpdate()->get() as $row) {
                    $new = $row->replicate();
                    $new->quotation_id = $this->quotation->id;
                    $repriced = $reference && $rates->restoreDuplicateInputs($new);
                    $new->save();
                    $snapshot = $row->calculation_snapshot;
                    if ($snapshot && !$repriced) {
                        $new->setExactValues(array_intersect_key($snapshot['values'], array_flip(\App\Support\Exact\Persistence::columns($new))));
                        $new->calculation_snapshot = $snapshot;
                        $new->saveQuietly();
                    }
                }
            });
            $this->quotation->refresh();
            $this->setFilename();
        });
        // ######## FIN CALCULOS EXACTOS SAB ########

        return [
            'success' => true,
            'data' => [
                'id' => $this->quotation->id,
            ],
        ];

    }

    public function anular($id)
    {
        $obj = Quotation::find($id);
        $obj->state_type_id = 11;
        $obj->save();
        return [
            'success' => true,
            'message' => 'Producto anulado con éxito'
        ];
    }

    public function mergeData($inputs)
    {

        $this->company = Company::active();

        $values = [
            'user_id' => auth()->id(),
            'external_id' => Str::uuid()->toString(),
            'customer' => PersonInput::set($inputs['customer_id'], isset($inputs['customer_address_id']) ? $inputs['customer_address_id'] : null),
            'establishment' => EstablishmentInput::set($inputs['establishment_id']),
            'fiscal_environment' => $this->company->fiscal_environment,
            'state_type_id' => '01'
        ];

        $inputs->merge($values);

        return $inputs->all();
    }


    private function setFilename()
    {

        $name = [$this->quotation->prefix, $this->quotation->id, date('Ymd')];
        $this->quotation->filename = join('-', $name);
        $this->quotation->save();

    }


    public function table($table)
    {
        switch ($table) {
            case 'customers':

                $visible = SabPwaWeb::requested(request()) ? SabPwaQuotations::customers()
                    : Person::whereType('customers')->whereIsEnabled();
                $customers = $visible->orderBy('name')->take(20)->get()->transform(function ($row) {
                    /** @var Person $row */
                    return $row->getCollectionData();
                    /** Se ha movido al modelo */
                    return [
                        'id' => $row->id,
                        'description' => $row->number . ' - ' . $row->name,
                        'name' => $row->name,
                        'number' => $row->number,
                        'identity_document_type_id' => $row->identity_document_type_id,
                        'identity_document_type_code' => $row->identity_document_type->code,
                        'addresses' => $row->addresses,
                        'address' => $row->address
                    ];
                });
                return $customers;

                break;

            case 'items':

                return SearchItemController::getItemsToQuotation();

                /*
                $warehouse = Warehouse::where('establishment_id', auth()->user()->establishment_id)->first();

                $items = Item::orderBy('description')->whereIsActive()
                    // ->with(['warehouses' => function($query) use($warehouse){
                    //     return $query->where('warehouse_id', $warehouse->id);
                    // }])
                    ->take(20)->get();

                $this->ReturnItem($items);

                return $items;
                */

                break;
            default:
                return [];

                break;
        }
    }


    /**
     * Realiza la busqueda de producto en cotizacion.
     * @param Request $request
     * @return array
     */
    public function searchItems(Request $request)
    {
        $items = SearchItemController::getItemsToQuotation($request);
        return compact('items');

    }

    /**
     * Normaliza la salida de la colección de items para su consumo en las funciones.
     *
     */
    public function ReturnItem(&$item)
    {
        $configuration = Configuration::first();
        $establishment_id = auth()->user()->establishment_id;
        $warehouse = \Modules\Inventory\Models\Warehouse::where('establishment_id', $establishment_id)->first();

        $item->transform(function ($row) use ($configuration, $warehouse) {
            /** @var \App\Models\Tenant\Item $row */
            return $row->getDataToItemModal($warehouse, false, true);
            /** Se ha movido al modelo*/
            $full_description = $this->getFullDescription($row);
            return [
                'id' => $row->id,
                'full_description' => $full_description,
                'description' => $row->description,
                'currency_type_id' => $row->currency_type_id,
                'model' => $row->model,
                'brand' => $row->brand,
                'currency_type_symbol' => $row->currency_type->symbol,
                'sale_unit_price' => $row->sale_unit_price,
                'purchase_unit_price' => $row->purchase_unit_price,
                'unit_type_id' => $row->unit_type_id,
                'sale_affectation_igv_type_id' => $row->sale_affectation_igv_type_id,
                'purchase_affectation_igv_type_id' => $row->purchase_affectation_igv_type_id,
                'is_set' => (bool)$row->is_set,
                'has_igv' => (bool)$row->has_igv,
                'calculate_quantity' => (bool)$row->calculate_quantity,
                'item_unit_types' => collect($row->item_unit_types)->transform(function ($row) {
                    return [
                        'id' => $row->id,
                        'description' => "{$row->description}",
                        'item_id' => $row->item_id,
                        'unit_type_id' => $row->unit_type_id,
                        'quantity_unit' => $row->quantity_unit,
                        'price1' => $row->price1,
                        'price2' => $row->price2,
                        'price3' => $row->price3,
                        'price_default' => $row->price_default,
                    ];
                }),
                'warehouses' => collect($row->warehouses)->transform(function ($row) {
                    return [
                        'warehouse_id' => $row->warehouse->id,
                        'warehouse_description' => $row->warehouse->description,
                        'stock' => $row->stock,

                    ];
                }),

            ];
        });
    }

    public function searchItemById($id)
    {

        $items = SearchItemController::getItemsToQuotation(null, $id);
        return compact('items');

    }


    public function searchCustomerById($id)
    {
        return $this->searchClientById($id);

    }

    public function download($external_id, $format)
    {
        $quotation = $this->quotationForPdf($external_id);
        $headers = $this->generalPdfResponseFileHeaders($quotation->filename);
        $headers['Content-Disposition'] = \Symfony\Component\HttpFoundation\HeaderUtils::makeDisposition(
            'attachment', \App\Services\Fiscal\DocumentFileName::visible($quotation->filename).'.pdf'
        );
        return response($this->renderPdf($quotation, $format), 200, $headers);
    }

    public function toPrint($external_id, $format)
    {
        $quotation = $this->quotationForPdf($external_id);
        $headers = $this->generalPdfResponseFileHeaders($quotation->filename);
        $headers['Cache-Control'] = 'no-store, no-cache, must-revalidate, max-age=0, post-check=0, pre-check=0';
        $headers['Pragma'] = 'no-cache';
        $headers['Expires'] = 'Sat, 26 Jul 1997 05:00:00 GMT';

        return response($this->renderPdf($quotation, $format), 200, $headers);
    }

    private function quotationForPdf($externalId)
    {
        return DB::connection('tenant')->transaction(function () use ($externalId) {
            $quotation = Quotation::withoutEagerLoads()->where('external_id', $externalId)->lockForUpdate()->first();
            if (!$quotation) throw new Exception("El código {$externalId} es inválido, no se encontro la cotización relacionada");
            $quotation->load(['user', 'fiscal_environment_type', 'state_type', 'currency_type', 'items', 'payments']);
            return $quotation;
        });
    }

    /** Capture the same consistent data used for printing, without writing shared storage. */
    public function emailPdf($externalId): array
    {
        $quotation = $this->quotationForPdf($externalId);
        return ['quotation' => $quotation, 'bytes' => $this->renderPdf($quotation, 'a4')];
    }

    public function createPdf($quotation = null, $format_pdf = null, $filename = null)
    {
        $document = $quotation ?? $this->quotation;
        $this->uploadFile($filename ?? $document->filename, $this->renderPdf($document, $format_pdf), 'quotation');
    }

    protected function renderPdf($quotation, $format_pdf)
    {
        ini_set("pcre.backtrack_limit", "5000000");
        $template = new Template();

        $document = $quotation;
        $company = ($this->company != null) ? $this->company : Company::active();

        $configuration = Configuration::first();

        $establishment_pdf = Establishment::find($document->establishment_id);
        $base_template = $establishment_pdf->template_pdf;

        $isTicket = in_array($format_pdf, ['ticket', 'ticket_80', 'ticket_58'], true);
        if ($isTicket) {
            $base_template = $establishment_pdf->template_ticket_pdf;
        }

        $html = $template->pdf($base_template, "quotation", $company, $document, $isTicket ? 'ticket' : $format_pdf,
            ['quotation_narrow_ticket' => $isTicket]);

        if ($isTicket) {

            $width = $format_pdf === 'ticket_58' ? 56 : 78;
            if ($format_pdf !== 'ticket_58' && config('tenant.enabled_template_ticket_80')) $width = 76;

            $company_name = (strlen($company->name) / 20) * 10;
            $company_address = (strlen($document->establishment->address) / 30) * 10;
            $company_number = $document->establishment->telephone != '' ? '10' : '0';
            $customer_name = strlen($document->customer->name) > '25' ? '10' : '0';
            $customer_address = (strlen($document->customer->address) / 200) * 10;
            $p_order = $document->purchase_order != '' ? '10' : '0';

            $total_exportation = $document->total_exportation != '' ? '10' : '0';
            $total_free = $document->total_free != '' ? '10' : '0';
            $total_unaffected = $document->total_unaffected != '' ? '10' : '0';
            $total_exonerated = $document->total_exonerated != '' ? '10' : '0';
            $total_taxed = $document->total_taxed != '' ? '10' : '0';
            $quantity_rows = count($document->items);
            $payments = $document->payments->count() * 5;
            $discount_global = 0;
            $terms_condition = $document->terms_condition ? 15 : 0;
            $contact = $document->contact ? 15 : 0;

            $document_description = ($document->description) ? count(explode("\n", $document->description)) * 3 : 0;


            foreach ($document->items as $it) {
                if ($it->discounts) {
                    $discount_global = $discount_global + 1;
                }
            }
            $legends = $document->legends != '' ? '10' : '0';

            $pdf = new Mpdf([
                'mode' => 'utf-8',
                'format' => [
                    $width,
                    120 +
                    ($quantity_rows * 8) +
                    ($quantity_rows * 25) +
                    ($discount_global * 3) +
                    $company_name +
                    $company_address +
                    $company_number +
                    $customer_name +
                    $customer_address +
                    $p_order +
                    $legends +
                    $total_exportation +
                    $total_free +
                    $total_unaffected +
                    $payments +
                    $total_exonerated +
                    $terms_condition +
                    $contact +
                    $document_description +
                    $total_taxed],
                'margin_top' => 2,
                'margin_right' => $format_pdf === 'ticket_58' ? 2 : 5,
                'margin_bottom' => 0,
                'margin_left' => $format_pdf === 'ticket_58' ? 2 : 5,
                'default_font' => 'monospace'
            ]);
        } else if ($format_pdf === 'a5') {

            $company_name = (strlen($company->name) / 20) * 10;
            $company_address = (strlen($document->establishment->address) / 30) * 10;
            $company_number = $document->establishment->telephone != '' ? '10' : '0';
            $customer_name = strlen($document->customer->name) > '25' ? '10' : '0';
            $customer_address = (strlen($document->customer->address) / 200) * 10;
            $p_order = $document->purchase_order != '' ? '10' : '0';

            $total_exportation = $document->total_exportation != '' ? '10' : '0';
            $total_free = $document->total_free != '' ? '10' : '0';
            $total_unaffected = $document->total_unaffected != '' ? '10' : '0';
            $total_exonerated = $document->total_exonerated != '' ? '10' : '0';
            $total_taxed = $document->total_taxed != '' ? '10' : '0';
            $quantity_rows = count($document->items);
            $discount_global = 0;
            foreach ($document->items as $it) {
                if ($it->discounts) {
                    $discount_global = $discount_global + 1;
                }
            }
            $legends = $document->legends != '' ? '10' : '0';


            $alto = ($quantity_rows * 8) +
                ($discount_global * 3) +
                $company_name +
                $company_address +
                $company_number +
                $customer_name +
                $customer_address +
                $p_order +
                $legends +
                $total_exportation +
                $total_free +
                $total_unaffected +
                $total_exonerated +
                $total_taxed;
            $diferencia = 148 - (float)$alto;

            $pdf = new Mpdf([
                'mode' => 'utf-8',
                'format' => [
                    210,
                    $diferencia + $alto
                ],
                'margin_top' => 2,
                'margin_right' => 5,
                'margin_bottom' => 0,
                'margin_left' => 5,
                'default_font' => 'arial'
            ]);


        } else {


            $pdf_font_regular = config('tenant.pdf_name_regular');
            $pdf_font_bold = config('tenant.pdf_name_bold');

            if ($pdf_font_regular != false) {
                $defaultConfig = (new ConfigVariables())->getDefaults();
                $fontDirs = $defaultConfig['fontDir'];

                $defaultFontConfig = (new FontVariables())->getDefaults();
                $fontData = $defaultFontConfig['fontdata'];

                $default = [
                    'fontDir' => array_merge($fontDirs, [
                        app_path('CoreFacturalo' . DIRECTORY_SEPARATOR . 'Templates' .
                            DIRECTORY_SEPARATOR . 'pdf' .
                            DIRECTORY_SEPARATOR . $base_template .
                            DIRECTORY_SEPARATOR . 'font')
                    ]),
                    'fontdata' => $fontData + [
                            'custom_bold' => [
                                'R' => $pdf_font_bold . '.ttf',
                            ],
                            'custom_regular' => [
                                'R' => $pdf_font_regular . '.ttf',
                            ],
                        ],
                    'default_font' => 'arial'
                ];

                if ($base_template == 'citec') {
                    $default = [
                        'mode' => 'utf-8',
                        'margin_top' => 2,
                        'margin_right' => 0,
                        'margin_bottom' => 0,
                        'margin_left' => 0,
                        'fontDir' => array_merge($fontDirs, [
                            app_path('CoreFacturalo' . DIRECTORY_SEPARATOR . 'Templates' .
                                DIRECTORY_SEPARATOR . 'pdf' .
                                DIRECTORY_SEPARATOR . $base_template .
                                DIRECTORY_SEPARATOR . 'font')
                        ]),
                        'fontdata' => $fontData + [
                                'custom_bold' => [
                                    'R' => $pdf_font_bold . '.ttf',
                                ],
                                'custom_regular' => [
                                    'R' => $pdf_font_regular . '.ttf',
                                ],
                            ],
                        'default_font' => 'arial'
                    ];

                }

                $pdf = new Mpdf($default);
            }
            else {
                $pdf = new Mpdf([
                    'default_font' => 'arial'
                ]);
            }
        }

        $path_css = app_path('CoreFacturalo' . DIRECTORY_SEPARATOR . 'Templates' .
            DIRECTORY_SEPARATOR . 'pdf' .
            DIRECTORY_SEPARATOR . $base_template .
            DIRECTORY_SEPARATOR . 'style.css');

        $stylesheet = file_get_contents($path_css);

        $pdf->WriteHTML($stylesheet, HTMLParserMode::HEADER_CSS);
        // $pdf->WriteHTML($html, HTMLParserMode::HTML_BODY);

        if (!$isTicket) {
            if (config('tenant.pdf_template_footer')) {

                $html_footer = $template->pdfFooter($base_template, $document);
                $html_footer_images = "";
                $this->setPdfFooterImages($html_footer_images, $configuration, $format_pdf, $template, $base_template);

                $pdf->setAutoBottomMargin = 'stretch';

                $pdf->SetHTMLFooter($html_footer_images . $html_footer);

            }
            //$html_footer = $template->pdfFooter();
            //$pdf->SetHTMLFooter($html_footer);
        }

        $pdf->WriteHTML($html, HTMLParserMode::HTML_BODY);

        return $pdf->output('', 'S');
    }


    /**
     * Asignar imagenes en footer
     *
     * @param string $html_footer_images
     * @param Configuration $configuration
     * @param string $format_pdf
     * @param Template $template
     * @param string $base_template
     * @return void
     */
    public function setPdfFooterImages(&$html_footer_images, $configuration, $format_pdf, $template, $base_template)
    {
        if ($format_pdf === 'a4' && $configuration->applyImagesInPdfFooter() && in_array($base_template, ['default', 'default3'])) {
            $html_footer_images = $template->pdfFooterImages($base_template, $configuration->getBase64PdfFooterImages());
        }
    }


    public function uploadFile($filename, $file_content, $file_type)
    {
        $this->uploadStorage($filename, $file_content, $file_type);
    }

    public function email(Request $request)
    {
        $request->validate([
            'customer_email' => 'required|email'
        ]);

        $client = Person::find($request->customer_id);
        $quotation = Quotation::find($request->id);
        $customer_email = $request->input('customer_email');

        // $this->reloadPDF($quotation, "a4", $quotation->filename);

        $email = $customer_email;
        $mailable = new QuotationEmail($client, $quotation);
        $id = (int)$request->id;
        $sendIt = EmailController::SendMail($email, $mailable, $id, 3);
        /*
        Configuration::setConfigSmtpMail();
        $array_email = explode(',', $customer_email);
        if (count($array_email) > 1) {
            foreach ($array_email as $email_to) {
                $email_to = trim($email_to);
                if(!empty($email_to)) {
                    Mail::to($email_to)->send(new QuotationEmail($client, $quotation));
                }
            }
        } else {
            Mail::to($customer_email)->send(new QuotationEmail($client, $quotation));
        }
        */
        return [
            'success' => $sendIt,
            'message' => $sendIt ? 'El correo fue enviado satisfactoriamente.' : 'No se pudo enviar el correo. Revise la configuración y el registro de envíos.'
        ];
    }


    public function savePayments($quotation, $payments)
    {

        foreach ($payments as $payment) {

            // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
            $values = \App\Services\Payments\ReceiptAmounts::forMethod($payment['payment_method_type_id'] ?? null, $quotation->currency_type_id, $quotation->exchange_rate_sale, $payment);
            \App\Services\Payments\AppliedReceiptBalance::assertFits(\App\Services\Payments\AppliedReceiptBalance::values($quotation, false, true), $values);
            $record_payment = $quotation->payments()->make(array_replace($payment, $values));
            $record_payment->calculation_snapshot = $values['calculation_snapshot'];
            $record_payment->save();
            // ######## FIN MONEDA DEL MEDIO DE COBRO ########

            $this->createGlobalPayment($record_payment, $payment);
        }
    }

    /** Keep previously recorded movements and their frozen currency details intact. */
    private function syncExistingPayments($quotation, array $payments, $previousCurrency, array $items, bool $preserveAll): void
    {
        // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
        $new = \App\Services\Payments\ExistingReceipts::synchronize($quotation, $payments, $previousCurrency, $preserveAll);
        $quotation->save();
        if ($items) {
            \App\Support\Exact\CommercialCalculation::defer($quotation, function () use ($quotation, $items) {
                // ######## INICIO CALCULOS EXACTOS SAB ########
                // Reutilizar las partidas propias para preservar los operandos exactos
                // que no cambiaron; el snapshot recibido del cliente no es autoridad.
                $stored = $quotation->items()->withoutEagerLoads()->lockForUpdate()->get()->keyBy('id');
                $kept = [];
                foreach ($items as $row) {
                    $id = $row['id'] ?? null;
                    foreach (['price_input', 'quantity_input'] as $field) {
                        if (($row[$field] ?? null) === null) unset($row[$field]);
                    }
                    unset($row['calculation_snapshot'], $row['quotation_id']);
                    if ($id !== null && $id !== '') {
                        if (!$stored->has($id) || isset($kept[(string) $id])) {
                            \App\Services\Fiscal\FiscalAmounts::error('items', 'La partida no pertenece a esta cotización o está repetida.');
                        }
                        $line = $stored->get($id);
                        unset($row['id']);
                        $line->fill($row);
                        $line->save();
                        $kept[(string) $id] = true;
                    } else {
                        unset($row['id']);
                        $line = $quotation->items()->create($row);
                        $kept[(string) $line->id] = true;
                    }
                }
                $quotation->items()->whereNotIn('id', array_keys($kept))->delete();
                // ######## FIN CALCULOS EXACTOS SAB ########
            });
        } else {
            $quotation->items()->delete();
        }
        if (\App\Services\Payments\AppliedReceiptBalance::values($quotation, false, true)['total_difference']->isNegative()) {
            \App\Services\Payments\Classification::error('total', 'El total no puede ser menor que los cobros aplicados.');
        }
        $this->savePayments($quotation, $new);
        // ######## FIN MONEDA DEL MEDIO DE COBRO ########
    }

    public function changed($id)
    {
        $record = Quotation::find($id);
        $record->changed = true;
        $record->save();

        return [
            'success' => true
        ];
    }

    public function updateStateType($state_type_id, $id)
    {
        $record = Quotation::find($id);
        $record->state_type_id = $state_type_id;
        $record->save();

        return [
            'success' => true,
            'message' => 'Estado actualizado correctamente'
        ];
    }

    /**
     * Datos para el modal de definición/confirmación de precios (ecommerce).
     */
    public function pricesRecord($id)
    {
        $quotation = Quotation::with(['items', 'currency_type', 'person'])->findOrFail($id);

        if (! $quotation->isFromEcommerce()) {
            return [
                'success' => false,
                'message' => 'Solo las cotizaciones de tienda virtual usan este flujo.',
            ];
        }

        if ((string) $quotation->state_type_id === '11') {
            return [
                'success' => false,
                'message' => 'La cotización está anulada.',
            ];
        }

        $items = $quotation->items->map(function ($row) {
            $itemJson = \App\Support\Exact\JsonDecimals::decode($row->getAttributes()['item'] ?? '{}');
            $suggested = (
                $itemJson['suggested_unit_price']
                ?? $itemJson['sale_unit_price']
                ?? $row->unit_price
                ?? 0
            );

            return [
                'id' => $row->id,
                'item_id' => $row->item_id,
                'description' => $itemJson['description'] ?? $row->name_product_pdf ?? 'Producto',
                'internal_id' => $itemJson['internal_id'] ?? null,
                'quantity' => \App\Support\Exact\Decimal::represent($row->exactValue('quantity')),
                'affectation_igv_type_id' => $row->affectation_igv_type_id ?: '10',
                // ########## INICIO CAMBIO AFECTACIÓN IVA
                'percentage_igv' => \App\Support\Exact\Decimal::represent($row->exactValue('percentage_igv')),
                // ######### FIN CAMBIO AFECTACIÓN IVA
                'unit_price' => \App\Support\Exact\Decimal::represent($row->exactValue('unit_price')),
                'suggested_unit_price' => \App\Support\Exact\Decimal::represent($suggested),
                'discount_percentage' => $this->extractItemDiscountPercentage(\App\Support\Exact\PdfAmounts::adjustments($row, 'discounts')),
                'total_discount' => \App\Support\Exact\Decimal::represent($row->exactValue('total_discount')),
                'total' => \App\Support\Exact\Decimal::represent($row->exactValue('total')),
                'calculation_snapshot' => $row->calculation_snapshot,
                'discounts' => \App\Support\Exact\PdfAmounts::adjustments($row, 'discounts'),
                'charges' => \App\Support\Exact\PdfAmounts::adjustments($row, 'charges'),
            ];
        })->values();

        $customerData = is_array($quotation->customer)
            ? $quotation->customer
            : (array) $quotation->customer;
        $customerName = $customerData['name']
            ?? optional($quotation->person)->name
            ?? '';

        return [
            'success' => true,
            'data' => [
                'id' => $quotation->id,
                'number_full' => $quotation->number_full,
                'identifier' => $quotation->identifier,
                'customer_name' => $customerName,
                'currency_type_id' => $quotation->currency_type_id,
                'current_percentage_igv' => \App\Support\Venezuela\Localization::exactTaxPercentage(),
                'discounts' => \App\Support\Exact\PdfAmounts::adjustments($quotation, 'discounts'),
                'charges' => \App\Support\Exact\PdfAmounts::adjustments($quotation, 'charges'),
                'total_prepayment' => \App\Support\Exact\Decimal::represent($quotation->exactValue('total_prepayment')),
                'state_type_id' => $quotation->state_type_id,
                'needs_price_confirmation' => $quotation->needsPriceConfirmation(),
                'total' => \App\Support\Exact\Decimal::represent($quotation->exactValue('total')),
                'total_taxed' => \App\Support\Exact\Decimal::represent($quotation->exactValue('total_taxed')),
                'total_igv' => \App\Support\Exact\Decimal::represent($quotation->exactValue('total_igv')),
                'items' => $items,
            ],
        ];
    }

    /**
     * Actualiza cantidades, precios y descuentos %, recalcula IGV/totales y regenera PDF.
     * Los ítems quedan listos para generar Factura/Boleta/NV con los mismos valores.
     */
    public function updatePrices(Request $request)
    {
        $request->validate([
            'id' => 'required|integer',
            'items' => 'required|array|min:1',
            'items.*.id' => 'required|integer',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.unit_price' => 'required|numeric|gt:0',
            'items.*.discount_percentage' => 'nullable|numeric|min:0|max:100',
        ]);

        try {
            $quotation = null;

            DB::connection('tenant')->transaction(function () use ($request, &$quotation) {
                $quotation = Quotation::with('items')->lockForUpdate()->findOrFail($request->input('id'));

                if (! $quotation->isFromEcommerce()) {
                    throw new Exception('Solo se pueden confirmar precios en cotizaciones de tienda virtual.');
                }

                if ((string) $quotation->state_type_id === '11') {
                    throw new Exception('No se puede modificar una cotización anulada.');
                }

                if ($quotation->documents()->exists()) {
                    throw new Exception('La cotización ya tiene comprobantes asociados.');
                }

                $submitted = collect($request->input('items'));
                $stored = $quotation->items()->withoutEagerLoads()->lockForUpdate()->get()->keyBy('id');
                $ids = $submitted->pluck('id')->map(fn ($id) => (string) $id);
                if ($ids->unique()->count() !== $ids->count() || $ids->count() !== $stored->count()
                    || $ids->contains(fn ($id) => !$stored->has($id))) {
                    throw new Exception('Las partidas deben pertenecer a esta cotización y no pueden repetirse.');
                }
                \App\Support\Exact\CommercialCalculation::defer($quotation, function () use ($submitted, $stored) {
                    foreach ($submitted as $payload) {
                        $row = $stored->get($payload['id']);
                        if (!in_array($row->affectation_igv_type_id, ['10', '20', 'EXP'], true)) {
                            throw new Exception('Esta partida requiere una afectación de IVA vigente.');
                        }
                        $quantity = \App\Support\Exact\Decimal::input($payload['quantity'], 'items.quantity');
                        $unitPrice = \App\Support\Exact\Decimal::input($payload['unit_price'], 'items.unit_price');
                        $percentage = \App\Support\Exact\Decimal::input($payload['discount_percentage'] ?? '0', 'items.discount_percentage');
                        $pct = \App\Support\Exact\Decimal::of($percentage);
                        if (\App\Support\Exact\Decimal::of($quantity)->isLessThanOrEqualTo(0)
                            || \App\Support\Exact\Decimal::of($unitPrice)->isLessThanOrEqualTo(0)
                            || $pct->isNegative() || $pct->isGreaterThan(100)) {
                            throw new Exception('Cantidad, precio o descuento inválido.');
                        }
                        $rawDiscounts = $row->getAttributes()['discounts'] ?? null;
                        $discounts = $rawDiscounts ? \App\Support\Exact\JsonDecimals::decode($rawDiscounts) : [];
                        $editable = [];
                        foreach ($discounts as $index => $discount) {
                            $discount = (array) $discount;
                            if (($discount['discount_type_id'] ?? '') === '00' && empty($discount['from_global_distribution'])) $editable[] = $index;
                        }
                        if (count($editable) > 1 || ($editable && !empty(((array)$discounts[$editable[0]])['is_amount']))) {
                            throw new Exception('Esta partida tiene descuentos que requieren la edición completa.');
                        }
                        $old = $editable ? (array)$discounts[$editable[0]] : null;
                        $oldPercentage = $old ? (isset($old['percentage']) ? \App\Support\Exact\Decimal::of($old['percentage'])
                            : \App\Support\Exact\Decimal::inputRational($old['factor'] ?? '0')->multipliedBy(100)) : \App\Support\Exact\Decimal::of(0);
                        if (!$oldPercentage->isEqualTo($pct)) {
                            if ($editable) unset($discounts[$editable[0]]);
                            if (!$pct->isZero()) $discounts[] = ['discount_type_id'=>'00','description'=>'Descuento',
                                'percentage'=>\App\Support\Exact\Decimal::represent($pct),'is_amount'=>false];
                            $row->discounts = array_values($discounts);
                        }
                        foreach (['quantity'=>$quantity, 'unit_price'=>$unitPrice] as $field=>$value) {
                            if (\App\Support\Exact\Decimal::represent($row->exactValue($field)) !== \App\Support\Exact\Decimal::represent($value)) $row->$field = $value;
                        }
                        $item = \App\Support\Exact\JsonDecimals::decode($row->getAttributes()['item'] ?? '{}');
                        $item['sale_unit_price'] = \App\Support\Exact\Decimal::represent($unitPrice);
                        $item['unit_price'] = \App\Support\Exact\Decimal::represent($unitPrice);
                        $item['prices_pending'] = false;
                        $row->item = $item;
                        $row->save();
                    }
                });
                if (\App\Services\Payments\AppliedReceiptBalance::values($quotation, false, true)['total_difference']->isNegative()) {
                    throw new Exception('El total no puede ser menor que los cobros aplicados.');
                }
            });

            try {
                if ($quotation && $quotation->filename) {
                    $this->createPdf($quotation->fresh(['items', 'user', 'fiscal_environment_type', 'state_type', 'currency_type']), 'a4', $quotation->filename);
                }
            } catch (Exception $pdfError) {
                // Los precios ya se guardaron; el PDF puede regenerarse luego.
            }

            $fresh = $quotation->fresh();

            return [
                'success' => true,
                'message' => 'Cotización actualizada correctamente.',
                'data' => [
                    'id' => $fresh->id,
                    'total' => \App\Support\Exact\Decimal::represent($fresh->exactValue('total')),
                    'total_discount' => \App\Support\Exact\Decimal::represent($fresh->exactValue('total_discount')),
                    'needs_price_confirmation' => $fresh->needsPriceConfirmation(),
                ],
            ];
        } catch (Exception $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Extrae el % de descuento de ítem desde el JSON discounts (tipo 00).
     *
     * @param  mixed  $discounts
     */
    private function extractItemDiscountPercentage($discounts): string
    {
        foreach ($discounts as $entry) {
            $row = (array) $entry;
            if (($row['discount_type_id'] ?? '') === '00' && empty($row['from_global_distribution'])) {
                return \App\Support\Exact\PdfAmounts::adjustmentPercent($row);
            }
        }
        return '0';
    }

    public function itemWarehouses($item_id)
    {

        $record = Item::find($item_id);
        // dd($record->warehouses);

        $establishment_id = auth()->user()->establishment_id;
        $warehouse = ModuleWarehouse::where('establishment_id', $establishment_id)->first();

        return collect($record->warehouses)->transform(function ($row) use ($warehouse) {
            return [
                'warehouse_description' => $row->warehouse->description,
                'stock' => $row->stock,
                'warehouse_id' => $row->warehouse_id,
                'checked' => ($row->warehouse_id == $warehouse->id) ? true : false,
            ];
        });

    }
}
