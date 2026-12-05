<?php

namespace Modules\Accounting\Models;

use Modules\Accounting\Support\ReconciliationScheduleClock;

/** Scheduler control timestamps use UTC even when SAB's app timezone differs. */
abstract class ReconciliationScheduleRecord extends OwnedModel
{
    public function freshTimestamp()
    {
        return ReconciliationScheduleClock::now();
    }

    protected function asDateTime($value)
    {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value)) {
            return \Illuminate\Support\Carbon::instance(ReconciliationScheduleClock::parse($value));
        }
        return parent::asDateTime($value);
    }
}
