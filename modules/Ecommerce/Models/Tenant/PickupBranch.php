<?php

namespace Modules\Ecommerce\Models\Tenant;

use App\Models\Tenant\ModelTenant;
use App\Models\Tenant\Establishment;

/**
 * Modelo para las sucursales de recojo en tienda del módulo Ecommerce.
 * Permite al cliente elegir un punto de recojo como alternativa al delivery.
 */
class PickupBranch extends ModelTenant
{
    protected $table = 'ecommerce_pickup_branches';

    protected $fillable = [
        'name',
        'address',
        'active',
        'establishment_id',
    ];

    protected $casts = [
        'active' => 'boolean',
    ];

    /**
     * Scope para obtener solo las sucursales activas
     */
    public function scopeActive($query)
    {
        return $query->where('active', true);
    }

    public function establishment()
    {
        return $this->belongsTo(Establishment::class, 'establishment_id');
    }

    /**
     * Retorna los campos públicos para el frontend
     */
    public function getCollectionData(): array
    {
        return [
            'id'      => $this->id,
            'name'    => $this->name,
            'address' => $this->address,
            'active'  => $this->active,
            'establishment_id' => $this->establishment_id,
            'establishment_name' => optional($this->establishment)->description,
        ];
    }
}
