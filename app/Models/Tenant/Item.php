<?php

// ######## INICIO MIGRACIÓN MONEDA VENEZUELA ########

namespace App\Models\Tenant;
use App\Models\Tenant\Catalogs\AffectationIgvType;
use App\Models\Tenant\Catalogs\CatColorsItem;
use App\Models\Tenant\Catalogs\CatItemMoldCavity;
use App\Models\Tenant\Catalogs\CatItemMoldProperty;
use App\Models\Tenant\Catalogs\CatItemPackageMeasurement;
use App\Models\Tenant\Catalogs\CatItemProductFamily;
use App\Models\Tenant\Catalogs\CatItemStatus;
use App\Models\Tenant\Catalogs\CatItemUnitBusiness;
use App\Models\Tenant\Catalogs\CurrencyType;
use App\Models\Tenant\Catalogs\UnitType;
use Carbon\Carbon;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use App\Helpers\CacheHelper;
use Modules\Account\Models\Account;
use Modules\Digemid\Models\CatDigemid;
use Modules\Inventory\Helpers\InventoryValuedKardex;
use Modules\Inventory\Models\Warehouse;
use Modules\Item\Models\Brand;
use Modules\Item\Models\Category;
use Modules\Item\Models\ItemLot;
use Modules\Item\Models\ItemLotsGroup;
use Modules\Item\Models\WebPlatform;
use Picqer\Barcode\BarcodeGeneratorPNG;
use Modules\Purchase\Models\WeightedAverageCost;
use Modules\Purchase\Helpers\WeightedAverageCostHelper;
use App\Support\Exact\Decimal as D;


/**
 * Class Item
 *
 * @package App\Models\Tenant
 * @mixin ModelTenant
 * @method static Builder|Item newModelQuery()
 * @method static Builder|Item newQuery()
 * @method static Builder|Item pharmacy()
 * @method static Builder|Item query()
 * @method static Builder|Item whereFilterValuedKardex($params)
 * @method static Builder|Item whereHasInternalId()
 * @method static Builder|Item whereIsActive()
 * @method static Builder|Item whereIsNotActive()
 * @method static Builder|Item whereIsSet()
 * @method static Builder|Item whereNotIsSet()
 * @method static Builder|Item ForProduction()
 * @method static Builder|Item whereNotService()
 * @method static Builder|Item whereService()
 * @method static Builder|Item whereTypeUser()
 * @method static Builder|Item ProductSupply()
 * @method static Builder|Item ProductEnded()
 * @method static Builder|Item whereWarehouse()
 * @property \Illuminate\Database\Eloquent\Collection|ItemMovementRelExtra[] $item_movement_rel_extras
 * @property Account $account
 * @property Brand $brand
 * @property Bool $is_for_production
 * @property CatDigemid|null $cat_digemid
 * @property Category $category
 * @property CurrencyType $currency_type
 * @property \Illuminate\Database\Eloquent\Collection|\App\Models\Tenant\DispatchItem[] $dispatch_items
 * @property int|null $dispatch_items_count
 * @property \Illuminate\Database\Eloquent\Collection|\App\Models\Tenant\DocumentItem[] $document_items
 * @property int|null $document_items_count
 * @property mixed $attributes
 * @property \Illuminate\Database\Eloquent\Collection|\App\Models\Tenant\ItemImage[] $images
 * @property int|null $images_count
 * @property \Illuminate\Database\Eloquent\Collection|\App\Models\Tenant\InventoryKardex[] $inventory_kardex
 * @property int|null $inventory_kardex_count
 * @property \Illuminate\Database\Eloquent\Collection|ItemLot[] $item_lots
 * @property int|null $item_lots_count
 * @property \Illuminate\Database\Eloquent\Collection|\App\Models\Tenant\ItemMovementRelExtra[] $item_movement_rel_extra
 * @property int|null $item_movement_rel_extra_count
 * @property \App\Models\Tenant\ItemType $item_type
 * @property \Illuminate\Database\Eloquent\Collection|\App\Models\Tenant\ItemUnitType[] $item_unit_types
 * @property int|null $item_unit_types_count
 * @property \Illuminate\Database\Eloquent\Collection|\App\Models\Tenant\Kardex[] $kardex
 * @property int|null $kardex_count
 * @property \Illuminate\Database\Eloquent\Collection|ItemLot[] $lots
 * @property int|null $lots_count
 * @property \Illuminate\Database\Eloquent\Collection|ItemLotsGroup[] $lots_group
 * @property int|null $lots_group_count
 * @property AffectationIgvType $purchase_affectation_igv_type
 * @property \Illuminate\Database\Eloquent\Collection|\App\Models\Tenant\PurchaseItem[] $purchase_item
 * @property int|null $purchase_item_count
 * @property AffectationIgvType $sale_affectation_igv_type
 * @property \Illuminate\Database\Eloquent\Collection|\App\Models\Tenant\SaleNoteItem[] $sale_note_items
 * @property int|null $sale_note_items_count
 * @property \Illuminate\Database\Eloquent\Collection|\App\Models\Tenant\ItemSet[] $sets
 * @property int|null $sets_count
 * @property \Illuminate\Database\Eloquent\Collection|\App\Models\Tenant\ItemTag[] $tags
 * @property int|null $tags_count
 * @property \Illuminate\Database\Eloquent\Collection|\App\Models\Tenant\TechnicalServiceItem[] $technical_service_item
 * @property int|null $technical_service_item_count
 * @property UnitType $unit_type
 * @property \Illuminate\Database\Eloquent\Collection|\App\Models\Tenant\ItemWarehousePrice[] $warehousePrices
 * @property int|null $warehouse_prices_count
 * @property \Illuminate\Database\Eloquent\Collection|\App\Models\Tenant\ItemWarehouse[] $warehouses
 * @property int|null $warehouses_count
 * @property WebPlatform $web_platform
 * @method static Builder|Item whereFilterValuedKardexFormatSunat($params)
* @property \Illuminate\Database\Eloquent\Collection|ItemSupply[] $supplies
* @property \Illuminate\Database\Eloquent\Collection|ItemSupply[] supplies_items

 */
class Item extends ModelTenant
{
    protected $with = ['item_type', 'unit_type', 'currency_type', 'warehouses','item_unit_types', 'tags','item_lots'];
    protected $appends = ['modifiers'];

    // ######## INICIO CONTRATO UNIDADES DE MEDIDA VENEZUELA ########
    public const DEFAULT_UNIT_TYPE = UnitType::DEFAULT_UNIT_TYPE;
    public const SERVICE_UNIT_TYPE = UnitType::SERVICE_UNIT_TYPE;
    // ######## FIN CONTRATO UNIDADES DE MEDIDA VENEZUELA ########

    protected $fillable = [
        'warehouse_id',
        'name',
        'second_name',
        'description',
        'model',
        'technical_specifications',
        'item_type_id',
        'internal_id',
        'item_code',
        'item_code_gs1',
        'unit_type_id',
        'currency_type_id',
        'sale_unit_price',
        'purchase_unit_price',
        'suggested_price',

        'sale_affectation_igv_type_id',
        'purchase_affectation_igv_type_id',
        'calculate_quantity',
        'has_igv',

        'stock',
        'stock_min',
        'percentage_of_profit',

        'attributes',
        'image',
        'image_medium',
        'image_small',

        'account_id',
        'date_of_due',
        'is_set',
        'sale_unit_price_set',
        'is_dish',
        'apply_store',
        'apply_restaurant',
        'brand_id',
        'category_id',
        'lot_code',
        'lots_enabled',
        'active',
        'hidden_search',
        'line',
        'series_enabled',
        'purchase_has_igv',
        'web_platform_id',
        'barcode',
        'sanitary',
        'cod_digemid',
        'is_for_production',

        'favorite',
        'restaurant_favorite',

        'exchange_points',
        'quantity_of_points',
        'factory_code',
        'restrict_sale_cpe',

        'preparation_area_id',

        // 'warehouse_id'
    ];

    protected $casts = [
        'date_of_due' => 'date',
        'is_for_production' => 'boolean',
        'has_igv' => 'boolean',
        'purchase_has_igv' => 'boolean',
        'sale_unit_price' => 'float',
        'purchase_unit_price' => 'float',
        'favorite' => 'boolean',
        'exchange_points' => 'boolean',
        'quantity_of_points' => 'float',
        'restrict_sale_cpe' => 'boolean',
        'hidden_search' => 'boolean',
    ];

    protected static function booted()
    {

        // Cualquier evento relacionado a este modelo eliminará la cache de los tags
        //TODO faltaria revisar las actualizaciones masivas, como funciona laravel esas actualizaciones se tiene que realizar configuración extra
        static::created(function ($item){
            CacheHelper::flush(['items_list']);
            CacheHelper::flush(['item_detail']);
        });

        static::updated(function ($item){
            CacheHelper::flush(['items_list']);
            CacheHelper::flush(['item_detail']);
        });

        static::deleted(function ($item){
            CacheHelper::flush(['items_list']);
            CacheHelper::flush(['item_detail']);
        });

        static::saved(function ($item){
            CacheHelper::flush(['items_list']);
            CacheHelper::flush(['item_detail']);
        });
    }

    /**
     * @return string
     */
    public function getSanitary() {
        return $this->sanitary;
    }

    /**
     * @param string $sanitary
     *
     * @return Item
     */
    public function setSanitary($sanitary) {
        $this->sanitary = $sanitary;
        return $this;
    }

    /**
     * @return string
     */
    public function getCodDigemid() {
        return $this->cod_digemid;
    }

    /**
     * @param string $cod_digemid
     *
     * @return Item
     */
    public function setCodDigemid($cod_digemid) {
        $this->cod_digemid = $cod_digemid;
        return $this;
    }

    /**
     * @return mixed
     */
    public function getDescription() {
        return $this->description;
    }

    /**
     * @param mixed $description
     *
     * @return Item
     */
    public function setDescription($description) {
        $this->description = $description;
        return $this;
    }

    /*protected static function boot()
    {
        parent::boot();
        static::addGlobalScope('active', function (Builder $builder) {
            $builder->where('active', 1);
        });
    }*/

    public function getAttributesAttribute($value)
    {
        return (is_null($value))?null:json_decode($value);
    }

    protected function description(): Attribute
    {
        return Attribute::make(
            get: fn ($value) => self::clean($value),
        );
    }

    protected function textFilter(): Attribute
    {
        return Attribute::make(
            get: fn ($value) => self::clean($value),
        );
    }

    protected function name() : Attribute
    {
        return Attribute::make(
            get: fn ($value) => self::clean($value),
        );
    }

    public static function clean($value)
    {
        if (!is_string($value)) {
            return $value;
        }

        $value = preg_replace('/[\x00-\x1F\x7F]/u', '', $value);

        $value = preg_replace('/\s+/u', ' ', $value);

        return trim($value);
    }

    public function setAttributesAttribute($value)
    {
        $this->attributes['attributes'] = (is_null($value))?null:json_encode($value);
    }

    /**
     * @return BelongsTo
     */
    public function account()
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo
     */
    public function item_type()
    {
        return $this->belongsTo(ItemType::class);
    }

    /**
     * @return BelongsTo
     */
    public function unit_type()
    {
        return $this->belongsTo(UnitType::class, 'unit_type_id');
    }

    /**
     * @return BelongsTo
     */
    public function currency_type()
    {
        return $this->belongsTo(CurrencyType::class, 'currency_type_id');
    }

    /**
     * @return HasMany
     */
    public function kardex()
    {
        return $this->hasMany(Kardex::class);
    }

    /**
     * Se usa en la relacion con el inventario kardex en modules/Inventory/Traits/InventoryTrait.php.
     * Tambien se debe tener en cuenta modules/Inventory/Providers/InventoryKardexServiceProvider.php y
     * app/Providers/KardexServiceProvider.php para la correcta gestion de kardex
     *
     * @return HasMany
     */
    public function inventory_kardex()
    {
        return $this->hasMany(InventoryKardex::class);
    }


    /**
     * @return HasOne
     */
    public function cat_digemid()
    {
        return $this->hasOne(CatDigemid::class);
    }

    /**
     * @return HasMany
     */
    public function purchase_item()
    {
        return $this->hasMany(PurchaseItem::class);
    }

    /**
     * @return HasMany
     */
    public function dispatch_items()
    {
        return $this->hasMany(DispatchItem::class);
    }

    /**
     * Many-to-many relationship with modifier groups.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    public function modifierGroups()
    {
        return $this->belongsToMany(\Modules\Restaurant\Models\ModifierGroup::class, 'item_modifier_group', 'item_id', 'modifier_group_id')->withTimestamps();
    }

    /**
     * Accessor to return modifier groups with only specific fields.
     * Items are automatically decoded from JSON by Laravel's cast.
     *
     * @return \Illuminate\Support\Collection
     */
    public function getModifiersAttribute()
    {
        return $this->modifierGroups->map(function($group) {
            return [
                'name' => $group->name,
                'active' => $group->active,
                'items' => $group->items,
                'selection_type' => $group->selection_type,
            ];
        });
    }

    /**
     * @return BelongsTo
     */
    public function sale_affectation_igv_type()
    {
        return $this->belongsTo(AffectationIgvType::class, 'sale_affectation_igv_type_id');
    }

    /**
     * @return BelongsTo
     */
    public function purchase_affectation_igv_type()
    {
        return $this->belongsTo(AffectationIgvType::class, 'purchase_affectation_igv_type_id');
    }

    public function weighted_average_cost()
    {
        return $this->morphOne(WeightedAverageCost::class, 'origin');
    }

    public function weighted_average_costs()
    {
        return $this->hasMany(WeightedAverageCost::class, 'item_id');
    }

    /**
     * @param Builder $query
     *
     * @return Builder
     */
    public function scopeWhereWarehouse($query)
     {
        $establishment_id = auth()->user()->establishment_id;
        $warehouse = Warehouse::where('establishment_id', $establishment_id)->first();
        if ($warehouse) {
            return $query->whereHas('warehouses', function($query) use($warehouse) {
                            $query->where('warehouse_id', $warehouse->id);
                        })->orWhere('unit_type_id', self::SERVICE_UNIT_TYPE);
        }
        return $query;
     }

    /**
     * @param Builder $query
     *
     * @return Builder
     */
    public function scopeWhereTypeUser($query)
    {
        $user = auth()->user();
        return ($user->type == 'seller') ? $this->scopeWhereWarehouse($query) : null;
    }

    /**
     * @param Builder $query
     *
     * @return Builder
     */
    public function scopeWhereNotIsSet($query)
    {
        return $query->where('is_set', false);
    }

    /**
     * @param Builder $query
     *
     * @return Builder
     */
    public function scopeWhereIsNotService($query)
    {
        return $query->where('unit_type_id', '!=', self::SERVICE_UNIT_TYPE);
    }

    /**
     * @param Builder $query
     *
     * @return Builder
     */
    public function scopeWhereIsActive($query)
    {
        return $query->where('active', true);
    }

    /**
     * Excluye los productos marcados como ocultos de los buscadores.
     * Solo debe aplicarse en las búsquedas por texto/listado/código de barras,
     * no cuando se carga un item por id (para no romper documentos existentes).
     *
     * @param Builder $query
     *
     * @return Builder
     */
    public function scopeWhereNotHiddenSearch($query)
    {
        return $query->where('hidden_search', false);
    }

    /**
     * @param Builder $query
     *
     * @return Builder
     */
    public function scopeWhereIsSet($query)
    {
        return $query->where('is_set', true);
    }


    /**
     * @param Builder $query
     *
     * @return Builder|\Illuminate\Database\Query\Builder
     */
    public function scopePharmacy($query){
        return $query
            ->whereNotNull('items.cod_digemid')
            ->select('items.*')
            ->join('cat_digemid','cat_digemid.item_id','=','items.id')
            ;
    }

    /**
     * @return int
     */
    public function getStockByWarehouse()
    {
        // Listados que ya precargaron el stock con preloadStockByWarehouse().
        if ($this->preloaded_stock_by_warehouse !== null) {
            return $this->preloaded_stock_by_warehouse;
        }

        if(auth()->user())
        {
            $establishment_id = auth()->user()->establishment_id;
            $warehouse = Warehouse::forEstablishment($establishment_id);
            if ($warehouse) {
                // El stock se lee siempre fresco de item_warehouse (no de la relacion
                // cacheada), pero sin recargar warehouses ni su almacen: en listados
                // eso costaba dos consultas por producto.
                $stock = ItemWarehouse::where('item_id', $this->id)
                    ->where('warehouse_id', $warehouse->id)
                    ->value('stock');

                return ($stock !== null) ? $stock : 0;
            }
        }

        return 0;
    }

    /**
     * Stock del almacen del usuario precargado para toda una coleccion.
     * No es un atributo del modelo, asi que no se filtra en toArray().
     *
     * @var mixed
     */
    public $preloaded_stock_by_warehouse = null;

    /**
     * Resuelve en una sola consulta el stock de todos los productos de un listado,
     * en lugar de una consulta por producto dentro de getStockByWarehouse().
     *
     * @param  iterable  $items
     * @return void
     */
    public static function preloadStockByWarehouse($items)
    {
        if (!auth()->user()) {
            return;
        }

        $items = collect($items);

        if ($items->isEmpty()) {
            return;
        }

        // Mismo almacen que resuelve getStockByWarehouse(), para no devolver
        // el stock de otro establecimiento.
        $warehouse = Warehouse::forEstablishment(auth()->user()->establishment_id);

        if (!$warehouse) {
            return;
        }

        $stocks = ItemWarehouse::where('warehouse_id', $warehouse->id)
            ->whereIn('item_id', $items->pluck('id')->all())
            ->pluck('stock', 'item_id');

        foreach ($items as $item) {
            $item->preloaded_stock_by_warehouse = $stocks->get($item->id, 0);
        }
    }

    /**
     * @return int
     */
    public function getStockByWarehouseMain()
    {
        $warehouse = Warehouse::where('establishment_id', 1)->first();
        if (!$warehouse) {
            return 0;
        }
        $item_warehouse = $this->warehouses->where('warehouse_id',$warehouse->id)->first();
        return ($item_warehouse) ? $item_warehouse->stock : 0;
    }


    /**
     * @return HasMany
     */
    public function warehouses()
    {
        return $this->hasMany(ItemWarehouse::class)->with('warehouse');
    }


    /**
     * @return HasMany
     */
    public function item_unit_types()
    {
        return $this->hasMany(ItemUnitType::class);
    }

    /**
     * @return HasMany
     */
    public function tags()
    {
        return $this->hasMany(ItemTag::class);
    }

    /**
     * @return HasMany
     */
    public function sets()
    {
        return $this->hasMany(ItemSet::class);
    }

    /**
     * @return BelongsTo
     */
    public function brand()
    {
        return $this->belongsTo(Brand::class)->withDefault([
            'id' => '',
            'name' => ''
        ]);
    }

    /**
     * @return BelongsTo
     */
    public function category()
    {
        return $this->belongsTo(Category::class)->withDefault([
            'id' => '',
            'name' => ''
        ]);
    }

    /**
     * @return BelongsTo
     */
    public function preparationArea()
    {
        return $this->belongsTo(\Modules\Restaurant\Models\RestaurantPreparationArea::class, 'preparation_area_id')->withDefault([
            'id' => '',
            'name' => '',
            'printer' => ''
        ]);
    }

    /**
     * Producto principal del cual deriva esta variación
     *
     * @return BelongsTo
     */
    public function parent()
    {
        return $this->belongsTo(Item::class, 'parent_item_id');
    }

    /**
     * Variaciones (items derivados) de este producto
     *
     * @return HasMany
     */
    public function variations()
    {
        return $this->hasMany(Item::class, 'parent_item_id');
    }

    /**
     * Valores de variable que representa esta variación (Talla=M, Color=Rojo...)
     *
     * @return HasMany
     */
    public function variationValues()
    {
        return $this->hasMany(\Modules\Item\Models\ItemVariationValue::class, 'item_id');
    }

    /**
     * Etiqueta legible de la variación, ej: "M / Rojo".
     * No se agrega a $appends para evitar queries en cada serialización.
     *
     * @return string
     */
    public function getVariationLabelAttribute()
    {
        return $this->variationValues
            ->map(function ($row) {
                return $row->value ? $row->value->value : null;
            })
            ->filter()
            ->implode(' / ');
    }

    /**
     * Atributos de la variación listos para pintarse como etiquetas,
     * ej: [['variable' => 'Color', 'value' => 'Rojo', 'color' => '#e53935']].
     * El orden es el de creación (item_variation_values.id), igual que el
     * de la etiqueta. Precargar variationValues.value y variationValues.variable
     * para no disparar queries por fila.
     *
     * @return array
     */
    public function getVariationAttributesData()
    {
        if (!$this->parent_item_id) {
            return [];
        }

        return $this->variationValues
            ->sortBy('id')
            ->map(function ($row) {
                if (!$row->value) {
                    return null;
                }

                return [
                    'variable' => $row->variable ? $row->variable->name : null,
                    'value' => $row->value->value,
                    'color' => $row->value->color,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return HasMany
     */
    public function item_lots()
    {
        return $this->hasMany(ItemLot::class, 'item_id');
    }

    /**
     * @return MorphMany
     */
    public function lots()
    {
        return $this->morphMany(ItemLot::class, 'item_loteable');
    }

    /**
     * @return HasMany
     */
    public  function images()
    {
        return $this->hasMany(ItemImage::class, 'item_id');
    }

    /**
     * @return HasMany
     */
    public function lots_group()
    {
        return $this->hasMany(ItemLotsGroup::class, 'item_id');
    }

    /**
     * Relación con los insumos del restaurante asignados a este item
     * @return HasMany
     */
    public function restaurantItemSupplies()
    {
        return $this->hasMany(\Modules\Restaurant\Models\RestaurantItemSupply::class, 'item_id');
    }

    /**
     * Relación con los insumos a través de la tabla pivote
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    public function restaurantSupplies()
    {
        return $this->belongsToMany(
            \Modules\Restaurant\Models\Supply::class,
            'restaurant_item_supplies',
            'item_id',
            'supply_id'
        )->withPivot('quantity','calculation_snapshot')->withTimestamps();
    }

    /**
     * Indica si el producto tiene insumos asignados sin disparar una consulta
     * cuando la relacion ya fue cargada (listados con eager loading).
     *
     * @return bool
     */
    public function hasRestaurantSupplies()
    {
        if ($this->relationLoaded('restaurantSupplies')) {
            return $this->restaurantSupplies->isNotEmpty();
        }

        return $this->restaurantSupplies()->exists();
    }

    /**
     * Indica si el producto es un set/combo, reutilizando la relacion cargada.
     *
     * @return bool
     */
    public function hasItemSets()
    {
        if ($this->relationLoaded('sets')) {
            return $this->sets->isNotEmpty();
        }

        // items_sets recorre la misma tabla (item_sets) y la FK de
        // individual_item_id impide filas huerfanas, asi que sirve igual.
        if ($this->relationLoaded('items_sets')) {
            return $this->items_sets->isNotEmpty();
        }

        return $this->sets()->exists();
    }

    /**
     * Calcula el stock disponible del producto en base a los insumos
     * Retorna la cantidad máxima de productos que se pueden preparar con el stock actual de insumos
     *
     * Ejemplo: Si un plato usa 0.2kg de arroz y hay 2kg en stock, retorna 10
     * Si usa múltiples insumos, retorna el menor stock posible entre todos
     *
     * @return int
     */
    public function getRestaurantStock()
    {
        // En listados la relacion ya viene cargada; se usa esa data en lugar de
        // volver a consultar los insumos producto por producto.
        if ($this->relationLoaded('restaurantSupplies')) {
            $itemSupplies = $this->restaurantSupplies->map(function ($supply) {
                return (object) ['supply' => $supply, 'quantity' => \App\Support\Exact\Decimal::read($supply->pivot,'quantity')];
            });
        } else {
            $itemSupplies = $this->restaurantItemSupplies()->with('supply')->get();
        }

        // Si no tiene insumos asignados, retorna 0
        if ($itemSupplies->isEmpty()) {
            return 0;
        }

        $possibleStock = [];

        foreach ($itemSupplies as $itemSupply) {
            $supply = $itemSupply->supply;

            // Si algún insumo no existe o no tiene stock, no se puede preparar
            if (!$supply || \App\Support\Exact\Decimal::read($supply,'stock')->isLessThanOrEqualTo(0)) {
                return 0;
            }

            // Calcular cuántos productos se pueden hacer con este insumo
            // stock_insumo / cantidad_requerida_por_producto
            $required=$itemSupply instanceof \Illuminate\Database\Eloquent\Model ? $itemSupply->exactValue('quantity') : \App\Support\Exact\Decimal::of($itemSupply->quantity);
            if ($required->isLessThanOrEqualTo(0)) \App\Services\Fiscal\FiscalAmounts::error('quantity','La cantidad de insumo debe ser positiva.');
            $possible = (string) \App\Support\Exact\Decimal::read($supply,'stock')->dividedBy($required)->quotient();
            $possibleStock[] = $possible;
        }

        // Retornar el menor stock posible (el insumo limitante)
        return \App\Support\Exact\Decimal::represent(array_reduce($possibleStock,fn($a,$b)=>$a===null ? \App\Support\Exact\Decimal::of($b) : \App\Support\Exact\Decimal::min($a,$b)));
    }

    /**
     * Relación muchos a muchos con los items que componen el set
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    public function items_sets()
    {
        return $this->belongsToMany(
            Item::class,           // Queremos objetos de la tabla Items
            'item_sets',           // A través de esta tabla
            'item_id',             // La llave del combo
            'individual_item_id'   // La llave del producto individual
        )->withPivot('quantity','calculation_snapshot');
    }

    /**
     * Calcula el stock disponible del set en base a los items que lo componen
     * Retorna la cantidad máxima de sets que se pueden preparar con el stock actual de items
     *
     * Ejemplo: Si un set usa 2 unidades de item A y hay 10 en stock, y usa 3 unidades de item B y hay 9 en stock,
     * retorna 3 (porque el item B es el limitante)
     *
     * @return int
     */

    public function getRestaurantStockSet() {
        $items = $this->items_sets;
        $possibleStocks = [];

        foreach ($items as $item) {
            $required=\App\Support\Exact\Decimal::read($item->pivot,'quantity');
            if ($required->isLessThanOrEqualTo(0)) \App\Services\Fiscal\FiscalAmounts::error('quantity','La cantidad del componente debe ser positiva.');
            if ($item->hasRestaurantSupplies()) {
                // Si el item del set tiene insumos asignados, se calcula su stock en base a esos insumos
                $itemStock = $item->getRestaurantStock();
                $possibleStocks[] = (string) \App\Support\Exact\Decimal::of($itemStock)->dividedBy($required)->quotient();
                continue;
            } else {
                // Si el item del set no tiene insumos asignados, se toma su stock normal
                $itemStock = $item->exactValue('stock');
                $possibleStocks[] = (string) \App\Support\Exact\Decimal::of($itemStock)->dividedBy($required)->quotient();
                continue;
            }
        }

        return $possibleStocks ? \App\Support\Exact\Decimal::represent(array_reduce($possibleStocks,fn($a,$b)=>$a===null ? \App\Support\Exact\Decimal::of($b) : \App\Support\Exact\Decimal::min($a,$b))) : '0';
    }

    /**
     * @param Builder $query
     *
     * @return Builder
     */
    public function scopeWhereNotService($query)
    {
        return $query->where('unit_type_id','!=', self::SERVICE_UNIT_TYPE);
    }

    /**
     * @param Builder $query
     *
     * @return Builder
     */
    public function scopeWhereService($query)
    {
        return $query->where('unit_type_id', self::SERVICE_UNIT_TYPE);
    }

    /**
     * @return HasMany
     */
    public  function document_items()
    {
        return $this->hasMany(DocumentItem::class, 'item_id');
    }

    /**
     * @return HasMany
     */
    public  function sale_note_items()
    {
        return $this->hasMany(SaleNoteItem::class, 'item_id');
    }

    /**
     * @param Builder                               $query
     * @param                                       $params
     *
     * @return Builder
     */
    public function scopeWhereFilterValuedKardex(Builder $query, $params)
    {
        /*
        $query->OrWhereHas('document_items', function ($q) use ($params) {
            $q->whereHas('document', function ($q1) use ($params) {
                $q1->whereStateTypeAccepted()
                    ->whereTypeUser()
                    ->whereBetween('date_of_issue', [$params->date_start, $params->date_end]);
                if ($params->establishment_id) {
                    $q1->where('establishment_id', $params->establishment_id);
                }
            });
        });
        $query->OrWhereHas('sale_note_items', function ($q) use ($params) {
            $q->whereHas('sale_note', function ($q1) use ($params) {
                $q1->whereStateTypeAccepted()
                    ->whereNotChanged()
                    ->whereTypeUser()
                    ->whereBetween('date_of_issue', [$params->date_start, $params->date_end]);
                if ($params->establishment_id) {
                    $q1->where('establishment_id', $params->establishment_id);
                }
            });

        });

        return $query;
        */
        // No selecciona corectamente los establecimeintos.
        if (property_exists($params,'establishment_id') && $params->establishment_id) {
        // if ($params->establishment_id) {
            return $query->with(['document_items' => function ($q) use ($params) {
                $q->whereHas('document', function ($q) use ($params) {
                    $q->whereStateTypeAccepted()
                        ->whereTypeUser()
                        ->whereBetween('date_of_issue', [$params->date_start, $params->date_end])
                        ->where('establishment_id', $params->establishment_id);
                });
            },
                'sale_note_items' => function ($q) use ($params) {
                    $q->whereHas('sale_note', function ($q) use ($params) {
                        $q->whereStateTypeAccepted()
                            ->whereNotChanged()
                            ->whereTypeUser()
                            ->whereBetween('date_of_issue', [$params->date_start, $params->date_end])
                            ->where('establishment_id', $params->establishment_id);
                    });
                }]);

        }

        return $query->with(['document_items' => function ($q) use ($params) {
            $q->whereHas('document', function ($q) use ($params) {
                $q->whereStateTypeAccepted()
                    ->whereTypeUser()
                    ->whereBetween('date_of_issue', [$params->date_start, $params->date_end]);
            });
        },
            'sale_note_items' => function ($q) use ($params) {
                $q->whereHas('sale_note', function ($q) use ($params) {
                    $q->whereStateTypeAccepted()
                        ->whereNotChanged()
                        ->whereTypeUser()
                        ->whereBetween('date_of_issue', [$params->date_start, $params->date_end]);
                });
            }]);
    }

    /**
     * @param Builder $query
     *
     * @return Builder
     */
    public function scopeWhereIsNotActive($query)
    {
        return $query->where('active', false);
    }

    /**
     * @param Builder $query
     *
     * @return Builder
     */
    public function scopeWhereHasInternalId($query)
    {
        return $query->where('internal_id','!=', null);
    }

    /**
     * @return BelongsTo
     */
    public function web_platform()
    {
        return $this->belongsTo(WebPlatform::class);
    }

    /**
     * @return HasMany
     */
    public function warehousePrices()
    {
        return $this->hasMany(ItemWarehousePrice::class, 'item_id')->select('id','item_id', 'price', 'warehouse_id');
    }

    public function billingWarehousePrices(): HasMany
    {
        return $this->warehousePrices()->addSelect('calculation_snapshot');
    }

    /**
     * @return HasMany
     */
    public function warehouse_prices()
    {
        return $this->hasMany(ItemWarehousePrice::class, 'item_id');
    }

    public static function getSaleUnitPriceByWarehouse(Item $item, int $warehouseId): string
    {
        // ######## INICIO CALCULOS EXACTOS SAB ########
        return \App\Support\Exact\Decimal::represent(self::exactSaleUnitPriceByWarehouse($item, $warehouseId));
        // ######## FIN CALCULOS EXACTOS SAB ########
    }

    // ######## INICIO CALCULOS EXACTOS SAB ########
    public static function exactSaleUnitPriceByWarehouse(Item $item, int $warehouseId, bool $forInvoice = false): \Brick\Math\BigRational
    {
        $prices = $forInvoice ? $item->billingWarehousePrices : $item->warehousePrices;
        $warehousePrice = $prices->where('item_id', $item->id)
            ->where('warehouse_id', $warehouseId)
            ->first();

        return $warehousePrice ? \App\Support\Exact\Decimal::readRequired($warehousePrice, 'price')
            : \App\Support\Exact\Decimal::readRequired($item, 'sale_unit_price');
    }

    public function modalPriceValues(int $warehouseId, bool $forInvoice = false): array
    {
        $sale = self::exactSaleUnitPriceByWarehouse($this, $warehouseId, $forInvoice);
        $purchase = $this->exactValue('purchase_unit_price');
        $multiplier = \App\Support\Venezuela\Localization::exactTaxMultiplier();
        $base = $this->purchase_has_igv ? $purchase->dividedBy($multiplier) : $purchase;
        $gross = $this->purchase_has_igv ? $purchase : $base->multipliedBy($multiplier);
        $values = ['unit_price'=>$sale, 'sale_unit_price'=>$sale, 'purchase_unit_value'=>$base, 'purchase_unit_price'=>$gross];
        $snapshot = $this->selectionPriceSnapshot($warehouseId, $forInvoice);
        $snapshot['values'] = array_replace($snapshot['values'], array_map([\App\Support\Exact\Decimal::class, 'fraction'], $values));
        return array_merge(\App\Support\Exact\Decimal::values($values), ['calculation_snapshot'=>$snapshot]);
    }

    /** Raw purchase prices and selected sale price; warehouse stock has a separate source. */
    public function selectionPriceSnapshot(int $warehouseId, bool $forInvoice = false): array
    {
        $snapshot = $this->calculation_snapshot ?? \App\Support\Exact\Decimal::snapshot([]);
        unset($snapshot['values']['stock']);
        $price = self::exactSaleUnitPriceByWarehouse($this, $warehouseId, $forInvoice);
        $snapshot['values']['sale_unit_price'] = $snapshot['values']['unit_price'] = \App\Support\Exact\Decimal::fraction($price);
        $snapshot['inputs']['selected_warehouse_id'] = $warehouseId;
        return $snapshot;
    }
    // ######## FIN CALCULOS EXACTOS SAB ########

    /**
     * Devuelve la esuctura de item para los select correspondientes.
     *
     * @param \App\Models\Tenant\Warehouse|Warehouse $warehouse
     * @param false                                  $extended
     *
     * @return array
     */
    public function getFullDescription($warehouse, $extended = false) {

        $desc = ($this->internal_id) ? $this->internal_id.' - '.$this->description : $this->description;
        $category = ($this->category) ? "{$this->category->name}" : '';
        $brand = ($this->brand) ? "{$this->brand->name}" : '';
        if ($this->unit_type_id != self::SERVICE_UNIT_TYPE) {
            if (isset($this['stock'])) {
                $warehouse_stock = D::format(D::readRequired($this, 'stock'), 2);
            } else {
                $warehouseRow = $warehouse ? $this->warehouses->where('warehouse_id', $warehouse->id)->first() : null;
                $warehouse_stock = $warehouseRow ? D::format(D::readRequired($warehouseRow, 'stock'), 2) : '0.00';
            }
            $stock = ($this->warehouses && $warehouse) ? "{$warehouse_stock}" : '';
        } else {
            $stock = '';
        }
        // sin marca/categoría no se arrastra el separador ("00012 - Polo - ")
        $parts = ($extended == false) ? [$desc, $brand] : [$desc, $category, $brand];
        $desc = implode(' - ', array_filter($parts, function ($part) {
            return trim($part) !== '';
        }));
        return [
            'full_description'      => $desc,
            'brand'                 => $brand,
            'category'              => $category,
            'stock'                 => $stock,
            'warehouse_description' => $warehouse->description,
        ];
    }

    /**
     * Devuelve la relacion con el almacen dado
     * @param int $warehouse_id
     *
     * @return HasMany
     */
    public function getCurrentItemWarehouse($warehouse_id){
        return $this->warehouses()->where('warehouse_id',$warehouse_id);
    }

    private function getLotsBySerie($warehouse, $series,  $search_item_by_series)
    {
        $lots = [];


        if($search_item_by_series){

            $lots = $this->item_lots()->where('has_sale', false)
                                ->where('warehouse_id', $warehouse->id)
                                ->where('series', $series)
                                ->take(1)
                                ->get();

        // dd($search_item_by_series, $lots, $this->item_lots);
        }

        return $lots;
    }

    /**
     * Devuelve un estandar de estructura para items.
     * Es utilizado en :
     * app/Http/Controllers/Tenant/DocumentController.php
     * modules/Order/Http/Controllers/OrderNoteController.php
     *
     * @param \App\Models\Tenant\Warehouse|Warehouse|null $warehouse
     * @param false                                       $with_lots_has_sale
     * @param false                                       $extended_description
 *
     * @return array
     */
    public function getDataToItemModal(
        $warehouse = null,
        $with_lots_has_sale = false,
        $extended_description = false,
        $series = null,
        $search_item_by_series = false,
        $aditional_data = true,
        bool $forInvoice = false
    ) {

        if ($warehouse == null) {
            $establishment_id = auth()->user()->establishment_id;
            $warehouse = Warehouse::where('establishment_id', $establishment_id)->first();
        }
        $detail = $this->getFullDescription($warehouse, $extended_description);
        $realtion_item_unit_types = $this->item_unit_types;
        $lots_grp = $this->lots_group;

        $lots = $this->getLotsBySerie($warehouse, $series, $search_item_by_series);
        $blank = [];
        $currentColors = collect($blank);
        $ItemUnitsPerPackage = collect($blank);
        $ItemMoldProperty = collect($blank);
        $ItemProductFamily = collect($blank);
        $ItemMoldCavity = collect($blank);
        $ItemPackageMeasurement = collect($blank);
        $ItemStatus = collect($blank);
        $ItemSize = collect($blank);
        $ItemUnitBusiness = collect($blank);

        if($aditional_data === true){
            $currentColors = $this->getItemColor()->transform(function ($row) {
                return $row->cat_colors_item_id;
            });
            $ItemUnitsPerPackage = $this->getItemUnitsPerPackage()->transform(function ($row) {
                return $row->cat_item_units_per_package_id;
            });
            $ItemMoldProperty = $this->getItemMoldProperty()->transform(function ($row) {
                return $row->cat_item_mold_properties_id;
            });


            $ItemProductFamily = $this->getItemProductFamily()->transform(function ($row) {
                return $row->cat_item_product_family_id;
            });
            $ItemMoldCavity = $this->getItemMoldCavity()->transform(function ($row) {
                return $row->cat_item_mold_cavities_id;
            });
            $ItemPackageMeasurement = $this->getItemPackageMeasurement()->transform(function ($row) {
                return $row->cat_item_package_measurements_id;
            });
            $ItemStatus = $this->getItemStatus()->transform(function ($row) {
                return $row->cat_item_status_id;
            });
            $ItemUnitBusiness = $this->getItemUnitBusiness()->transform(function ($row) {
                return $row->cat_item_unit_business_id;
            });

            $ItemSize = $this->getItemSize()->transform(function ($row) {
                return $row->cat_item_size_id;
            });

        }

        if ($with_lots_has_sale == true) {
            $lots = $this->item_lots->where('has_sale', false)->transform(function ($row) {
                return [
                    'id'           => \App\Database\IntegerTransport::value($row->id),
                    'series'       => $row->series,
                    'date'         => $row->date,
                    'item_id'      => $row->item_id,
                    'warehouse_id' => $row->warehouse_id,
                    'has_sale'     => (bool)$row->has_sale,
                    'lot_code'     => ($row->item_loteable_type)
                        ?
                        (isset($row->item_loteable->lot_code)
                            ?
                            $row->item_loteable->lot_code
                            :
                            null)
                        :
                        null,
                ];
            })->values();
        }
        $stock = $detail['stock'];

        // Obtiene el stock basado el en almacen itemwarehouse
        $stockItemWarehouse = $this->getCurrentItemWarehouse($warehouse->id)->first();
        if(is_object($stockItemWarehouse)) {
            $stock = $stockItemWarehouse->stock;
        }

        $stockPerCategory = ItemMovement::getStockByCategory($this->id,auth()->user()->establishment_id);
        $currency = $this->currency_type;
        if(empty($currency )){
            $currency = new CurrencyType();
        }

        // ######## INICIO CALCULOS EXACTOS SAB ########
        $prices = $this->modalPriceValues($warehouse->id, $forInvoice);
        $purchase_unit_price = $prices['purchase_unit_price'];
        $purchase_unit_value = $prices['purchase_unit_value'];
        // ######## FIN CALCULOS EXACTOS SAB ########

        $data = [
            'id'                               => $this->id,
            'item_code'                    => $this->item_code,
            'full_description'                 => $detail['full_description'],
            'model'                            => $this->model,
            'brand'                            => $detail['brand'],
            'text_filter' => $this->text_filter,
            'stock_by_extra'                            =>  $stockPerCategory,
            'warehouse_description'            => $detail['warehouse_description'],
            'extra'                         => collect([
                                                'colors' => null,
                                                'CatItemUnitsPerPackage' => null,
                                                'CatItemMoldProperty' => null,
                                                'CatItemProductFamily' => null,
                                                'CatItemMoldCavity' => null,
                                                'CatItemPackageMeasurement' => null,
                                                'CatItemStatus' => null,
                                                'CatItemSize' => null,
                                                'CatItemUnitBusiness' => null,
                                             ]),
            'category'                         => $detail['category'],
            'stock'                            => $stock,
            'internal_id'                      => $this->internal_id,
            'description'                      => $this->description,
            'currency_type_id'                 => $this->currency_type_id,
            'currency_type_symbol'             => $currency->symbol,
            'has_igv'                          => (bool)$this->has_igv,
            'sale_unit_price'                  => $prices['sale_unit_price'],
            'purchase_has_igv'                 => $this->purchase_has_igv,
            'purchase_unit_value'              => $purchase_unit_value,
            'purchase_unit_price'              => $purchase_unit_price,
            'unit_type_id'                     => $this->unit_type_id,
            'original_unit_type_id'                     => $this->unit_type_id,
            'sale_affectation_igv_type'     => $this->sale_affectation_igv_type,
            'sale_affectation_igv_type_id'     => $this->sale_affectation_igv_type_id,
            'purchase_affectation_igv_type_id' => $this->purchase_affectation_igv_type_id,
            'calculate_quantity'               => (bool)$this->calculate_quantity,
            'colors' => $currentColors,
            'CatItemUnitsPerPackage' => $ItemUnitsPerPackage,
            'CatItemMoldProperty' => $ItemMoldProperty,
            'CatItemProductFamily' => $ItemProductFamily,
            'CatItemMoldCavity' => $ItemMoldCavity,
            'CatItemPackageMeasurement' => $ItemPackageMeasurement,
            'CatItemStatus' => $ItemStatus,
            'CatItemSize' => $ItemSize,
            'CatItemUnitBusiness' => $ItemUnitBusiness,
            'item_unit_types' => $this->getItemUnitTypesWithPrices($forInvoice),
            'warehouses' => collect($this->warehouses)->transform(function ($warehouses) use ($warehouse) {
                return [
                    'warehouse_description' => $warehouses->warehouse->description,
                    'stock'                 => (!empty($warehouses->stock)) ? $warehouses->stock : 0,
                    'warehouse_id'          => $warehouses->warehouse_id,
                    'checked'               => ($warehouses->warehouse_id == $warehouse->id) ? true : false,
                ];
            }),
            // se listaran atributos necesarios en pdf de otra forma
            'attributes'     => $this->getAttributesAttribute($this->attributes['attributes']),
            'lots_group'     => collect($lots_grp)->transform(function ($lots_group) {
                return [
                    'id'          => $lots_group->id,
                    'code'        => $lots_group->code,
                    'quantity'    => $lots_group->quantity,
                    'date_of_due' => $lots_group->date_of_due,
                    'checked'     => false,
                    'compromise_quantity' => 0
                ];
            }),
            'lots'           => $lots,
            'lots_enabled'   => (bool)$this->lots_enabled,
            'series_enabled' => (bool)$this->series_enabled,
            'is_set'         => (bool)$this->is_set,

            'lot_code'    => $this->lot_code,
            'date_of_due' => !empty($this->date_of_due) ? $this->date_of_due->format('Y-m-d') : null,
            'barcode'     => $this->barcode,
            'change_free_affectation_igv'     => false,
            'original_affectation_igv_type_id'     => $this->sale_affectation_igv_type_id,
            'is_for_production'=>$this->isIsForProduction(),
            'exchange_points' => $this->exchange_points,
            'quantity_of_points' => $this->quantity_of_points,
            'exchanged_for_points' => false, //para determinar si desea canjear el producto
            'used_points_for_exchange' => null, //total de puntos
            'factory_code' => $this->factory_code,
            'restrict_sale_cpe' => $this->restrict_sale_cpe,
            'image_url' => $this->getImageUrl(),
            'name' => $this->name,
            'preparation_area_id' => $this->preparation_area_id,
            'preparation_area' => $this->preparationArea,
            'parent_item_id' => $this->parent_item_id,
            'variations_count' => (int) ($this->variations_count ?? 0),
            'variations' => ((int) ($this->variations_count ?? 0)) > 0
                ? $this->variations()
                    ->whereIsActive()
                    ->with(['variationValues.value', 'variationValues.variable'])
                    ->orderBy('id')
                    ->get()
                    ->map(function ($variation) use ($forInvoice) {
                        return [
                            'id' => $variation->id,
                            'description' => $variation->description,
                            'variation_label' => $variation->variation_label,
                            'variation_attributes' => $variation->getVariationAttributesData(),
                            'internal_id' => $variation->internal_id,
                            'barcode' => $variation->barcode,
                            'stock' => $variation->getStockByWarehouse(),
                            'stock_min' => $forInvoice ? D::represent(D::readRequired($variation, 'stock_min')) : (float) $variation->stock_min,
                            'sale_unit_price' => $forInvoice ? D::represent(D::readRequired($variation, 'sale_unit_price')) : (float) $variation->sale_unit_price,
                            'unit_type_id' => $variation->unit_type_id,
                        ];
                    })
                    ->values()
                : [],
        ];

        // El nombre de producto, por defecto, sera la misma descripcion.
        $data['name_product_pdf']="<p>".$data['description']."</p>";

        return array_merge($data, $prices);
    }


    /**
     * Obtener atributos del campo attributes
     *
     * @return array
     */
    public function getItemAttributes()
    {
        $attributes = $this->getAttributesAttribute($this->attributes['attributes']);

        return $attributes ?? [];
    }

    public function setUnitTypeIdAttribute($value)
    {
        $this->attributes['unit_type_id'] = str_replace(' ', '',$value);
    }

    public function setCurrencyTypeIdAttribute($value)
    {
        $this->attributes['currency_type_id'] = str_replace(' ', '',$value);
    }

    /**
     * @return Model|\Illuminate\Database\Query\Builder|mixed|CatDigemid|object|null
     */
    public function getCatDigemid(){
        return CatDigemid::where('item_id',$this->id)->first();
    }

    /**
     * Devuelte el conjunto de tipos de igv que estan exonerados
     *
     * @return string[]
     */
    public static function AffectationIgvTypesExoneratedUnaffected(){
        return ['20', '21', '30', '31', '32', '33', '34', '35', '36', '37'];
    }

    /**
     * Retorna item_unit_types con sus precios en el formato que consume el POS
     * (usado por PosCollection y por la busqueda de items por codigo de barras)
     *
     * @param Configuration|null $configuration
     * @param Collection|null $all_prices_label
     * @return Collection
     */
    public function getItemUnitTypesForPos($configuration = null, $all_prices_label = null)
    {
        $configuration = $configuration ?? Configuration::first();
        $all_prices_label = $all_prices_label ?? PriceLabel::all();

        return collect($this->item_unit_types)->transform(function ($row) use ($configuration, $all_prices_label) {

            // ya viene transformado (arreglo plano), se retorna tal cual
            if (is_array($row)) {
                return $row;
            }

            $row->loadMissing('prices.priceLabel');
            $quantity = D::readRequired($row, 'quantity_unit');
            $presentationValues = ['quantity_unit' => $quantity];
            foreach (['price1', 'price2', 'price3'] as $field) {
                if ($row->getAttribute($field) !== null) $presentationValues[$field] = D::readRequired($row, $field);
            }
            $labels_id = $row->prices->pluck('price_label_id')->toArray();
            $prices = $row->prices->map(function ($price) use ($row, $quantity) {
                $price_label = $price->priceLabel;
                $amount = D::readRequired($price, 'price');

                return [
                    'id' => $price->id,
                    'item_unit_type_id' => $row->id,
                    'item_unit_type_price_id' => $price->id,
                    'price_label_id' => $price->price_label_id,
                    'position' => $price_label->position,
                    'description' => $row->description,
                    'unit_type_id' => $row->unit_type_id,
                    'quantity_unit' => D::represent($quantity),
                    'label' => $price_label->label,
                    'price' => D::represent($amount),
                    'calculation_snapshot' => D::snapshot(['price' => $amount, 'quantity_unit' => $quantity]),
                    'is_active' => $price ? (bool)$price->is_active : false,
                ];
            });

            $missingLabel = $all_prices_label->whereNotIn('id', $labels_id)->first();

            if ($missingLabel) {
                $prices->push([
                    'id' => null,
                    'price_label_id' => $missingLabel->id,
                    'position' => $missingLabel->position,
                    'label' => $missingLabel->label,
                    'price' => 0,
                    'is_active' => $missingLabel->is_active
                ]);
            }

            return [
                'id' => $row->id,
                'description' => "{$row->description}",
                'item_id' => $row->item_id,
                'unit_type_id' => $row->unit_type_id,
                'quantity_unit' => D::represent($quantity),
                'calculation_snapshot' => D::snapshot($presentationValues),
                'price1' => isset($presentationValues['price1']) ? D::represent($presentationValues['price1']) : null,
                'price2' => isset($presentationValues['price2']) ? D::represent($presentationValues['price2']) : null,
                'price3' => isset($presentationValues['price3']) ? D::represent($presentationValues['price3']) : null,
                'price_default' => $row->price_default,
                'barcode' => $row->barcode ?? '',
                'prices' => $prices->toArray(),
            ];
        })->values();
    }

    /**
     * Obtener item_unit_types con prices dinámicos
     * Maneja tanto arrays (ya transformados) como relaciones Eloquent
     *
     * @return array|\Illuminate\Support\Collection
     */
    protected function getItemUnitTypesWithPrices(bool $forInvoice = false)
    {
        // Si ya es un array plano, retornar tal cual
        $allPricesLabel = PriceLabel::all();
        if (is_array($this->item_unit_types)) {
            return $this->item_unit_types;
        }

        // Si es una Collection, verificar si los elementos son arrays o modelos Eloquent
        if ($this->item_unit_types instanceof \Illuminate\Database\Eloquent\Collection) {
            $itemPrices = $this->item_unit_types;
            // Si el primer elemento es un array, significa que ya fue transformado por getCollectionData()
            if ($itemPrices && is_array($itemPrices)) {
                return $this->item_unit_types;
            }

            // Si el primer elemento es un modelo Eloquent, cargar prices y transformar
            if ($itemPrices && is_object($itemPrices)) {

                $itemPrices->each(function ($value, $key) {
                    // Cargar relación prices con priceLabel solo si aún no está cargada
                    if (!is_array($value)) {
                        if (!$value->relationLoaded('prices')) {
                            $value->loadMissing('prices.priceLabel');
                        }
                    }
                });
                return $this->item_unit_types->map(function ($row) use ($allPricesLabel, $forInvoice) {

                    if (is_array($row)) {
                        $prices = collect($row['prices']);
                    } else {
                        $prices = $row->prices;
                    }

                    $labels_id = $prices->pluck('price_label_id')->toArray();

                    $prices = $prices->map(function ($source) use ($forInvoice) {
                        $price = (object) $source;
                        $label = is_array($source) ? $price : $price->priceLabel;
                        $value = $forInvoice ? D::readRequired($source, 'price') : null;
                        $row = [
                            'id'             => $price->id,
                            'price_label_id' => $price->price_label_id,
                            'position'       => $label->position,
                            'label'          => $label->label,
                            'price'          => $forInvoice ? D::represent($value, 2, true) : number_format($price->price, 2, '.', ''),
                            'is_active'      => (bool) $price->is_active,
                        ];
                        if ($forInvoice) {
                            $row['calculation_snapshot'] = D::snapshot(['price' => $value]);
                        }
                        return $row;
                    });

                    $missingLabel = $allPricesLabel->whereNotIn('id', $labels_id)->first();

                    if ($missingLabel) {
                        $prices->push([
                            'id' => null,
                            'price_label_id' => $missingLabel->id,
                            'position' => $missingLabel->position,
                            'label' => $missingLabel->label,
                            'price' => 0,
                            'is_active' => $missingLabel->is_active
                        ]);
                    }

                    $row = (object) $row;

                    return [
                        'id' => $row->id,
                        'description' => $row->description,
                        'item_id' => $row->item_id,
                        'unit_type_id' => $row->unit_type_id,
                        'quantity_unit' => $row->quantity_unit,
                        'price_default' => $row->price_default,
                        'barcode' => $row->barcode,
                        'prices' => $prices,
                    ];

                })->values();
            }
        }

        // Fallback: retornar tal cual
        return $this->item_unit_types;
    }

    /**
     * Retorna un standar de nomenclatura para el modelo
     *
     * @param Configuration|null $configuration
     *
     * @return array
     */
    public function getCollectionData(Configuration $configuration = null, $isRestaurant = false){
        if(empty($configuration)){
            $configuration =  Configuration::first();
        }
        $brand = null;
        if (!empty($this->brand_id)) {
            $brand = $this->brand()->first()->name;
        }
        $has_igv_description = null;
        $purchase_has_igv_description = null;

        $affectation_igv_types_exonerated_unaffected = self::AffectationIgvTypesExoneratedUnaffected();

        if (in_array($this->sale_affectation_igv_type_id, $affectation_igv_types_exonerated_unaffected) || $this->sale_affectation_igv_type_id === 'EXP') {
            $has_igv_description = 'No';
        } else {
            $has_igv_description = ((bool)$this->has_igv) ? 'Si' : 'No';
        }

        if (in_array($this->purchase_affectation_igv_type_id, $affectation_igv_types_exonerated_unaffected)) {
            $purchase_has_igv_description = 'No';
        } else {
            $purchase_has_igv_description = ((bool)$this->purchase_has_igv) ? 'Si' : 'No';
        }
        $digemid_exportable = false;
        $name_disa = '';
        $laboratory = '';
        $currentColors = ItemColor::where('item_id', $this->id)->get()->transform(function ($row) {
            return $row->TransformDatatoEdit();
        });

        if($configuration->isPharmacy()) {
            $digemid = $this->getCatDigemid();
            if (!empty($digemid)) {
                $digemid_exportable = (bool)$digemid->active;
                $name_disa = $digemid->getNomProd();
                $laboratory = $digemid->getNomTitular();
            }
        }

        $decimal_units = (int)$configuration->decimal_quantity;
        $stockPerCategory = ItemMovement::getStockByCategory($this->id,auth()->user()->establishment_id);
        $has_igv = (bool)$this->has_igv;
        // ########## INICIO CAMBIO AFECTACIÓN IVA
        $igv = \App\Support\Venezuela\Localization::exactTaxMultiplier();
        // ######### FIN CAMBIO AFECTACIÓN IVA
        $affectation_igv_types_exonerated_unaffected = self::AffectationIgvTypesExoneratedUnaffected();
        if (in_array($this->sale_affectation_igv_type_id, $affectation_igv_types_exonerated_unaffected) || $this->sale_affectation_igv_type_id === 'EXP') {
            // Exonerado, solo se multiplica por la unidad para que no haga cambio.
            $igv = \App\Support\Exact\Decimal::of(1);
        }
        $itemSupply = $this->supplies;
        if(!emptY($itemSupply)){
            $itemSupply = $itemSupply->transform(function (ItemSupply $row ){
                return $row-> getCollectionData();
            });
        }
        $salePriceWithIgv = \App\Support\Exact\Decimal::readRequired($this, 'sale_unit_price');
        if (!$has_igv) {
            $salePriceWithIgv = $salePriceWithIgv->multipliedBy($igv);
        }
        $displayPriceWithIgv = D::format($salePriceWithIgv, $configuration->priceDisplayDecimals(), '.', '');
        $salePriceWithIgv = D::format($salePriceWithIgv, $decimal_units, '.', '');
        $currency = $this->currency_type;
        if(empty($currency )){
            $currency = new CurrencyType();
        }

        $show_sale_unit_price = "{$currency->symbol} {$this->getFormatSaleUnitPrice()}";

        $defaultImage = $configuration->product_default_image ?? 'imagen-no-disponible.jpg';
        $defaultImagePath = $defaultImage === 'imagen-no-disponible.jpg'
            ? asset('logo/imagen-no-disponible.jpg')
// ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
            : tenant_asset('storage/defaults/' . $defaultImage);
// ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE

        // Calcular stock de restaurant basado en insumos
        $restaurantStock = 0;
        if ($isRestaurant) {
            $has_supplies = $this->restaurantSupplies()->exists();
            if ($has_supplies) {
                $restaurantStock = $this->getRestaurantStock();
            }
            $has_sets = $this->items_sets()->exists();
            if ($has_sets) {
                $restaurantStock = $this->getRestaurantStockSet();
            }
        }

        return [
            'name_disa' => $name_disa,
            'laboratory' => $laboratory,
            'exportable_pharmacy' => $digemid_exportable,
            'colors' => $currentColors,
            'stock_by_extra' => $stockPerCategory,
            'id' => $this->id,
            'sanitary' => $this->sanitary,
            'cod_digemid' => $this->cod_digemid,
            'unit_type_id' => $this->unit_type_id,
            'unit_type_text' => $this->getUnitTypeText(),
            'description' => $this->description,
            'name' => $this->name,
            'second_name' => $this->second_name,
            'model' => $this->model,
            'barcode' => $this->barcode,
            'brand' => $brand,
            'category_description' => optional($this->category)->name,
            'warehouse_id' => $this->warehouse_id,
            'internal_id' => $this->internal_id,
            'item_code' => $this->item_code,
            'item_code_gs1' => $this->item_code_gs1,
            'stock' => $this->getStockByWarehouse(),
            'stock_min' => $this->stock_min,
            'parent_item_id' => $this->parent_item_id,
            // Identificación de la variación en el listado: nombre del producto
            // principal + atributos (Color, Talla...) como etiquetas
            'base_description' => $this->parent_item_id ? optional($this->parent)->description : null,
            'variation_attributes' => $this->getVariationAttributesData(),
            'variations_count' => (int) ($this->variations_count ?? 0),
            'variations_stock' => !is_null($this->variations_stock) ? (float) $this->variations_stock : null,
            'currency_type_id' => $this->currency_type_id,
            'currency_type_symbol' => $currency->symbol,
            'sale_affectation_igv_type_id' => $this->sale_affectation_igv_type_id,
            'purchase_affectation_igv_type_id' => $this->purchase_affectation_igv_type_id,
            'amount_sale_unit_price' => $this->sale_unit_price,
            'calculate_quantity' => (bool)$this->calculate_quantity,
            'has_igv' => (bool)$this->has_igv,
            'active' => (bool)$this->active,
            'hidden_search' => (bool)$this->hidden_search,
            'has_igv_description' => $has_igv_description,
            'purchase_has_igv_description' => $purchase_has_igv_description,
            'sale_unit_price' => $show_sale_unit_price,
            'display_sale_unit_price' => $currency->symbol.' '.D::format(D::read($this, 'sale_unit_price'), $configuration->priceDisplayDecimals(), '.', ''),
            'display_purchase_unit_price' => $currency->symbol.' '.D::format(D::read($this, 'purchase_unit_price'), $configuration->priceDisplayDecimals(), '.', ''),
            'display_sale_unit_price_with_igv' => "{$currency->symbol} $displayPriceWithIgv",
            // 'sale_unit_price' => "{$currency->symbol} {$this->sale_unit_price}",
            'sale_unit_price_with_igv' => "{$currency->symbol} $salePriceWithIgv",
            'purchase_unit_price' => "{$currency->symbol} {$this->purchase_unit_price}",
            'created_at' => ($this->created_at) ? $this->created_at->format('Y-m-d H:i:s') : '',
            'updated_at' => $this->updated_at?->format('Y-m-d H:i:s') ?? '',
            'warehouses' => collect($this->warehouses)->transform(function ($row) {
                return [
                    'warehouse_description' => $row->warehouse->description,
                    'stock' => $row->stock,
                ];
            }),
            'apply_store' => (bool)$this->apply_store,
            'apply_restaurant' => (bool)$this->apply_restaurant,
            'restaurant_stock' => $restaurantStock,
            'has_supplies' => $isRestaurant ? $has_supplies : null,
            'is_dish' => $isRestaurant ? $this->is_dish : null,
            'has_sets' => $isRestaurant ? $has_sets : null,
            'image_url' => ($this->image !== 'imagen-no-disponible.jpg')
// ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
                ? tenant_asset('storage/uploads/items/' . $this->image)
// ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
                : $defaultImagePath,

            'image_url_medium' => ($this->image_medium !== 'imagen-no-disponible.jpg')
// ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
                ? tenant_asset('storage/uploads/items/' . $this->image_medium)
// ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
                : $defaultImagePath,

            'image_url_small' => ($this->image_small !== 'imagen-no-disponible.jpg')
// ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
                ? tenant_asset('storage/uploads/items/' . $this->image_small)
// ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
                : $defaultImagePath,
            'tags' => $this->tags,
            'tags_id' => $this->tags->pluck('tag_id'),
            'item_unit_types' => $this->item_unit_types->transform(function ($row) use ($decimal_units) {
                /** @var ItemUnitType $row */
                return $row->getCollectionData($decimal_units);
                /** Movido al modelo */
                return [
                    'id' => $row->id,
                    'description' => "{$row->description}",
                    'item_id' => $row->item_id,
                    'unit_type_id' => $row->unit_type_id,
                    'quantity_unit' => number_format($this->quantity_unit, $configuration->decimal_quantity, '.', ''),
                    'price1' => number_format($this->price1, $configuration->decimal_quantity, '.', ''),
                    'price2' => number_format($this->price2, $configuration->decimal_quantity, '.', ''),
                    'price3' => number_format($this->price3, $configuration->decimal_quantity, '.', ''),
                    'price_default' => $this->price_default,
                ];
            }),
            'item_warehouse_prices' => $this->warehousePrices->transform(function ($row) {
                return [
                    'id' => $row->id,
                    'item_id' => $row->item_id,
                    'warehouse_id' => $row->warehouse_id,
                    'price' => $row->price,
                    'description' => $row->warehouse->description,
                ];
            }),
            'is_for_production'=>$this->isIsForProduction(),
            'supplies' => $itemSupply,

        ];
    }


    /**
     * Obtener precio unitario entero o con decimales
     *
     * @return string
     */
    public function getFormatSaleUnitPrice()
    {
        return D::represent(D::read($this, 'sale_unit_price'));
    }


    /**
     * Establece un standar para insersion por catalogo DIGEMID
     *
     * Este proviene del excel, debe tener la estructura :
     *
     * $Cod_Prod = $row[0];
     * $Nom_Prod = $row[1];
     * $Concent = $row[2];
     * $Nom_Form_Farm = $row[3];
     * $Nom_Form_Farm_Simplif = $row[4];
     * $Presentac = $row[5];
     * $Fracciones = $row[6];
     * $Fec_Vcto_Reg_Sanitario = $row[7];
     * $Num_RegSan = $row[8];
     * $Nom_Titular = $row[9];
    * $Situacion = $row[10];
     *
     * @param array $data
     *
     * @return $this
     */
    public function fillFormDigemid($data){

        $model = substr($data[5],0,100);
        $line = substr($data[4],0,255);

        $this->cod_digemid = $data[0];

        $active = 1;
        if(strtolower(trim($data[10])) !== 'act'){
            $active = 0;
        }
        $warehouse = auth()->user()->establishment_id;
        $today =  Carbon::now()->format('Y-m-d');
        $this
            ->setInArray('sanitary',$data[8])
            ->setInArray('internal_id',$data[0])
            ->setInArray('description',$data[1])
            ->setInArray('second_name',$data[1]." ".$data[2])
            ->setInArray('name', $data[3].' '. $data[1]." ".$data[2])
            ->setInArray('sale_affectation_igv_type_id',10)
            ->setInArray('purchase_affectation_igv_type_id',$this->sale_affectation_igv_type_id)
            ->setInArray('item_type_id','01')
            ->setInArray('barcode',$this->internal_id)
            ->setInArray('lot_code',$this->internal_id)
            ->setInArray('model',$model)
            ->setInArray('line',$line)
            ->setInArray('lots_enabled',true)
            ->setInArray('stock',0)
            ->setInArray('stock_min',0)
            ->setInArray('currency_type_id','VES')
            ->setInArray('unit_type_id',self::DEFAULT_UNIT_TYPE)
            ->setInArray('active',$active)
            ->setInArray('sale_unit_price',1)
            ->setInArray('sale_unit_price_set',null)
            ->setInArray('has_igv',true)
            ->setInArray('is_set',false)
            ->setInArray('purchase_has_igv',true)
            ->setInArray('purchase_unit_price',0)
            ->setInArray('suggested_price',0)
            ->setInArray('warehouse_id',$warehouse)
            ->setInArray('image','imagen-no-disponible.jpg')
            ->setInArray('image_medium','imagen-no-disponible.jpg')
            ->setInArray('image_small','imagen-no-disponible.jpg')
            ->setInArray('date_of_due',$today)
            ->setInArray('item_code',$this->cod_digemid)
            ->setInArray('brand_id',null)
            ->setInArray('category_id',null)

        /*
        'technical_specifications',
        'item_code_gs1',
        'sale_affectation_igv_type_id',
        'purchase_affectation_igv_type_id',
        'calculate_quantity',
        'percentage_of_profit',
        'attributes',
        'account_id',
        'apply_store',
        'apply_restaurant',
        'series_enabled',
        'web_platform_id',
        */
        ;
        $this->description = substr($this->description,0,600);
        $this->second_name = substr($this->second_name,0,600);
        $this->name = substr($this->name,0,600);
        return $this;
    }

    /**
     * Si la propiedad es nula, establece el valor value
     * @param $property
     * @param $value
     *
     * @return $this
     */
    protected function setInArray($property,$value){

        if($this->{$property} == null){
            $this->{$property} = $value;
        }

        return $this;
    }

    /**
     * @param $cod
     *
     * @return Item|Model|\Illuminate\Database\Query\Builder|mixed|object|null
     */
    public static function FindByCodDigemid($cod){
        return self::where('cod_digemid',$cod)->first();

    }

    /**
     * Devuelve el modelo de WebPlatform Asociado
     *
     * @return \Illuminate\Database\Eloquent\Collection|Model|mixed|WebPlatform|WebPlatform[]|null
     */
    public function getWebPlatformModel(){
        return WebPlatform::find($this->web_platform_id);
    }

    /**
     * @return ItemSet[]|Builder[]|\Illuminate\Database\Eloquent\Collection|\Illuminate\Database\Query\Builder[]|Collection|mixed|null
     */
    public function getSetItems(){

        $is_set = (bool) $this->is_set;
        if($is_set){
            return  ItemSet::where('item_id',$this->id)->get();
        }
        return null;
    }

    /**
     * Devuelve una estructura en comun para el reporte Kardex
     * @return array
     */
    public function getReportValuedKardexCollection(){

        $values_records = InventoryValuedKardex::getValuesRecords($this->document_items, $this->sale_note_items);
        $quantity_sale = $values_records['quantity_sale'];
        $total_sales = $values_records['total_sales'];
        $item_cost = $quantity_sale * $this->purchase_unit_price;
        $valued_unit = $total_sales - $item_cost;
        $item = $this;
        return [
            'id' => $this->id,
            'item_description' => $this->description,
            'category_description' => optional($this->category)->name,
            'brand_description' => optional($this->brand)->name,
            'unit_type_id' => $this->unit_type_id,
            'quantity_sale' => number_format($quantity_sale, 2, ".", ""),
            'purchase_unit_price' => number_format($this->purchase_unit_price, 2, ".", ""),
            'total_sales' => number_format($total_sales, 2, ".", ""),
            'item_cost' => number_format($item_cost, 2, ".", ""),
            'valued_unit' => number_format($valued_unit, 2, ".", ""),
            'warehouses' => $this->warehouses->transform(function ($row, $key) use ($item) {
                return [
                    'id' => $row->id,
                    'stock' => $row->stock,
                    'warehouse_description' => $row->warehouse->description,
                    'description' => "{$row->warehouse->description} - {$row->stock}",
                    'sale_unit_price' => self::getSaleUnitPriceByWarehouse($item, $row->id),
                ];
            }),
            'weighted_cost' => WeightedAverageCostHelper::onlyWeightedAverageCost($this->id)
        ];
    }


    /**
     * Almacena las unidades por almacen para poder guardarlos en la tabla.
     *
     * @param array $ItemUnitsPerPackage
     *
     * @return $this
     * @throws Exception
     */
    public function setItemUnitsPerPackage(array $ItemUnitsPerPackage = []) {

        return $this->setExtraData(ItemUnitsPerPackage::class,'cat_item_units_per_package_id',$ItemUnitsPerPackage);


    }

    public function getItemUnitsPerPackage(){
        return ItemUnitsPerPackage::where('item_id', $this->id)->where('active',1)->get();
    }
    /**
     * Almacena los colores para poder guardarlos en la tabla.
     * @param array $colors
     *
     * @return $this
     * @throws Exception
     */
    public function setItemColor($colors = []) {
        return $this->setExtraData(ItemColor::class,'cat_colors_item_id',$colors);
    }

    public function getItemColor(){
        return ItemColor::where('item_id', $this->id)->where('active',1)->get();
    }

    public function setItemMoldProperty($data = []) {
        return $this->setExtraData(ItemMoldProperty::class,'cat_item_mold_properties_id',$data);
    }
    public function getItemMoldProperty(){
        return ItemMoldProperty::where('item_id', $this->id)->where('active',1)->get();
    }
    public function setItemUnitBusiness($data = []) {
        return $this->setExtraData(ItemUnitBusiness::class,'cat_item_unit_business_id',$data);
    }

    public function getItemUnitBusiness(){
        return ItemUnitBusiness::where('item_id', $this->id)->where('active',1)->get();
    }
    public function setItemStatus($data = []) {
        return $this->setExtraData(ItemStatus::class,'cat_item_status_id',$data);
    }

    public function getItemStatus(){
        return ItemStatus::where('item_id', $this->id)->where('active',1)->get();
    }

    public function setItemPackageMeasurement($data = []) {
        return $this->setExtraData(ItemPackageMeasurement::class,'cat_item_package_measurements_id',$data);
    }

    public function getItemPackageMeasurement(){
        return ItemPackageMeasurement::where('item_id', $this->id)->where('active',1)->get();
    }
    public function setItemMoldCavity($data = []) {
        return $this->setExtraData(ItemMoldCavity::class,'cat_item_mold_cavities_id',$data);
    }

    public function getItemMoldCavity(){
        return ItemMoldCavity::where('item_id', $this->id)->where('active',1)->get();
    }
    public function setItemProductFamily($data = []) {
        return $this->setExtraData(ItemProductFamily::class,'cat_item_product_family_id',$data);
    }
    public function setItemSize($data = []) {
        return $this->setExtraData(ItemSize::class,'cat_item_size_id',$data);
    }

    public function getItemProductFamily(){
        return ItemProductFamily::where('item_id', $this->id)->where('active',1)->get();
    }
    public function getItemSize(){
        return ItemSize::where('item_id', $this->id)->where('active',1)->get();
    }

    /**
     * @param  ItemMoldProperty|ItemUnitBusiness|ItemStatus|ItemColor|ItemUnitsPerPackage|ItemProductFamily|ItemMoldCavity|ItemPackageMeasurement|null      $class
     * @param string $field_id
     * @param array  $data
     *
     * @return $this
     */
    protected function setExtraData($class,$field_id = '',$data = []): Item
    {
        $dataCollection = collect($data);
        $currentRow = $class::where('item_id',$this->id)
            ->whereNotIn($field_id,$dataCollection)
            ->get();

        foreach ($currentRow as $row){
            $row->setActive(false)->push();
            $row->delete();
        }



        foreach($dataCollection as $item){

            if($field_id=='cat_item_product_family_id' && get_class($item)==CatItemProductFamily::class) {
                $item = $item->id;
            }
            $ck = [
                'item_id'=>$this->id,
                $field_id=>$item
            ];
            $newRow = $class::where($ck)->first();

            if(empty($newRow)) {
                $newRow = new $class($ck);
            }

            $newRow->setActive(true)->push();
        }
        return $this;
    }
    /**
     * @param  ItemMoldProperty|ItemUnitBusiness|ItemStatus|ItemColor|ItemUnitsPerPackage|ItemProductFamily|ItemMoldCavity|ItemPackageMeasurement|null      $class
     * @param string $field_id
     * @param array  $data
     *
     * @return $this
     */
    public function setExtraDataByCatalogCategory($class,$field_id = '',$data = []){
        return $this->setExtraData($class, $field_id, $data);
    }
    /**
     * Genera una estructura unica para los datos extra.
     *
     * @param       $array
     * @param array $row
     */
    public static function SaveExtraDataToRequest(&$array, $row = [])
    {

        if(isset($row['item'], $row['item']['extra'])) {
            $extra = $row['item']['extra'];


            $extraKey = static function (string $field) use ($extra): ?int {
                $value = $extra[$field] ?? null;
                if ($value === null) return null;
                if ($value === 0 || $value === '0') return 0;
                $id = \App\Database\IntegerTransport::positiveKey($value);
                if ($id === null) {
                    \App\Services\Fiscal\FiscalAmounts::error('items.item.extra.'.$field, 'Seleccione un identificador de catálogo válido.');
                }
                return $id;
            };

            $colors_id = $extraKey('colors');
            $CatItemUnitsPerPackage_id = $extraKey('CatItemUnitsPerPackage');
            $CatItemMoldProperty_id = $extraKey('CatItemMoldProperty');
            $CatItemProductFamily_id = $extraKey('CatItemProductFamily');
            $CatItemMoldCavity_id = $extraKey('CatItemMoldCavity');
            $CatItemPackageMeasurement_id = $extraKey('CatItemPackageMeasurement');
            $CatItemStatus_id = $extraKey('CatItemStatus');
            $CatItemUnitBusiness_id = $extraKey('CatItemUnitBusiness');
            $CatItemSize_id = $extraKey('CatItemSize');


            $array['item']['extra']["colors"] = $colors_id;
            $array['item']['extra']["CatItemUnitsPerPackage"] = $CatItemUnitsPerPackage_id;
            $array['item']['extra']["CatItemMoldProperty"] = $CatItemMoldProperty_id;
            $array['item']['extra']["CatItemProductFamily"] = $CatItemProductFamily_id;
            $array['item']['extra']["CatItemMoldCavity"] = $CatItemMoldCavity_id;
            $array['item']['extra']["CatItemPackageMeasurement"] = $CatItemPackageMeasurement_id;
            $array['item']['extra']["CatItemStatus"] = $CatItemStatus_id;
            $array['item']['extra']["CatItemUnitBusiness"] = $CatItemUnitBusiness_id;
            $array['item']['extra']["CatItemSize"] = $CatItemSize_id;

            // Guarda el nombre del campo si existe

            $colors_string = '';
            if (!empty($colors_id)) {
                $temp = CatColorsItem::find($colors_id);
                if ($temp !== null) {
                    $colors_string = $temp->getName();
                }
            }
            $CatItemUnitsPerPackage_string = '';

            if (!empty($CatItemUnitsPerPackage_id)) {
                $temp = CatItemUnitBusiness::find($CatItemUnitsPerPackage_id);
                if ($temp !== null) {
                    $CatItemUnitsPerPackage_string = $temp->getName();
                }
            }
            $CatItemMoldProperty_string = '';

            if (!empty($CatItemMoldProperty_id)) {
                $temp = CatItemMoldProperty::find($CatItemMoldProperty_id);
                if ($temp !== null) {
                    $CatItemMoldProperty_string = $temp->getName();
                }
            }
            $CatItemProductFamily_string = '';

            if (!empty($CatItemProductFamily_id)) {
                $temp = CatItemProductFamily::find($CatItemProductFamily_id);
                if ($temp !== null) {
                    $CatItemProductFamily_string = $temp->getName();
                }
            }
            $CatItemMoldCavity_string = '';

            if (!empty($CatItemMoldCavity_id)) {
                $temp = CatItemMoldCavity::find($CatItemMoldCavity_id);
                if ($temp !== null) {
                    $CatItemMoldCavity_string = $temp->getName();
                }
            }
            $CatItemPackageMeasurement_string = '';

            if (!empty($CatItemPackageMeasurement_id)) {
                $temp = CatItemPackageMeasurement::find($CatItemPackageMeasurement_id);
                if ($temp !== null) {
                    $CatItemPackageMeasurement_string = $temp->getName();
                }
            }
            $CatItemStatus_string = '';

            if (!empty($CatItemStatus_id)) {
                $temp = CatItemStatus::find($CatItemStatus_id);
                if ($temp !== null) {
                    $CatItemStatus_string = $temp->getName();
                }
            }
            $CatItemUnitBusiness_string = '';

            if (!empty($CatItemUnitBusiness_id)) {
                $temp = CatItemUnitBusiness::find($CatItemUnitBusiness_id);
                if ($temp !== null) {
                    $CatItemUnitBusiness_string = $temp->getName();
                }
            }

            $CatItemSize_string = '';

            if (!empty($CatItemSize_id)) {
                $temp = CatItemSize::find($CatItemSize_id);
                if ($temp !== null) {
                    $CatItemSize_string = $temp->getName();
                }
            }


            $array['item']['extra']["string"]["colors"] = $colors_string;
            $array['item']['extra']["string"]["CatItemUnitsPerPackage"] = $CatItemUnitsPerPackage_string;
            $array['item']['extra']["string"]["CatItemMoldProperty"] = $CatItemMoldProperty_string;
            $array['item']['extra']["string"]["CatItemProductFamily"] = $CatItemProductFamily_string;
            $array['item']['extra']["string"]["CatItemMoldCavity"] = $CatItemMoldCavity_string;
            $array['item']['extra']["string"]["CatItemPackageMeasurement"] = $CatItemPackageMeasurement_string;
            $array['item']['extra']["string"]["CatItemStatus"] = $CatItemStatus_string;
            $array['item']['extra']["string"]["CatItemUnitBusiness"] = $CatItemUnitBusiness_string;
            $array['item']['extra']["string"]["CatItemSize"] = $CatItemSize_string;
        }
    }

    /**
     *
     * Añade elementos extra al momento de generar el pdf
     *
     * @param $array
     */
    public function getExtraDataToPrint(&$array){

        $array['image_url'] = ($this->image !== 'imagen-no-disponible.jpg')
// ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
            ? tenant_asset('storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'items' . DIRECTORY_SEPARATOR . $this->image)
// ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
            : asset("/logo/{$this->image}");
        $array['image_url_medium']=($this->image_medium !== 'imagen-no-disponible.jpg')
// ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
            ? tenant_asset('storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'items' . DIRECTORY_SEPARATOR . $this->image_medium)
// ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
            : asset("/logo/{$this->image_medium}");
        $array['image_url_small'] =($this->image_small !== 'imagen-no-disponible.jpg')
// ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
            ? tenant_asset('storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'items' . DIRECTORY_SEPARATOR . $this->image_small)
// ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
            : asset("/logo/{$this->image_small}");

    }

    /**
     * Crea o actualiza el precio de inventario.
     *
     * @param int    $item_warehouse_id
     * @param int    $warehouse_id
     * @param string $price
     *
     * @return $this
     * @throws Exception
     */
    public function setItemWarehousePrice(
        $item_warehouse_id = 0,
        $warehouse_id = 0,
        $price = ''
    )
    {
        if ($price != '') {
            ItemWarehousePrice::updateOrCreate([
                'item_id' => $this->id,
                'warehouse_id' => $warehouse_id,
            ], [
                'price' => $price,
            ]);
        } else if ($item_warehouse_id != 0) {
                ItemWarehousePrice::findOrFail($item_warehouse_id)->delete();
        }
        return $this;
    }

    /**
     * Llamado estatico de setItemWarehousePrice
     *
     * @param int    $item_id
     * @param int    $item_warehouse_id
     * @param int    $warehouse_id
     * @param string $price
     *
     * @return bool
     * @throws Exception
     */
    public static function setStaticItemWarehousePrice(
        $item_id = 0,
        $item_warehouse_id = 0,
        $warehouse_id = 0,
        $price = ''
    )
    {
        if($item_id != 0){
            $item = self::find($item_id);
            if($item !== null){
                $item->setItemWarehousePrice(
                    $item_warehouse_id ,
                    $warehouse_id ,
                    $price
                );
                return true;
            }
        }
        return false;
    }

    /**
     * Deuelve codificacion 64 para el codigo de barras
     *
     * @param int   $height
     * @param int[] $colour
     *
     * @return string
     */
    public function getBarCode(int $height = 60, $colour = [0,0,0]){

       $code = $this->getIdentificacionCode();
        if(empty($code)) {
            return null;
        }
        $generator = new BarcodeGeneratorPNG();
        return  "data:image/png;base64,".base64_encode($generator->getBarcode($code, $generator::TYPE_CODE_128, 1, $height, $colour));
    }

    /**
     * Obtiene el codigo de barras o el codigo interno para devolverlo
     * @return string|null
     */
    public function getIdentificacionCode()
    {
        $code = $this->barcode;
        if(empty($code)){
            $code = $this->internal_id;
        }
        return $code;
    }


    /**
     * Obtiene una estructura estandar para generar los codigos de barra
     * Normalmente, el alto ($barCodeHeight) de codigo de barradas es 60 px.
     *
     * @param int $barCodeHeight
     *
     * @return array
     */
    public function getBarCodeData($barCodeHeight = 60 ){

        $currency = $this->currency_type;
        if(empty($currency )){
            $currency = new CurrencyType();
        }
        $data = [];
        $data['internal_id'] = $this->internal_id;
        $data['name'] = $this->getDescription();
        $data['model'] = $this->model;
        $data['code'] = $this->getIdentificacionCode();
        $data['short_name'] = substr($data['name'],0,30);
        $data['short_model'] = substr($data['model'],0,10);
        $data['bar_code'] = $this->getBarCode($barCodeHeight);
        $data['price'] = $currency->symbol." ".$this->withoutRounding();
        $data['second_name'] = $this->second_name;
        $data['short_second_name'] = substr($data['second_name'],0,4);
        $data['talla'] = $data['short_second_name'];
        return $data;
    }


    /**
     * Genera los numeros para el codigo de barras sin redondeo.
     *
     * @param int $total_decimals
     *
     * @return mixed|string
     */
    public  function withoutRounding( $total_decimals = 2) {
        $number = (string)$this->sale_unit_price;
        if($number === '') {
            $number = '0';
        }
        if(strpos($number, '.') === false) {
            $number .= '.';
        }
        $number_arr = explode('.', $number);

        $decimals = substr($number_arr[1], 0, $total_decimals);
        if($decimals === false) {
            $decimals = '0';
        }

        $return = '';
        if($total_decimals == 0) {
            $return = $number_arr[0];
        } else {
            if(strlen($decimals) < $total_decimals) {
                $decimals = str_pad($decimals, $total_decimals, '0', STR_PAD_RIGHT);
            }
            $return = $number_arr[0] . '.' . $decimals;
        }
        return $return;
    }

    public function getDataToPurchase(){

        $full_description = ($this->internal_id)?$this->internal_id.' - '.$this->description:$this->description;
        return [
            'id' => $this->id,
            'item_code'  => $this->item_code,
            'full_description' => $full_description,
            'description' => $this->description,
            'currency_type_id' => $this->currency_type_id,
            'currency_type_symbol' => $this->currency_type->symbol,
            'sale_unit_price' => $this->sale_unit_price,
            'purchase_unit_price' => $this->purchase_unit_price,
            // ######## INICIO CALCULOS EXACTOS SAB ########
            'calculation_snapshot' => $this->calculation_snapshot,
            // ######## FIN CALCULOS EXACTOS SAB ########
            'unit_type_id' => $this->unit_type_id,
            'sale_affectation_igv_type_id' => $this->sale_affectation_igv_type_id,
            'purchase_affectation_igv_type_id' => $this->purchase_affectation_igv_type_id,
            'purchase_has_igv' => (bool) $this->purchase_has_igv,
            'lots_enabled' => (bool) $this->lots_enabled,
            'item_unit_types' => collect($this->item_unit_types)->transform(function($row) {
                // validar este
                /*
                dd([
                    __LINE__,
                    __FILE__,
                    $this->item_unit_types
                ]);
                */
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
            'series_enabled' => (bool) $this->series_enabled,

            // 'warehouses' => collect($row->warehouses)->transform(function($row) {
            //     return [
            //         'warehouse_id' => $row->warehouse->id,
            //         'warehouse_description' => $row->warehouse->description,
            //         'stock' => $row->stock,
            //     ];
            // })
        ];
    }


    /**
     * @param Builder                               $query
     * @param                                       $params
     *
     * @return Builder
     */
    public function scopeWhereFilterValuedKardexFormatSunat(Builder $query, $params)
    {

        if ($params->establishment_id) {

            return $query->with([
                    'document_items' => function ($q) use ($params) {
                        $q->whereHas('document', function ($q) use ($params) {
                            $q->whereValuedKardexFormatSunat($params)
                                ->where('establishment_id', $params->establishment_id);
                        });
                    },
                    'purchase_item' => function ($q) use ($params) {
                        $q->whereHas('purchase', function ($q) use ($params) {
                            $q->whereValuedKardexFormatSunat($params)
                                ->where('establishment_id', $params->establishment_id);
                        });
                    },
                    'dispatch_items' => function ($q) use ($params) {
                        $q->whereHas('dispatch', function ($q) use ($params) {
                            $q->whereValuedKardexFormatSunat($params)
                                ->where('establishment_id', $params->establishment_id);
                        });
                    },
                    'sale_note_items' => function ($q) use ($params) {
                        $q->whereHas('sale_note', function ($q) use ($params) {
                            $q->whereValuedKardexFormatSunat($params)
                                ->where('establishment_id', $params->establishment_id);
                        });
                    }
                ])
                ->without([
                    'currency_type', 'item_type', 'warehouses', 'item_unit_types', 'tags'
                ]);
        }


        return $query->with([
                'document_items' => function ($q) use ($params) {
                    $q->whereHas('document', function ($q) use ($params) {
                        $q->whereValuedKardexFormatSunat($params);
                    });
                },
                'purchase_item' => function ($q) use ($params) {
                    $q->whereHas('purchase', function ($q) use ($params) {
                        $q->whereValuedKardexFormatSunat($params);
                    });
                },
                'dispatch_items' => function ($q) use ($params) {
                    $q->whereHas('dispatch', function ($q) use ($params) {
                        $q->whereValuedKardexFormatSunat($params);
                    });
                },
                'sale_note_items' => function ($q) use ($params) {
                    $q->whereHas('sale_note', function ($q) use ($params) {
                        $q->whereValuedKardexFormatSunat($params);
                    });
                }
            ])
            ->without([
                'currency_type', 'item_type', 'warehouses', 'item_unit_types', 'tags'
            ]);
    }


    /**
     * Buscar codigo de la tabla 6
     */
    public function findUnitTypeCodeTableSix()
    {

        $record = $this->findUnitTypeCodeTableSixByDescription( strtoupper($this->unit_type->description) );
        if($record) return $record;

        //buscar otros
        $others = $this->findUnitTypeCodeTableSixByDescription('OTROS');
        $others['description'] = $others['description'] .' - '. strtoupper($this->unit_type->description);

        return $others;
    }


    /**
     * Buscar codigo de la tabla 6 por descripcion de unidad
     */
    public function findUnitTypeCodeTableSixByDescription($description)
    {

        return $this->getDataTableSixKardexSunat()->first(function($row) use($description){
            return $row['description'] == strtoupper($description);
        });

    }

    /**
     * Datos de unidad de medida para la exportación local del Kardex valorizado.
     */
    public function getDataTableSixKardexSunat()
    {
        return collect([
            ['code' => '01', 'description' => 'KILOGRAMOS'],
            ['code' => '02', 'description' => 'LIBRAS'],
            ['code' => '03', 'description' => 'TONELADAS LARGAS'],
            ['code' => '04', 'description' => 'TONELADAS MÉTRICAS'],
            ['code' => '05', 'description' => 'TONELADAS CORTAS'],
            ['code' => '06', 'description' => 'GRAMOS'],
            ['code' => '07', 'description' => 'UNIDADES'],
            ['code' => '08', 'description' => 'LITROS'],
            ['code' => '09', 'description' => 'GALONES'],
            ['code' => '10', 'description' => 'BARRILES'],
            ['code' => '11', 'description' => 'LATAS'],
            ['code' => '12', 'description' => 'CAJAS'],
            ['code' => '13', 'description' => 'MILLARES'],
            ['code' => '14', 'description' => 'METROS CÚBICOS'],
            ['code' => '15', 'description' => 'METROS'],
            ['code' => '99', 'description' => 'OTROS'],
        ]);
    }


    /**
     * @return HasMany
     */
    public  function technical_service_item()
    {
        return $this->hasMany(TechnicalServiceItem::class, 'item_id');
    }

    /**
     * Devuelve el total de stock basado en la tabla item_movement
     *
     * Si $establisnment_id es diferente a 0, se sumaria basado en el establecimiento. Solo se suma los elementos countable
     *
     * @param int $establisnment_id
     *
     * @return \Illuminate\Database\Query\Builder
     */
    public function getNewStock($establisnment_id = 0)
    {
        $query = \DB::connection('tenant')
            ->table('item_movement')
            ->where('countable', 1)
            ->where('item_id', $this->id);
        if ($establisnment_id != 0) {
            $query->where('establishment_id', $establisnment_id);
        }
        // Validacion para almacen?
        $query = $query->select(\DB::raw(' sum(quantity) as total'))->first();

        return $query->total;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function item_movement_rel_extra()
    {
        return $this->hasMany(ItemMovementRelExtra::class);
    }

    /**
     * Devuelve una estructura comun para los datos extra
     *
     * @return array
     */
    public function getExtraDataFields()
    {
        $data = [
                'colors' => ItemColor::ByItem($this->id)->get(),
                'CatItemUnitsPerPackage' => ItemUnitsPerPackage::ByItem($this->id)->get(),
                'CatItemMoldProperty' => ItemMoldProperty::ByItem($this->id)->get(),
                'CatItemUnitBusiness' => ItemUnitBusiness::ByItem($this->id)->get(),
                'CatItemStatus' => ItemStatus::ByItem($this->id)->get(),
                'CatItemPackageMeasurement' => ItemPackageMeasurement::ByItem($this->id)->get(),
                'CatItemMoldCavity' => ItemMoldCavity::ByItem($this->id)->get(),
                'CatItemProductFamily' => ItemProductFamily::ByItem($this->id)->get(),
                'CatItemSize' => ItemSize::ByItem($this->id)->get(),

        ];
        return $data;

    }

    /**
     * @return string|null
     */
    public function getUnitTypeText(){
        if(!empty($this->unit_type)) {
            return $this->unit_type->description;
        }

        return null;
    }

    public function scopeForProduction($query){
        return $query->where([
             ['item_type_id', '01'],
            ['unit_type_id', '!=', self::SERVICE_UNIT_TYPE],
             ['is_for_production', 1],
             ['is_set', 0]
        ]);

    }

    public function scopeForProductionSupply($query){
        return $query->where([
                ['item_type_id', '01'],
                ['unit_type_id', '!=', self::SERVICE_UNIT_TYPE],
                ['is_for_production', 0],
                ['is_set', 0]
        ]);

    }

    /**
     * Devuelve codigo interno - descripcion producto
     *
     * @return array
     */
    public function getInternalIdDescription()
    {
        return $this->internal_id ? "{$this->internal_id} - {$this->description}" : $this->description;
    }

    /**
     * @return HasMany
     */
    public function supplies()
    {
        return $this->hasMany(ItemSupply::class);
    }
    /**
     * @return HasMany
     */
    public function supplies_items()
    {
        return $this->hasMany(ItemSupply::class,'individual_item_id');
    }

    /**
     * @return bool
     */
    public function isIsForProduction(): bool
    {
        return (bool) $this->is_for_production;
    }

    /**
     * @param Builder $query
     *
     * @return mixed
     */
    public function scopeProductEnded(Builder $query){
        return $query->where([
            ['item_type_id', '01'],
            ['unit_type_id', '!=', self::SERVICE_UNIT_TYPE],
            ['is_for_production', 1]
        ])
            ->with('supplies')
            ->whereNotIsSet();
    }

    /**
     * @param Builder $query
     *
     * @return mixed
     */
    public function scopeProductSupply(Builder $query){
        $sup = ItemSupply::select('individual_item_id')->distinct()->pluck('individual_item_id');
        return $query->where([
            ['unit_type_id', '!=', self::SERVICE_UNIT_TYPE],
        ])
            ->wherein('id',$sup)
            ->with('supplies_items')
            ->whereNotIsSet()
            // ->join('items', 'item_supplies.individual_item_id', '=', 'items.id')
            ->distinct();
    }


    /**
     * Almacenes asociados al producto
     *
     * @return array
     */
    public function getDataWarehouses()
    {
        return collect($this->warehouses)->transform(function($row){
            return [
                'warehouse_description' => $row->warehouse->description,
                'stock' => $row->stock,
                'warehouse_id' => $row->warehouse_id,
            ];
        });
    }


    /**
     * @param Builder $query
     *
     * @return Builder
     */
    public function scopeCategory($query, $id = null)
    {
        if($id){
            return $query->where('category_id', $id);
        }
    }

    public function scopeWhereStockMin($query)
    {
        $stockmin = (int)$this->stock_min;
        return $query->whereHas('warehouses', function($query) use($stockmin) {
            $query->where('stock', '<=', $stockmin);
        });
    }

    public function scopeWhereStockMinValidate($query)
    {
        $stockmin = (int)$this->stock_min;
        return $query->whereHas('warehouses', function($query) use($stockmin) {
            $query->where('stock', '>', $stockmin);
        });
    }


    /**
     *
     * Obtener presentaciones
     *
     * Usado en:
     * PosController
     *
     * @param  bool $search_item_by_barcode_presentation
     * @param  string $barcode_presentation
     * @return array
     */
    public function getItemUnitTypesBarcode($search_item_by_barcode_presentation, $barcode_presentation)
    {
        return $search_item_by_barcode_presentation ? $this->item_unit_types()->where('barcode', $barcode_presentation)->get() : $this->item_unit_types;
    }

    /**
     *
     * Filtrar por codigo de barra de presentacion
     *
     * Usado en:
     * PosController
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeOrFilterItemUnitTypeBarcode($query, $barcode)
    {
        return $query->orWhereHas('item_unit_types', function($query) use($barcode) {
            $query->where('barcode', $barcode);
        });
    }

    /**
     *
     * Filtrar por codigo de barra de presentacion
     *
     * Usado en:
     * SearchItemController
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeFilterItemUnitTypeBarcode($query, $barcode)
    {
        return $query->whereHas('item_unit_types', function($query) use($barcode) {
            $query->where('barcode', $barcode);
        });
    }


    /**
     *
     * Filtro para no incluir relaciones en consulta
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeWhereFilterWithOutRelations($query)
    {
        return $query->withOut(['item_type', 'unit_type', 'currency_type', 'warehouses','item_unit_types', 'tags', 'item_lots']);
    }


    /**
     *
     * Filtro para consulta al actualizar precios
     *
     * Usado en:
     * ItemUpdatePriceImport
     *
     * @param Builder $query
     * @param  string $internal_id
     * @return Builder
     */
    public function scopeWhereFilterUpdatePrices($query, $internal_id)
    {
        return $query->whereFilterWithOutRelations()->where('internal_id', $internal_id)->select('id', 'internal_id', 'sale_unit_price', 'purchase_unit_price');
    }


    /**
     *
     * Filtro avanzado para busqueda
     * Usado en:
     * ItemController - records
     * Modules\Inventory\Http\Controllers\ItemController - advancedItemsSearch
     * Modules\Inventory\Http\Controllers\InventoryController - records
     *
     * @param Builder $query
     * @param  string $column
     * @param  string $value
     * @return Builder
     *
     */
    public function scopeWhereAdvancedRecordsSearch($query, $column, $value)
    {
        $search_values = $this->getSearchValues($value);

        return $query->where(function($q) use($search_values, $column){

            foreach ($search_values as $search_value)
            {
                $q->where($column, 'like', "%{$search_value}%");
            }

        });
    }


    /**
     *
     * Filtro para busqueda avanzada de items en reporte kardex
     *
     * @param  Builder $query
     * @return Builder
     */
    public function scopeWhereFilterReportKardex($query)
    {
        return $query->whereNotIsSet()->where([['item_type_id', '01'], ['unit_type_id', '!=', self::SERVICE_UNIT_TYPE]]);
    }


    /**
     *
     * Datos del item para busqueda avanzada
     *
     * Usado en:
     * Modules\Inventory\Http\Controllers\ItemController
     *
     * @return array
     */
    public function getRowResourceAdvancedSearch()
    {

        $full_description = $this->getFullDescriptionAdvancedSearch();

        return [
            'id' => $this->id,
            'full_description' => $full_description,
            'internal_id' => $this->internal_id,
            'description' => $this->description,
        ];
    }


    /**
     *
     * Descripcion del item para busqueda avanzada
     *
     * @return string
     */
    public function getFullDescriptionAdvancedSearch()
    {
        $description = ($this->internal_id) ? $this->internal_id . ' - ' . $this->description : $this->description;

        $category = "";
        if($this->category) $category = ($this->category->id) ? " - {$this->category->name}" : "";

        $brand = "";
        if($this->brand) $brand = ($this->brand->id) ? " - {$this->brand->name}" : "";

        return "{$description}{$category}{$brand}";
    }


    /**
     *
     * Obtener datos para lista de items en app
     *
     * @return array
     */
    public function getApiRowResource()
    {

        $currency = $this->currency_type;
        $show_sale_unit_price = "{$currency->symbol} {$this->getFormatSaleUnitPrice()}";

        return [
            'id' => $this->id,
            'full_description' => $this->getFullDescriptionAdvancedSearch(),
            'unit_type_id' => $this->unit_type_id,
            'unit_type_description' => $this->getUnitTypeText(),
            'description' => $this->description,
            'name' => $this->name,
            'second_name' => $this->second_name,
            'barcode' => $this->barcode,
            'internal_id' => $this->internal_id,
            'item_code' => $this->item_code,
            'currency_type_id' => $this->currency_type_id,
            'currency_type_symbol' => $currency->symbol,
            'sale_affectation_igv_type_id' => $this->sale_affectation_igv_type_id,
            'has_igv' => (bool)$this->has_igv,
            'sale_unit_price' => (float) $this->sale_unit_price,
            'show_sale_unit_price' => $show_sale_unit_price,
            'image_url' => $this->getImageUrl(),
            'purchase_affectation_igv_type_id' => $this->purchase_affectation_igv_type_id,
            'purchase_unit_price' => $this->purchase_unit_price,
            'category_id' => $this->category_id,
            'active' => (bool) $this->active,
            'stock' => $this->getWarehouseCurrentStock(),
            'stock_min' => (float)$this->stock_min,
            'favorite' => $this->favorite,


            'warehouses' => $this->getApiDataWarehouses(),
            'item_unit_types' => $this->getApiDataItemUnitTypes(),
        ];
    }


    /**
     *
     * Datos de almacenes asociados al item
     *
     * @return array
     */
    public function getApiDataWarehouses()
    {
        return $this->warehouses->transform(function($row) {
            return [
                'warehouse_description' => $row->warehouse->description,
                'stock' => $row->stock,
                'warehouse_id' => $row->warehouse_id,
            ];
        });
    }


    /**
     *
     * Datos de lista de precios asociados al item
     *
     * @return array
     */
    public function getApiDataItemUnitTypes()
    {
        return $this->item_unit_types->transform(function($row) {
            return [
                'id' => $row->id,
                'description' => $row->description,
                'unit_type_id' => $row->unit_type_id,
                'quantity_unit' => $row->quantity_unit,
                'price1' => $row->price1,
                'price2' => $row->price2,
                'price3' => $row->price3,
                'price_default' => $row->price_default,
            ];
        });
    }


    /**
     *
     * Obtener url de la imagen del producto
     *
     * @return string
     */
    // ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
    public function getImageUrl($variant = 'original')
    {
        return app(\App\Services\Storage\ItemMedia::class)->url($this, $variant);
    }
    // ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE


    /**
     *
     * Filtro para búsqueda de items desde el listado de la app
     *
     * @param  Builder $query
     * @param  string $input
     * @param  int $search_by_barcode
     * @return Builder
     */
    public function scopeWhereFilterRecordsApi($query, $input, $search_by_barcode)
    {
        if ($search_by_barcode) {
            return $query->where('barcode', $input)
                         ->limit(1)
                         ->whereHasInternalId()
                         ->whereWarehouse()
                         ->orderBy('description');
        }

        $keywords = array_filter(explode(' ', $input));
        $query->where(function ($q) use ($keywords, $input) {
            foreach ($keywords as $word) {
                $q->where('description', 'like', "%{$word}%");
            }
            $q->orWhere('internal_id', 'like', "%{$input}%");
        });

        return $query->whereHasInternalId()
                    ->whereWarehouse()
                    ->orderBy('description');
    }


    /**
     *
     * Redimensionar imagen
     *
     * @param  string $temp_path
     * @param  float $size
     * @return \Image
     */
    public function getImageResize($temp_path, $size)
    {

        $image = \Image::make($temp_path);

        return $image->resize($size, null, function ($constraint) {
            $constraint->aspectRatio();
            $constraint->upsize();
        });

    }


    /**
     *
     * Filtrar por categoria
     *
     * @param  Builder $query
     * @param  int $category_id
     * @return Builder
     */
    public function scopeFilterByCategory($query, $category_id)
    {
        if($category_id)  $query->where('category_id', $category_id);

        return $query;
    }


    /**
     *
     * Obtener stock del almacen asociado al usuario
     *
     * @param  Warehouse $warehouse
     * @return float
     */
    public function getWarehouseCurrentStock($warehouse = null)
    {
        $stock = 0;

        if($this->unit_type_id !== self::SERVICE_UNIT_TYPE)
        {
            $warehouse = $warehouse ?? Warehouse::select('id')->where('establishment_id', auth()->user()->establishment_id)->first();

            if($warehouse)
            {
                $item_warehouse =  ItemWarehouse::select('stock')->where([['item_id', $this->id],['warehouse_id', $warehouse->id]])->first();

                if($item_warehouse) $stock = $item_warehouse->stock;
            }
        }

        return (float) $stock;
    }


    /**
     *
     * Filtro para no incluir todas las relaciones en consulta
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeFilterRecordsSaleApi($query, $request)
    {

        $configuration = Configuration::first();
        $category_id = $request->category_id ??  null;
        $favorite = $request->has('favorite') && (bool) $request->favorite;
        $record =  $query->whereFilterWithOutRelations()
                    ->with(['category', 'brand', 'currency_type'])
                    ->whereFilterRecordsApi($request->input,$request->search_by_barcode)
                    ->filterByCategory($category_id)
                    ->filterFavorite($favorite)
                    ->whereIsActive();

        if ($configuration->isShowServiceOnPos() !== true) {
            $record->where('unit_type_id', '!=', self::SERVICE_UNIT_TYPE);
        }

        // Inventario (app): filtrar por el stock de un almacen concreto
        $record->filterStockByWarehouse($request->warehouse_id ?? null, $request->stock_filter ?? null);

        return $record;
    }

    /**
     *
     * Filtrar por stock en un almacen (modulo inventario de la app).
     * Misma semantica que InventoryController::getCommonRecords (modulo Inventory).
     * Un item sin fila en item_warehouse cuenta como stock 0.
     *
     * @param  Builder $query
     * @param  int|null $warehouse_id
     * @param  string|null $stock_filter all|positive|negative|zero|min_alert|safe
     * @return Builder
     */
    public function scopeFilterStockByWarehouse($query, $warehouse_id, $stock_filter)
    {
        if (!$stock_filter || $stock_filter === 'all') return $query;

        $warehouse_id = $warehouse_id ?: optional(Warehouse::select('id')->where('establishment_id', auth()->user()->establishment_id)->first())->id;
        if (!$warehouse_id) return $query;

        $has_stock_row = function ($q) use ($warehouse_id, $stock_filter) {
            $q->where('warehouse_id', $warehouse_id);
            switch ($stock_filter) {
                case 'positive': $q->where('stock', '>', 0); break;
                case 'negative': $q->where('stock', '<', 0); break;
                case 'zero': $q->where('stock', '=', 0); break;
                case 'min_alert': $q->where('stock', '>', 0)->whereColumn('stock', '<=', 'items.stock_min'); break;
                case 'safe': $q->whereColumn('stock', '>', 'items.stock_min'); break;
            }
        };

        if ($stock_filter === 'zero') {
            return $query->where(function ($q) use ($has_stock_row, $warehouse_id) {
                $q->whereHas('warehouses', $has_stock_row)
                  ->orWhereDoesntHave('warehouses', function ($w) use ($warehouse_id) {
                      $w->where('warehouse_id', $warehouse_id);
                  });
            });
        }

        return $query->whereHas('warehouses', $has_stock_row);
    }


    /**
     *
     * Filtrar favoritos
     *
     * @param  Builder $query
     * @param  bool $favorite
     * @return Builder
     */
    public function scopeFilterFavorite($query, $favorite)
    {
        if($favorite)  $query->where('favorite', $favorite);

        return $query;
    }


    /**
     *
     * Stock por almacen uniforme para la API movil (records-scroll, document/tables, search-items).
     * Un establecimiento = un almacen: la app muestra el nombre del establecimiento.
     *
     * @param  \Illuminate\Support\Collection $warehouses
     * @return \Illuminate\Support\Collection
     */
    public static function transformWarehousesForApi($warehouses)
    {
        return collect($warehouses)->map(function ($row) {
            return [
                'warehouse_id' => $row->warehouse_id,
                'establishment_id' => optional($row->warehouse)->establishment_id,
                'warehouse_description' => optional($row->warehouse)->description,
                'stock' => (float) $row->stock,
            ];
        })->values();
    }

    public function getSaleApiRowResource($warehouse)
    {
        $configuration =  Configuration::first();
        $currency = $this->currency_type;
        $decimal_units = (int)$configuration->decimal_quantity;
        $salePrice = D::readRequired($this, 'sale_unit_price');

        return [
            'id' => $this->id,
            'item_id' => $this->id,
            'name' => $this->name,
            'full_description' => $this->getInternalIdDescription(),
            'description' => $this->description,
            'currency_type_id' => $this->currency_type_id,
            'internal_id' => $this->internal_id,
            'item_code' => $this->item_code,
            'barcode' => $this->barcode,
            'currency_type_symbol' => $currency->symbol,
            'sale_unit_price' => $this->generalApplyNumberFormat($salePrice),
            'calculation_snapshot' => D::snapshot(['sale_unit_price' => $salePrice]),
            'purchase_unit_price' => $this->generalApplyNumberFormat($this->purchase_unit_price),
            'unit_type_id' => $this->unit_type_id,
            'sale_affectation_igv_type_id' => $this->sale_affectation_igv_type_id,
            'has_igv' => (bool) $this->has_igv,
            'purchase_has_igv' => (bool) $this->purchase_has_igv,
            'purchase_affectation_igv_type_id' => $this->purchase_affectation_igv_type_id,
            'percentage_of_profit' => (float) $this->percentage_of_profit,
            'favorite' => $this->favorite,
            'quantity' => 0,
            'item_unit_types' => $this->item_unit_types->transform(function ($row) use ($decimal_units) {
                /** @var ItemUnitType $row */
                return $row->getCollectionData($decimal_units, withExactAmounts: true);
            }),
            'stock' => $this->getWarehouseCurrentStock($warehouse),
            // inventario (app): minimo y flags de lotes/series para bloquear traslado/ajuste
            'stock_min' => (float) $this->stock_min,
            'lots_enabled' => (bool) $this->lots_enabled,
            'series_enabled' => (bool) $this->series_enabled,
            'image_url' => $this->getImageUrl(),
            'brand_id' => $this->brand_id,
            'category_id' => $this->category_id,
            'is_set' => $this->is_set,
            'warehouses' => self::transformWarehousesForApi($this->warehouses),
        ];
    }


    /**
     * Stock de variantes para revision inventario
     *
     * @param  int $establishment_id
     * @return array
     */
    public function getStockByVariantsInventoryReview($establishment_id)
    {
        return ItemMovement::getStockByVariantSizeColor($this->id, $establishment_id);
    }


    /**
     *
     * Filtrar por almacen
     *
     * @param  Builder $query
     * @param  int $warehouse_id
     * @return Builder
     */
    public function scopeFilterByWarehouseId($query, $warehouse_id)
    {
        if(!is_null($warehouse_id) && $warehouse_id != 'all')
        {
            $query->whereHas('warehouses', function ($query) use ($warehouse_id) {
                return $query->where('warehouse_id', $warehouse_id);
            });
        }

        return $query;
    }


    /**
     *
     * Filtro por coincidencia para X campo
     *
     * @param  Builder $query
     * @param  string $column
     * @param  string $input
     * @return Builder
     */
    public function scopeWhereColumnFilterLike($query, $column, $input)
    {
        return $query->where($column, 'like', "%{$input}%");
    }


    /**
     *
     * Filtro por coincidencia para X campo de una tabla relacionada
     *
     * @param  Builder $query
     * @param  string $relation
     * @param  string $column
     * @param  string $input
     * @return Builder
     */
    public function scopeFilterLikeCustomRelation($query, $relation, $column, $input)
    {
        return $query->whereHas($relation, function($q) use($column, $input){
            return $q->where($column, 'like', "%{$input}%");
        });
    }


    /**
     *
     * Filtro para reporte ajuste stock - inventario
     *
     * @param  Builder $query
     * @param  string $column
     * @param  string $input
     * @return Builder
     */
    public function scopeFilterRecordsStockReport($query, $column, $input)
    {
        switch($column)
        {
            case 'description':
            case 'internal_id':
            case 'model':
                $query->whereColumnFilterLike($column, $input);
                break;

            case 'category':
            case 'brand':
                $query->filterLikeCustomRelation($column, 'name', $input);
                break;
        }

        return $query;
    }


    /**
     * @return bool
     */
    public function checkIsNotService()
    {
        return $this->unit_type_id !== self::SERVICE_UNIT_TYPE;
    }


    /**
     * @return bool
     */
    public function checkIsSet()
    {
        return $this->is_set;
    }


    /**
     *
     * Obtener item por codigo interno
     *
     * Usado para importacion lotes/series en movimientos
     *
     * @return Item
     */
    public static function getItemByInternalId($internal_id)
    {
        return self::whereFilterWithOutRelations()
                    ->where('internal_id', $internal_id)
                    ->select([
                        'id',
                        'internal_id',
                        'series_enabled',
                        'lots_enabled'
                    ])
                    ->first();
    }


    /**
     *
     * Obtener lotes para gestionar compra/venta/movimiento
     *
     * @return array
     */
    public function getLotsGroupForCompromise()
    {
        return $this->lots_group->transform(function ($lots_group) {
            return [
                'id'          => $lots_group->id,
                'code'        => $lots_group->code,
                'quantity'    => $lots_group->quantity,
                'date_of_due' => $lots_group->date_of_due,
                'checked'     => false,
                'compromise_quantity' => 0
            ];
        });
    }


    /**
     *
     * Filtrar por codigo de barras
     *
     * @param Builder $query
     * @param string $barcode
     * @return Builder
     */
    public function scopeFilterByBarcode(Builder $query, $barcode)
    {
        return $query->where('barcode', $barcode);
    }


    /**
     *
     * @return bool
     */
    public function hasServiceUnitType()
    {
        return $this->unit_type_id === self::SERVICE_UNIT_TYPE;
    }

    public static function getListPriceItems()
    {
        $prices = ['price1', 'price2', 'price3'];
        $resource = [];

        foreach ($prices as $price) {
            $configuration = Configuration::first();
            $resource[$price] = $configuration->{$price.'_label'};
        }

        return $resource;
    }


}


// ######## FIN MIGRACIÓN MONEDA VENEZUELA ########
