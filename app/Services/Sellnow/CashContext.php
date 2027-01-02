<?php

namespace App\Services\Sellnow;

use App\Models\Tenant\Cash;

/** Explicit, already-authorized cash for one VendeYa transaction only. */
final class CashContext
{
    private static ?Cash $cash = null;

    public static function current(): ?Cash
    {
        return self::$cash;
    }

    private static ?\Illuminate\Database\Connection $localInvoice = null;

    public static function localInvoice(): bool
    {
        return self::$localInvoice !== null && self::$localInvoice === \Illuminate\Support\Facades\DB::connection('tenant');
    }

    public static function run(Cash $cash, callable $callback, bool $localInvoice = false)
    {
        $previous = self::$cash;
        $previousInvoice = self::$localInvoice;
        self::$localInvoice = $localInvoice ? $cash->getConnection() : null;
        self::$cash = $cash;
        try {
            return $callback();
        } finally {
            self::$cash = $previous;
            self::$localInvoice = $previousInvoice;
        }
    }
}
