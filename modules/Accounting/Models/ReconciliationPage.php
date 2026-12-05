<?php

namespace Modules\Accounting\Models;

final class ReconciliationPage extends OwnedModel
{
    protected $casts = ['records' => 'array', 'page_number' => 'integer', 'record_count' => 'integer'];
}
