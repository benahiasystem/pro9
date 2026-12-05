<?php

namespace Modules\Accounting\Models;

use Brick\Math\BigDecimal;

final class FiscalRecord extends OwnedModel
{
    protected $casts = ['amounts_ves' => 'array', 'tax_components' => 'array', 'rule_snapshot' => 'array', 'event_date' => 'date:Y-m-d', 'version' => 'integer'];

    public const AMOUNT_FIELDS = ['base', 'vat', 'other_taxes', 'total'];

    public function projectedAmounts(): array
    {
        $credit = str_ends_with($this->kind, '_credit_note');
        $amounts = [];
        foreach (self::AMOUNT_FIELDS as $field) {
            $amount = BigDecimal::of($this->amounts_ves[$field] ?? '0');
            $amounts[$field] = (string) ($credit ? $amount->negated() : $amount);
        }
        if ($this->status === 'voided') {
            return ['amounts_ves_exact' => array_fill_keys(self::AMOUNT_FIELDS, '0'), 'voided_amounts_ves' => $amounts];
        }
        return ['amounts_ves_exact' => $amounts];
    }
}
