<?php

namespace Modules\Accounting\Domain;

use App\Support\Exact\Decimal as D;

final class MatchAmount
{
    public static function positive(mixed $input): array
    {
        if (!is_array($input) || count($input) !== 2 || !is_string($input['n'] ?? null) || !is_string($input['d'] ?? null) || !preg_match('/^[1-9][0-9]{0,127}$/D', $input['n']) || !preg_match('/^[1-9][0-9]{0,127}$/D', $input['d'])) { throw new ApiProblem('PAYMENT_MATCH_AMOUNT', 'Indica una fracción positiva con numerador y denominador enteros de texto de hasta 128 dígitos.'); }
        return D::fraction($input);
    }

    public static function bounded(mixed $value): array
    {
        $fraction = D::fraction($value);
        if (strlen(ltrim($fraction['n'], '-')) > 256 || strlen($fraction['d']) > 256) { throw new ApiProblem('PAYMENT_MATCH_PRECISION_LIMIT', 'La suma exacta supera 256 dígitos. No se redondeó ni registró la asociación.', 413); }
        return $fraction;
    }
}
