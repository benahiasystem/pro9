<?php

namespace Modules\Accounting\Models;

/** Internal tenant-wide mutex/projection. Never expose this model as an API resource. */
final class PurchaseClaimHead extends \Illuminate\Database\Eloquent\Model
{
    use \Illuminate\Database\Eloquent\Concerns\HasUuids;
    use \App\Tenancy\Traits\UsesTenantConnection;
    protected $table = 'accounting_purchase_claim_heads';
    protected $guarded = [];
    protected $casts = ['version' => 'integer'];
}
