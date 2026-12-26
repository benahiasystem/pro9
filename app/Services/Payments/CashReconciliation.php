<?php

namespace App\Services\Payments;

use App\Models\Tenant\Cash;
use App\Support\Exact\Decimal as D;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class CashReconciliation
{
    public static function expected(array $balances): array
    {
        return array_map(fn($row) => D::represent(D::readRequired($row, 'final_balance')), $balances);
    }

    public static function calculate(array $balances, array $input): array
    {
        $rules = ['reason' => ['nullable', 'string', 'max:500']];
        foreach (['counted', 'expected'] as $key) {
            $rules[$key] = ['required', 'array:VES,USD'];
            foreach (['VES', 'USD'] as $currency) {
                $rules["$key.$currency"] = ['required', 'string', 'regex:/^-?\d{1,18}(?:\.\d{1,12})?$/D'];
            }
        }
        Validator::make($input, $rules, [
            'required' => 'Ingrese ambos importes en VES y USD, incluso si son cero.',
            'regex' => 'Indique un importe decimal válido.',
            'array' => 'Solo se admiten VES y USD.',
        ])->validate();

        $counts = [];
        foreach (self::expected($balances) as $currency => $expected) {
            if (!D::of($input['expected'][$currency])->isEqualTo($expected)) {
                throw new ConflictHttpException('El efectivo esperado cambió. Revise los importes y vuelva a confirmar.');
            }
            $counted = D::of($input['counted'][$currency]);
            if ($counted->isNegative()) Classification::error("counted.$currency", 'El contado no puede ser negativo.');
            $difference = $counted->minus($expected);
            if (!$difference->isZero() && trim($input['reason'] ?? '') === '') {
                Classification::error('reason', 'Justifique la diferencia de efectivo antes de cerrar.');
            }
            $counts[$currency] = [
                'counted' => D::represent($counted),
                'difference' => D::input(D::represent($difference), "difference.$currency"),
            ];
        }
        return $counts;
    }

    public static function summary(Cash $cash, array $balances): array
    {
        $status = $cash->state ? 'Abierta' : 'Sin arqueo';
        $amounts = [];
        if ($cash->closing_origin === 'manual') {
            $status = 'Cuadrada';
            foreach ($balances as $currency => $balance) {
                $diff = D::readRequired($balance, 'difference');
                if (!$diff->isZero()) $status = 'Con diferencias';
                $amounts[$currency] = [
                    'expected' => D::represent(D::readRequired($balance, 'final_balance')),
                    'counted' => D::represent(D::readRequired($balance, 'counted')),
                    'difference' => D::represent($diff),
                    'status' => $diff->isZero() ? 'Cuadrada' : ($diff->isNegative() ? 'Faltante' : 'Sobrante'),
                ];
            }
        }
        return [
            'status' => $status, 'amounts' => $amounts,
            'origin' => $cash->closing_origin ?? ($cash->state ? null : 'historical'),
            'reason' => $cash->closing_reason, 'closed_by' => $cash->closed_by,
            'name' => $cash->closed_by_name, 'date' => $cash->date_closed, 'time' => $cash->time_closed,
        ];
    }
}
