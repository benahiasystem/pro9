<?php

namespace Modules\Accounting\Models;

/** Private review carrier, never a received invoice or financial document. */
final class PurchaseClaimCase extends OwnedModel
{
    protected $casts = ['version' => 'integer', 'created_by' => 'integer', 'observation' => 'array'];
}
