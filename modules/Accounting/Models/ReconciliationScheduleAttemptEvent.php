<?php

namespace Modules\Accounting\Models;

final class ReconciliationScheduleAttemptEvent extends ReconciliationScheduleRecord
{
    protected $casts = ['version_before' => 'integer', 'version_after' => 'integer', 'projection_before' => 'array', 'projection_after' => 'array', 'evidence' => 'array'];
}
