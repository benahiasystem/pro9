<?php

namespace App\Http\Controllers\Tenant;

use App\CoreFacturalo\TicketPdf;
use App\CoreFacturalo\Helpers\Storage\StorageDocument;
use App\CoreFacturalo\Requests\Inputs\Common\EstablishmentInput;
use App\CoreFacturalo\Requests\Inputs\Common\PersonInput;
use App\CoreFacturalo\Template;
use App\Http\Controllers\Controller;
use App\Http\Controllers\SearchItemController;
use App\Http\Requests\Tenant\SaleNoteRequest;
use App\Http\Resources\Tenant\SaleNoteCollection;
use App\Http\Resources\Tenant\SaleNoteResource;
use App\Http\Resources\Tenant\SaleNoteResource2;
use App\Mail\Tenant\SaleNoteEmail;
use App\Models\Tenant\BankAccount;
use App\Models\Tenant\Catalogs\AffectationIgvType;
use App\Models\Tenant\Catalogs\AttributeType;
use App\Models\Tenant\Catalogs\ChargeDiscountType;
use App\Models\Tenant\Catalogs\CurrencyType;
use App\Models\Tenant\Cash;
use App\Models\Tenant\Catalogs\DocumentType;
use App\Models\Tenant\Catalogs\OperationType;
use App\Models\Tenant\Catalogs\PriceType;
use App\Models\Tenant\Company;
use App\Models\Tenant\Configuration;
use App\Models\Tenant\Dispatch;
use App\Models\Tenant\Establishment;
use App\Models\Tenant\Item;
use App\Models\Tenant\ItemWarehouse;
use App\Models\Tenant\PaymentMethodType;
use App\Models\Tenant\Person;
use App\Models\Tenant\SaleNote;
use App\Models\Tenant\SaleNoteItem;
use App\Models\Tenant\SaleNotePayment;
use App\Services\SalesCustomerIdentityPolicy;
use App\Models\Tenant\Document;
use App\Models\Tenant\Series;
use App\Services\SeriesResolver;
use App\Models\Tenant\User;
use App\Traits\OfflineTrait;
use Carbon\Carbon;
use ErrorException;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Modules\Document\Traits\SearchTrait;
use Modules\Finance\Traits\FinanceTrait;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Traits\InventoryTrait;
use Modules\Item\Models\ItemLot;
use Modules\Item\Models\ItemLotsGroup;
use Modules\Sale\Helpers\SaleNoteHelper;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\HTMLParserMode;
use App\Support\Pdf\Mpdf;
use App\Models\Tenant\DispatchSaleNote;
use App\Http\Resources\Tenant\DispatchSaleNoteCollection;
use Modules\Finance\Traits\FilePaymentTrait;
// use App\Http\Resources\Tenant\SaleNoteGenerateDocumentResource;
// use App\Models\Tenant\Warehouse;
use App\CoreFacturalo\HelperFacturalo;


class SaleNoteController extends Controller
{
    // ######## INICIO VERIFICACION FINAL DE CALCULOS ########
    private bool $checkingCalculation = false;
    private array $deferredPaymentFiles = [];
    // ######## FIN VERIFICACION FINAL DE CALCULOS ########


    use FinanceTrait;
    use InventoryTrait;
    use SearchTrait;
    use StorageDocument;
    use OfflineTrait;
    use FilePaymentTrait;

    protected $sale_note;
    protected $company;
    protected $apply_change;
    public $configuration;
    public $document;

    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            $user = $request->user();
            if ($user?->type === 'seller') {
                abort_unless($user->searchLevel('sale_notes'), 403);
            }
            return $next($request);
        })->only(['index','create','records','totals','saleNotesByClient','duplicate','anulate','recordsDispatch',
            'recordDispatch','recordsDispatchNote','statusUpdate','destroyStatus','destroy_sale_note_item','deleteRelationInvoice']);
    }

    public function index()
    {
        $company = Company::select('fiscal_environment')->first();
        $company_environment  = $company->fiscal_environment;
        $configuration = Configuration::select('ticket_58')->first();

        return view('tenant.sale_notes.index', compact('company_environment', 'configuration'));
    }


    public function create($id = null)
    {
        if ($id) SaleNote::withoutEagerLoads()->whereTypeUser()->findOrFail($id);
        $cash = Cash::where([['user_id', auth()->user()->id], ['state', true]])->first();

        if (!$cash) {
            return redirect()->route('tenant.cash.index', ['redirect_reason' => 'no_cash_sale_note']);
        }

        return view('tenant.sale_notes.form', compact('id'));
    }






    /**
     * Busca el texto $search en la cadena de caracteres $text
     * @param $search
     * @param $text
     * @return bool
     */
    public function searchInString($search, $text){
        return !(strpos($text, $search) === false);
    }

    public function columns()
    {
        return [
            'date_of_issue' => 'Fecha de emisión',
            'customer' => 'Cliente',
        ];
    }

    public function columns2()
    {
        return [
            // Series filtradas por contexto (oculta dedicadas / restringe al grupo activo). Ver SeriesResolver.
            'series' => app(SeriesResolver::class)->applyContext(Series::whereIn('document_type_id', ['80']))->get(),

        ];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return \App\Http\Resources\Tenant\SaleNoteCollection
     */
    public function records(Request $request)
    {

        $records = $this->getRecords($request);

        /* $records = new SaleNoteCollection($records->paginate(config('tenant.items_per_page')));
        dd($records); */
        return new SaleNoteCollection($records->paginate(config('tenant.items_per_page')));

    }


    /**
     * @param $request
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private function getRecords($request){
        if (!$request->filled('column')) {
            $request->merge(['column' => 'date_of_issue']);
        }
        $records = SaleNote::whereTypeUser();
        // Solo devuelve matriculas
        if($request != null && $request->has('onlySuscription') && (bool)$request->onlySuscription == true){
            $records->whereNotNull('grade')->whereNotNull('section') ;
        }
        // Solo devuelve Suscripciones que tengan relacion en user_rel_suscription_plans.
        if($request != null && $request->has('onlyFullSuscription') && (bool)$request->onlyFullSuscription == true){
            $records->whereNotNull('user_rel_suscription_plan_id')
                ->whereNull('grade')->whereNull('section')
            ;
        }
        if($request->column == 'customer'){
            $records->whereHas('person', function($query) use($request){
                                    $query
                                        ->where('name', 'like', "%{$request->value}%")
                                        ->orWhere('number', 'like', "%{$request->value}%");
                                })
                                ->latest();

        }else{
            $records->where($request->column, 'like', "%{$request->value}%")
                    ->latest('id');
        }
        if ($request->series === \App\Services\Fiscal\FiscalIdentity::EMPTY_SERIES_FILTER) {
            $records->where('series', '');
        } elseif($request->series) {
            $records->where('series', 'like', '%' . $request->series . '%');
        }
        if($request->number) {
            $records->where('number', 'like', '%' . $request->number . '%');
        }
        if($request->total_canceled != null) {
            $records->where('total_canceled', $request->total_canceled);
        }

        if($request->purchase_order) {
            $records->where('purchase_order', $request->purchase_order);
        }
        if($request->license_plate) {
            $records->where('license_plate', $request->license_plate);
        }
        if($request->observations) {
            $records->where('observation', 'like', '%' . $request->observations . '%');
        }
        return $records;
    }


    public function searchCustomers(Request $request)
    {

        $customers = \App\Http\Middleware\SabPwaWeb::requested($request)
            ? \App\Http\Middleware\SabPwaQuotations::searchCustomers($request->input)
            : Person::where(function ($query) use ($request): void {
                    $query->where('number','like', "%{$request->input}%")
                        ->orWhere('name','like', "%{$request->input}%");
                })->whereType('customers')->whereSalesIdentityActive()->orderBy('name')
                ->whereIsEnabled();
        $customers = $customers->get()->transform(function(Person $row) {
                                return $row->getCollectionData();
                                return [
                                    'id' => $row->id,
                                    'description' => $row->number.' - '.$row->name,
                                    'seller_id' => $row->seller_id,
                                    'seller' => $row->seller,
                                    'name' => $row->name,
                                    'number' => $row->number,
                                    'identity_document_type_id' => $row->identity_document_type_id,
                                    'identity_document_type_code' => $row->identity_document_type->code
                                ];
                            });

        return compact('customers');
    }

    public function tables()
    {
        $user = new User();
        if(\Auth::user()){
            $user = \Auth::user();
        }
        $establishment_id =  $user->establishment_id;
        $userId =  $user->id;
        $customers = $this->table('customers');
        $establishments = Establishment::where('id', auth()->user()->establishment_id)->get();
        $currency_types = CurrencyType::whereActive()->get();
        $discount_types = ChargeDiscountType::whereType('discount')->whereLevel('item')->get();
        $charge_types = ChargeDiscountType::whereType('charge')->whereLevel('item')->get();
        $global_charge_types = ChargeDiscountType::whereIn('id', ['50'])->get();
        $company = Company::active();
        $payment_method_types = PaymentMethodType::active()->get();
        $series = collect(app(SeriesResolver::class)->applyContext(Series::query())->get())->transform(function($row) {
            return [
                'id' => $row->id,
                'contingency' => (bool) $row->contingency,
                'document_type_id' => $row->document_type_id,
                'establishment_id' => $row->establishment_id,
                'number' => $row->number
            ];
        });
        $payment_destinations = $this->getPaymentDestinations();
        $configuration = Configuration::select('destination_sale','ticket_58')->first();
        // $sellers = User::GetSellers(false)->get();
        $sellers = User::getSellersToNvCpe($establishment_id,$userId)
            ->each(fn (User $seller) => $seller->makeHidden(['api_token', 'password']));
        $global_discount_types = ChargeDiscountType::getGlobalDiscounts();

        return compact('customers', 'establishments','currency_types', 'discount_types', 'configuration',
                         'charge_types','company','payment_method_types', 'series', 'payment_destinations','sellers', 'global_charge_types', 'global_discount_types');
    }

    public function changed($id)
    {
        $sale_note = SaleNote::whereTypeUser()->findOrFail($id);
        $sale_note->changed = true;
        $sale_note->save();
    }


    public function item_tables()
    {
        // $items = $this->table('items');
        $items = SearchItemController::getItemsToSaleNote();
        $categories = [];
        $affectation_igv_types = AffectationIgvType::whereActive()->get();
        $price_types = PriceType::whereActive()->get();
        $discount_types = ChargeDiscountType::whereType('discount')->whereLevel('item')->get();
        $charge_types = ChargeDiscountType::whereType('charge')->whereLevel('item')->get();
        $attribute_types = AttributeType::whereActive()->orderByDescription()->get();

        $operation_types = OperationType::whereActive()->get();
        $is_client = $this->getIsClient();

        return compact('items',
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
        if ($note = request()->attributes->get('sabSaleNote')) {
            if (request()->has('preview')) {
                $format = request()->query('preview');
                abort_unless(in_array($format, ['a4', 'a5', 'ticket', 'ticket_58'], true), 404);
                return $this->toPrint($note->external_id, $format)->deleteFileAfterSend();
            }
            $result = [
                'id' => $note->id, 'serie' => $note->series, 'number' => $note->number,
                'number_full' => $note->number_full, 'total' => $note->total, 'pwa_preview' => true,
            ];
            foreach (['a4','a5','ticket','ticket_58'] as $format) {
                $result['print_'.$format] = '/sale-notes/record/'.$note->id.'?preview='.$format;
            }
            return ['data' => $result];
        }
        $record = new SaleNoteResource(SaleNote::whereTypeUser()->findOrFail($id));

        return $record; //record
    }

    public function record2($id)
    {
        $record = new SaleNoteResource2(SaleNote::whereTypeUser()->findOrFail($id));

        return $record;
    }

    public function updateCustomFields(Request $request)
    {
        $request->validate([
            'id' => 'required|integer',
            'custom_fields_data' => 'nullable|array'
        ]);

        $saleNote = SaleNote::whereTypeUser()->findOrFail($request->input('id'));
        $saleNote->custom_fields_data = $request->input('custom_fields_data', []);
        $saleNote->save();

        return [
            'success' => true,
            'data' => $saleNote->custom_fields_data
        ];
    }

    public function store(SaleNoteRequest $request)
    {
        $data = $request->all();
        $user = $request->user();
        if ($user?->type === 'seller' && !$user->searchLevel('sale_notes')) {
            abort_unless(empty($data['id']) && $user->searchLevel('pos'), 403);
        }
        if (empty($data['source_module'])) {
            $existing = !empty($data['id']) ? SaleNote::withoutEagerLoads()->whereTypeUser()->findOrFail($data['id']) : null;
            $data['source_module'] = $existing ? $existing->source_module : 'WEB';
        }

        return $this->storeWithData($data);
    }


    public function storeWithData($inputs, bool $deferPdfUntilCommit = false)
    {
        // ######## INICIO MONEDA DOCUMENTAL DE VENTAS ########
        \App\Services\SalesDocumentCurrency::validate($inputs['currency_type_id'] ?? null);
        // ######## FIN MONEDA DOCUMENTAL DE VENTAS ########
        \App\Services\ThirdPartyInvoicePolicy::assertInput($inputs);
        // ######## INICIO POLITICA IDENTIDAD ACTIVA EN VENTAS ########
        SalesCustomerIdentityPolicy::assertCustomerAllowed($inputs['customer_id'] ?? null);
        // ######## FIN POLITICA IDENTIDAD ACTIVA EN VENTAS ########
        DB::connection('tenant')->beginTransaction();
        try {
            $isUpdate = true;
            if (!isset($inputs['id'])) {
                $inputs['id'] = false;
                $isUpdate = false;
            }
            $this->checkingCalculation = isset($inputs['expected_calculation']);
            $this->deferredPaymentFiles = [];
            Company::query()->lockForUpdate()->firstOrFail();
            $previousNote = $isUpdate ? SaleNote::whereTypeUser()->lockForUpdate()->findOrFail($inputs['id']) : null;
            if ($previousNote) $this->assertSaleNoteSourceEditable($previousNote);
            $previousCurrency = $previousNote ? $previousNote->currency_type_id : null;
            if ($previousNote && $previousNote->order_note_id && in_array((string)$previousNote->state_type_id, \App\Models\Tenant\Document::VOIDED_REJECTED_IDS, true)) {
                \App\Services\Payments\Classification::error('order_note_id','No se puede editar una nota de venta anulada o rechazada.');
            }
            if ($previousNote && (string)($inputs['order_note_id'] ?? $previousNote->order_note_id ?? '') !== (string)($previousNote->order_note_id ?? '')) {
                \App\Services\Payments\Classification::error('order_note_id','No se puede cambiar el pedido de origen de una nota.');
            }
            if ($previousNote && $previousNote->order_note_id && !array_key_exists('order_note_id',$inputs)) $inputs['order_note_id']=$previousNote->order_note_id;
            $inputs=\App\Services\Fiscal\OrderInvoiceInventory::prepare($inputs,true,$previousNote ? $previousNote->id : null);
            // ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
            if (!$isUpdate) {
                \App\Services\Payments\QuotationReceiptsRequired::assertPresent($inputs['quotation_id'] ?? null, $inputs['payments'] ?? []);
                \App\Services\Payments\TechnicalServiceReceiptsRequired::assertPresent($inputs['technical_service_id'] ?? null, $inputs['payments'] ?? []);
            }
            // ######## FIN CLASIFICACION DE COBROS Y CAJA ########
            $rates = app(\App\Services\ExchangeRates\SalesExchangeRateService::class);
            if ($previousNote?->sales_rate_claim_id) $inputs['exchange_rate_sale'] = $previousNote->exchange_rate_sale;
            $claim = $isUpdate ? null : $rates->apply($inputs, empty($inputs['quotation_id']) && empty($inputs['order_note_id']));
            $data = $this->mergeData($inputs, $isUpdate);

            // Preserve server-owned pack composition when an existing line is edited.
            $oldLines=$previousNote ? $previousNote->items()->lockForUpdate()->get()->keyBy('id') : collect();
            $oldPacks=$oldLines->filter(fn($line)=>isset($line->calculation_snapshot['inputs']['sale_note_pack_inventory']));
            $explicitIds=collect($data['items'])->pluck('record_id')->filter()->map(fn($id)=>(string)$id)->all();
            $unidentifiedCounts=collect($data['items'])->filter(fn($row)=>empty($row['record_id']))->countBy('item_id'); $usedPackLines=[];
            foreach ($data['items'] as &$row) {
                unset($row['_verified_sale_note_pack_inventory']);
                $recordId=$row['record_id'] ?? null;
                if ($recordId && (!$previousNote || !$oldLines->has($recordId))) \App\Services\Fiscal\FiscalAmounts::error('items','La partida no pertenece a esta nota de venta.');
                $old=$recordId ? $oldPacks->get($recordId) : null;
                if (!$recordId) {
                    $matches=$oldPacks->where('item_id',$row['item_id'])->reject(fn($line)=>in_array((string)$line->id,$explicitIds,true));
                    if ($matches->count() && (($unidentifiedCounts[$row['item_id']] ?? 0)!==1 || $matches->count()!==1)) {
                        \App\Services\Fiscal\FiscalAmounts::error('items','Identifique cada partida original del paquete para conservar su composición.');
                    }
                    if ($matches->count()===1) $old=$matches->first();
                }
                if ($old && (int)$old->item_id===(int)$row['item_id']) {
                    if (isset($usedPackLines[$old->id])) \App\Services\Fiscal\FiscalAmounts::error('items','La partida del paquete está repetida.');
                    $usedPackLines[$old->id]=true;
                    $row['_verified_sale_note_pack_inventory']=$old->calculation_snapshot['inputs']['sale_note_pack_inventory'];
                }
            }
            unset($row);

            $this->sale_note =  SaleNote::query()->updateOrCreate(['id' => $inputs['id']], $data);
            $rates->link($this->sale_note, $claim);

            // ######## INICIO CALCULOS EXACTOS SAB ########
            \App\Support\Exact\CommercialCalculation::defer($this->sale_note, function () use ($data) {
            //se elimina los items para activar el evento deleted del modelo y controlar el inventario
            $this->deleteAllItems($this->sale_note->items);


            foreach($data['items'] as $row)
            {

                // $item_id = isset($row['id']) ? $row['id'] : null;
                $item_id = isset($row['record_id']) ? $row['record_id'] : null;
                $sale_note_item = SaleNoteItem::query()->firstOrNew(['id' => $item_id]);
                if ($sale_note_item->exists && $sale_note_item->sale_note_id != $this->sale_note->id) abort(403);

                if(isset($row['item']['lots'])){
                    $row['item']['lots'] = isset($row['lots']) ? $row['lots']:$row['item']['lots'];
                }

                $this->setIdLoteSelectedToItem($row);
                $sale_note_item->fill($row);
                $sale_note_item->sale_note_id = $this->sale_note->id;
                if (isset($row['_verified_sale_note_pack_inventory'])) $sale_note_item->setRelation('verifiedSaleNotePackInventory',(object)$row['_verified_sale_note_pack_inventory']);
                $sale_note_item->save();

                if(isset($row['lots'])){

                    foreach($row['lots'] as $lot) {
                        $record_lot = ItemLot::query()->findOrFail($lot['id']);
                        $record_lot->has_sale = true;
                        $record_lot->update();
                    }
                }

                // control de lotes

                $id_lote_selected = $this->getIdLoteSelectedItem($row);

                // si tiene lotes y no fue generado a partir de otro documento (pedido...)
                if($id_lote_selected && !$this->sale_note->isGeneratedFromExternalRecord())
                {
                    if(is_array($id_lote_selected))
                    {
                        // presentacion - factor de lista de precios
                        $quantity_unit = isset($sale_note_item->item->presentation->quantity_unit) ? $sale_note_item->item->presentation->quantity_unit : 1;

                        foreach ($id_lote_selected as $item)
                        {
                            $lot = ItemLotsGroup::query()->find($item['id']);
                            $lot->quantity = $lot->quantity - ($quantity_unit * $item['compromise_quantity']);
                            $this->validateStockLotGroup($lot, $sale_note_item);
                            $lot->save();
                        }

                    }
                    else {

                        $quantity_unit = 1;
                        if(isset($row['item']) && isset($row['item']['presentation'])&&isset($row['item']['presentation']['quantity_unit'])){
                            $quantity_unit = $row['item']['presentation']['quantity_unit'];
                        }
                        $lot = ItemLotsGroup::find($id_lote_selected);
                        $lot->quantity = ($lot->quantity - ($row['quantity'] * $quantity_unit));
                        $lot->save();
                    }

                }
                // control de lotes

            }

            });
            // ######## FIN CALCULOS EXACTOS SAB ########
            //pagos
            $payments = $isUpdate
                ? \App\Services\Payments\ExistingReceipts::synchronize($this->sale_note, $data['payments'], $previousCurrency, filter_var($inputs['preserve_existing_payments'] ?? false, FILTER_VALIDATE_BOOLEAN))
                : $data['payments'];
            $this->savePayments($this->sale_note, $payments, $isUpdate,
                filter_var($inputs['separate_cash_change'] ?? false, FILTER_VALIDATE_BOOLEAN));
            $this->saveFee($this->sale_note, $data['fee'] ?? []);

            \App\Services\Payments\CalculationExpectation::verify($this->sale_note,$inputs);
            if (request()->attributes->get('sabPwaCashNote') === true) {
                \App\Http\Middleware\SabPwaSaleNotes::confirmCashSale($this->sale_note, $inputs);
            }
            foreach ($this->deferredPaymentFiles as [$fileInput,$receipt]) $this->saveFilesFromPayments($fileInput,$receipt,'sale_notes');
            $this->deferredPaymentFiles = [];

            $this->setFilename();
            $this->regularizePayments();
            $writeConnection=DB::connection('tenant');
            if ($deferPdfUntilCommit || ($writeConnection->transactionLevel()>1 && !$this->compensatesPdfOnRollback())) {
                $note = $this->sale_note;
                DB::connection('tenant')->afterCommit(function () use ($note) {
                    try { $this->createPdf($note, 'a4', $note->filename); }
                    catch (\Throwable $e) { \Log::warning('No se pudo generar el PDF de la nota de Hotel después del cierre.', ['sale_note_id'=>$note->id, 'error'=>get_class($e)]); }
                });
            } else {
                if ($writeConnection instanceof \App\Database\PostgresConnection) $writeConnection->assertBeforeCommitValidations();
                $this->createPdf($this->sale_note,"a4", $this->sale_note->filename);
            }
            DB::connection('tenant')->commit();

            return [
                'success' => true,
                'data' => [
                    'id' => $this->sale_note->id,
                    'number_full' => $this->sale_note->number_full,
                ],
                'links' => [
                    'print_ticket' => url('')."/sale-notes/print/{$this->sale_note->external_id}/ticket",
                ]
            ];

        }
        catch(Exception $e)
        {
            if ($e instanceof \App\Services\Payments\CalculationChanged ||
                ($e instanceof \Illuminate\Validation\ValidationException && isset($e->errors()['exchange_rate_sale']))) {
                DB::connection('tenant')->rollBack();
                throw $e;
            }
            $this->generalWriteErrorLog($e);

            DB::connection('tenant')->rollBack();
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    /** A batch with file restoration can keep PDF failure inside its database write. */
    protected function compensatesPdfOnRollback(): bool
    {
        return false;
    }

    private function saveFee($document, $fee)
    {
        // Al editar, reemplazar cuotas (evita acumular historial de crédito en el PDF).
        $document->fee()->delete();

        // ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
        $paid = \App\Support\Exact\Decimal::of(0);
        foreach ($document->payments()->get() as $payment) {
            $paid = $paid->plus(\App\Support\Exact\Decimal::readRequired($payment, 'payment'));
        }
        $total = $document->total_payable === null ? $document->exactValue('total') : $document->exactValue('total_payable');
        $outstanding = \App\Support\Exact\Decimal::max(0, $total->minus($paid));
        \App\Support\Exact\Installments::save($document,array_values($fee),$outstanding);
        // ######## FIN CLASIFICACION DE COBROS Y CAJA ########

        $document->unsetRelation('fee');
    }

    /**
     *
     * Obtener lote seleccionado
     *
     * @todo regularizar lots_group, no se debe guardar en bd, ya que tiene todos los lotes y no los seleccionados, reemplazar por IdLoteSelected
     *
     * @param  array $row
     * @return array
     */
    private function getIdLoteSelectedItem($row)
    {
        $id_lote_selected = null;

        if(isset($row['IdLoteSelected']))
        {
            $id_lote_selected = $row['IdLoteSelected'];
        }
        else
        {
            if(isset($row['item']['lots_group']))
            {
                $id_lote_selected = collect($row['item']['lots_group'])->where('compromise_quantity', '>', 0)->toArray();
            }
        }

        return $id_lote_selected;
    }


    /**
     *
     * Asignar lote a item (regularizar propiedad en json item)
     *
     * @param  array $row
     * @return void
     */
    private function setIdLoteSelectedToItem(&$row)
    {
        if(isset($row['IdLoteSelected']))
        {
            $row['item']['IdLoteSelected'] = $row['IdLoteSelected'];
        }
        else
        {
            $row['item']['IdLoteSelected'] = isset($row['item']['IdLoteSelected']) ? $row['item']['IdLoteSelected'] : null;
        }
    }


    private function regularizePayments(){
        // ######## INICIO CALCULOS EXACTOS SAB ########
        $balance = \App\Support\Exact\SaleNoteBalance::values($this->sale_note, true);
        $this->sale_note->total_canceled = $balance['total_difference']->isZero();
        $this->sale_note->save();
        // ######## FIN CALCULOS EXACTOS SAB ########
    }


    public function destroy_sale_note_item($id)
    {
        DB::connection('tenant')->transaction(function () use ($id) {
            Company::query()->lockForUpdate()->firstOrFail();
            $sourceId=SaleNoteItem::whereKey($id)->value('sale_note_id');
            $note=SaleNote::whereTypeUser()->lockForUpdate()->findOrFail($sourceId);
            $this->assertSaleNoteSourceEditable($note);
            $item=$note->items()->lockForUpdate()->findOrFail($id);
            if ($note->order_note_id) \App\Services\Payments\Classification::error('items','Las partidas de una nota generada desde un pedido se conservan completas.');
            if(isset($item->item->lots)) foreach($item->item->lots as $lot) {
                $record_lot = ItemLot::findOrFail($lot->id);
                $record_lot->has_sale = false;
                $record_lot->update();
            }
            $item->delete();
        });

        return [
            'success' => true,
            'message' => 'eliminado'
        ];
    }

    public function mergeData($inputs, $isUpdate = false)
    {

        $this->company = Company::active();

        // Para matricula, se busca el hijo en atributos
        $attributes = $inputs['attributes']??[];
        $children = $attributes['children_customer_id']??null;
        $type_period = isset($inputs['type_period']) ? $inputs['type_period'] : null;
        $quantity_period = isset($inputs['quantity_period']) ? $inputs['quantity_period'] : null;
        $d_of_issue = new Carbon($inputs['date_of_issue']);
        $automatic_date_of_issue = null;

        if($type_period && $quantity_period > 0){

            $add_period_date = ($type_period == 'month') ? $d_of_issue->addMonths($quantity_period): $d_of_issue->addYears($quantity_period);
            $automatic_date_of_issue = $add_period_date->format('Y-m-d');

        }

        if (key_exists('series_id', $inputs)) {
            $series = Series::query()->find($inputs['series_id'])->number;
        } else {
            $series = \App\Services\SeriesNumbering::normalizeCode($inputs['series'] ?? null);
        }

        $number = null;

        if($inputs['id'])
        {
            $number = $inputs['number'];
            $sale_note = SaleNote::find($inputs['id']);
        }
        else{

            $number = '#';

        }
        $seller_id = isset($inputs['seller_id'])?(int)$inputs['seller_id']:0;
        if($seller_id == 0){
            $seller_id = auth()->id();
        }
        $additional_information = isset($inputs['additional_information'])?$inputs['additional_information']:'';


        $values = [
            'additional_information' => $additional_information,
            'automatic_date_of_issue' => $automatic_date_of_issue,
            'user_id' => $isUpdate ? $sale_note->user_id : auth()->id(),
            'seller_id' => $seller_id,
            'external_id' => Str::uuid()->toString(),
            'customer' => PersonInput::set($inputs['customer_id']),
            'establishment' => EstablishmentInput::set($inputs['establishment_id']),
            'fiscal_environment' => $this->company->fiscal_environment,
            'state_type_id' => '01',
            'series' => $series,
            'number' => $number
        ];
        if(!empty($children)){
            $customer = PersonInput::set($inputs['customer_id']);
            $customer['children'] = PersonInput::set($children);
            $values['customer'] = $customer;
        }

        $this->setDataPointSystemToValues($values, $inputs);


        unset($inputs['series_id']);

//        $inputs->merge($values);
        $inputs = array_merge($inputs, $values);

        if (trim(strip_tags(html_entity_decode($inputs['terms_condition'] ?? ''))) === '') {
            if (!array_key_exists('show_terms_condition', $inputs)
                || filter_var($inputs['show_terms_condition'], FILTER_VALIDATE_BOOLEAN)) {
                $configuration = Configuration::select('terms_condition_sale')->first();
                $inputs['terms_condition'] = $configuration->terms_condition_sale ?? '';
            }
        }

        return $inputs;
    }


    /**
     * Configuración de sistema por puntos
     *
     * @param  array $values
     * @param  array $inputs
     * @return void
     */
    private function setDataPointSystemToValues(&$values, $inputs)
    {
        $configuration = Configuration::getDataPointSystem();

        $created_from_pos = $inputs['created_from_pos'] ?? false;

        if($created_from_pos && $configuration->enabled_point_system)
        {
            $values['point_system'] = $configuration->enabled_point_system;
            $values['point_system_data'] = [
                'point_system_sale_amount' => $configuration->point_system_sale_amount,
                'quantity_of_points' => $configuration->quantity_of_points,
                'round_points_of_sale' => $configuration->round_points_of_sale,
            ];
        }
    }


//    public function recreatePdf($sale_note_id)
//    {
//        $this->sale_note = SaleNote::find($sale_note_id);
//        $this->createPdf();
//    }

    private function setFilename()
    {
        $name = [$this->sale_note->series === '' ? 'SIN_SERIE_S'.$this->sale_note->establishment_id : $this->sale_note->series, $this->sale_note->number, date('Ymd')];
        $this->sale_note->filename = join('-', $name);

        $this->sale_note->unique_filename = $this->sale_note->fiscal_environment . '-' . $this->sale_note->filename; //campo único para evitar duplicados

        $this->sale_note->save();
    }

    public function toPrint($external_id, $format) {


        $sale_note = SaleNote::where('external_id', $external_id)
            ->when(auth()->user()?->type === 'seller', fn($query) => $query->whereTypeUser())->firstOrFail();

        if (!$sale_note) throw new Exception("El código {$external_id} es inválido, no se encontro la nota de venta relacionada");

        $this->reloadPDF($sale_note, $format, $sale_note->filename);
        $temp = tempnam(sys_get_temp_dir(), 'sale_note');

        file_put_contents($temp, $this->getStorage($sale_note->filename, 'sale_note'));

        /*
        $headers = [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$sale_note->filename.'.pdf'.'"'
        ];
        */

        return response()->file($temp, $this->generalPdfResponseFileHeaders($sale_note->filename));
    }

    private function reloadPDF($sale_note, $format, $filename) {
        $this->createPdf($sale_note, $format, $filename);
    }


    /**
     *
     * Obtener el ancho del ticket dependiendo del formato
     *
     * @param  string $format_pdf
     * @return int
     */
    public function getWidthTicket($format_pdf)
    {
        return TicketPdf::saleNoteWidth($format_pdf);
    }


    public function createPdf($sale_note = null, $format_pdf = null, $filename = null, $output = 'pdf')
    {
        ini_set("pcre.backtrack_limit", "5000000");
        $template = new Template();
        $pdf = new Mpdf();

        $this->company = ($this->company != null) ? $this->company : Company::active();
        $this->document = ($sale_note != null) ? $sale_note : $this->sale_note;

        $this->configuration = Configuration::first();
        // $configuration = $this->configuration->formats;
        $base_template = Establishment::find($this->document->establishment_id)->template_pdf;
        if (in_array($format_pdf, ['ticket', 'ticket_58', 'ticket_80'])) {
            $base_template = Establishment::find($this->document->establishment_id)->template_ticket_pdf;
        }

        $html = $template->pdf($base_template, "sale_note", $this->company, $this->document, $format_pdf);

        $pdf_margin_top = 2;
        $pdf_margin_right = 5;
        $pdf_margin_bottom = 0;
        $pdf_margin_left = 5;

        if (in_array($format_pdf, ['ticket', 'ticket_58', 'ticket_80'], true)) {
            $width = $this->getWidthTicket($format_pdf);
            $company_logo      = ($this->company->logo) ? 40 : 0;
            $company_name      = (strlen($this->company->name) / 20) * 10;
            $company_address   = (strlen($this->document->establishment->address) / 30) * 10;
            $company_number    = $this->document->establishment->telephone != '' ? '10' : '0';
            $customer_name     = strlen($this->document->customer->name) > '25' ? '10' : '0';
            $customer_address  = (strlen((string) ($this->document->customer->address ?? '')) / 200) * 10;
            $p_order           = $this->document->purchase_order != '' ? '10' : '0';

            $total_exportation = $this->document->total_exportation != '' ? '10' : '0';
            $total_free        = $this->document->total_free != '' ? '10' : '0';
            $total_unaffected  = $this->document->total_unaffected != '' ? '10' : '0';
            $total_exonerated  = $this->document->total_exonerated != '' ? '10' : '0';
            $total_taxed       = $this->document->total_taxed != '' ? '10' : '0';
            $quantity_rows     = count($this->document->items);
            $discount_global = 0;
            $extra_by_item_description = 0;
            foreach ($this->document->items as $it) {
                if(strlen($it->item->description)>100){
                    $extra_by_item_description +=24;
                }
                if (in_array($format_pdf, ['ticket','ticket_58'], true)) {
                    if (strlen(\App\Support\Exact\Decimal::represent(\App\Support\Exact\Decimal::read($it, 'quantity'))) > 7) {
                        $extra_by_item_description += 6;
                    }
                    if ($base_template === 'modern-2027') {
                        $extra_by_item_description += 4 * max(0, (int) ceil(mb_strlen(strip_tags((string) $it->item->description)) / 22) - 1);
                    }
                    if ($format_pdf === 'ticket_58' && $base_template === 'marca_de_agua') {
                        foreach ((array) ($it->item->IdLoteSelected ?? []) as $lot) {
                            $code=trim((string) data_get($lot, 'code', ''));
                            if ($code !== '') $extra_by_item_description += 5 * (int) ceil((mb_strlen($code) + mb_strlen((string) data_get($lot, 'date_of_due', '')) + 12) / 25);
                        }
                        foreach ((array) ($it->item->lots ?? []) as $serial) {
                            $code=trim((string) data_get($serial, 'series', ''));
                            if (data_get($serial, 'has_sale') && $code !== '') $extra_by_item_description += 5 * (int) ceil((mb_strlen($code) + 7) / 25);
                        }
                    }
                }
                if ($it->discounts) {
                    $discount_global = $discount_global + 1;
                }
            }
            $legends = $this->document->legends != '' ? '10' : '0';
            $bank_accounts = BankAccount::count() * 6;
            $base_height = 120;

            $ticketConfig = [
                'mode' => 'utf-8',
                'format' => [
                    $width,
                    $base_height + (str_contains($html,'data-pdf-unit-price-rounding') ? 20 : 0) + ((in_array($format_pdf, ['ticket','ticket_58'], true) && in_array($base_template, ['default','modern-2027'], true)) ? 6 : 0) +
                    ($quantity_rows * 8)+
                    (($format_pdf === 'ticket_58' && in_array($base_template, ['Plantilla_personalizable','default','marca_de_agua'], true)) ? $quantity_rows * 20 : 0) +
                    (($format_pdf === 'ticket_58' && $base_template === 'modern-2027')
                        ? \App\Support\Exact\PdfQuantities::extraHeight58($this->document->items) : 0) +
                    ($discount_global * 3) +
                    $company_logo +
                    $company_name +
                    $company_address +
                    $company_number +
                    $customer_name +
                    $customer_address +
                    $p_order +
                    $legends +
                    $bank_accounts +
                    $total_exportation +
                    $total_free +
                    $total_unaffected +
                    $total_exonerated +
                    $extra_by_item_description +
                    $total_taxed],
                'margin_top' => $pdf_margin_top,
                'margin_right' => $pdf_margin_right,
                'margin_bottom' => $pdf_margin_bottom,
                'margin_left' => $pdf_margin_left,
                'default_font' => 'monospace'
            ];
            $pdf = new Mpdf($ticketConfig);
        } else if($format_pdf === 'a5'){

            $company_name      = (strlen($this->company->name) / 20) * 10;
            $company_address   = (strlen($this->document->establishment->address) / 30) * 10;
            $company_number    = $this->document->establishment->telephone != '' ? '10' : '0';
            $customer_name     = strlen($this->document->customer->name) > '25' ? '10' : '0';
            $customer_address  = (strlen((string) ($this->document->customer->address ?? '')) / 200) * 10;
            $p_order           = $this->document->purchase_order != '' ? '10' : '0';

            $total_exportation = $this->document->total_exportation != '' ? '10' : '0';
            $total_free        = $this->document->total_free != '' ? '10' : '0';
            $total_unaffected  = $this->document->total_unaffected != '' ? '10' : '0';
            $total_exonerated  = $this->document->total_exonerated != '' ? '10' : '0';
            $total_taxed       = $this->document->total_taxed != '' ? '10' : '0';
            $quantity_rows     = count($this->document->items);
            $discount_global = 0;
            foreach ($this->document->items as $it) {
                if ($it->discounts) {
                    $discount_global = $discount_global + 1;
                }
            }
            $legends           = $this->document->legends != '' ? '10' : '0';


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

                $pdf = new Mpdf([
                    'fontDir' => array_merge($fontDirs, [
                        app_path('CoreFacturalo'.DIRECTORY_SEPARATOR.'Templates'.
                                                DIRECTORY_SEPARATOR.'pdf'.
                                                DIRECTORY_SEPARATOR.$base_template.
                                                DIRECTORY_SEPARATOR.'font')
                    ]),
                    'fontdata' => $fontData + [
                        'custom_bold' => [
                            'R' => $pdf_font_bold.'.ttf',
                        ],
                        'custom_regular' => [
                            'R' => $pdf_font_regular.'.ttf',
                        ],
                    ],
                    'default_font' => 'arial'
                ]);
            }
            else {
                $pdf = new Mpdf([
                    'default_font' => 'arial'
                ]);
            }

        }

        $path_css = app_path('CoreFacturalo'.DIRECTORY_SEPARATOR.'Templates'.
                                             DIRECTORY_SEPARATOR.'pdf'.
                                             DIRECTORY_SEPARATOR.$base_template.
                                             DIRECTORY_SEPARATOR.'style.css');

        $stylesheet = file_get_contents($path_css);

        // para impresion automatica
        if($output == 'html') return $this->getHtmlDirectPrint($pdf, $stylesheet, $html);

        $footer = config('tenant.pdf_template_footer')
            ? $template->pdfFooter($base_template === 'full_height' ? 'default' : $base_template, $this->document)
            : null;
        if (isset($ticketConfig)) {
            $pdf = TicketPdf::saleNote($pdf, $ticketConfig, $stylesheet, $html, $footer);
        } else {
            $pdf->WriteHTML($stylesheet, HTMLParserMode::HEADER_CSS);
            $pdf->WriteHTML($html, HTMLParserMode::HTML_BODY);
            if ($footer !== null) {
                $pdf->SetHTMLFooter($footer);
            }
        }

        $helper_facturalo = new HelperFacturalo();

        if($helper_facturalo->isAllowedAddDispatchTicket($format_pdf, 'sale-note', $this->document))
        {
            $helper_facturalo->addDocumentDispatchTicket($pdf, $this->company, $this->document, [
                $template,
                $base_template,
                $width,
                ($quantity_rows * 8) + $extra_by_item_description +200
            ]);
        }
        if($helper_facturalo->isAllowedAddDispatchTicketIndividual($format_pdf, 'sale-note'))
        {
            $helper_facturalo->addDocumentDispatchTicket($pdf, $this->company, $this->document, [
                $template,
                $base_template,
                $width,
                ($quantity_rows * 8) + $extra_by_item_description +200
            ], true);
        }


        $bytes = $pdf->output('', 'S');
        if ($output === 'string') return $bytes;
        $this->uploadFile($this->document->filename, $bytes, 'sale_note');
    }


    /**
     *
     * Html para impresion directa
     *
     * @param  Mpdf $pdf
     * @param  string $stylesheet
     * @param  string $html
     * @return string
     */
    public function getHtmlDirectPrint(&$pdf, $stylesheet, $html)
    {
        $path_html = app_path('CoreFacturalo' . DIRECTORY_SEPARATOR . 'Templates' . DIRECTORY_SEPARATOR . 'pdf' . DIRECTORY_SEPARATOR . 'ticket_html.css');
        $ticket_html = file_get_contents($path_html);
        $pdf->WriteHTML($ticket_html, HTMLParserMode::HEADER_CSS);
        $pdf->WriteHTML($html, HTMLParserMode::HTML_BODY);

        return "<style>".$ticket_html.$stylesheet."</style>".$html;
    }


    /**
     *
     * Impresión directa en pos
     *
     * @param  int $id
     * @param  string $format
     * @return string
     */
    public function toTicket($id, $format = 'ticket')
    {
        $document = SaleNote::whereTypeUser()->findOrFail($id);

        if (!$document) throw new Exception("El código {$id} es inválido, no se encontro documento relacionado");

        return $this->createPdf($document, $format, $document->filename, 'html');
    }


    public function uploadFile($filename, $file_content, $file_type)
    {
        $this->uploadStorage($filename, $file_content, $file_type);
    }



    public function table($table)
    {
        switch ($table) {
            case 'customers':

                $customers = Person::whereType('customers')
                    ->whereSalesIdentityActive()
                    ->whereIsEnabled()->orderBy('name')->take(20)->get()->transform(function(Person$row) {
                    return $row->getCollectionData();
                    return [
                        'id' => $row->id,
                        'description' => $row->number.' - '.$row->name,
                        'seller' => $row->seller,
                        'seller_id' => $row->seller_id,
                        'name' => $row->name,
                        'number' => $row->number,
                        'identity_document_type_id' => $row->identity_document_type_id,
                        'identity_document_type_code' => $row->identity_document_type->code
                    ];
                });
                return $customers;

                break;

            case 'items':

                return SearchItemController::getItemsToSaleNote();
                $establishment_id = auth()->user()->establishment_id;
                $warehouse = Warehouse::where('establishment_id', $establishment_id)->first();
                // $warehouse_id = ($warehouse) ? $warehouse->id:null;

                $items_u = Item::whereWarehouse()->whereIsActive()->whereNotIsSet()->orderBy('description')->take(20)->get();

                $items_s = Item::where('unit_type_id','SERV')->whereIsActive()->orderBy('description')->take(10)->get();

                $items = $items_u->merge($items_s);

                return collect($items)->transform(function($row) use($warehouse){

                    /** @var Item $row */
                    return $row->getDataToItemModal($warehouse);
                    /* Movido al modelo */
                    $detail = $this->getFullDescription($row, $warehouse);
                    return [
                        'id' => $row->id,
                        'full_description' => $detail['full_description'],
                        'brand' => $detail['brand'],
                        'category' => $detail['category'],
                        'stock' => $detail['stock'],
                        'description' => $row->description,
                        'currency_type_id' => $row->currency_type_id,
                        'currency_type_symbol' => $row->currency_type->symbol,
                        'sale_unit_price' => round($row->sale_unit_price, 2),
                        'purchase_unit_price' => $row->purchase_unit_price,
                        'unit_type_id' => $row->unit_type_id,
                        'sale_affectation_igv_type_id' => $row->sale_affectation_igv_type_id,
                        'purchase_affectation_igv_type_id' => $row->purchase_affectation_igv_type_id,
                        'has_igv' => (bool) $row->has_igv,
                        'lots_enabled' => (bool) $row->lots_enabled,
                        'series_enabled' => (bool) $row->series_enabled,
                        'is_set' => (bool) $row->is_set,
                        'warehouses' => collect($row->warehouses)->transform(function($row) use($warehouse_id){
                            return [
                                'warehouse_id' => $row->warehouse->id,
                                'warehouse_description' => $row->warehouse->description,
                                'stock' => $row->stock,
                                'checked' => ($row->warehouse_id == $warehouse_id) ? true : false,
                            ];
                        }),
                        'item_unit_types' => $row->item_unit_types,
                        'lots' => [],
                        // 'lots' => $row->item_lots->where('has_sale', false)->where('warehouse_id', $warehouse_id)->transform(function($row) {
                        //     return [
                        //         'id' => $row->id,
                        //         'series' => $row->series,
                        //         'date' => $row->date,
                        //         'item_id' => $row->item_id,
                        //         'warehouse_id' => $row->warehouse_id,
                        //         'has_sale' => (bool)$row->has_sale,
                        //         'lot_code' => ($row->item_loteable_type) ? (isset($row->item_loteable->lot_code) ? $row->item_loteable->lot_code:null):null
                        //     ];
                        // }),
                        'lots_group' => collect($row->lots_group)->transform(function($row){
                            return [
                                'id'  => $row->id,
                                'code' => $row->code,
                                'quantity' => $row->quantity,
                                'date_of_due' => $row->date_of_due,
                                'checked'  => false
                            ];
                        }),
                        'lot_code' => $row->lot_code,
                        'date_of_due' => $row->date_of_due
                    ];
                });


                break;
            default:

                return [];

                break;
        }
    }


    public function searchItems(Request $request)
    {

        // dd($request->all());
        $establishment_id = auth()->user()->establishment_id;
        $warehouse = Warehouse::where('establishment_id', $establishment_id)->first();
        $warehouse_id = ($warehouse) ? $warehouse->id : null;
        /*
        $items_not_services = $this->getItemsNotServices($request);
        $items_services = $this->getItemsServices($request);
        $all_items = $items_not_services->merge($items_services);

        $items = collect($all_items)->transform(function($row) use($warehouse_id, $warehouse){
        */
        $items = SearchItemController::getItemsToSaleNote($request);

        /*
        $items = SearchItemController::getItemsToSaleNote($request)->transform(function ($row) use ($warehouse_id, $warehouse) {
            $detail = $this->getFullDescription($row, $warehouse);

            return [
                'id' => $row->id,
                'full_description' => $detail['full_description'],
                'brand' => $detail['brand'],
                'category' => $detail['category'],
                'stock' => $detail['stock'],
                'description' => $row->description,
                'currency_type_id' => $row->currency_type_id,
                'currency_type_symbol' => $row->currency_type->symbol,
                'sale_unit_price' => round($row->sale_unit_price, 2),
                'purchase_unit_price' => $row->purchase_unit_price,
                'unit_type_id' => $row->unit_type_id,
                'sale_affectation_igv_type_id' => $row->sale_affectation_igv_type_id,
                'purchase_affectation_igv_type_id' => $row->purchase_affectation_igv_type_id,
                'has_igv' => (bool)$row->has_igv,
                'lots_enabled' => (bool)$row->lots_enabled,
                'series_enabled' => (bool)$row->series_enabled,
                'is_set' => (bool)$row->is_set,
                'warehouses' => collect($row->warehouses)->transform(function ($row) use ($warehouse_id) {
                    return [
                        'warehouse_id' => $row->warehouse->id,
                        'warehouse_description' => $row->warehouse->description,
                        'stock' => $row->stock,
                        'checked' => ($row->warehouse_id == $warehouse_id) ? true : false,
                    ];
                }),
                'item_unit_types' => $row->item_unit_types,
                'lots' => [],
                'lots_group' => collect($row->lots_group)->transform(function ($row) {
                    return [
                        'id' => $row->id,
                        'code' => $row->code,
                        'quantity' => $row->quantity,
                        'date_of_due' => $row->date_of_due,
                        'checked' => false
                    ];
                }),
                'lot_code' => $row->lot_code,
                'date_of_due' => $row->date_of_due
            ];
        });
*/
        return compact('items');

    }


    public function searchItemById($id)
    {
        return  SearchItemController::getItemsToSaleNote(null, $id);
        $establishment_id = auth()->user()->establishment_id;
        $warehouse = Warehouse::where('establishment_id', $establishment_id)->first();
        $search_item = $this->getItemsNotServicesById($id);

        if(count($search_item) == 0){
            $search_item = $this->getItemsServicesById($id);
        }

        $items = collect($search_item)->transform(function($row) use($warehouse){
            $detail = $this->getFullDescription($row, $warehouse);
            return [
                'id' => $row->id,
                'full_description' => $detail['full_description'],
                'brand' => $detail['brand'],
                'category' => $detail['category'],
                'stock' => $detail['stock'],
                'description' => $row->description,
                'currency_type_id' => $row->currency_type_id,
                'currency_type_symbol' => $row->currency_type->symbol,
                'sale_unit_price' => round($row->sale_unit_price, 2),
                'purchase_unit_price' => $row->purchase_unit_price,
                'unit_type_id' => $row->unit_type_id,
                'sale_affectation_igv_type_id' => $row->sale_affectation_igv_type_id,
                'purchase_affectation_igv_type_id' => $row->purchase_affectation_igv_type_id,
                'has_igv' => (bool)$row->has_igv,
                'lots_enabled' => (bool)$row->lots_enabled,
                'series_enabled' => (bool)$row->series_enabled,
                'is_set' => (bool)$row->is_set,
                'warehouses' => collect($row->warehouses)->transform(function ($row) use ($warehouse) {
                    return [
                        'warehouse_id' => $row->warehouse->id,
                        'warehouse_description' => $row->warehouse->description,
                        'stock' => $row->stock,
                        'checked' => ($row->warehouse_id == $warehouse->id) ? true : false,
                    ];
                }),
                'item_unit_types' => $row->item_unit_types,
                'lots' => [],
                'lots_group' => collect($row->lots_group)->transform(function ($row) {
                    return [
                        'id' => $row->id,
                        'code' => $row->code,
                        'quantity' => $row->quantity,
                        'date_of_due' => $row->date_of_due,
                        'checked' => false
                    ];
                }),
                'lot_code' => $row->lot_code,
                'date_of_due' => $row->date_of_due
            ];
        });

        return compact('items');
    }


    public function getFullDescription($row, $warehouse){

        $desc = ($row->internal_id)?$row->internal_id.' - '.$row->description : $row->description;
        $category = ($row->category) ? "{$row->category->name}" : "";
        $brand = ($row->brand) ? "{$row->brand->name}" : "";

        if($row->unit_type_id != 'SERV')
        {
            $warehouse_stock = ($row->warehouses && $warehouse) ? number_format($row->warehouses->where('warehouse_id', $warehouse->id)->first() != null ? $row->warehouses->where('warehouse_id', $warehouse->id)->first()->stock : 0 ,2) : 0;
            $stock = ($row->warehouses && $warehouse) ? "{$warehouse_stock}" : "";
        }
        else{
            $stock = '';
        }


        $desc = "{$desc} - {$brand}";

        return [
            'full_description' => $desc,
            'brand' => $brand,
            'category' => $category,
            'stock' => $stock,
        ];
    }


    public function searchCustomerById($id)
    {
        return $this->searchClientById($id);

    }

    public function option_tables()
    {
        $establishment = Establishment::where('id', auth()->user()->establishment_id)->first();
        // Series filtradas por contexto (oculta dedicadas / restringe al grupo activo). Ver SeriesResolver.
        $series = app(SeriesResolver::class)->applyContext(Series::where('establishment_id', $establishment->id))->get();
        // ########## INICIO CAMBIO SOLO FACTURAS Y NOTAS DE VENTA
        $document_types_invoice = DocumentType::whereIn('id', ['01'])->get();
        // ######### FIN CAMBIO SOLO FACTURAS Y NOTAS DE VENTA
        $payment_method_types = PaymentMethodType::active()->get();
        $payment_destinations = $this->getPaymentDestinations();
        $sellers = User::GetSellers(false)->get()
            ->each(fn (User $seller) => $seller->makeHidden(['api_token', 'password']));
        $configuration = Configuration::select(['restrict_sale_items_cpe', 'global_discount_type_id','restrict_receipt_date', 'shipping_time_days'])->first();
        $global_discount_types = ChargeDiscountType::getGlobalDiscounts();

        return compact('series', 'document_types_invoice', 'payment_method_types', 'payment_destinations','sellers', 'configuration', 'global_discount_types');
    }

    public function email(Request $request)
    {
        $company = Company::active();
        $record = SaleNote::whereTypeUser()->findOrFail($request->input('id'));
        $customer_email = $request->input('customer_email');

        $email = $customer_email;
        $mailable = new SaleNoteEmail($company, $record);
        $id = (int) $request->id;
        $sendIt = EmailController::SendMail($email, $mailable, $id, 2);
        /*
        Configuration::setConfigSmtpMail();
        $array_email = explode(',', $customer_email);
        if (count($array_email) > 1) {
            foreach ($array_email as $email_to) {
                $email_to = trim($email_to);
                if(!empty($email_to)) {
                    Mail::to($email_to)->send(new SaleNoteEmail($company, $record));
                }
            }
        } else {
            Mail::to($customer_email)->send(new SaleNoteEmail($company, $record));
        }*/

        return [
            'success' => $sendIt,
            'message' => $sendIt ? 'El correo fue enviado satisfactoriamente.' : 'No se pudo enviar el correo. Revise la configuración y el registro de envíos.'
        ];
    }


    public function dispatches()
    {
        $dispatches = Dispatch::latest()->get(['id','series','number'])->transform(function($row) {
            return [
                'id' => $row->id,
                'series' => $row->series,
                'number' => $row->number,
                'number_full' => $row->number_full,
            ];
        }); ;

        return $dispatches;
    }

    public function enabledConcurrency(Request $request)
    {

        $sale_note = SaleNote::whereTypeUser()->findOrFail($request->id);
        $sale_note->enabled_concurrency = $request->enabled_concurrency;
        $sale_note->update();

        return [
            'success' => true,
            'message' => ($sale_note->enabled_concurrency) ? 'Recurrencia activada':'Recurrencia desactivada'
        ];

    }

    public function anulate($id)
    {

        DB::connection('tenant')->transaction(function () use ($id) {

            Company::query()->lockForUpdate()->firstOrFail();
            $obj = SaleNote::whereTypeUser()->lockForUpdate()->findOrFail($id);
            if (in_array((string)$obj->state_type_id, \App\Models\Tenant\Document::VOIDED_REJECTED_IDS, true)) return;
            $this->assertSaleNoteSourceEditable($obj);
            if ($obj->order_note_id && $obj->document_id && \App\Models\Tenant\Document::whereKey($obj->document_id)
                ->whereNotIn('state_type_id',\App\Models\Tenant\Document::VOIDED_REJECTED_IDS)->exists()) {
                \App\Services\Payments\Classification::error('sale_note','No se puede anular una nota con una factura vigente.');
            }
            $obj->state_type_id = 11;
            $obj->save();
            if ($obj->order_note_id) {
                foreach ($obj->items as $line) (new \App\Services\Fiscal\OrderSaleNoteLegacyInventory())->reverse($line);
                return;
            }

            // $establishment = Establishment::where('id', auth()->user()->establishment_id)->first();
            $warehouse = Warehouse::where('establishment_id',$obj->establishment_id)->first();

            foreach ($obj->items as $sale_note_item) {

                (new \App\Services\Fiscal\SaleNoteGlobalInventory())->reverse($sale_note_item);

                // voided sets
                $this->voidedSaleNoteItem($sale_note_item, $warehouse);
                $this->reverseSaleNoteComponents($sale_note_item);
                // voided sets

                //habilito las series
                // ItemLot::where('item_id', $item->item_id )->where('warehouse_id', $warehouse->id)->update(['has_sale' => false]);
                $this->voidedLots($sale_note_item);

            }

        });

        return [
            'success' => true,
            'message' => 'N. Venta anulada con éxito'
        ];


    }

    private function assertSaleNoteSourceEditable(SaleNote $note): void
    {
        if ($note->document_id && Document::whereKey($note->document_id)->whereNotIn('state_type_id',Document::VOIDED_REJECTED_IDS)->exists()) {
            \App\Services\Payments\Classification::error('sale_note','La nota tiene una factura vigente y conserva sus partidas.');
        }
        if (Dispatch::where('reference_sale_note_id',$note->id)->whereNotIn('state_type_id',Document::VOIDED_REJECTED_IDS)->exists()) {
            \App\Services\Payments\Classification::error('sale_note','La nota tiene una orden de entrega vigente y conserva sus partidas.');
        }
    }

    public function voidedSaleNoteItem($sale_note_item, $warehouse)
    {
        if (($sale_note_item->calculation_snapshot['inputs']['inventory_service_without_movement'] ?? false) === true) return;
        if (\App\Services\Fiscal\SaleNotePackInventory::apply($sale_note_item,1)) return;

        $warehouse_id = $sale_note_item->warehouse_id ?: optional($warehouse)->id;
        if (isset($sale_note_item->calculation_snapshot['inputs']['sale_note_component_movements'])) {
            $warehouse_id = $sale_note_item->sale_note->inventory_kardex()
                ->whereKey($sale_note_item->inventory_kardex_id)->value('warehouse_id');
        }
        if (!$warehouse_id) \App\Services\Fiscal\FiscalAmounts::error('inventory','No se encontró el almacén de la nota de venta.');

        if(!$sale_note_item->item->is_set){

            $presentationQuantity = (!empty($sale_note_item->item->presentation)) ? $sale_note_item->item->presentation->quantity_unit : 1;

            $quantity=$sale_note_item->exactValue('quantity')->multipliedBy(\App\Support\Exact\Decimal::of($presentationQuantity));
            $sale_note_item->sale_note->inventory_kardex()->create([
                'date_of_issue' => date('Y-m-d'),
                'item_id' => $sale_note_item->item_id,
                'warehouse_id' => $warehouse_id,
                'quantity' => $quantity,
            ]);

            $wr = ItemWarehouse::where([['item_id', $sale_note_item->item_id],['warehouse_id', $warehouse_id]])->lockForUpdate()->first();
            if (!$wr) \App\Services\Fiscal\FiscalAmounts::error('inventory','No se encontró el saldo de almacén de la partida.');

            $wr->stock = $wr->exactValue('stock')->plus($quantity);
            $wr->save();

        }else{

            $item = Item::findOrFail($sale_note_item->item_id);

            foreach ($item->sets as $it) {

                $ind_item  = $it->individual_item;
                $item_set_quantity  = ($it->quantity) ? $it->quantity : 1;
                $presentationQuantity = 1;
                $warehouse = $this->findWarehouse($sale_note_item->sale_note->establishment_id);
                $this->createInventoryKardexSaleNote($sale_note_item->sale_note, $ind_item->id , (1 * ($sale_note_item->quantity * $presentationQuantity * $item_set_quantity)), $warehouse->id, $sale_note_item->id);
                if(!$sale_note_item->sale_note->order_note_id) $this->updateStock($ind_item->id , (1 * ($sale_note_item->quantity * $presentationQuantity * $item_set_quantity)), $warehouse->id);

            }

        }

    }


    /**
     *
     * Totales de nota venta, se visualiza en el listado
     *
     * @param  Request $request
     * @return array
     */
    public function totals(Request $request)
    {
        $query = $this->getRecords($request)->whereStateTypeAccepted()->whereFilterWithOutRelations()->filterCurrencyPen();

        // ######## INICIO CALCULOS EXACTOS SAB ########
        return \App\Support\Exact\SaleNoteBalance::listing($query);
        // ######## FIN CALCULOS EXACTOS SAB ########
    }


    public function downloadExternal($external_id, $format = 'a4')
    {
        $document = SaleNote::where('external_id', $external_id)
            ->when(auth()->user()?->type === 'seller', fn($query) => $query->whereTypeUser())->firstOrFail();
        $this->reloadPDF($document, $format, null);
        return $this->downloadStorage($document->filename, 'sale_note');

    }


    public function savePayments($sale_note, $payments, $isUpdate = false, bool $separateCashChange = false){

        // ######## INICIO CALCULOS EXACTOS SAB ########
        return \App\Support\Exact\Settlement::defer($sale_note, function () use ($sale_note, $payments, $isUpdate, $separateCashChange) {
        $newPayments = [];
        foreach ($payments as $payment) {
            $quotationSource = !empty($payment['source_quotation_payment_id']) || (!empty($payment['quotation_id']) && !empty($payment['id']));
            $technicalSource = !empty($payment['source_technical_service_payment_id']) || (!empty($payment['technical_service_id']) && !empty($payment['id']));
            if (isset($payment['change_disbursements']) && ($isUpdate || $quotationSource || $technicalSource
                || !isset($payment['tendered_amount']) || !is_array($payment['change_disbursements']))) {
                \App\Services\Payments\Classification::error('change_disbursements', 'Seleccione los métodos de vuelto de un cobro nuevo.');
            }
            if ($quotationSource && $technicalSource) {
                \App\Services\Payments\Classification::error('payments', 'Seleccione un único cobro de origen.');
            }
            if ($quotationSource) {
                \App\Services\Payments\QuotationReceipt::applyToSaleNote($sale_note, $payment);
            } elseif ($technicalSource) {
                \App\Services\Payments\CommercialSourceReceipt::applyToSaleNote($sale_note, $payment, 'technical_service');
            } elseif (!empty($payment['id']) || !empty($payment['document_id']) || !empty($payment['quotation_id']) || !empty($payment['technical_service_id'])) {
                \App\Services\Payments\Classification::error('payments', 'No se puede copiar un cobro registrado como un cobro nuevo.');
            } else {
                $newPayments[] = $payment;
            }
        }
        $payments = $newPayments;
        // ######## FIN CALCULOS EXACTOS SAB ########
        // ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES
        // ######## INICIO CALCULOS EXACTOS SAB ########
        $methods = array_values(array_unique(array_map(fn($row)=>(string)($row['payment_method_type_id'] ?? ''), $payments)));
        return \App\Services\Payments\LockedPaymentMethods::run($sale_note->getConnection(), $methods, function ($lockedMethods) use ($sale_note, $payments, $isUpdate, $methods, $separateCashChange) {
        $activeMethods = $lockedMethods->all($sale_note->getConnection());
        $active = $activeMethods->keys()->map(fn($id)=>(string)$id)->all();
        if (array_diff($methods, $active)) {
            \App\Services\Fiscal\FiscalAmounts::error('payment_method_type_id','La forma de pago seleccionada no está disponible.');
        }
        $currencies = $activeMethods->pluck('currency_type_id')->unique()->values()->all();
        \App\Services\Payments\MethodCurrency::assertActiveCurrencies($sale_note->getConnection(), $currencies);
        // ######## FIN CALCULOS EXACTOS SAB ########
        // ######### FIN CAMBIO CATÁLOGOS DE NOMBRES

        // ######## INICIO CALCULOS EXACTOS SAB ########
        $paid = \App\Support\Exact\SaleNoteBalance::values($sale_note, true);
        $cashMethods=$activeMethods->where('collection_kind','cash')->keys()->map(fn($id)=>(string)$id)->all();
        // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
        $payments = array_values($payments);
        $selections = [];
        foreach ($payments as $index => $payment) {
            if (isset($payment['change_disbursements'])) $selections[$index] = $payment['change_disbursements'];
        }
        if ($activeMethods->where('currency_type_id', 'USD')->where('collection_kind', 'cash')->isNotEmpty()
            || collect($payments)->contains(fn ($row) => isset($row['tendered_amount']))) {
            $payments = \App\Services\Fiscal\SaleNoteIgtf::prepare($sale_note, $payments, $activeMethods,
                $paid['total_difference'], !$isUpdate && ($sale_note->created_from_pos || $separateCashChange));
        } else {
            $prepared = [];
            foreach ($payments as $index => $row) {
                $amounts = \App\Services\Payments\ReceiptAmounts::prepare($activeMethods->get($row['payment_method_type_id']), $sale_note->currency_type_id, $sale_note->exchange_rate_sale, $row);
                $prepared[$index] = $amounts;
                $payments[$index] = array_replace($row, $amounts);
                if ($amounts['currency_type_id'] === $sale_note->currency_type_id) {
                    // Preserve the requested precision for TenderAllocation's audit snapshot.
                    $payments[$index]['payment'] = $row['original_amount'] ?? $row['payment'];
                }
            }
            $payments = \App\Support\Exact\TenderAllocation::calculate($paid['total_difference'], array_values($payments), $cashMethods, $sale_note->currency_type_id);
            foreach ($payments as $index => &$row) {
                $gross = \App\Support\Exact\Decimal::of($prepared[$index]['original_amount']);
                $change = \App\Support\Exact\Decimal::of($row['change']);
                $receivedChange = \App\Support\Exact\Decimal::convert($change, $sale_note->currency_type_id, $row['currency_type_id'], $row['exchange_rate']);
                if (!$receivedChange->isEqualTo(\App\Support\Exact\Decimal::represent($receivedChange, 2))) {
                    \App\Services\Fiscal\FiscalAmounts::error('payments', 'El vuelto no puede expresarse en céntimos de la moneda recibida; ajuste el importe.');
                }
                $net = $gross->minus($receivedChange);
                if ($net->isNegative()) \App\Services\Fiscal\FiscalAmounts::error('payments', 'El vuelto supera el importe recibido.');
                $row['original_amount'] = \App\Support\Exact\Decimal::represent($net);
                $row['calculation_snapshot']['values']['original_amount'] = \App\Support\Exact\Decimal::fraction($net);
                $row['calculation_snapshot']['values']['tendered_original_amount'] = \App\Support\Exact\Decimal::fraction($gross);
                $row['calculation_snapshot']['values']['received_change'] = \App\Support\Exact\Decimal::fraction($receivedChange);
                if (!$isUpdate && ($sale_note->created_from_pos || $separateCashChange) && $receivedChange->isPositive()) {
                    $row['calculation_snapshot']['cash_change_disbursement'] = true;
                }
            }
            unset($row);
        }
        // ######## FIN MONEDA DEL MEDIO DE COBRO ########
        // ######## FIN CALCULOS EXACTOS SAB ########

        foreach ($payments as $index => $row) {
            $plan = null;
            if (isset($selections[$index])) {
                $plan = \App\Services\Payments\SaleNoteChange::plan($sale_note, $row, $selections[$index]);
                $row['calculation_snapshot']['cash_change_disbursement'] = true;
                $row['calculation_snapshot']['change_plan'] = $plan['calculation_snapshot'];
            }

            // ######## INICIO CALCULOS EXACTOS SAB ########
            $record_payment = $sale_note->payments()->make($row);
            $record_payment->setRelation('associated_record_payment',$sale_note);
            $record_payment->setRelation('payment_method_type',$activeMethods->get($row['payment_method_type_id']));
            $record_payment->calculation_snapshot = $row['calculation_snapshot'];
            $record_payment->save();
            // ######## FIN CALCULOS EXACTOS SAB ########

            \App\Services\Payments\ReceiptDestination::attach($record_payment, $row, $lockedMethods);
            if ($plan) {
                \App\Services\Payments\SaleNoteChange::register($record_payment, $plan);
            } elseif ($record_payment->calculation_snapshot['cash_change_disbursement'] ?? false) {
                $outflow = (new \App\Models\Tenant\SaleNoteChangeDisbursement())->newFromBuilder($record_payment->getAttributes());
                $outflow->setRelation('associated_record_payment', $sale_note);
                \App\Services\Payments\ReceiptDestination::attach($outflow, ['payment_destination_id'=>'cash'], $lockedMethods);
            }
            if($isUpdate){
                $this->createCashDocumentPayment($record_payment,false);
            }

            if(isset($row['payment_filename'])){
                $record_payment->payment_file()->create([
                    'filename' => $row['payment_filename']
                ]);
            }

            // para carga de voucher
            if ($this->checkingCalculation) $this->deferredPaymentFiles[] = [$row,$record_payment];
            else $this->saveFilesFromPayments($row, $record_payment, 'sale_notes');
        }
        });
        });
    }


    private function voidedLots($item){

        $i_lots_group = isset($item->item->lots_group) ? $item->item->lots_group:[];
        $lot_group_selecteds_filter = collect($i_lots_group)->where('compromise_quantity', '>', 0);
        $lot_group_selecteds =  $lot_group_selecteds_filter->all();

        if(count($lot_group_selecteds) > 0){

            foreach ($lot_group_selecteds as $lt) {
                $lot = ItemLotsGroup::find($lt->id);
                $lot->quantity = $lot->quantity + $lt->compromise_quantity;
                $lot->save();
            }

        }

        if(isset($item->item->lots)){
            foreach ($item->item->lots as $it) {
                if($it->has_sale == true){
                    $ilt = ItemLot::find($it->id);
                    $ilt->has_sale = false;
                    $ilt->save();
                }
            }
        }
    }

    public function saleNotesByClient(Request $request)
    {
        $request->validate([
            'client_id' => 'required|numeric|min:1',
        ]);
        $clientId = $request->client_id;
        $records = SaleNote::whereTypeUser()->without(['user', 'fiscal_environment_type', 'state_type', 'currency_type', 'payments'])
                            ->select('series', 'number', 'id', 'date_of_issue', 'total', 'calculation_snapshot')
                            ->where('customer_id', $clientId)
                            ->whereNull('document_id')
                            ->whereIn('state_type_id', ['01', '03', '05'])
                            ->orderBy('number', 'desc');

        $dateOfIssue = $request->date_of_issue;
        $dateOfDue = $request->date_of_due;
        if ($dateOfIssue&&!$dateOfDue) {
            $records = $records->where('date_of_issue', $dateOfIssue);
        }

        if ($dateOfIssue&&$dateOfDue) {
            $records = $records->whereBetween('date_of_issue', [$dateOfIssue,$dateOfDue]);
        }
        $sum_total=0;
        $records = $records->take(20)
            ->get();
        // ######## INICIO CALCULOS EXACTOS SAB ########
        $exactTotal = \App\Support\Exact\Decimal::sum($records->map(fn($row)=>\App\Support\Exact\Decimal::readRequired($row,'total')));
        $sum_total=\App\Support\Exact\Decimal::represent($exactTotal);
        // ######## FIN CALCULOS EXACTOS SAB ########
        return response()->json([
            'success' => true,
            'data' => $records,
            'sum_total' => $sum_total,
            'calculation_snapshot' => \App\Support\Exact\Decimal::snapshot(['sum_total'=>$exactTotal]),
        ], 200);
    }

    public function getItemsFromNotes(Request $request)
    {
        $request->validate([
            'notes_id' => 'required|array|min:1',
            'notes_id.*' => 'required|integer|min:1|distinct',
        ]);
        // ######## INICIO CALCULOS EXACTOS SAB ########
        return \App\Support\Exact\ReadSnapshot::run(DB::connection('tenant'),function () use ($request) {
            return response()->json(['success'=>true]+\App\Support\Exact\SaleNoteConversionLines::preview($request->notes_id,$request->boolean('select_all')));
        });
        // ######## FIN CALCULOS EXACTOS SAB ########
    }


    public function getConfigGroupItems()
    {
        return [
            'group_items_generate_document' => Configuration::select('group_items_generate_document')->first()->group_items_generate_document
        ];
    }

    /**
     * Proceso de duplicar una nota de venta por post
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function duplicate(Request $request)
    {
        $rates = app(\App\Services\ExchangeRates\SalesExchangeRateService::class);
        $reference = $rates->reserveDuplicate(SaleNote::whereTypeUser()->findOrFail($request->id));
        DB::connection('tenant')->transaction(function () use ($request, $rates, $reference) {
            $obj = SaleNote::whereTypeUser()->lockForUpdate()->findOrFail($request->id);
            $this->sale_note = $obj->replicate(['sales_rate_claim_id']);
            $this->sale_note->external_id = Str::uuid()->toString();
            $this->sale_note->state_type_id = '01' ;
            $this->sale_note->number = '#' ;
            $this->sale_note->unique_filename = null;
            $this->sale_note->date_of_issue = now()->toDateTimeString();
            $this->sale_note->due_date = now()->toDateTimeString();
            $this->sale_note->time_of_issue = now()->toTimeString();

            $this->sale_note->changed = false;
            $this->sale_note->document_id = null;

            $rates->applyDuplicate($this->sale_note, $reference);
            $this->sale_note->save();

            foreach($obj->items as $row)
            {
                $new = $row->replicate();
                $new->sale_note_id = $this->sale_note->id;
                if ($reference) $rates->restoreDuplicateInputs($new);
                $new->save();
            }

            $this->sale_note->refresh();
            $this->setFilename();
        });

        return [
            'success' => true,
            'data' => [
                'id' => $this->sale_note->id,
            ],
        ];

    }




    /**
     * Retorna arreglo para generar nota de venta desde ecommerce
     *
     * @param Request $request
     * @return array
     */
    public function transformDataOrder(Request $request){

        $data = SaleNoteHelper::transformForOrder($request->all());

        return [
            'data' => $data
        ];

    }


    /**
     * Retorna items para generar json en checkout de hoteles
     *
     * @param Request $request
     * @return array
     */
    public function getItemsByIds(Request $request)
    {
        return SearchItemController::TransformToModalSaleNote(Item::whereIn('id', $request->ids)->get());
    }

    /**
     * Despachos de la nv
     *
     * @param  int $sale_note_id
     * @return array
     */
    public function recordsDispatch($sale_note_id)
    {
        $sale_note = SaleNote::whereTypeUser()->whereFilterWithOutRelations()
                                ->with(['dispatch_sale'])
                                ->select([
                                    'id',
                                    'number',
                                    'series'
                                ])
                                ->findOrFail($sale_note_id);

        return [
            'id' => $sale_note->id,
            'number_full' => $sale_note->number_full,
            'status_dispatch' => $sale_note->getStatusDispatch(),
            'records' => new DispatchSaleNoteCollection($sale_note->dispatch_sale),
        ];

        /*
        $records = DispatchSaleNote::where('sale_note_id', $sale_note_id)->get();

        return new DispatchSaleNoteCollection($records);
        */

    }

    public function recordDispatch(Request $request)
    {
        $id = $request->input('id');

        $record = $id ? $this->visibleDispatches()->findOrFail($id) : new DispatchSaleNote();
        SaleNote::withoutEagerLoads()->whereTypeUser()->findOrFail($request->input('sale_note_id', $record->sale_note_id));
        $record->fill($request->all());
        $record->save();
        return [
            'success' => true,
            'message' => ($id)?'Despacho editado con éxito':'Despacho registrado con éxito'
        ];
    }

    private function visibleDispatches()
    {
        return DispatchSaleNote::whereHas('sale_note', fn($query) => $query->whereTypeUser());
    }

    public function recordsDispatchNote($dispatch_id)
    {
        $records = $this->visibleDispatches()->whereKey($dispatch_id)->get();

        return new DispatchSaleNoteCollection($records);
    }

    public function statusUpdate(Request $request){
        //dd($request->all());
        $id = $request->input('dispatch_id');

        $records = $this->visibleDispatches()->findOrFail($id);

        $records = $records->update([
            'status' => $request->input('status_display'),
        ]);

        return [
            'success' => true,
            'message' => 'Se actualizo el estado de despacho con éxito'
        ];

    }

    public function destroyStatus($id)
    {
        $records = $this->visibleDispatches()->findOrFail($id);
        $records = $records->delete();
        return [
            'success' => true,
            'message' => 'Despacho eliminado con exito'
        ];
    }
    /** Evita que el endpoint heredado desvincule una factura sin revertirla. */
    public function deleteRelationInvoice(Request $request) {
        // ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
        // Este endpoint heredado no revierte la factura ni sus cobros. No puede
        // romper la trazabilidad o volver a habilitar la nota para facturarla.
        return DB::connection('tenant')->transaction(function () use ($request) {
            $saleNote = SaleNote::withoutEagerLoads()->whereTypeUser()->lockForUpdate()->findOrFail($request->id);
            if ($saleNote->document_id) {
                \App\Services\Payments\Classification::error('sale_note_id', 'La nota está vinculada a una factura. Regularice la factura y sus cobros mediante el flujo correspondiente.');
            }
            return ['success' => true];
        });
        // ######## FIN CLASIFICACION DE COBROS Y CAJA ########
    }


    /**
     *
     * Data para generar cpe desde nv
     *
     * @param  int $id
     * @return SaleNoteGenerateDocumentResource
     */
    // public function recordGenerateDocument($id)
    // {
    //     return new SaleNoteGenerateDocumentResource(SaleNote::findOrFail($id));
    // }


}
