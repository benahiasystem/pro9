<?php

namespace Modules\Accounting\Models;

final class PurchaseClaimEvent extends OwnedModel
{
    protected $casts = ['sequence' => 'integer', 'reviewed_by' => 'integer', 'evidence' => 'array', 'request_payload' => 'array'];
}
