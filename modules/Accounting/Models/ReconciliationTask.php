<?php

namespace Modules\Accounting\Models;

final class ReconciliationTask extends OwnedModel
{
    protected $casts = ['page_number' => 'integer', 'version' => 'integer', 'reviewed_by' => 'integer', 'reviewed_at' => 'datetime'];
}
