<?php

namespace Modules\Accounting\Models;

final class ReconciliationScheduleAuthorization extends ReconciliationScheduleRecord
{
    protected $casts = ['version_before' => 'integer', 'version_after' => 'integer', 'authorized_by' => 'integer', 'definition' => 'array', 'request_payload' => 'array', 'evidence' => 'array'];
}
