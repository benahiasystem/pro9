<?php

namespace Modules\Accounting\Models;

final class ReconciliationSchedulePartition extends ReconciliationScheduleRecord
{
    // Lease/retry are explicit UTC strings; parsing must not use SAB's app timezone.
    protected $casts = ['version' => 'integer', 'epoch' => 'integer', 'from_date' => 'date:Y-m-d', 'to_date' => 'date:Y-m-d', 'receipt' => 'array'];
}
