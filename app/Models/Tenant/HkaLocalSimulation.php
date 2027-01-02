<?php

namespace App\Models\Tenant;

final class HkaLocalSimulation extends ModelTenant
{
    protected $guarded = ['id'];

    protected $casts = [
        'payload' => 'array',
        'response' => 'array',
    ];
}
