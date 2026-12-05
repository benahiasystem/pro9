<?php

namespace Modules\Accounting\Models;

final class ReconciliationRun extends OwnedModel
{
    protected $casts = ['manifest' => 'array', 'captured_at' => 'datetime', 'sequence' => 'integer', 'created_by' => 'integer', 'record_count' => 'integer', 'page_count' => 'integer', 'difference_count' => 'integer'];

    public function getCapturedAtAttribute($value): \Carbon\CarbonImmutable
    {
        // Both legacy manual cuts and scheduled cuts store this business fact
        // as Caracas DATETIME; a worker's PHP timezone must not reinterpret it.
        $time = \Carbon\CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $value, 'America/Caracas');
        if (!$time || $time->format('Y-m-d H:i:s') !== $value) { throw new \UnexpectedValueException('La captura no conserva una fecha local válida.'); }
        return $time;
    }
}
