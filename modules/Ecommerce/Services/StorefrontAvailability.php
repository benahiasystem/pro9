<?php

namespace Modules\Ecommerce\Services;

use App\Models\Tenant\User;

class StorefrontAvailability
{
    public function isEnabled(): bool
    {
        // El superadmin guarda la habilitación de la tienda en el usuario 1 del tenant.
        $owner = User::query()->withoutEagerLoads()->find(1);

        return $owner !== null && $owner->searchModule('ecommerce');
    }
}
