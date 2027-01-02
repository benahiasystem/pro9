<?php

    namespace Modules\Order\Http\Controllers;

    use App\CoreFacturalo\Helpers\Storage\StorageDocument;
    use App\CoreFacturalo\Requests\Inputs\Common\EstablishmentInput;
    use App\CoreFacturalo\Requests\Inputs\Common\PersonInput;
    use App\CoreFacturalo\Requests\Inputs\DocumentInput;
    use App\CoreFacturalo\Requests\Web\Validation\DocumentValidation;
    use App\CoreFacturalo\Template;
    use App\Http\Controllers\Controller;
    use App\Http\Controllers\SearchItemController;
    use App\Http\Controllers\Tenant\DocumentController;
    use App\Http\Controllers\Tenant\EmailController;
    use App\Http\Controllers\Tenant\SaleNoteController;
    use App\Http\Requests\Tenant\DocumentRequest;
    use App\Http\Requests\Tenant\SaleNoteRequest;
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
    use App\Models\Tenant\Document;
    use App\Models\Tenant\SaleNote;
    use App\Models\Tenant\PaymentMethodType;
    use App\Models\Tenant\Person;
    use App\Models\Tenant\Quotation;
    use App\Models\Tenant\Series;
    use App\Services\SeriesResolver;
    use App\Services\Payments\Classification;
    use App\Services\Payments\ReceiptAmounts;
    use App\Support\Exact\Decimal;
    use Illuminate\Support\Arr;
    use App\Models\Tenant\Warehouse;
    use App\Traits\OfflineTrait;
    use Exception;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Str;
    use Modules\Finance\Traits\FinanceTrait;
    use Modules\Order\Http\Requests\OrderNoteRequest;
    use Modules\Order\Http\Resources\OrderNoteCollection;
    use Modules\Order\Http\Resources\OrderNoteDocumentCollection;
    use Modules\Order\Http\Resources\OrderNoteResource;
    use Modules\Order\Mail\OrderNoteEmail;
    use Modules\Order\Models\OrderNote;
    use Modules\Order\Models\OrderNoteItem;
    use Mpdf\Config\ConfigVariables;
    use Mpdf\Config\FontVariables;
    use Mpdf\HTMLParserMode;
    use App\Support\Pdf\Mpdf;
    use Mpdf\MpdfException;
    use Throwable;


    /**
     * Class OrderNoteController
     *
     * @package Modules\Order\Http\Controllers
     * @mixin Controller
     */
    class OrderNoteController extends Controller
    {

        use FinanceTrait;
        use StorageDocument;
        use OfflineTrait;

        protected $order_note;
        protected $company;

        public function index()
        {
            $company = Company::select('fiscal_environment')->first();
            $company_environment = $company->fiscal_environment;
            $configuration = Configuration::first();

            return view('order::order_notes.index', compact('company_environment', 'configuration'));
        }


        public function create()
        {

            return view('order::order_notes.form');

        }

        public function edit($id)
        {
            $resourceId = $id;
            $configuration = Configuration::first();
            return view('order::order_notes.form_edit', compact('resourceId', 'configuration'));
        }

        public function columns()
        {
            return [
                'date_of_issue' => 'Fecha de emisión',
                'delivery_date' => 'Fecha de entrega',
                'user_name' => 'Vendedor',
                'customer' => 'Cliente',
            ];
        }

        public function records(Request $request)
        {
            $records = $this->getRecords($request);

            // $collect = new OrderNoteCollection($records->paginate(config('tenant.items_per_page')));
            $collect = new OrderNoteCollection($records->paginate(5));

            return $collect;
        }

        private function getRecords($request)
        {

            if ($request->column == 'user_name') {

                $records = OrderNote::whereHas('user', function ($query) use ($request) {
                    $query->where('name', 'like', "%{$request->value}%");
                })
                    ->whereTypeUser()
                    ->latest();

            } elseif ($request->column == 'customer') {

                $records = OrderNote::where('customer->name', 'like', '%' . $request->value . '%')
                    ->whereTypeUser()
                    ->latest();

            } else {

                $records = OrderNote::where($request->column, 'like', "%{$request->value}%")
                    ->whereTypeUser()
                    ->latest();

            }

            if($request->state) {
                $records->where('state_type_id', $request->state);
            }

            if($request->state_payment != '') {
                $ids = $records->pluck('id');
                $documents = Document::whereIn('order_note_id', $ids)
                                    ->where('total_canceled', $request->state_payment)
                                    ->pluck('order_note_id');
                $sale_note = SaleNote::whereIn('order_note_id', $ids)
                                    ->where('total_canceled', $request->state_payment)
                                    ->pluck('order_note_id');

                // Collection::union preserves keys, so overlapping numeric
                // indexes from the two plucks can silently discard IDs.
                $union = $documents->concat($sale_note)->unique()->values();

                $records = OrderNote::whereIn('id', $union)
                                    ->whereTypeUser()
                                    ->latest();
            }

            return $records;
        }

        public function updateCustomFields(Request $request)
        {
            $request->validate([
                'id' => 'required|integer',
                'custom_fields_data' => 'nullable|array'
            ]);

            $orderNote = OrderNote::findOrFail($request->input('id'));
            $orderNote->custom_fields_data = $request->input('custom_fields_data', []);
            $orderNote->save();

            return [
                'success' => true,
                'data' => $orderNote->custom_fields_data
            ];
        }

        public function documents(Request $request)
        {

            $records = OrderNote::doesntHave('documents')
                ->doesntHave('sale_notes')
                ->where('state_type_id', '01')
                ->whereTypeUser()
                ->latest();

            return new OrderNoteDocumentCollection($records->paginate(config('tenant.items_per_page')));
        }


        public function document_tables()
        {
            $establishment = Establishment::where('id', auth()->user()->establishment_id)->first();
            $series = app(SeriesResolver::class)->applyContext(Series::where('establishment_id', $establishment->id))->get();
            // $document_types_invoice = DocumentType::whereIn('id', ['01', '03', '80'])->get();

            return compact('series', 'establishment');
        }


        public function generateDocuments(Request $request)
        {
            // ########## INICIO CAMBIO FACTURAS Y NOTAS DE VENTA EN PEDIDOS
            $request->validate([
                'documents' => ['required', 'array', 'min:1'],
                'documents.*.document_type_id' => ['required', 'in:01,80'],
            ]);

            foreach ($request->input('documents', []) as $index => $row) {
                if (($row['document_type_id'] ?? null) !== '01') continue;

                $series = Series::where('id', $row['series_id'] ?? null)
                    ->where('establishment_id', $row['establishment_id'] ?? null)
                    ->where('document_type_id', '01')
                    ->first();

                if (!$series || $series->contingency) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        "documents.{$index}.series_id" => 'Seleccione una serie ordinaria de factura para el pedido.',
                    ]);
                }
            }
            // ######### FIN CAMBIO FACTURAS Y NOTAS DE VENTA EN PEDIDOS

            DB::connection('tenant')->transaction(function () use ($request) {

                foreach ($request->documents as $row) {

                    if ($row['document_type_id'] === "80") {

                        $result = app(SaleNoteController::class)->store(new SaleNoteRequest($row));

                    } else {

                        $data_val = DocumentValidation::validation($row);

                        $result = app(DocumentController::class)->storeFromOrderConversion(new DocumentRequest(DocumentInput::set($data_val)));

                    }

                    if (!is_array($result) || empty($result['success'])) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'documents' => is_array($result) && !empty($result['message'])
                                ? $result['message']
                                : 'No se pudo generar el comprobante del pedido.',
                        ]);
                    }
                }

            });

            return [
                'success' => true,
                'message' => 'Comprobantes generados'
            ];

        }


        public function searchCustomers(Request $request)
        {

            $customers = \App\Http\Middleware\SabPwaWeb::requested($request)
                ? \App\Http\Middleware\SabPwaQuotations::searchCustomers($request->input)
                : Person::where(function ($query) use ($request): void {
                    $query->where('number', 'like', "%{$request->input}%")
                        ->orWhere('name', 'like', "%{$request->input}%");
                })->whereType('customers')->whereSalesIdentityActive()->orderBy('name');
            $customers = $customers->get()->transform(function ($row) {
                    return [
                        'id' => $row->id,
                        'description' => $row->number . ' - ' . $row->name,
                        'name' => $row->name,
                        'number' => $row->number,
                        'identity_document_type_id' => $row->identity_document_type_id,
                        'identity_document_type_code' => $row->identity_document_type->code,
                        'address' => $row->address,
                    ];
                });

            return compact('customers');
        }

        public function searchItemById($id)
        {
            $items = SearchItemController::getItemsToOrderNote(null, $id);
            return compact('items');

        }

        public function searchItems(Request $request)
        {
            $items = \App\Http\Middleware\SabPwaWeb::requested($request)
                ? SearchItemController::pwaOrderItems($request) : SearchItemController::getItemsToOrderNote($request);
            return compact('items');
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
            $document_type_03_filter = config('tenant.document_type_03_filter');
            $payment_method_types = PaymentMethodType::active()->orderBy('id', 'desc')->get();
            $payment_destinations = $this->getPaymentDestinations();

            return compact('customers', 'establishments', 'currency_types', 'discount_types', 'charge_types', 'company', 'document_type_03_filter', 'payment_method_types', 'payment_destinations');
        }

        public function table($table)
        {
            switch ($table) {
                case 'customers':

                    $query = \App\Http\Middleware\SabPwaWeb::requested(request())
                        ? \App\Http\Middleware\SabPwaQuotations::customers()
                        : Person::whereType('customers')->whereSalesIdentityActive();
                    $customers = $query->orderBy('name')->take(20)->get()->transform(function ($row) {
                        return [
                            'id' => $row->id,
                            'description' => $row->number . ' - ' . $row->name,
                            'name' => $row->name,
                            'number' => $row->number,
                            'identity_document_type_id' => $row->identity_document_type_id,
                            'identity_document_type_code' => $row->identity_document_type->code,
                            'address' => $row->address,
                        ];
                    });
                    return $customers;

                    break;

                case 'items':
                    if (\App\Http\Middleware\SabPwaWeb::requested(request())) {
                        return SearchItemController::pwaOrderItems();
                    }


                    $warehouse = Warehouse::where('establishment_id', auth()->user()->establishment_id)->first();

                    $items = Item::orderBy('description')->whereIsActive()->whereNotIsSet()->whereNotHiddenSearch()
                        // ->with(['warehouses' => function($query) use($warehouse){
                        //     return $query->where('warehouse_id', $warehouse->id);
                        // }])
                        ->get()->transform(function ($row) use ($warehouse) {
                            /** @var Item $row */
                            return $row->getDataToItemModal($warehouse, true, true);
                            $full_description = $this->getFullDescription($row);
                            // $full_description = ($row->internal_id)?$row->internal_id.' - '.$row->description:$row->description;
                            $lots = $row->item_lots->where('has_sale', false);
                            return [
                                'id' => $row->id,
                                'full_description' => $full_description,
                                'description' => $row->description,
                                'currency_type_id' => $row->currency_type_id,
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
                                'warehouses' => collect($row->warehouses)->transform(function ($row) use ($warehouse) {
                                    return [
                                        'warehouse_id' => $row->warehouse->id,
                                        'warehouse_description' => $row->warehouse->description,
                                        'stock' => $row->stock,
                                        'checked' => ($row->warehouse_id == $warehouse->id) ? true : false,
                                    ];
                                }),
                                'lots' => $lots->transform(function ($row) {
                                    return [
                                        'id' => $row->id,
                                        'series' => $row->series,
                                        'date' => $row->date,
                                        'item_id' => $row->item_id,
                                        'warehouse_id' => $row->warehouse_id,
                                        'has_sale' => (bool)$row->has_sale,
                                        'lot_code' => ($row->item_loteable_type) ?
                                            (isset($row->item_loteable->lot_code) ?
                                                $row->item_loteable->lot_code :
                                                null) :
                                            null
                                    ];
                                })->values(),
                                'series_enabled' => (bool)$row->series_enabled,
                            ];
                        });
                    return $items;

                    break;
                default:
                    return [];

                    break;
            }
        }

        public function getFullDescription($row)
        {

            $desc = ($row->internal_id) ? $row->internal_id . ' - ' . $row->description : $row->description;
            $category = ($row->category) ? " - {$row->category->name}" : "";
            $brand = ($row->brand) ? " - {$row->brand->name}" : "";

            $desc = "{$desc} {$category} {$brand}";

            return $desc;
        }

        public function option_tables()
        {
            $establishment = Establishment::where('id', auth()->user()->establishment_id)->first();
            $series = app(SeriesResolver::class)->applyContext(Series::where('establishment_id', $establishment->id))->get();
            // ########## INICIO CAMBIO FACTURAS Y NOTAS DE VENTA EN PEDIDOS
            // ########## INICIO CAMBIO SOLO FACTURA Y NOTA DE VENTA
            $document_types_invoice = DocumentType::whereIn('id', ['01', '80'])->get();
            // ######### FIN CAMBIO SOLO FACTURA Y NOTA DE VENTA
            // ######### FIN CAMBIO FACTURAS Y NOTAS DE VENTA EN PEDIDOS
            $payment_method_types = PaymentMethodType::getPaymentMethodTypes();
            $payment_destinations = $this->getPaymentDestinations();

            return compact('series', 'document_types_invoice', 'payment_method_types', 'payment_destinations');
        }

        public function item_tables()
        {
            // $items = $this->table('items');
            $items = \App\Http\Middleware\SabPwaWeb::requested(request())
                ? SearchItemController::pwaOrderItems() : SearchItemController::getItemsToOrderNote();
            $categories = [];
            $affectation_igv_types = AffectationIgvType::whereActive()->get();
            $price_types = PriceType::whereActive()->get();
            $operation_types = OperationType::whereActive()->get();
            $discount_types = ChargeDiscountType::whereType('discount')->whereLevel('item')->get();
            $charge_types = ChargeDiscountType::whereType('charge')->whereLevel('item')->get();
            $attribute_types = AttributeType::whereActive()->orderByDescription()->get();
            $is_client = $this->getIsClient();

            return compact(
                'items',
                'categories',
                'affectation_igv_types',
                'price_types',
                'discount_types',
                'charge_types',
                'attribute_types',
                'operation_types',
                'is_client'
            );
        }

        public function record($id)
        {
            if (\App\Http\Middleware\SabPwaWeb::requested(request())) {
                $order = \App\Http\Middleware\SabPwaOrderNotes::visible(request())->with('items')->findOrFail($id);
                $fields = ['id', 'establishment_id', 'customer_id', 'currency_type_id', 'payment_method_type_id',
                    'date_of_due', 'date_of_issue', 'delivery_date', 'exchange_rate_sale', 'description',
                    'shipping_address', 'prepayments', 'observation', 'additional_data', 'total'];
                $data = $order->only($fields);
                foreach (['date_of_due', 'date_of_issue', 'delivery_date'] as $date) {
                    $data[$date] = $order->{$date}?->format('Y-m-d');
                }
                $data['items'] = $order->items->map(function ($line) {
                    $row = $line->only(array_diff($line->getFillable(), ['order_note_id']));
                    $row['id'] = $line->id;
                    foreach (['charges', 'discounts', 'attributes'] as $key) {
                        $row[$key] = array_values((array) $row[$key]);
                    }
                    $row['affectation_igv_type'] = ['description' => $line->affectation_igv_type?->description];
                    return $row;
                });
                return ['data' => ['id' => $order->id, 'order_note' => $data]];
            }
            $record = new OrderNoteResource(
                OrderNote::with(['payment_method_type'])->whereTypeUser()->findOrFail($id)
            );

            return $record;
        }

        public function record2($id)
        {
            if (\App\Http\Middleware\SabPwaWeb::requested(request())) {
                $order = \App\Http\Middleware\SabPwaOrderNotes::visible(request())->with('items')->findOrFail($id);
                $data = $order->only(['id', 'user_id', 'establishment_id', 'customer_id', 'currency_type_id', 'date_of_issue',
                    'date_of_due', 'exchange_rate_sale', 'total', 'total_value', 'total_igv', 'total_taxes']);
                $data['items'] = $order->items->map(function ($row) {
                    $line = $row->only(['id', 'item_id', 'quantity', 'unit_price', 'total', 'affectation_igv_type_id', 'warehouse_id']);
                    $line['item'] = \Illuminate\Support\Arr::only((array) $row->item,
                        ['id', 'description', 'unit_type_id', 'IdLoteSelected', 'lots_group']);
                    return $line;
                });
                $data['prepayments'] = array_values((array) $order->prepayments);
                return ['data' => ['id' => $order->id, 'external_id' => $order->external_id,
                    'identifier' => $order->identifier, 'order_note' => $data]];
            }
            $record = new OrderNoteResource(OrderNote::whereTypeUser()->findOrFail($id));

            return $record;
        }

        /**
         * @param OrderNoteRequest $request
         *
         * @return array
         * @throws Throwable
         */
        public function store(OrderNoteRequest $request)
        {
            $data = $this->mergeArray($request);
            /* @todo Deberia pasarse a facturalo para tenerlo como standar */
            $drafts = [];
            if (\App\Http\Middleware\SabPwaWeb::requested($request) || $request->attributes->get('sab.integration_order')) {
                $drafts = $data['prepayments'];
                $data['prepayments'] = [];
            }
            DB::connection('tenant')->transaction(function () use ($data, $drafts) {
                $this->order_note = OrderNote::create($data);

                foreach ($data['items'] as $row)
                {
                    $this->generalSetIdLoteSelectedToItem($row);
                    $this->order_note->items()->create($row);
                }

                if ($drafts) {
                    $this->appendPrepayments([], $drafts);
                }
                $this->setFilename();
                $this->createPdf($this->order_note, "a4", $this->order_note->filename);

            }, 3);

            return [
                'success' => true,
                'data' => [
                    'id' => $this->order_note->id,
                    'external_id' => $this->order_note->external_id,
                    'number_full' => $this->order_note->number_full,
                    'filename' => $this->order_note->filename,
                    'print_ticket' => $this->order_note->getUrlPrintPdf('ticket'),
                ],
            ];
        }

        /**
         * Recibe un Request y lo transforma en array para poder ser procesado por el modelo.
         *
         * @param Request|null $request
         * @param null         $order_note
         *
         * @return array
         */
        public function mergeArray(Request $request = null, $order_note = null)
        {

            $this->company = Company::active();
            $data = $request->toArray();
            $values = [
                'user_id' => ($order_note) ? $order_note->user_id : auth()->id(),
                'external_id' => Str::uuid()->toString(),
                'customer' => PersonInput::set($request->customer_id),
                'establishment' => EstablishmentInput::set($request->establishment_id),
                'fiscal_environment' => $this->company->fiscal_environment,
                'state_type_id' => '01',
                'type' => 'order-notes',
            ];

            return array_merge($data, $values);
        }

        private function setFilename()
        {

            $name = [$this->order_note->prefix, $this->order_note->id, date('Ymd')];
            $this->order_note->filename = join('-', $name);
            $this->order_note->save();

        }

        /**
         * @param null $order_note
         * @param null $format_pdf
         * @param null $filename
         *
         * @throws MpdfException
         */
        public function createPdf($order_note = null, $format_pdf = null, $filename = null)
        {
            ini_set("pcre.backtrack_limit", "5000000");
            $template = new Template();
            $pdf = new Mpdf();

            $document = ($order_note != null) ? $order_note : $this->order_note;
            $company = ($this->company != null) ? $this->company : Company::active();
            $filename = ($filename != null) ? $filename : $this->order_note->filename;

            // $base_template = config('tenant.pdf_template');
            $establishment_pdf = Establishment::find($document->establishment_id);
            $base_template = $establishment_pdf->template_pdf;

            if (in_array($format_pdf, ['ticket', 'ticket_80', 'ticket_58'], true)) {
                $base_template = $establishment_pdf->template_ticket_pdf;
            }

            $html = $template->pdf($base_template, "order_note", $company, $document, $format_pdf);

            if ($format_pdf === 'ticket' or $format_pdf === 'ticket_80' or $format_pdf === 'ticket_58') {

                $width = 78;
                $pdf_margin_top = 2;
                $pdf_margin_right = 5;
                $pdf_margin_bottom = 0;
                $pdf_margin_left = 5;
                if (config('tenant.enabled_template_ticket_80')) $width = 76;

                if ($format_pdf === 'ticket_58') {
                    $width = 58;
                    $pdf_margin_top = 1;
                    $pdf_margin_right = 1;
                    $pdf_margin_bottom = 0;
                    $pdf_margin_left = 1;
                }

                $company_name = (strlen($company->name) / 20) * 10;
                $company_address = (strlen($document->establishment->address) / 30) * 10;
                $company_number = $document->establishment->telephone != '' ? '10' : '0';
                $customer_name = strlen($document->customer->name) > '25' ? '10' : '0';
                $customer_address = (strlen((string) ($document->customer->address ?? '')) / 200) * 10;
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
                $payments_quantity = count($document->getCollectPrepayments());

                $pdf = new Mpdf([
                    'mode' => 'utf-8',
                    'format' => [
                        $width,
                        120 +
                        ($quantity_rows * 8) +
                        (($format_pdf === 'ticket_58' && $base_template === 'modern-2027')
                            ? \App\Support\Exact\PdfQuantities::extraHeight58($document->items) : 0) +
                        ($payments_quantity * 8) +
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
                        $total_taxed],
                    'margin_top' => $pdf_margin_top,
                    'margin_right' => $pdf_margin_right,
                    'margin_bottom' => $pdf_margin_bottom,
                    'margin_left' => $pdf_margin_left,
                ]);
            } else {
                if ($format_pdf === 'a5') {

                    $company_name = (strlen($company->name) / 20) * 10;
                    $company_address = (strlen($document->establishment->address) / 30) * 10;
                    $company_number = $document->establishment->telephone != '' ? '10' : '0';
                    $customer_name = strlen($document->customer->name) > '25' ? '10' : '0';
                    $customer_address = (strlen((string) ($document->customer->address ?? '')) / 200) * 10;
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
                            $diferencia + $alto,
                        ],
                        'margin_top' => 2,
                        'margin_right' => 5,
                        'margin_bottom' => 0,
                        'margin_left' => 5,
                    ]);


                } else {

                    $pdf_font_regular = config('tenant.pdf_name_regular');
                    $pdf_font_bold = config('tenant.pdf_name_bold');

                    if ($pdf_font_regular != false) {
                        $defaultConfig = (new ConfigVariables())->getDefaults();
                        $fontDirs = $defaultConfig['fontDir'];

                        $defaultFontConfig = (new FontVariables())->getDefaults();
                        $fontData = $defaultFontConfig['fontdata'];

                        $pdf = new Mpdf([
                            'fontDir' => array_merge($fontDirs, [
                                app_path('CoreFacturalo' . DIRECTORY_SEPARATOR . 'Templates' .
                                    DIRECTORY_SEPARATOR . 'pdf' .
                                    DIRECTORY_SEPARATOR . $base_template .
                                    DIRECTORY_SEPARATOR . 'font'),
                            ]),
                            'fontdata' => $fontData + [
                                    'custom_bold' => [
                                        'R' => $pdf_font_bold . '.ttf',
                                    ],
                                    'custom_regular' => [
                                        'R' => $pdf_font_regular . '.ttf',
                                    ],
                                ],
                        ]);
                    }
                }
            }

            $path_css = app_path('CoreFacturalo' . DIRECTORY_SEPARATOR . 'Templates' .
                DIRECTORY_SEPARATOR . 'pdf' .
                DIRECTORY_SEPARATOR . $base_template .
                DIRECTORY_SEPARATOR . 'style.css');

            $stylesheet = file_get_contents($path_css);

            $pdf->WriteHTML($stylesheet, HTMLParserMode::HEADER_CSS);
            $pdf->WriteHTML($html, HTMLParserMode::HTML_BODY);

            if ($format_pdf != 'ticket') {
                if (config('tenant.pdf_template_footer')) {
                    $html_footer = $template->pdfFooter($base_template, $this->order_note);
                    $pdf->SetHTMLFooter($html_footer);
                }
                //$html_footer = $template->pdfFooter();
                //$pdf->SetHTMLFooter($html_footer);
            }

            $this->uploadFile($filename, $pdf->output('', 'S'), 'order_note');
        }

        public function uploadFile($filename, $file_content, $file_type)
        {
            $this->uploadStorage($filename, $file_content, $file_type);
        }

        // ######## INICIO ANTICIPOS REFERENCIALES DE PEDIDO ########
        private function appendPrepayments(array $existing, array $new): void
        {
            $order = $this->order_note->refresh();
            $paid = Decimal::sum(array_map(fn ($row) => Decimal::readRequired((array)$row, 'payment'), $existing));
            if ($paid->isGreaterThan(Decimal::read($order, 'total'))) {
                Classification::error('total', 'El importe del pedido es inferior a los anticipos registrados.');
            }
            foreach ($new as $row) {
                $receipt = ReceiptAmounts::forMethod($row['payment_method_type_id'], $order->currency_type_id, $order->exchange_rate_sale, $row);
                $method = $receipt['payment_method_snapshot'];
                $destination = $row['payment_destination_id'] ?? null;
                if ($method['collection_kind'] === 'cash') {
                    if ($destination !== null && $destination !== 'cash') {
                        Classification::error('payment_destination_id', 'Seleccione caja para un anticipo en efectivo.');
                    }
                    $destination = 'cash';
                } elseif ($method['collection_kind'] === 'account' && $method['bank_account_id']) {
                    if ($destination !== null && (!is_scalar($destination) || (string)$destination !== (string)$method['bank_account_id'])) {
                        Classification::error('payment_destination_id', 'Seleccione la cuenta configurada en el medio de pago.');
                    }
                    $destination = $method['bank_account_id'];
                } else {
                    Classification::error('payment_method_type_id', 'Seleccione un medio de pago con destino válido.');
                }
                $paid = $paid->plus(Decimal::readRequired($receipt, 'payment'));
                if ($paid->isGreaterThan(Decimal::read($order, 'total'))) {
                    Classification::error('additional_prepayments', 'El importe aplicado supera el saldo pendiente del pedido.');
                }
                $existing[] = Arr::only($row, ['date_of_payment', 'payment_method_type_id', 'reference']) +
                    ['payment_destination_id' => $destination] + $receipt;
            }
            $order->prepayments = $existing;
            $order->save();
        }
        // ######## FIN ANTICIPOS REFERENCIALES DE PEDIDO ########

        public function update(OrderNoteRequest $request)
        {
            DB::connection('tenant')->transaction(function () use ($request) {

                // ######## INICIO EDICIÓN TRANSACCIONAL DEL INVENTARIO DEL PEDIDO ########
                $query = \App\Http\Middleware\SabPwaWeb::requested($request)
                    ? \App\Http\Middleware\SabPwaOrderNotes::visible($request)
                        ->where(fn ($builder) => $builder->whereNull('quotation_id')->orWhere('quotation_id', 0))
                        ->where('external_id', $request->attributes->get('sabOrderExternalId'))
                    : OrderNote::query();
                $this->order_note = $query->lockForUpdate()->findOrFail($request['id']);
                if ((string)$this->order_note->state_type_id !== '01') \App\Services\Payments\Classification::error('order','No se puede editar un pedido anulado o rechazado.');
                if ($this->order_note->documents()->whereNotIn('state_type_id',\App\Models\Tenant\Document::VOIDED_REJECTED_IDS)->exists()
                    || $this->order_note->sale_notes()->whereNotIn('state_type_id',\App\Models\Tenant\Document::VOIDED_REJECTED_IDS)->exists()) {
                    \App\Services\Payments\Classification::error('order','No se puede editar un pedido que ya tiene un comprobante vigente.');
                }
                $existing=$this->order_note->items()->lockForUpdate()->get()->keyBy('id');
                $rows=$request->input('items',[]); $seen=[];
                foreach ($rows as $row) {
                    $id=$this->getRowIdItem($row);
                    if (!$id) continue;
                    if (isset($seen[$id]) || !$existing->has($id)) \App\Services\Payments\Classification::error('items','La partida no pertenece al pedido o está repetida.');
                    $seen[$id]=true;
                }
                $data = $this->mergeArray($request, $this->order_note);
                // ######## INICIO CONSERVACION DE ANTICIPOS AL EDITAR ########
                $existingPrepayments = array_values((array)$this->order_note->prepayments);
                if ($request->has('additional_prepayments')) {
                    unset($data['prepayments']);
                    if ((int)$request->input('previous_prepayment_count', -1) !== count($existingPrepayments)) {
                        Classification::error('additional_prepayments', 'Los anticipos del pedido cambiaron. Recargue el pedido antes de guardar.');
                    }
                    if ($existingPrepayments && (string)$this->order_note->currency_type_id !== (string)$data['currency_type_id']) {
                        Classification::error('currency_type_id', 'El pedido conserva la moneda de sus anticipos registrados.');
                    }
                }
                // ######## FIN CONSERVACION DE ANTICIPOS AL EDITAR ########
                $data['external_id']=$this->order_note->external_id;
                $data['state_type_id']=$this->order_note->state_type_id;
                foreach (['sale_note_id','order_note_id','dispatch_id'] as $field) {
                    if (array_key_exists($field,$data) && (string)($data[$field] ?? '') !== (string)($this->order_note->$field ?? '')) {
                        \App\Services\Payments\Classification::error('order','No se puede cambiar el origen de inventario al editar el pedido.');
                    }
                }
                $this->order_note->fill($data);
                // ######## INICIO CALCULOS EXACTOS SAB ########
                // Guardar la cabecera antes de las partidas: sus eventos recalculan
                // los totales y el guardado del nombre no debe sobrescribirlos.
                $this->order_note->save();
                // ######## FIN CALCULOS EXACTOS SAB ########

                foreach ($existing as $id=>$line) if (!isset($seen[$id])) {
                    $this->assertSimpleOrderInventory($line);
                    $line->delete();
                }

                // Actualiza o crea items
                foreach ($rows as $row) {
                    $item_id = $this->getRowIdItem($row);
                    $order_note_item = $item_id ? $existing[$item_id] : new OrderNoteItem();
                    $oldQuantity=$item_id ? $order_note_item->exactValue('quantity') : null;
                    $oldItem=$item_id ? $order_note_item->item : null;
                    $oldWarehouse=$item_id ? $order_note_item->warehouse_id : null;
                    $oldLine=$item_id ? clone $order_note_item : null;
                    $recordedLot=$item_id && isset($order_note_item->calculation_snapshot['inputs']['order_lot_inventory']);
                    $recordedSerial=$item_id && isset($order_note_item->calculation_snapshot['inputs']['order_serial_inventory']);

                    $this->generalSetIdLoteSelectedToItem($row);
                    if ($item_id && ((int)$order_note_item->item_id !== (int)($row['item_id'] ?? 0)
                        || (string)($oldWarehouse ?? '') !== (string)($row['warehouse_id'] ?? '')
                        || (bool)data_get($oldItem,'is_set',false) !== (bool)data_get($row,'item.is_set',false)
                        || (string)data_get($oldItem,'unit_type_id','') !== (string)data_get($row,'item.unit_type_id','')
                        || json_encode(data_get($oldItem,'presentation')) !== json_encode(data_get($row,'item.presentation'))
                        || (!$recordedLot && json_encode(data_get($oldItem,'IdLoteSelected')) !== json_encode(data_get($row,'item.IdLoteSelected')))
                        || (!$recordedLot && json_encode(data_get($oldItem,'lots_group')) !== json_encode(data_get($row,'item.lots_group')))
                        || (!$recordedSerial && json_encode(data_get($oldItem,'lots')) !== json_encode(data_get($row,'item.lots'))))) {
                        \App\Services\Payments\Classification::error('items','Para cambiar el producto, almacén, presentación o lotes, quite la partida y agréguela nuevamente.');
                    }
                    $order_note_item->fill($row);
                    $order_note_item->order_note_id = $this->order_note->id;
                    $order_note_item->save();
                    $quantityChanged=$item_id && !$oldQuantity->isEqualTo($order_note_item->exactValue('quantity'));
                    $lotsChanged=$recordedLot && (json_encode(data_get($oldItem,'IdLoteSelected')) !== json_encode(data_get($row,'item.IdLoteSelected'))
                        || json_encode(data_get($oldItem,'lots_group')) !== json_encode(data_get($row,'item.lots_group')));
                    $serialsChanged=$recordedSerial && json_encode(data_get($oldItem,'lots')) !== json_encode(data_get($row,'item.lots'));
                    if ($recordedSerial && $recordedLot && ($quantityChanged || $lotsChanged || $serialsChanged)) {
                        $snapshot=$order_note_item->calculation_snapshot;
                        $warehouse=(int)$snapshot['inputs']['order_lot_inventory']['warehouse_id'];
                        if ($warehouse !== (int)$snapshot['inputs']['order_serial_inventory']['warehouse_id']) \App\Services\Payments\Classification::error('items','Los lotes y seriales deben pertenecer al mismo almacén.');
                        $lots=\App\Services\Fiscal\OrderLotInventory::capture($order_note_item,$warehouse);
                        $serials=\App\Services\Fiscal\OrderSerialInventory::capture($order_note_item,$warehouse);
                        if ($lots === null || $serials === null) \App\Services\Payments\Classification::error('items','Seleccione los lotes y seriales de la partida.');
                        $serials=\App\Services\Fiscal\OrderTrackedInventory::verifyAssociation($order_note_item,$lots,$serials);
                        \App\Services\Fiscal\OrderTrackedInventory::apply($oldLine,1);
                        $snapshot['inputs']['order_lot_inventory']=$lots;
                        $snapshot['inputs']['order_serial_inventory']=$serials;
                        $order_note_item->calculation_snapshot=$snapshot;
                        $order_note_item->getConnection()->table($order_note_item->getTable())->where('id',$order_note_item->id)
                            ->update(['calculation_snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR),'item'=>$order_note_item->getAttributes()['item']]);
                        \App\Services\Fiscal\OrderTrackedInventory::apply($order_note_item,-1);
                    } elseif ($recordedSerial && ($quantityChanged || $serialsChanged)) {
                        $snapshot=$order_note_item->calculation_snapshot;
                        $warehouse=(int)$snapshot['inputs']['order_serial_inventory']['warehouse_id'];
                        $replacement=\App\Services\Fiscal\OrderSerialInventory::capture($order_note_item,$warehouse);
                        if ($replacement === null) \App\Services\Payments\Classification::error('items','Seleccione los seriales de la partida.');
                        \App\Services\Fiscal\OrderSerialInventory::apply($oldLine,1);
                        $snapshot['inputs']['order_serial_inventory']=$replacement;
                        $order_note_item->calculation_snapshot=$snapshot;
                        $order_note_item->getConnection()->table($order_note_item->getTable())->where('id',$order_note_item->id)
                            ->update(['calculation_snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR),'item'=>$order_note_item->getAttributes()['item']]);
                        \App\Services\Fiscal\OrderSerialInventory::apply($order_note_item,-1);
                    } elseif ($recordedLot && ($quantityChanged || $lotsChanged)) {
                        $snapshot=$order_note_item->calculation_snapshot;
                        $warehouse=(int)$snapshot['inputs']['order_lot_inventory']['warehouse_id'];
                        $replacement=\App\Services\Fiscal\OrderLotInventory::capture($order_note_item,$warehouse);
                        if ($replacement === null) \App\Services\Payments\Classification::error('items','Seleccione los lotes de la partida.');
                        \App\Services\Fiscal\OrderLotInventory::apply($oldLine,1);
                        $snapshot['inputs']['order_lot_inventory']=$replacement;
                        $order_note_item->calculation_snapshot=$snapshot;
                        $order_note_item->getConnection()->table($order_note_item->getTable())->where('id',$order_note_item->id)
                            ->update(['calculation_snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR),'item'=>$order_note_item->getAttributes()['item']]);
                        \App\Services\Fiscal\OrderLotInventory::apply($order_note_item,-1);
                    } elseif ($quantityChanged) {
                        $this->assertSimpleOrderInventory($order_note_item,true);
                        $this->adjustSimpleOrderInventory($order_note_item,$oldQuantity->minus($order_note_item->exactValue('quantity')));
                    }
                }

                // ######## INICIO GUARDADO DE ANTICIPOS AL EDITAR ########
                $newPrepayments = $request->input('additional_prepayments', []);
                if ($newPrepayments || ($existingPrepayments && $request->attributes->get('sab.integration_order'))) {
                    $this->appendPrepayments($existingPrepayments, $newPrepayments);
                }
                // ######## FIN GUARDADO DE ANTICIPOS AL EDITAR ########
                $this->setFilename();
                // ######## FIN EDICIÓN TRANSACCIONAL DEL INVENTARIO DEL PEDIDO ########
            });

            return [
                'success' => true,
                'data' => [
                    'id' => $this->order_note->id,
                ],
            ];
        }

        private function assertSimpleOrderInventory(OrderNoteItem $line, bool $quantityChange=false): void
        {
            $item=$line->item;
            $recordedPack=isset($line->calculation_snapshot['inputs']['order_pack_inventory']);
            $recordedLot=isset($line->calculation_snapshot['inputs']['order_lot_inventory']);
            $recordedSerial=isset($line->calculation_snapshot['inputs']['order_serial_inventory']);
            if ((!empty($item->is_set) && !$recordedPack) || ((!empty($item->IdLoteSelected) || !empty($item->lots_group)) && (!$recordedLot || $quantityChange)) || (!empty($item->lots) && (!$recordedSerial || $quantityChange))) {
                \App\Services\Payments\Classification::error('items','La edición de inventario para paquetes, lotes o seriales aún no está disponible.');
            }
        }

        private function adjustSimpleOrderInventory(OrderNoteItem $line, $delta): void
        {
            if (($line->calculation_snapshot['inputs']['inventory_service_without_movement'] ?? false) === true) return;
            if (\App\Services\Fiscal\OrderPackInventory::apply($line,$delta)) return;
            $order=$this->order_note;
            $moves=!$order->sale_note_id && !$order->order_note_id && !$order->dispatch_id;
            if ($order->dispatch_id && $order->dispatch) $moves=!$order->dispatch->discountsPhysicalStock();
            if (!$moves) return;
            $factor=\App\Support\Exact\Decimal::of(data_get($line->item,'presentation.quantity_unit',1));
            $quantity=$delta->multipliedBy($factor);
            if ($quantity->isZero()) return;
            $recordedWarehouse=$line->calculation_snapshot['inputs']['order_inventory_warehouse_id'] ?? null;
            if ($recordedWarehouse) $warehouse=\Modules\Inventory\Models\Warehouse::findOrFail($recordedWarehouse);
            else {
                $establishmentId=$line->warehouse_id
                    ? \Modules\Inventory\Models\Warehouse::findOrFail($line->warehouse_id)->establishment_id
                    : auth()->user()->establishment_id;
                $warehouse=\Modules\Inventory\Models\Warehouse::where('establishment_id',$establishmentId)->firstOrFail();
            }
            $stock=\Modules\Inventory\Models\ItemWarehouse::where('item_id',$line->item_id)->where('warehouse_id',$warehouse->id)->lockForUpdate()->firstOrFail();
            $stock->stock=$stock->exactValue('stock')->plus($quantity);
            if ($quantity->isNegative() && $stock->exactValue('stock')->isNegative() && \Modules\Inventory\Models\InventoryConfiguration::firstOrFail()->stock_control) {
                \App\Services\Payments\Classification::error('items','No hay inventario suficiente para la cantidad del pedido.');
            }
            $stock->save();
            $order->inventory_kardex()->create(['date_of_issue'=>date('Y-m-d'),'item_id'=>$line->item_id,'warehouse_id'=>$warehouse->id,'quantity'=>$quantity]);
        }




        /**
         *
         * Obtener id de la fila al editar pedido
         *
         * @param  array $row
         * @return int|null
         */
        private function getRowIdItem($row)
        {
            if (isset($row['id']) && $row['id']) {
                return $row['id'];
            }

            if (isset($row['record_id']) && $row['record_id']) {
                return $row['record_id'];
            }

            return null;
        }


        public function destroy_order_note_item($id)
        {

            DB::connection('tenant')->transaction(function () use ($id) {

                $orderId = OrderNoteItem::whereKey($id)->value('order_note_id');
                $order = OrderNote::query()->lockForUpdate()->findOrFail($orderId);
                if ((string)$order->state_type_id !== '01') \App\Services\Payments\Classification::error('order','No se puede editar un pedido anulado o rechazado.');
                if ($order->documents()->whereNotIn('state_type_id',\App\Models\Tenant\Document::VOIDED_REJECTED_IDS)->exists()
                    || $order->sale_notes()->whereNotIn('state_type_id',\App\Models\Tenant\Document::VOIDED_REJECTED_IDS)->exists()) {
                    \App\Services\Payments\Classification::error('order','No se puede editar un pedido que ya tiene un comprobante vigente.');
                }
                $item = $order->items()->lockForUpdate()->findOrFail($id);
                $this->assertSimpleOrderInventory($item);
                $item->delete();

            });

            return [
                'success' => true,
                'message' => 'Item eliminado'
            ];
        }

        public function duplicate(Request $request)
        {
            DB::connection('tenant')->transaction(function () use ($request) {
                $obj = OrderNote::query()->lockForUpdate()->findOrFail($request->id);
                $this->order_note = $obj->replicate();
                $this->order_note->external_id = Str::uuid()->toString();
                $this->order_note->state_type_id = '01';
                $this->order_note->save();
                foreach ($obj->items()->lockForUpdate()->get() as $row) {
                    $new = $row->replicate();
                    $new->order_note_id = $this->order_note->id;
                    $new->save();
                }
                $this->setFilename();
            });

            return [
                'success' => true,
                'data' => [
                    'id' => $this->order_note->id,
                ],
            ];

        }

        public function voided($id)
        {
            $this->updateStateType('11', $id);

            return [
                'success' => true,
                'message' => 'Pedido anulado con éxito'
            ];
        }

        public function filter()
        {
            $state_types = \App\Models\Tenant\StateType::whereIn('id', ['01', '03', '05', '07', '09', '13'])->get();

            return compact('state_types');
        }

        public function updateStateType($state_type_id, $id)
        {
            // ######## INICIO CAMBIO TRANSACCIONAL DE ESTADO DEL PEDIDO ########
            if (!in_array((string)$state_type_id,['01','03','05','07','09','11','13'],true)) {
                \App\Services\Payments\Classification::error('state_type_id','Seleccione un estado de pedido válido.');
            }
            DB::connection('tenant')->transaction(function () use ($id,$state_type_id) {
                $record=OrderNote::query()->lockForUpdate()->findOrFail($id);
                $previous=(string)$record->state_type_id; $next=(string)$state_type_id;
                if ($previous === $next) return;
                if (in_array($previous,['09','11'],true)) \App\Services\Payments\Classification::error('state_type_id','No se puede reactivar un pedido anulado o rechazado.');
                if (in_array($next,['09','11'],true)) {
                    if ($record->documents()->whereNotIn('state_type_id',\App\Models\Tenant\Document::VOIDED_REJECTED_IDS)->exists()
                        || $record->sale_notes()->whereNotIn('state_type_id',\App\Models\Tenant\Document::VOIDED_REJECTED_IDS)->exists()) {
                        \App\Services\Payments\Classification::error('order','No se puede anular un pedido con comprobantes vigentes.');
                    }
                    foreach ($record->items()->lockForUpdate()->get() as $line) $this->assertSimpleOrderInventory($line);
                }
                $record->state_type_id=$next; $record->save();
            });
            // ######## FIN CAMBIO TRANSACCIONAL DE ESTADO DEL PEDIDO ########

            return [
                'success' => true,
                'message' => 'Estado actualizado correctamente'
            ];
        }

        /**
         * @param      $inputs
         * @param null $order_note
         *
         * @return mixed
         * @deprecated  use mergeArray instead
         */
        public function mergeData($inputs, $order_note = null)
        {

            $this->company = Company::active();

            $values = [
                'user_id' => ($order_note) ? $order_note->user_id : auth()->id(),
                'external_id' => Str::uuid()->toString(),
                'customer' => PersonInput::set($inputs['customer_id']),
                'establishment' => EstablishmentInput::set($inputs['establishment_id']),
                'fiscal_environment' => $this->company->fiscal_environment,
                'state_type_id' => '01'
            ];

            $inputs->merge($values);

            return $inputs->all();
        }

        /**
         * @param $id
         *
         * @return array
         */
        public function searchCustomerById($id)
        {

            return $this->searchClientById($id);
        }

        public function download($external_id, $format)
        {
            $order_note = OrderNote::where('external_id', $external_id)->first();

            if (!$order_note) throw new Exception("El código {$external_id} es inválido, no se encontro el pedido relacionado");

            $this->reloadPDF($order_note, $format, $order_note->filename);

            return $this->downloadStorage($order_note->filename, 'order_note');
        }

        private function reloadPDF($order_note, $format, $filename)
        {
            $this->createPdf($order_note, $format, $filename);
        }

        public function toPrint($external_id, $format)
        {
            $order_note = OrderNote::where('external_id', $external_id)->first();

            if (!$order_note) throw new Exception("El código {$external_id} es inválido, no se encontro el pedido relacionado");

            $this->reloadPDF($order_note, $format, $order_note->filename);
            $temp = tempnam(sys_get_temp_dir(), 'order_note');

            file_put_contents($temp, $this->getStorage($order_note->filename, 'order_note'));

            /*
            $headers = [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$order_note->filename.'.pdf'.'"'
            ];
            */

            return response()->file($temp, $this->generalPdfResponseFileHeaders($order_note->filename));
        }

        public function email(Request $request)
        {

            $client = Person::find($request->customer_id);
            $order_note = OrderNote::find($request->id);
            $customer_email = $request->input('customer_email');

            // $this->reloadPDF($order_note, "a4", $order_note->filename);
            $email = $customer_email;
            $mailable = new OrderNoteEmail($client, $order_note);
            $id = (int)$order_note->id;
            $model = __FILE__ . ";;" . __LINE__;
            $sendIt = EmailController::SendMail($email, $mailable, $id, $model);
            /*
            Configuration::setConfigSmtpMail();
            $array_email = explode(',', $customer_email);
            if (count($array_email) > 1) {
                foreach ($array_email as $email_to) {
                    $email_to = trim($email_to);
                    if(!empty($email_to)) {
                        Mail::to($email_to)->send(new OrderNoteEmail($client, $order_note));
                    }
                }
            } else {
                Mail::to($customer_email)->send(new OrderNoteEmail($client, $order_note));
            }*/
            return [
                'success' => $sendIt,
                'message' => $sendIt ? 'El correo fue enviado satisfactoriamente.' : 'No se pudo enviar el correo. Revise la configuración y el registro de envíos.'
            ];
        }

        public function getQuotationToOrderNote(Quotation $id)
        {
            $company = Company::query()->first();
            $configuration = Configuration::query()->first();

            return $id->getCollectionData($company, $configuration, true);
        }

        /**
         * @return OrderNote
         */
        public function getOrderNote()
        {
            return $this->order_note;
        }

        /**
         * @param OrderNote $order_note
         *
         * @return OrderNoteController
         */
        public function setOrderNote(OrderNote $order_note)
        {
            $this->order_note = $order_note;
            return $this;
        }

    }
