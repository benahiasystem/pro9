<?php

namespace App\Support\Exact;

use App\Models\Tenant\Configuration;

final class PriceDisplay
{
    public static function precision(): int
    {
        return Configuration::first()?->priceDisplayDecimals() ?? 2;
    }

    public static function forField($record, string $field, int $precision): string
    {
        return Decimal::format(Decimal::read($record, $field), $precision);
    }
}
