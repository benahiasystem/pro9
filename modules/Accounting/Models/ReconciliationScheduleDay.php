<?php

namespace Modules\Accounting\Models;

final class ReconciliationScheduleDay extends ReconciliationScheduleRecord
{
    protected $casts = ['sequence' => 'integer', 'slot_date' => 'date:Y-m-d', 'definition' => 'array'];
}
