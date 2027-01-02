<?php
// ######## INICIO MODALIDAD DE EMISIÓN FISCAL ########

namespace Modules\Order\Models;

use App\Models\Tenant\Catalogs\DocumentType;
use App\Models\Tenant\Catalogs\TransferReasonType;
use App\Models\Tenant\Catalogs\TransportModeType;
use App\Models\Tenant\Catalogs\UnitType;
use App\Models\Tenant\User;
use App\Models\Tenant\FiscalEnvironment;
use App\Models\Tenant\StateType;
use App\Models\Tenant\Person;
use App\Models\Tenant\Establishment;
use App\Models\Tenant\ModelTenant;
use App\Models\Tenant\Dispatch;
use Modules\Dispatch\Models\Dispatcher;
use Modules\Dispatch\Models\Driver;

class OrderForm extends ModelTenant
{
    public function scopeWhereTypeUser($query)
    {
        $user = auth()->user();
        if ($user && $user->type === 'seller') {
            $query->where('user_id', $user->id);
        }

        return $query;
    }

    protected $with = ['user', 'fiscal_environment_type', 'state_type', 'unit_type', 'transport_mode_type',
                       'transfer_reason_type', 'items', 'driver', 'dispatcher'];

    protected $fillable = [
        'user_id',
        'external_id',
        'establishment_id',
        'establishment',
        'fiscal_environment',
        'state_type_id',
        'prefix',
        'date_of_issue',
        'time_of_issue',
        'customer_id',
        'customer',
        'observations',
        'transport_mode_type_id',
        'transfer_reason_type_id',
        'transfer_reason_description',
        'date_of_shipping',
        'transshipment_indicator',
        'port_code',
        'unit_type_id',
        'total_weight',
        'packages_number',
        'container_number',
        'origin',
        'delivery',

        'dispatcher_id',
        'driver_id',
        'license_plates',
        'legends',
        'filename',
        'qr'
    ];

    protected $casts = [
        'date_of_issue' => 'date',
        'date_of_shipping' => 'date',
    ];

    public function getEstablishmentAttribute($value)
    {
        return (is_null($value))?null:(object) json_decode($value);
    }

    public function setEstablishmentAttribute($value)
    {
        $this->attributes['establishment'] = (is_null($value))?null:json_encode($value);
    }

    public function getCustomerAttribute($value)
    {
        return (is_null($value))?null:(object) json_decode($value);
    }

    public function setCustomerAttribute($value)
    {
        $this->attributes['customer'] = (is_null($value))?null:json_encode($value);
    }

    public function getOriginAttribute($value)
    {
        return (is_null($value))?null:(object) json_decode($value);
    }

    public function setOriginAttribute($value)
    {
        $this->attributes['origin'] = (is_null($value))?null:json_encode($value);
    }

    public function getDeliveryAttribute($value)
    {
        return (is_null($value))?null:(object) json_decode($value);
    }

    public function setDeliveryAttribute($value)
    {
        $this->attributes['delivery'] = (is_null($value))?null:json_encode($value);
    }

    public function getLicensePlatesAttribute($value)
    {
        return (is_null($value))?null:(object) json_decode($value);
    }

    public function setLicensePlatesAttribute($value)
    {
        $this->attributes['license_plates'] = (is_null($value))?null:json_encode($value);
    }


    public function getLegendsAttribute($value)
    {
        return (is_null($value))?null:(object) json_decode($value);
    }

    public function setLegendsAttribute($value)
    {
        $this->attributes['legends'] = (is_null($value))?null:json_encode($value);
    }

    public function dispatch()
    {
        return $this->hasOne(Dispatch::class, 'reference_order_form_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function person()
    {
        return $this->belongsTo(Person::class, 'customer_id');
    }

    public function establishment()
    {
        return $this->belongsTo(Establishment::class);
    }

    public function fiscal_environment_type()
    {
        return $this->belongsTo(FiscalEnvironment::class, 'fiscal_environment');
    }

    public function state_type()
    {
        return $this->belongsTo(StateType::class);
    }

    public function unit_type()
    {
        return $this->belongsTo(UnitType::class, 'unit_type_id');
    }

    public function transport_mode_type()
    {
        return $this->belongsTo(TransportModeType::class, 'transport_mode_type_id');
    }

    public function transfer_reason_type()
    {
        return $this->belongsTo(TransferReasonType::class, 'transfer_reason_type_id');
    }

    // ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES
    public function getTransferReasonLabelAttribute(): string
    {
        $reason = $this->getRelationValue('transfer_reason_type');

        return $reason ? $reason->displayDescription($this->transfer_reason_description) : '';
    }
    // ######### FIN CAMBIO CATÁLOGOS DE NOMBRES

    public function items()
    {
        return $this->hasMany(OrderFormItem::class);
    }

    public function getNumberFullAttribute()
    {
        return \App\Services\Fiscal\FiscalIdentity::numberFull($this->prefix, $this->id);
    }

    public function driver()
    {
        return $this->belongsTo(Driver::class);
    }

    public function dispatcher()
    {
        return $this->belongsTo(Dispatcher::class);
    }
}
// ######## FIN MODALIDAD DE EMISIÓN FISCAL ########
