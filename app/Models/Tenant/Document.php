<?php
// ######## INICIO TASAS OCHO DECIMALES: CONVERSIONES EXACTAS ########
// ######## FIN TASAS OCHO DECIMALES: CONVERSIONES EXACTAS ########
// ######## INICIO MIGRACIÓN MONEDA VENEZUELA ########

namespace App\Models\Tenant;
    use App\Support\Exact\Decimal as D;

use App\Http\Controllers\Tenant\DownloadController;
use App\Models\Tenant\Catalogs\CurrencyType;
use App\Models\Tenant\Catalogs\DocumentType;
use App\Models\Tenant\Catalogs\District;
use App\Traits\SellerIdTrait;
use Carbon\Carbon;
use Eloquent;
use ErrorException;
use Exception;
use App\Tenancy\Traits\UsesTenantConnection;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use App\Helpers\CacheHelper;
use Modules\BusinessTurn\Models\DocumentHotel;
use Modules\BusinessTurn\Models\DocumentTransport;
use Modules\Item\Models\WebPlatform;
use Modules\Order\Models\OrderNote;
use Modules\Sale\Models\TechnicalService;
use phpDocumentor\Reflection\Utils;
use Modules\Pos\Models\Tip;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Sale\Models\Agent;


/**
 * App\Models\Tenant\Document
 *
 * @property EloquentCollection|Note[] $affected_documents
 * @property int|null $affected_documents_count
 * @property EloquentCollection|DocumentFee[] $fee
 * @property string|null $grade
 * @property string|null $section
 * @property int|null $fee_count
 * @property mixed $additional_information
 * @property mixed $charges
 * @property mixed $company
 * @property mixed $customer
 * @property mixed $data_json
 * @property mixed $discounts
 * @property mixed $download_external_pdf
 * @property mixed $establishment
 * @property mixed $guides
 * @property mixed $is_editable
 * @property mixed $legends
 * @property mixed $number_full
 * @property mixed $number_to_letter
 * @property mixed $prepayments
 * @property string|null $payment_condition_id
 * @property string|null $payment_method_type_id
 * @property string|null $purchase_order
 * @property string|null $plate_number
 * @property int|null $quotation_id
 * @property int|null $sale_note_id
 * @property int|null $user_rel_suscription_plan_id
 * @property int|null $technical_service_id
 * @property int|null $order_note_id
 * @property int|null $dispatch_id
 * @property int|null $seller_id
 * @property string $exchange_rate_sale
 * @property Carbon|null $automatic_date_of_issue
 * @property string|null $type_period
 * @property int|null $quantity_period
 * @property bool $enabled_concurrency
 * @property bool $apply_concurrency
 * @property mixed $related
 * @property DocumentHotel|null $hotel
 * @property EloquentCollection|InventoryKardex[] $inventory_kardex
 * @property int|null $inventory_kardex_count
 * @property Invoice|null $invoice
 * @property EloquentCollection|Kardex[] $kardex
 * @property int|null $kardex_count
 * @property Note|null $note
 * @property EloquentCollection|DocumentPayment[] $payments
 * @property int|null $payments_count
 * @property Person $person
 * @property EloquentCollection|Dispatch[] $reference_guides
 * @property int|null $reference_guides_count
 * @property SummaryDocument|null $summary_document
 * @property DocumentTransport|null $transport
 * @property CurrencyType $currency_type
 * @property DocumentType $document_type
 * @property Group $group
 * @property OrderNote $order_note
 * @property Quotation $quotation
 * @property SaleNote $sale_note
 * @property User $seller
 * @property FiscalEnvironment $fiscal_environment_type
 * @property StateType $state_type
 * @property User $user
 * @property EloquentCollection|Cash[] $cashes
 * @property Collection|Dispatch[] $dispatches
 * @property Collection|DocumentFee[] $document_fees
 * @property Collection|DocumentHotel[] $document_hotels
 * @property EloquentCollection|DocumentItem[] $items
 * @property int|null $items_count
 * @property Dispatch|null $dispatch
 * @property EloquentCollection|GuideFile[] $guide_files
 * @property int|null $guide_files_count
 * @property PaymentCondition|null $payment_condition
 * @property PaymentMethodType $payment_method_type
 * @property TechnicalService|null $technical_service
 * @property Collection|DocumentPayment[] $document_payments
 * @property Collection|DocumentTransport[] $document_transports
 * @property Collection|Invoice[] $invoices
 * @property Collection|Kardex[] $kardexes
 * @property Collection|Note[] $notes_where_affected_document
 * @property Collection|Note[] $notes
 * @property Collection|Summary[] $summaries
 * @property Collection|Voided[] $voideds
 * @method static EloquentBuilder|Document newModelQuery()
 * @method static EloquentBuilder|Document newQuery()
 * @method static EloquentBuilder|Document query()
 * @method static EloquentBuilder|Document whereAffectationTypePrepayment($type)
 * @method static EloquentBuilder|Document whereHasPrepayment()
 * @method static EloquentBuilder|Document whereNotSent()
 * @method static EloquentBuilder|Document whereRegularizeShipping()
 * @method static EloquentBuilder|Document whereStateTypeAccepted()
 * @method static EloquentBuilder|Document whereTypeUser()
 * @method static EloquentBuilder|Document WhereEstablishmentId()
 * @mixin Eloquent
 * @method static EloquentBuilder|Document whereValuedKardexFormatSunat($params)
 */
class Document extends ModelTenant
{
    // Provider operations are internal; public resources expose DocumentEmissionView only.
    protected $hidden = ['emission'];
    use UsesTenantConnection;
    use \App\Models\Tenant\Traits\HasFiscalIdentity;
    use SellerIdTrait;


    // ######## INICIO PERSISTENCIA FISCAL VENEZUELA ########
    public function taxes() { return $this->hasMany(DocumentTax::class); }
    public function currency_totals() { return $this->hasOne(DocumentCurrencyTotal::class); }
    public function received_retentions() { return $this->hasMany(DocumentReceivedRetention::class); }
    public function guarantee_fund() { return $this->hasOne(DocumentGuaranteeFund::class); }
    public function fiscal_data() { return $this->hasOne(DocumentFiscalData::class); }
    public function emission() { return $this->hasOne(DocumentEmission::class); }
    // ######## INICIO CALCULOS EXACTOS SAB ########
    public function getRetentionAmountAttribute() { return D::represent($this->exactRetentionAmount()); }
    public function exactRetentionAmount(bool $current = false): \Brick\Math\BigRational
    {
        // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
        $rows=$current ? $this->received_retentions()->lockForUpdate()->get() : $this->received_retentions;
        return D::sum($rows->map(fn($r)=>D::read($r,'applied_amount')));
        // ######## FIN MONEDA DEL MEDIO DE COBRO ########
    }
    public function getGuaranteeAmountAttribute() { return D::represent($this->exactGuaranteeAmount()); }
    public function exactGuaranteeAmount(bool $current = false): \Brick\Math\BigRational
    {
        // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
        $record=$current ? $this->guarantee_fund()->lockForUpdate()->first() : $this->guarantee_fund;
        $fund=$record ? D::read($record,'amount') : D::of(0);
        $query=DocumentNoteAdjustment::where('affected_document_id',$this->id)->where('kind','fund')->where('status','applied');
        if ($current) $query->lockForUpdate();
        $adjustments=$this->exists ? $query->get() : collect();
        return D::max(0,$fund->minus(D::sum($adjustments->map(fn($r)=>$r->exactValue('amount')))));
        // ######## FIN MONEDA DEL MEDIO DE COBRO ########
    }
    public function getBalanceAttribute() { return D::represent($this->exactBalance()); }
    public function exactBalance(bool $current = false): \Brick\Math\BigRational
    {
        // ########## INICIO CAMBIO POSTGRESQL 17
        if (!$current && ($cached=\App\Support\Exact\ReadBalanceScope::value($this)) !== null) return $cached;
        // ######### FIN CAMBIO POSTGRESQL 17
        if ($this->document_type_id === '07' || ($this->document_type_id === '08' && $this->isVoidedOrRejected())) return D::of(0);
        // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
        $creditRows=collect(); $refunds=collect();
        if ($this->document_type_id === '01') {
            if ($current) {
                $ids=Note::where('affected_document_id',$this->id)->lockForUpdate()->pluck('document_id');
                $creditRows=Document::withoutEagerLoads()->whereIn('id',$ids)->where('document_type_id','07')
                    ->whereNotIn('state_type_id',self::VOIDED_REJECTED_IDS)->lockForUpdate()->get();
            } else $creditRows=\App\Services\Fiscal\FiscalNote::activeCredits($this)->get();
            $query=DocumentNoteRefund::where('affected_document_id',$this->id)->where('component','principal')->whereNull('reversed_at');
            if ($current) $query->lockForUpdate();
            $refunds=$query->get();
        }
        $credits=D::sum($creditRows->map(fn($r)=>$r->total_payable === null ? $r->exactValue('total') : $r->exactValue('total_payable')));
        $total=$this->total_payable === null ? $this->exactValue('total') : $this->exactValue('total_payable');
        $query=$this->payments()->whereNull('reversed_at');
        if ($current) $query->lockForUpdate();
        $payments=D::sum($query->get()->map(fn($r)=>$r->exactValue('payment')));
        return $total->minus($credits)->minus($payments)->minus($this->exactRetentionAmount($current))->minus($this->exactGuaranteeAmount($current))->plus(D::sum($refunds->map(fn($r)=>$r->exactValue('amount'))));
        // ######## FIN MONEDA DEL MEDIO DE COBRO ########
    }
    // ######## FIN CALCULOS EXACTOS SAB ########
    // ######## FIN PERSISTENCIA FISCAL VENEZUELA ########

    public const GROUP_INVOICE = '01';


    protected $with = [
        'user',
        'fiscal_environment_type',
        'state_type',
        'document_type',
        'currency_type',
        'group',
        'items',
        'invoice',
        'note',
        'payments',
        'fee'
    ];
    protected $fillable = [
        'user_id',
        'external_id',
        'establishment_id',
        'establishment',
        'fiscal_environment',
        'state_type_id',
        'group_id',
        'document_type_id',
        'series',
        'number',
        'date_of_issue',
        'time_of_issue',
        'customer_id',
        'customer',
        'currency_type_id',
        'purchase_order',
        'grade',
        'section',
        'quotation_id',
        'exchange_rate_sale',
        'exchange_rate_source',
        'exchange_rate_date',
        'total_prepayment',
        'calculation_snapshot',
        'total_discount',
        'total_charge',
        'total_exportation',
        'total_taxed',
        'total_exonerated',
        'total_igv',
        'total_base_other_taxes',
        'total_other_taxes',
        'total_taxes',
        'total_value',
        'total',
        'charges',
        'discounts',
        'prepayments',
        'guides',
        'related',
        'legends',
        'additional_information',
        'additional_data',
        'filename',
        'has_pdf',
        'has_prepayment',
        'affectation_type_prepayment',
        'data_json',
        'sale_note_id',
        'plate_number',
        'total_canceled',
        'order_note_id',
        'pending_amount_prepayment',
        'payment_method_type_id',
        'seller_id',
        'reference_data',
        'terms_condition',
        'payment_condition_id',
        'is_editable',
        'dispatch_id',
        'subtotal',
        'technical_service_id',
        'total_pending_payment', // Retenciones
        'user_rel_suscription_plan_id',
        'automatic_date_of_issue',
        'type_period',
        'quantity_period',
        'enabled_concurrency',
        'apply_concurrency',


        'sale_notes_relateds', //generar cpe desde multiples notas de venta
        'unique_filename',
        'point_system',
        'point_system_data',
        'folio',
        'agent_id',
        'dispatch_ticket_pdf',
        'hotel_data_persons',
        'source_module',
        'hotel_rent_id',
        'itinerant',
        'consigned_id',
        'consigned_address',
        'consigned_ubigeo',
        'custom_fields_data',
    ];

    // ########## INICIO CAMBIO POSTGRESQL 17
    public function getNumberAttribute($value)
    {
        // Match integer transport within PHP's range and retain the full unsigned range as text.
        if ($value === null) return null;
        $integer=filter_var($value,FILTER_VALIDATE_INT);
        return $integer === false ? $value : $integer;
    }
    // ######### FIN CAMBIO POSTGRESQL 17

    protected $casts = [
        'issuer' => 'array',
        'exchange_rate_date' => 'date',
        'date_of_issue' => 'date',
        'user_rel_suscription_plan_id' => 'int',
        'quantity_period' => 'int',
        'enabled_concurrency' => 'bool',
        'apply_concurrency' => 'bool',
        'total' => 'float',
        'point_system' => 'bool',
        'dispatch_ticket_pdf' => 'bool',
        'custom_fields_data' => 'array',
    ];

    public static function boot()
    {
        parent::boot();
        static::creating(function (self $model) {
            \Modules\Hotel\Services\CheckoutCreation::assertAllowed($model);
            self::adjustSellerIdField($model);
        });
        static::updating(fn (self $model) => \Modules\Hotel\Services\CheckoutCreation::assertLinkUnchanged($model));
    }

    protected static function booted()
    {
        // ######## INICIO MONEDA DOCUMENTAL DE VENTAS ########
        static::saving(fn ($document) => \App\Services\SalesDocumentCurrency::validateModel($document));
        // ######## FIN MONEDA DOCUMENTAL DE VENTAS ########
        static::updating(function ($document) {
            if ($document->isDirty('state_type_id') && in_array((string)$document->state_type_id, ['09','11'], true)
                && \App\Services\Fiscal\FiscalNote::hasRelatedNotes($document)) \App\Services\Fiscal\FiscalAmounts::error('document','La factura tiene notas registradas y conserva sus efectos comerciales originales.');
            if ($document->isDirty('state_type_id') && \App\Services\Fiscal\FiscalNote::ordinary($document)) \App\Services\Fiscal\FiscalAmounts::error('note','Una nota registrada conserva sus efectos; los ajustes posteriores requieren otra operación auditada.');
            if ($document->isDirty('state_type_id') && in_array((string)$document->state_type_id, ['09','11'], true)
                && \App\Services\Fiscal\HkaIgtfNote::applies($document)) \App\Services\Fiscal\FiscalDocumentPersistence::assertMutable($document);
        });
        static::deleting(function ($document) {
            if (\App\Services\Fiscal\FiscalNote::hasRelatedNotes($document)) \App\Services\Fiscal\FiscalAmounts::error('document','No se permite eliminar una factura con notas registradas.');
            if (\App\Services\Fiscal\FiscalNote::ordinary($document)) \App\Services\Fiscal\FiscalAmounts::error('note','No se permite eliminar una nota registrada.');
            if (\App\Services\Fiscal\HkaIgtfNote::applies($document)) \App\Services\Fiscal\FiscalDocumentPersistence::assertMutable($document);
        });
        static::created(function ($document){
            // saved invalidates both tags for this same write.
            if (\App\Services\Sellnow\CashContext::localInvoice()) return;
            CacheHelper::flush(['document_list']);
            CacheHelper::flush(['document_detail']);
        });

        static::updated(function ($document){
            // saved invalidates both tags for this same write.
            if (\App\Services\Sellnow\CashContext::localInvoice()) return;
            CacheHelper::flush(['document_list']);
            CacheHelper::flush(['document_detail']);
        });

        static::deleted(function ($document){
            \App\Services\Fiscal\DocumentEmissionView::invalidate();
            CacheHelper::flush(['document_list']);
            CacheHelper::flush(['document_detail']);
        });

        static::saved(function ($document){
            \App\Services\Fiscal\DocumentEmissionView::invalidate();
            CacheHelper::flush(['document_list']);
            CacheHelper::flush(['document_detail']);
        });
    }

    public function getTotalDiscountWithIgvAttribute() { return D::represent($this->exactDiscountWithIgv()); }
    public function exactDiscountWithIgv(): \Brick\Math\BigRational
    {
        $discount=D::of(0);
        foreach ($this->items as $line) foreach ($line->discounts ?: [] as $entry) {
            $amount=D::of($entry->amount_exact ?? $entry->amount_without_rounded ?? $entry->amount);
            if ($entry->discount_type_id === '00') $amount=$amount->multipliedBy(D::of(1)->plus($line->exactValue('percentage_igv')->dividedBy(100)));
            $discount=$discount->plus($amount);
        }
        if ($discount->isZero() && $this->exactValue('total_value')->isGreaterThan(0)) {
            $discount=$this->exactValue('total_discount')->multipliedBy($this->exactValue('total_value')->plus($this->exactValue('total_taxes')))->dividedBy($this->exactValue('total_value'));
        }
        return $discount;
    }

    /**
     * Datos esenciales de una factura/boleta para consumo por API.
     *
     * Los descuentos siguen el mismo criterio que getTotalDiscountWithIgvAttribute():
     * los que traen from_global_distribution provienen de repartir el descuento global
     * entre los ítems, así que se acumulan aparte y no se mezclan con el descuento
     * propio de cada línea.
     *
     * @return array
     */
    public function getApiResourceFind()
    {
        $global_discount = D::of(0);
        $person = $this->customer_id ? Person::find($this->customer_id) : null;
        $person_ubigeo = $this->resolvePersonUbigeo($person);

        $items = $this->items->map(function ($row) use (&$global_discount) {
            $item_discount = D::of(0);

            foreach (($row->discounts ?: []) as $discount) {
                // ########## INICIO CAMBIO IGV A IVA
                // discount_type_id "00" guarda el importe SIN IVA.
                // ######### FIN CAMBIO IGV A IVA
                $amount = D::of($discount->amount_exact ?? $discount->amount_without_rounded ?? $discount->amount);
                    if ($discount->discount_type_id === '00') $amount=$amount->multipliedBy(D::of(1)->plus($row->exactValue('percentage_igv')->dividedBy(100)));

                if (!empty($discount->from_global_distribution)) {
                    $global_discount = $global_discount->plus($amount);
                } else {
                    $item_discount = $item_discount->plus($amount);
                }
            }

            return [
                'id'             => (string) $row->getKey(),
                'quantity'       => D::represent($row->exactValue('quantity')),
                'unit_type_id'   => optional($row->item)->unit_type_id,
                'description'    => $row->name_product_pdf ?: optional($row->item)->description,
                'unit_price'     => D::represent($row->exactValue('unit_price')),
                // Solo el descuento propio de la linea, sin la parte repartida del global.
                'total_discount' => D::represent($item_discount),
                'total'          => D::represent($row->exactValue('total')),
            ];
        })->values()->all();

        return [
            'series'                 => $this->series,
            'number'                 => $this->number,
            'fiscal_identity' => $this->fiscal_identity,
            'iva_retention' => \App\Services\Fiscal\IvaRetentionService::view($this),
            'islr_retention' => \App\Services\Fiscal\IslrRetentionService::view($this),
            'document_type_id'       => $this->document_type_id,
            'date_of_issue'          => optional($this->date_of_issue)->format('Y-m-d'),
            'time_of_issue'          => $this->time_of_issue,
            'date_of_due'            => optional(optional($this->invoice)->date_of_due)->format('Y-m-d'),
            'currency_type_id'       => $this->currency_type_id,

            'customer_name'          => optional($this->customer)->name,
            'customer_number'        => format_person_identity_document($this->customer),
            'customer_address'       => $this->getApiResourceCustomerAddress(),
            'department_id'          => $person_ubigeo['department_id'],
            'province_id'            => $person_ubigeo['province_id'],
            'district_id'            => $person_ubigeo['district_id'],

            // Operaciones segun su afectacion al IGV.
            'total_taxed'            => D::represent($this->exactValue('total_taxed')),
            'total_exonerated'       => D::represent($this->exactValue('total_exonerated')),
            'total_exportation'      => D::represent($this->exactValue('total_exportation')),

            'total_igv'              => D::represent($this->exactValue('total_igv')),
            'subtotal'               => D::represent($this->exactValue('subtotal')),
            // Descuento global (con IGV), reconstruido desde los items.
            'total_discount_global'  => D::represent($global_discount),
            'total'                  => D::represent($this->exactValue('total')),

            'items'                  => $items,
            'terms_condition'        => $this->terms_condition,
            'legends'                => $this->legends,
            'seller'                 => $this->seller,
        ];
    }

    /**
     * Ubigeo del cliente, con respaldo en su direccion principal.
     *
     * Las columnas department_id / province_id / district_id de persons pueden quedar
     * vacias cuando el ubigeo solo llego a person_addresses (la fila main). Person::find()
     * no mira esa tabla, asi que aqui se consulta antes de devolver null.
     *
     * @param  \App\Models\Tenant\Person|null  $person
     * @return array
     */
    private function resolvePersonUbigeo($person)
    {
        $empty = ['department_id' => null, 'province_id' => null, 'district_id' => null];

        if (!$person) {
            return $empty;
        }

        if ($person->department_id && $person->province_id && $person->district_id) {
            return [
                'department_id' => $person->department_id,
                'province_id'   => $person->province_id,
                'district_id'   => $person->district_id,
            ];
        }

        $address = $person->addresses()
            ->orderByDesc('main')
            ->orderBy('id')
            ->first();

        if (!$address || !$address->department_id || !$address->province_id || !$address->district_id) {
            return $empty;
        }

        return [
            'department_id' => $address->department_id,
            'province_id'   => $address->province_id,
            'district_id'   => $address->district_id,
        ];
    }

    /**
     * Arma la direccion del cliente igual que las plantillas PDF: la direccion
     * registrada mas distrito, provincia y departamento, sin partes vacias.
     *
     * @return string|null
     */
    private function getApiResourceCustomerAddress()
    {
        $customer = $this->customer;

        if (!$customer) {
            return null;
        }

        $ubigeo = (isset($customer->district_id) && $customer->district_id !== '-')
            ? District::find($customer->district_id)
            : null;

        $parts = [
            $customer->address ?? null,
            optional($customer->district)->description ?: optional($ubigeo)->description,
            optional($customer->province)->description ?: optional(optional($ubigeo)->province)->description,
            optional($customer->department)->description
                ?: optional(optional(optional($ubigeo)->province)->department)->description,
        ];

        $parts = array_filter($parts, fn ($part) => !empty(trim((string) $part)));

        return $parts ? implode(', ', $parts) : null;
    }

    public function getAdditionalDataAttribute($value)
    {
        return (is_null($value))?null:(object) json_decode($value);
    }

    public function setAdditionalDataAttribute($value)
    {
        $this->attributes['additional_data'] = (is_null($value))?null:json_encode($value);
    }

    /**
     * Devuelve el ultimo numero por serie, si no existe devielve 0
     *
     * @param string $serie
     *
     * @return int
     */
    public static function getLastNumberBySerie($serie, $establishmentId = null)
    {
        $serie = \App\Services\SeriesNumbering::normalizeCode($serie);
        if ($serie === '' && !$establishmentId) throw new \InvalidArgumentException('La numeración requiere sucursal.');
        $query = Document::where('series', $serie);
        if ($establishmentId !== null) $query->where('establishment_id', $establishmentId);
        $t = $query->select('number')->orderby('number', 'DESC')->first();
        if (!empty($t)) {
            return $t->number;
        }
        return 0;
    }

    public function getEstablishmentAttribute($value)
    {
        return (is_null($value)) ? null : (object)json_decode($value);
    }

    public function setEstablishmentAttribute($value)
    {
        $this->attributes['establishment'] = (is_null($value)) ? null : json_encode($value);
    }

    public function getCustomerAttribute($value)
    {
        return (is_null($value)) ? null : (object)json_decode($value);
    }

    public function setCustomerAttribute($value)
    {
        $this->attributes['customer'] = (is_null($value)) ? null : json_encode($value);
    }

    public function getChargesAttribute($value)
    {
        return (is_null($value)) ? null : (object)json_decode($value);
    }

    public function setChargesAttribute($value)
    {
        $this->attributes['charges'] = (is_null($value)) ? null : json_encode($value);
    }

    public function getDiscountsAttribute($value)
    {
        return (is_null($value)) ? null : (object)json_decode($value);
    }

    public function setDiscountsAttribute($value)
    {
        $this->attributes['discounts'] = (is_null($value)) ? null : json_encode($value);
    }

    public function getPrepaymentsAttribute($value)
    {
        return (is_null($value)) ? null : (object)json_decode($value);
    }

    public function setPrepaymentsAttribute($value)
    {
        $this->attributes['prepayments'] = (is_null($value)) ? null : json_encode($value);
    }

    public function getGuidesAttribute($value)
    {
        return (is_null($value)) ? null : (object)json_decode($value);
    }

    public function setGuidesAttribute($value)
    {
        $this->attributes['guides'] = (is_null($value)) ? null : json_encode($value);
    }

    public function getRelatedAttribute($value)
    {
        return (is_null($value)) ? null : (object)json_decode($value);
    }

    public function setRelatedAttribute($value)
    {
        $this->attributes['related'] = (is_null($value)) ? null : json_encode($value);
    }







    public function getLegendsAttribute($value)
    {
        return (is_null($value)) ? null : (object)json_decode($value);
    }

    public function setLegendsAttribute($value)
    {
        $this->attributes['legends'] = (is_null($value)) ? null : json_encode($value);
    }

    public function getDataJsonAttribute($value)
    {
        return (is_null($value)) ? null : (object)json_decode($value);
    }

    public function setDataJsonAttribute($value)
    {
        $this->attributes['data_json'] = (is_null($value)) ? null : json_encode($value);
    }







    public function getPointSystemDataAttribute($value)
    {
        return (is_null($value)) ? null : (object)json_decode($value);
    }

    public function setPointSystemDataAttribute($value)
    {
        $this->attributes['point_system_data'] = (is_null($value)) ? null : json_encode($value);
    }

    public function setItinerantAttribute($value)
    {
        $this->attributes['itinerant'] = (is_null($value)) ? null : json_encode($value);
    }

    public function getItinerantAttribute($value)
    {
        return (is_null($value)) ? null : (object)json_decode($value);
    }
    public function getAdditionalInformationAttribute($value)
    {
        $arr = explode('|', $value ?? '');
        return $arr;
    }

    public function getHotelDataPersonsAttribute($value)
    {
        return (is_null($value)) ? null : (object)json_decode($value);
    }

    public function setHotelDataPersonsAttribute($value)
    {
        $this->attributes['hotel_data_persons'] = (is_null($value)) ? null : json_encode($value);
    }

    /**
     * @return BelongsTo
     */
    public function agent()
    {
        return $this->belongsTo(Agent::class);
    }

    /**
     * @return BelongsTo
     */
    public function relation_establishment()
    {
        return $this->belongsTo(Establishment::class, 'establishment_id');
    }

    /**
     * @return BelongsTo
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo
     */
    public function seller()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo
     */
    public function fiscal_environment_type()
    {
        return $this->belongsTo(FiscalEnvironment::class, 'fiscal_environment');
    }

    /**
     * @return BelongsTo
     */
    public function state_type()
    {
        return $this->belongsTo(StateType::class);
    }

    /**
     * @return BelongsTo
     */
    public function person()
    {
        return $this->belongsTo(Person::class, 'customer_id');
    }

    /**
     * @return BelongsTo
     */
    public function group()
    {
        return $this->belongsTo(Group::class);
    }

    /**
     * @return BelongsTo
     */
    public function document_type()
    {
        return $this->belongsTo(DocumentType::class, 'document_type_id');
    }

    /**
     * @return BelongsTo
     */
    public function currency_type()
    {
        return $this->belongsTo(CurrencyType::class, 'currency_type_id');
    }

    /**
     * @return Company|Model|mixed|object|null
     */
    public function getCompanyAttribute()
    {
        return Company::first();
    }

    /**
     * @return HasOne
     */
    public function invoice()
    {
        return $this->hasOne(Invoice::class);
    }

    /**
     * @return HasOne
     */
    public function note()
    {
        return $this->hasOne(Note::class);
    }

    /**
     * @return HasMany
     */
    public function items()
    {
        return $this->hasMany(DocumentItem::class);
    }

    /**
     * @return HasMany
     */
    public function kardex()
    {
        return $this->hasMany(Kardex::class);
    }

    /**
     * @return HasMany
     */
    public function payments()
    {
        return $this->hasMany(DocumentPayment::class)->whereNull('reversed_at');
    }

    /**
     * @return HasMany
     */
    public function fee()
    {
        return $this->hasMany(DocumentFee::class);
    }

    /**
     * Se usa en la relacion con el inventario kardex en modules/Inventory/Traits/InventoryTrait.php.
     * Tambien se debe tener en cuenta modules/Inventory/Providers/InventoryKardexServiceProvider.php y
     * app/Providers/KardexServiceProvider.php para la correcta gestion de kardex
     *
     * @return MorphMany
     */
    public function inventory_kardex()
    {
        return $this->morphMany(InventoryKardex::class, 'inventory_kardexable');
    }

    /**
     * @return BelongsTo
     */
    public function quotation()
    {
        return $this->belongsTo(Quotation::class);
    }

    /**
     * @return BelongsTo
     */
    public function sale_note()
    {
        return $this->belongsTo(SaleNote::class, 'sale_note_id');
    }

    /**
     * @return BelongsTo
     */
    public function dispatch()
    {
        return $this->belongsTo(Dispatch::class, 'dispatch_id');
    }

    /**
     * @return HasOne
     */
    public function hotel()
    {
        return $this->hasOne(DocumentHotel::class);
    }

    /**
     * @return HasOne
     */
    public function transport()
    {
        return $this->hasOne(DocumentTransport::class);
    }

    public function cash_document()
    {
        return $this->hasOne(CashDocument::class, 'document_id');
    }

    /**
     * @return string
     */
    public function getNumberFullAttribute()
    {
        // ######## INICIO NUMERACIÓN FISCAL VENEZUELA ########
        return $this->fiscal_identity['number_full'];
        // ######## FIN NUMERACIÓN FISCAL VENEZUELA ########
    }

    public function getNumberToLetterAttribute()
    {
        $legends = $this->legends;
        $legend = collect($legends)->where('code', '1000')->first();
        return $legend->value;
    }

    /**
     * @return string
     */
    /**
     * @return string
     */
    public function getDownloadExternalPdfAttribute()
    {
        return route('tenant.download.external_id', ['model' => 'document', 'type' => 'pdf', 'external_id' => $this->external_id]);
    }

    /**
     * @return string
     */
    /**
     * @param $query
     *
     * @return null
     */
    public function scopeWhereTypeUser($query, $params = [])
    {
        /** @var User $user */
        //$user_id = null;

        if (isset($params['user_id'])) {
            $user_id = (int)$params['user_id'];
            $user = User::find($user_id);
        } else {
            $user = auth()->user();
        }
        if (!$user || !$user->id) return $query->whereRaw('1 = 0');
        if ($user->type === 'admin') return $query;
        return $query->where(function ($scope) use ($user) {
            $scope->where('user_id', $user->id)->orWhere('seller_id', $user->id);
        })->latest();
    }

    /**
     * @param $query
     *
     * @return mixed
     */
    /**
     * @return HasMany
     */
    public function affected_documents()
    {
        return $this->hasMany(Note::class, 'affected_document_id');
    }

    /**
     * @param $query
     *
     * @return mixed
     */
    public function scopeWhereHasPrepayment($query)
    {
        return $query->where([['has_prepayment', true], ['was_deducted_prepayment', false], ['state_type_id', '05']])
            ->whereDoesntHave('affected_documents', function ($q) {
                $q->where('note_type', 'credit');
            });
    }

    /**
     * @return HasMany
     */
    public function reference_guides()
    {
        return $this->hasMany(Dispatch::class, 'reference_document_id', 'id');
    }

    /**
     * @return HasOne
     */


    /**
     * @param $query
     * @param $type
     *
     * @return mixed
     */
    public function scopeWhereAffectationTypePrepayment($query, $type)
    {
        return $query->where('affectation_type_prepayment', $type);
    }

    /**
     * @param $query
     *
     * @return mixed
     */
    public function scopeWhereStateTypeAccepted($query)
    {
        return $query->whereIn('state_type_id', ['01', '03', '05', '07', '13']);
    }

    /**
     * @return BelongsTo
     */
    public function payment_method_type()
    {
        return $this->belongsTo(PaymentMethodType::class);
    }

    /**
     * @param $query
     *
     * @return mixed
     */
    /**
     * @return BelongsTo
     */
    public function order_note()
    {
        return $this->belongsTo(OrderNote::class);
    }

    /**
     * @return BelongsTo
     */
    public function technical_service()
    {
        return $this->belongsTo(TechnicalService::class);
    }

    /**
     * @return BelongsTo
     */
    public function payment_condition()
    {
        return $this->belongsTo(PaymentCondition::class);
    }

    /**
     * @param $value
     *
     * @return bool
     */
    public function getIsEditableAttribute($value)
    {
        return \App\Services\Fiscal\DocumentEditPolicy::reason($this) === null;
    }

    /**
     * Actualiza los pdf que se encuentran en las carpetas
     *
     * @return $this
     * @throws Exception
     */
    public function updatePdfs()
    {
        // se genera un solo formato para ser guardado en storage, en este caso esta quedando el ultimo formato, en una actualizacion se podria deifinir por configuracion cual formato es el que esta asignado por defecto
        $formats = [
            'ticket',
            'a5',
            'a4',
        ];
        $DownloadController = new DownloadController();
        foreach ($formats as $format) {
            try {
                $DownloadController
                    ->toPrint('Document', $this->external_id, $format);
            } catch (ErrorException $e) {
                // do nothing
            }
        }
        return $this;

    }

    /**
     * Devuelve notas de credito o debito que afectan al documento
     *
     * @return Note[]|\Illuminate\Database\Eloquent\Builder[]|EloquentCollection|Builder[]|Collection|mixed
     */
    public function getNotes()
    {
        return Note::where('affected_document_id', $this->id)->get();
    }

    /**
     * @return float
     */
    public function getTotal(): string
    {
        return $this->total;
    }

    /**
     * @param float $total
     *
     * @return Document
     */
    public function setTotal($total): Document
    {
        $this->total = $total;
        return $this;
    }

    /**
     * Retorna una coleccion de nota de ventas con el formato especificado
     *
     * @return SaleNote[]|\Illuminate\Database\Eloquent\Builder[]|EloquentCollection|Builder[]|Collection|mixed
     */
    public function getNvCollection()
    {

        return SaleNote::where('document_id', $this->id)
            ->orWhere('id', $this->sale_note_id)
            ->get()
            ->transform(function ($sale_note) {
                /** @var SaleNote $sale_note */
                return $sale_note->getCollectionData();
            });
    }

    /**
     * @return array
     */
    public function getOrderNoteCollection()
    {
        if ($this->order_note_id === null) return [];
        $orderNote = OrderNote::find($this->order_note_id);
        if ($orderNote === null) return [];
        return $orderNote->getCollectionData();
    }

    /**
     * Devuelve una coleccion de plataformas web basado en los items.
     *
     * @return \Illuminate\Database\Eloquent\Builder[]|EloquentCollection|Builder[]|Collection|mixed|WebPlatform|WebPlatform[]
     */
    public function getPlatformThroughItems()
    {
        /**
         * @var EloquentCollection $items
         * @var WebPlatform $web_platforms
         */
        $items = $this->items->pluck('item_id');
        $web_platform_table_name = (new WebPlatform())->getTable();
        $item_table_name = (new Item())->getTable();
        return WebPlatform::leftJoin('items', "$web_platform_table_name.id", '=', "$item_table_name.web_platform_id")
            ->select("$web_platform_table_name.id", "$web_platform_table_name.name")
            ->wherein("$item_table_name.id", $items)
            ->get();
    }

    /**
     * @param $query
     *
     * @return mixed
     */
    public function scopeWhereValuedKardexFormatSunat($query, $params)
    {
        return $query->whereStateTypeAccepted()
            ->whereTypeUser()
            ->whereBetween('date_of_issue', [$params->date_start, $params->date_end])
            ->whereNull('sale_note_id')
            ->whereNull('order_note_id')
            ->whereNull('dispatch_id')
            ->where(function ($q) {
                $q->whereNull('sale_notes_relateds')
                    ->orWhere('sale_notes_relateds', '[]');
            });
    }


    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function guide_files()
    {
        return $this->hasMany(GuideFile::class);
    }

    public function tip()
    {
        return $this->morphOne(Tip::class, 'origin');
    }

    /**
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param int $establishment_id
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeWhereEstablishmentId(EloquentBuilder $query, $establishment_id = 0)
    {

        if ($establishment_id != 0) {
            $query->where('establishment_id', $establishment_id);
        }
        return $query;
    }

    /**
     * Devuelve el vendedor asociado, Si seller id es nulo, devolverá el usuario del campo user.
     *
     * @return User
     */
    public function getSellerData()
    {
        if (!empty($this->seller_id)) {
            return $this->seller;
        }
        return $this->user;

    }


    /**
     *
     * Filtros para reportes de comisiones
     * Usado en:
     * Modules\Report\Http\Controllers\ReportCommissionController
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param $date_start
     * @param $date_end
     * @param $establishment_id
     * @param $user_type
     * @param $user_seller_id
     * @param $row_user_id
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeWhereFilterCommission($query, $date_start, $date_end, $establishment_id, $user_type, $user_seller_id, $row_user_id)
    {

        $query->whereStateTypeAccepted()
            ->whereBetween('date_of_issue', [$date_start, $date_end])
            ->whereEstablishmentId($establishment_id);

        if ($user_seller_id) {
            $query->where($user_type, $user_seller_id);
        } else {
            $query->where($user_type, $row_user_id);
        }

        return $query;
    }


    /**
     * Obtener total del documento verificando el tipo de documento
     * NC descuenta
     * Usado en:
     * Modules\Report\Helpers\UserCommissionHelper para reporte de comisiones
     *
     * @return float
     */
    public function getTotalByDocumentType()
    {
        return $this->document_type_id === '07' ? $this->total * -1 : $this->total;
    }

    /**
     * @return string|null
     */
    public function getGrade(): ?string
    {
        return $this->grade;
    }

    /**
     * @param string|null $grade
     *
     * @return Document
     */
    public function setGrade(?string $grade): Document
    {
        $this->grade = $grade;
        return $this;
    }

    /**
     * @return string|null
     */
    public function getSection(): ?string
    {
        return $this->section;
    }

    /**
     * @param string|null $section
     *
     * @return Document
     */
    public function setSection(?string $section): Document
    {
        $this->section = $section;
        return $this;
    }

    /**
     * Devuelve el modelo del tipo de documetno actual
     *
     * @return DocumentType
     */
    public function getDocumentType()
    {
        return $this->document_type;
    }

    /**
     * Retornar placas registradas
     *
     * @return array
     */
    public function getPlateNumbers()
    {
        $plate_numbers = collect();

        if (in_array($this->document_type_id, ['01'])) {

            if ($this->plate_number) return $plate_numbers->push(['description' => $this->plate_number]);

            //obtener las placas registradas por cada item
            $this->items->each(function ($item) use ($plate_numbers) {

                $item->getPlateNumberByItems()->each(function ($row) use ($plate_numbers) {
                    $plate_numbers->push(['description' => $row->value]);
                });

            });

        }

        return $plate_numbers;

    }








    /**
     * registros asociados cuando se genera cpe desde multiples notas de venta
     *
     * @param $value
     */
    public function getSaleNotesRelatedsAttribute($value)
    {
        return (is_null($value)) ? null : (object)json_decode($value);
    }

    /**
     * registros asociados cuando se genera cpe desde multiples notas de venta
     *
     * @param $value
     */
    public function setSaleNotesRelatedsAttribute($value)
    {
        $this->attributes['sale_notes_relateds'] = (is_null($value)) ? null : json_encode($value);
    }

    /**
     *
     * Filtro para no incluir relaciones en consulta
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeWhereFilterWithOutRelations($query)
    {
        return $query->withOut([
            'user',
            'fiscal_environment_type',
            'state_type',
            'document_type',
            'currency_type',
            'group',
            'items',
            'invoice',
            'note',
            'payments',
            'fee'
        ]);
    }


    /**
     * Obtener diferencia de días en base a la fecha de emisión
     *
     * Usado en:
     * VoidedController - Validación de plazo de envío
     *
     * @param Carbon $value
     * @return int
     */
    public function getDiffInDaysDateOfIssue($value = null)
    {
        $date = $value ?? Carbon::now();

        return $this->date_of_issue->diffInDays($date);
    }


    /**
     * Validar si el documento fue generado a partir de un registro externo
     *
     * Usado en:
     * InventoryKardexServiceProvider
     *
     * @return bool
     */
    public function isGeneratedFromExternalRecord()
    {
        $generated = false;

        if (!is_null($this->order_note_id)) {
            $generated = true;
        }

        // @todo agregar mas registros relacionados

        return $generated;
    }


    /**
     *
     * Filtrar por rango de fechas
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     *
     */
    public function scopeFilterRangeDateOfIssue($query, $date_start, $date_end)
    {
        return $query->whereBetween('date_of_issue', [$date_start, $date_end]);
    }

    /**
     *
     * Filtrar facturas y boletas
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     *
     */
    public function scopeFilterDocumentTypeInvoice($query)
    {
        return $query->whereIn('document_type_id', ['01']);
    }

    /**
     *
     * @return string
     *
     */
    public function getVoidedDescription()
    {
        return $this->state_type_id === '11' ? 'SI' : 'NO';
    }


    /**
     *
     * Obtener pagos en efectivo
     *
     * @return Collection
     */
    public function getCashPayments()
    {
        return $this->payments()->whereFilterCashPayment()->get()->transform(function ($row) {
            {
                return $row->getRowResourceCashPayment();
            }
        });
    }


    /**
     *
     * Validar si el registro esta rechazado o anulado
     *
     * @return bool
     */
    public function isVoidedOrRejected()
    {
        return in_array($this->state_type_id, self::VOIDED_REJECTED_IDS);
    }


    /**
     *
     * Obtener el total de notas de credito de cada cpe
     *
     * @return float
     */
    public function getCreditNotesTotal()
    {
        return $this->affected_documents()
            ->join('documents', 'documents.id', '=', 'notes.document_id')
            ->whereHas('document', function ($query) {
                return $query->whereStateTypeAccepted()->where('document_type_id', '07');
            })
            ->sum('documents.total');
    }


    /**
     *
     * Obtener query de nc para subconsulta de cuentas por cobrar
     *
     * Usado en:
     * DashboardView
     * AccountsReceivable
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public static function getQueryCreditNotes()
    {
        return DB::connection('tenant')->table('notes')
            ->join('documents', 'documents.id', '=', 'notes.document_id')
            ->whereIn('documents.state_type_id', ['01', '03', '05', '07', '13'])
            ->where('documents.document_type_id', '07')
            ->select('affected_document_id', DB::raw('SUM(documents.total) as total_credit_notes'))
            ->groupBy('affected_document_id');
    }


    /**
     *
     * Retornar el total de pagos
     *
     * @return float
     */
    public function getTotalAllPayments()
    {

        $total_payments = 0;

        if (!$this->isVoidedOrRejected()) {
            $total_payments = D::sum($this->payments->map(fn($r)=>$r->exactValue('payment')));

            if ($this->currency_type_id === 'USD') {
                $total_payments = $this->generalConvertValueToPen($total_payments, $this->exchange_rate_sale);
            }
        }

        return D::represent($total_payments);
    }


    /**
     *
     * Filtrar documentos para generar resumen diario
     *
     * @param Builder $query
     * @param string $date_of_reference
     * @param string $fiscal_environment
     * @return Builder
     *
     */




    /**
     *
     * Filtrar registros para listado de documentos - app
     *
     * @param Builder $query
     * @param Request $request
     * @return Builder
     */
    public static function scopeFilterRecordsAppApi($query, $request)
    {

        $state_type_id = $request->state_type_id ?? 'all';

        $query->whereTypeUser()
            ->where(function ($q) use ($request) {
                $q->where('series', 'like', "%{$request->input}%")
                    ->orWhere('number', 'like', "%{$request->input}%");
            })
            ->where('document_type_id', $request->document_type_id);


        if ($state_type_id !== 'all') {
            $query->where('state_type_id', $request->state_type_id);
        }

        return $query;
    }

    /**
     *
     * Obtener relaciones necesarias o aplicar filtros para reporte pagos - finanzas
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeFilterRelationsGlobalPayment($query)
    {
        return $query->whereFilterWithOutRelations()
            ->with([
                'document_type' => function ($q) {
                    $q->select('id', 'description');
                },
            ])
            ->select([
                'id',
                'user_id',
                'external_id',
                'establishment_id',
                'fiscal_environment',
                'state_type_id',
                'document_type_id',
                'series',
                'number',
                'date_of_issue',
                'time_of_issue',
                'customer_id',
                'customer',
                'currency_type_id',
                'quotation_id',
                'exchange_rate_sale',
        'exchange_rate_source',
        'exchange_rate_date',
                'total',
                'filename',
                'sale_note_id',
                'total_canceled',
                'order_note_id',
                'payment_method_type_id',
                'seller_id',
                'payment_condition_id',
                'dispatch_id',
                'technical_service_id',
            ]);
    }


    /**
     *
     * Determina si es factura o boleta
     *
     * @return bool
     */
    public function isDocumentTypeInvoice()
    {
        return in_array($this->document_type_id, ['01'], true);
    }


    /**
     *
     * Determina si fue usado para sistema por puntos
     *
     * @return bool
     */
    public function isPointSystem()
    {
        return $this->point_system;
    }


    /**
     *
     * Obtener puntos por la venta
     *
     * @return float
     *
     */
    public function getPointsBySale()
    {
        $calculate_quantity_points = 0;

        if($this->isPointSystem())
        {
            $point_system_data = $this->point_system_data;
            $total = $this->exactValue('total');

            $value_quantity_points = $total->dividedBy($point_system_data->point_system_sale_amount)->multipliedBy($point_system_data->quantity_of_points);
            $calculate_quantity_points = D::represent($value_quantity_points,$point_system_data->round_points_of_sale ? 0 : 12);
        }

        return $calculate_quantity_points;
    }


    /**
     *
     * @param  string $format
     * @return string
     */
    public function getUrlPrintByFormat($format)
    {
        return url("print/document/{$this->external_id}/{$format}");
    }


    /**
     *
     * Filtrar registro para envio de mensajes por whatsapp
     *
     * @param Builder $query
     * @return Builder
     */
    public static function scopeFilterDataForSendMessage($query)
    {
        return $query->whereFilterWithOutRelations()
                    ->select([
                        'id',
                        'external_id',
                        'series',
                        'number',
                        'filename'
                    ]);
    }


    /**
     *
     * Placa para reporte de ventas
     *
     * @return string
     */
    public function getPlateNumberSaleReport()
    {
        return $this->plate_number;
    }


    /**
     *
     * @return bool
     */
    public function isCreditNote()
    {
        return $this->document_type_id === DocumentType::CREDIT_NOTE_ID;
    }


    /**
     *
     * Determina si es nota credito tipo 13
     *
     * @return bool
     */
    public function isCreditNoteAndType13()
    {
        if($this->isCreditNote())
        {
            if($this->note)
            {
                return $this->note->isTypePaymentDateAdjustments();
            }
        }

        return false;
    }


    /**
     *
     * Tipo de transaccion para caja
     *
     * @return string
     */
    public function getTransactionTypeCash()
    {
        return 'income';
    }


    /**
     *
     * Tipo de documento para caja
     *
     * @return string
     */
    public function getDocumentTypeCash()
    {
        return $this->getTable();
    }


    /**
     *
     * Datos para resumen diario de operaciones
     *
     * @return array
     */
    public function applySummaryDailyOperations()
    {
        return [
            'transaction_type' => $this->getTransactionTypeCash(),
            'document_type' => $this->getDocumentTypeCash(),
            'apply' => $this->hasAcceptedState(),
        ];
    }


    /**
     *
     * Obtener total de pagos en efectivo sin considerar destino
     *
     * @return float
     */
    public function totalCashPaymentsWithoutDestination()
    {
        return $this->payments()->filterCashPaymentWithoutDestination()->get()->map(fn($r)=>$r->exactValue('payment'))->pipe(fn($rows)=>D::represent(D::sum($rows)));
    }


    /**
     *
     * Obtener total de pagos en transferencia
     *
     * @return float
     */
    public function totalTransferPayments()
    {
        return $this->payments()->filterTransferPayment()->get()->map(fn($r)=>$r->exactValue('payment'))->pipe(fn($rows)=>D::represent(D::sum($rows)));
    }


    /**
     *
     * Validar si tiene estado permitido para calculos/etc
     *
     * @return bool
     */
    public function hasAcceptedState()
    {
        return in_array($this->state_type_id, self::STATE_TYPES_ACCEPTED, true);
    }


    /**
     *
     * @return bool
     */
    public function hasNationalCurrency()
    {
        return $this->currency_type_id === self::NATIONAL_CURRENCY_ID;
    }


    /**
     *
     * Obtener base imponible de la retencion en bolívares
     *
     * @return float
     */
    public function getRetentionTaxBase()
    {
        $total = \App\Services\ExchangeRates\ExchangeRateMath::rational('0');
        foreach ($this->received_retentions as $retention) {
            if ($retention->applied_amount <= 0) continue;
            $value = $retention->tax_kind === 'IVA' && $retention->taxable_base > 0 ? $retention->taxable_base : $retention->base;
            $base = \App\Services\ExchangeRates\ExchangeRateMath::rational($value);
            $total = $total->plus($retention->currency_type_id === 'USD' ? $base->multipliedBy($retention->exchange_rate) : $base);
        }
        return (float) \App\Services\ExchangeRates\ExchangeRateMath::finalAmount($total, 2);
    }


    /**
     *
     * @param  float $value
     * @return float
     */
    public function getValueGreaterZero($value)
    {
        if($value > 0) return $this->generalApplyNumberFormat($value);

        return null;
    }


    public function has_cash()
    {
        return $this->payments->contains('is_cash', true);
    }
}

// ######## FIN MIGRACIÓN MONEDA VENEZUELA ########
