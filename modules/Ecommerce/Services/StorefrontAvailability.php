<?php

namespace Modules\Ecommerce\Services;

use App\Models\Tenant\User;

class StorefrontAvailability
{
    public function isEnabled(): bool
    {
        // Ecommerce availability is assigned through the tenant's first user.
        $firstUser = User::query()->withoutEagerLoads()->first();

        return $firstUser !== null && $firstUser->searchModule('ecommerce');
    }
}
