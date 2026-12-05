<?php

namespace Modules\Accounting\Support;

final class SpreadsheetText
{
    public static function csv(string $value, bool $decimal = false): string
    {
        if ($decimal && preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D', $value)) { return $value; }
        return preg_match('/^(?:[\s\p{Z}]*[=+@\-\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]|[\t\r\n])/u', $value) ? "'" . $value : $value;
    }
}
