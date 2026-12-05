<?php

namespace Modules\Accounting\Domain;

final class OpenItemNature
{
    public const DEBT = 'debt';
    public const CREDIT = 'credit';
    public const ADVANCE = 'advance';
    public const VALUES = [self::DEBT, self::CREDIT, self::ADVANCE];

    public static function debit(string $side, string $nature): bool
    {
        return ($side === 'receivable') === ($nature === self::DEBT);
    }

    public static function label(string $nature): string
    {
        return match ($nature) {
            self::CREDIT => 'Saldo a favor',
            self::ADVANCE => 'Anticipo',
            default => 'Deuda',
        };
    }
}
