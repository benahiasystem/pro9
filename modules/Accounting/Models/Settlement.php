<?php

namespace Modules\Accounting\Models;

final class Settlement extends OwnedModel
{
    public const REFUNDS = ['refund_receivable', 'refund_payable'];
    public const BALANCE_ADJUSTMENTS = ['compensation', ...self::REFUNDS];
    public const DIRECTIONS = ['receipt', 'payment', ...self::BALANCE_ADJUSTMENTS];

    protected $casts = ['version' => 'integer'];
}
