<?php

namespace Modules\Accounting\Models;

final class ReconciliationSchedule extends ReconciliationScheduleRecord
{
    protected $casts = ['version' => 'integer'];
}
