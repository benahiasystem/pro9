<?php

namespace App\Services\Payments;

use App\Models\Tenant\Cash;
use App\Support\Exact\{Decimal as D, ReadSnapshot};
use Modules\Finance\Models\GlobalPayment;
use Modules\Pos\Models\CashTransaction;

// ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
final class CashLedger
{
    public static function rows(Cash $cash): array
    {
        $rows = []; $seen = [];
        GlobalPayment::query()->where('cash_session_id', $cash->id)->with('payment')->orderBy('id')->chunkById(250, function ($payments) use (&$rows, &$seen) {
            Movement::preload($payments);
            foreach ($payments as $payment) {
                $row = Movement::row($payment);
                if ($row && !isset($seen[$row['source']])) { $rows[]=$row; $seen[$row['source']]=true; }
            }
        });
        return $rows;
    }

    public static function summarize(iterable $rows, array $opening): array
    {
        $result = [];
        foreach (['VES','USD'] as $currency) {
            $initial = D::of($opening[$currency] ?? '0'); $income=$egress=D::of(0);
            foreach ($rows as $row) {
                if ($row['opening'] || $row['currency_type_id'] !== $currency || $row['method']['collection_kind'] !== 'cash') continue;
                $amount = D::readRequired($row, 'amount');
                if ($row['direction'] === 'income') $income=$income->plus($amount); else $egress=$egress->plus($amount);
            }
            $final = $initial->plus($income)->minus($egress);
            $result[$currency] = ['currency_type_id'=>$currency,'beginning_balance'=>D::represent($initial),
                'income'=>D::represent($income),'egress'=>D::represent($egress),'final_balance'=>D::represent($final),
                'calculation_snapshot'=>D::snapshot(['beginning_balance'=>$initial,'income'=>$income,'egress'=>$egress,'final_balance'=>$final])];
        }
        return $result;
    }

    public static function report(Cash $cash): array
    {
        self::authorize($cash);
        return ReadSnapshot::run($cash->getConnection(), function () use ($cash) {
            $rows = self::rows($cash);
            if ($cash->closing_origin) {
                return ['rows'=>$rows, 'report_version'=>2] + self::closingData($cash);
            }
            $opening = $cash->getConnection()->table('cash_currency_balances')->where('cash_id', $cash->id)
                ->pluck('beginning_balance', 'currency_type_id')->all();
            $balances = self::summarize($rows, $opening);
            return ['rows'=>$rows, 'balances_by_currency'=>$balances, 'report_version'=>2,
                'reconciliation'=>CashReconciliation::summary($cash, $balances)];
        });
    }

    public static function open(Cash $cash, array $input): void
    {
        $db = $cash->getConnection();
        $cash = Cash::query()->whereKey($cash->id)->lockForUpdate()->firstOrFail();
        if (!(bool)$cash->state) Classification::error('cash', 'La caja está cerrada.');
        if ($db->table('cash_currency_balances')->where('cash_id',$cash->id)->exists()) {
            $saved=$db->table('cash_currency_balances')->where('cash_id',$cash->id)->pluck('beginning_balance','currency_type_id');
            foreach (['VES','USD'] as $currency) {
                if (!isset($input['opening_balances'][$currency]) && ($currency !== 'VES' || !isset($input['beginning_balance']))) continue;
                $value=$input['opening_balances'][$currency] ?? $input['beginning_balance'];
                if (!D::of($value)->isEqualTo($saved[$currency])) Classification::error('opening_balances','La apertura registrada no se modifica; registre un movimiento de ajuste.');
            }
            return;
        }
        // ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
        // Resolve every positive opening before writing either balance.
        $openings = [];
        foreach (['VES','USD'] as $currency) {
            $value=D::input($input['opening_balances'][$currency] ?? ($currency === 'VES' ? ($input['beginning_balance'] ?? '0') : '0'), 'opening_balances.'.$currency);
            if (D::of($value)->isNegative()) Classification::error('opening_balances.'.$currency, 'El saldo inicial no puede ser negativo.');
            $openings[$currency] = ['value'=>$value, 'method'=>D::of($value)->isPositive() ? Classification::defaultCashMethod($currency) : null];
        }
        foreach ($openings as $currency=>$opening) {
            $value = $opening['value'];
            $balance=self::summarize([],[$currency=>$value])[$currency];
            $db->table('cash_currency_balances')->insert(['cash_id'=>$cash->id]+array_merge($balance,['calculation_snapshot'=>json_encode($balance['calculation_snapshot'],JSON_THROW_ON_ERROR)]));
            if (!D::of($value)->isPositive()) continue;
            $transaction=CashTransaction::create(['cash_id'=>$cash->id, 'currency_type_id'=>$currency,
                'date'=>$cash->date_opening, 'description'=>'Saldo inicial '.$currency, 'payment_method_type_id'=>$opening['method']->id,'payment'=>$value]);
            $transaction->global_payment()->create(['destination_type'=>Cash::class,'destination_id'=>$cash->id,
                'user_id'=>$cash->user_id,'fiscal_environment'=>\App\Models\Tenant\Company::active()->fiscal_environment]);
        }
        // ######## FIN CLASIFICACION DE COBROS Y CAJA ########
    }

    public static function checkTables(Cash $cash): void
    {
        if ($cash->state && \Modules\Restaurant\Models\RestaurantTable::where('status', 'notavailable')->exists()) {
            throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException('No se puede cerrar la caja mientras haya mesas abiertas.');
        }
    }

    public static function close(Cash $cash, array $input): array
    {
        return self::finish($cash, $input);
    }

    /** Only a new turn created inside the import transaction can skip counting. */
    public static function closeImport(Cash $cash): array
    {
        if (!$cash->wasRecentlyCreated || !$cash->apply_restaurant || !$cash->getConnection()->transactionLevel()) {
            Classification::error('cash', 'El turno no pertenece a una importación.');
        }
        return self::finish($cash, null);
    }

    private static function closingData(Cash $cash): array
    {
        $rows = $cash->getConnection()->table('cash_currency_balances')->where('cash_id', $cash->id)->orderByDesc('currency_type_id')->get();
        $balances = [];
        foreach ($rows as $row) {
            $balance = (array) $row;
            unset($balance['cash_id']);
            $balance['calculation_snapshot'] = json_decode($row->calculation_snapshot, true, 512, JSON_THROW_ON_ERROR);
            foreach (['beginning_balance', 'income', 'egress', 'final_balance', 'counted', 'difference'] as $field) {
                if (isset($balance[$field])) $balance[$field] = D::represent(D::readRequired($balance, $field));
            }
            $balances[$row->currency_type_id] = $balance;
        }
        // Preserve the balance contract. Physical counts are reported separately.
        $reconciliation = CashReconciliation::summary($cash, $balances);
        foreach (array_keys($balances) as $currency) {
            unset($balances[$currency]['counted'], $balances[$currency]['difference']);
        }
        return ['balances_by_currency'=>$balances, 'reconciliation'=>$reconciliation];
    }

    private static function finish(Cash $cash, ?array $manual): array
    {
        $result = $cash->getConnection()->transaction(function () use ($cash, $manual) {
            $cash = Cash::query()->whereKey($cash->id)->lockForUpdate()->firstOrFail();
            self::authorize($cash);
            if (!$cash->state) {
                $responsible = $cash->closed_by_name ? ' por '.$cash->closed_by_name : '';
                return ['success'=>true, 'already_closed'=>true, 'message'=>"La caja ya estaba cerrada$responsible. Se conserva el cierre original."] + self::closingData($cash);
            }
            if ($manual !== null) self::checkTables($cash);
            $table = $cash->getConnection()->table('cash_currency_balances')->where('cash_id', $cash->id);
            $opening = $table->pluck('beginning_balance', 'currency_type_id')->all();
            $balances = self::summarize(self::rows($cash), $opening);
            $counts = $manual === null ? [] : CashReconciliation::calculate($balances, $manual);
            foreach ($balances as $currency => $balance) {
                $values = $balance + ($counts[$currency] ?? []);
                $values['calculation_snapshot'] = json_encode($balance['calculation_snapshot'], JSON_THROW_ON_ERROR);
                $cash->getConnection()->table('cash_currency_balances')->updateOrInsert(
                    ['cash_id'=>$cash->id, 'currency_type_id'=>$currency], $values
                );
            }
            $cash->setExactValues(['beginning_balance'=>D::readRequired($balances['VES'],'beginning_balance'),
                'income'=>D::readRequired($balances['VES'],'income')->minus(D::readRequired($balances['VES'],'egress')),
                'final_balance'=>D::readRequired($balances['VES'],'final_balance')]);
            $cash->closing_origin = $manual === null ? 'import' : 'manual';
            $cash->closed_by = auth()->id();
            $cash->closed_by_name = auth()->user()?->name;
            $cash->closing_reason = $manual === null ? null : trim($manual['reason'] ?? '');
            $cash->state = false;
            $cash->date_closed = date('Y-m-d');
            $cash->time_closed = date('H:i:s');
            $cash->save();
            return ['success'=>true, 'message'=>'Caja cerrada con éxito']
                + self::closingData($cash);
        });
        $cash->refresh();
        return $result;
    }

    public static function authorizeReports(): void
    {
        $user = auth()->user();
        abort_unless($user && ($user->type === 'admin' || ($user->type === 'seller'
            && $user->searchLevel('cash')
            && \App\Models\Tenant\Configuration::AvailableReportSeller()?->available_cash_report_seller)), 403);
    }

    public static function authorize(Cash $cash): void
    {
        $user=auth()->user();
        if ($user && $user->type !== 'admin' && (string)$cash->user_id !== (string)auth()->id()) {
            throw new \Illuminate\Auth\Access\AuthorizationException('No puede acceder a la caja de otro usuario.');
        }
    }
}
// ######## FIN CLASIFICACION DE COBROS Y CAJA ########
