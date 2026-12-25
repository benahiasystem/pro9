<?php

namespace App\Support\Exact;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

// ######## INICIO CALCULOS EXACTOS SAB ########
final class Payables
{
    public static function dataset(array $filters, bool $unfiltered = false): ReportDataset
    {
        return ReadSnapshot::run(DB::connection('tenant'), function () use ($filters, $unfiltered) {
            return new ReportDataset((function () use ($filters, $unfiltered) {
                foreach (self::operands($filters, $unfiltered) as [$row, $type, $paid, $lastPayment]) {
                    yield self::row($row, $type, $paid, $lastPayment);
                }
            })());
        });
    }

    /** The source order is already the display order. Only format the requested positive balances. */
    public static function page(array $filters, int $perPage, int $page): array
    {
        if ($perPage < 1 || $perPage > 500 || $page < 1) throw new \InvalidArgumentException('Paginación fuera de rango.');
        return self::collectPage($filters, $perPage, $page);
    }

    public static function summaryForFilters(array $filters): array
    {
        return self::collectPage($filters, 0, 1)['summary'];
    }

    private static function collectPage(array $filters, int $perPage, int $page): array
    {
        return ReadSnapshot::run(DB::connection('tenant'), function () use ($filters, $perPage, $page) {
            $records = [];
            $offset = ($page - 1) * $perPage;
            $summary = self::summary((function () use ($filters, $offset, $perPage, &$records) {
                $position = 0;
                foreach (self::operands($filters) as [$row, $type, $paid, $lastPayment]) {
                    $values = self::amounts($row, $paid);
                    $rate = \App\Services\ExchangeRates\ExchangeRateMath::rate($row->exchange_rate_sale);
                    if (!$values['total_to_pay']->isPositive()) continue;
                    if ($position++ >= $offset && count($records) < $perPage) {
                        $records[] = self::detail($row, $type, $values, $lastPayment, $rate);
                    }
                    yield $values + ['currency_type_id'=>$row->currency_type_id];
                }
            })());
            return ['records'=>$records, 'summary'=>$summary,
                'meta'=>['current_page'=>$page, 'per_page'=>$perPage, 'total'=>$summary['count']]];
        });
    }

    private static function operands(array $filters, bool $unfiltered = false): \Generator
    {
        $db = DB::connection('tenant');
        $user = auth()->user();
        if (!$user) throw new \Illuminate\Auth\AuthenticationException();
        $sources = [['purchases','purchase_payments','purchase_id','purchase'], ['expenses','expense_payments','expense_id','expense']];
        if (!empty($filters['withBankLoan'])) $sources[] = ['bank_loans','bank_loan_payments','bank_loan_id','bank_loans'];
        [$start, $end] = self::dates($filters);
        foreach ($sources as [$table, $paymentTable, $foreign, $type]) {
            $query = $db->table($table)->whereIn($table.'.state_type_id', ['01','03','05','07','13'])->select($table.'.*');
            if ($table === 'purchases') {
                $query->select(array_map(fn($field) => 'purchases.'.$field, ['id','user_id','supplier_id','date_of_issue',
                    'date_of_due','series','number','currency_type_id','exchange_rate_sale','total','total_payable','calculation_snapshot']));
            }
            if ($user->type !== 'admin') {
                $query->where($table.'.user_id',$user->id)->where($table.'.establishment_id',$user->establishment_id);
            } elseif (!$unfiltered) {
                if (!empty($filters['user'])) $query->where($table.'.user_id',(int)$filters['user']);
                if (empty($filters['stablishmentTopaidAll']) && !empty($filters['establishment_id'])) $query->where($table.'.establishment_id',$filters['establishment_id']);
            }
            if ($table === 'bank_loans') {
                $query->join('bank_accounts', 'bank_accounts.id', '=', 'bank_loans.bank_account_id')
                    ->join('banks', 'banks.id', '=', 'bank_loans.bank_id')
                    ->addSelect('banks.description as bank_name', 'bank_accounts.description as bank_account_name', 'bank_accounts.id as supplier_id');
            } else {
                $query->join('persons', 'persons.id', '=', $table.'.supplier_id')->addSelect('persons.name as supplier_name')
                    ->leftJoin('users', 'users.id', '=', $table.'.user_id')->addSelect('users.name as creator_name');
                if ($table === 'purchases') $query->whereIn('purchases.document_type_id', ['01','GU75','NE76']);
                if (!empty($filters['supplier_id'])) $query->where($table.'.supplier_id', $filters['supplier_id']);
            }
            if ($start !== null) $query->whereBetween($table.'.date_of_issue', [$start, $end]);
            $lastId = 0;
            $paymentColumns = $db->getSchemaBuilder()->getColumnListing($paymentTable);
            do {
                $batch = (clone $query)->where($table.'.id', '>', $lastId)->orderBy($table.'.id')->limit(500)->get();
                if ($batch->isEmpty()) break;
                $ids = $batch->pluck('id')->all();
                $paymentQuery = $db->table($paymentTable)->whereIn($foreign, $ids)->orderBy('id');
                $fields = ['id', $foreign, 'payment', 'date_of_payment'];
                if (in_array('calculation_snapshot', $paymentColumns, true)) $fields[] = 'calculation_snapshot';
                $paymentQuery->select($fields);
                if (in_array('reverted_at', $paymentColumns, true)) $paymentQuery->whereNull('reverted_at');
                $paid = []; $lastPayment = [];
                foreach ($paymentQuery->lazyById(500) as $payment) {
                    $id = $payment->$foreign;
                    $paid[$id] = ($paid[$id] ?? Decimal::of(0))->plus(Decimal::readRequired($payment, 'payment'))->simplified();
                    $date = (string)$payment->date_of_payment;
                    if (!isset($lastPayment[$id]) || strcmp($date, $lastPayment[$id]) > 0) $lastPayment[$id] = $date;
                }
                foreach ($batch as $row) {
                    $lastId = $row->id;
                    yield [$row, $type, $paid[$row->id] ?? Decimal::of(0), $lastPayment[$row->id] ?? null];
                }
            } while (count($batch) === 500);
        }
    }

    public static function row($record, string $type, $paid, ?string $lastPayment): array
    {
        $row = (object)(is_array($record) ? $record : get_object_vars($record));
        return self::detail($row, $type, self::amounts($record, $paid), $lastPayment,
            \App\Services\ExchangeRates\ExchangeRateMath::rate($row->exchange_rate_sale));
    }

    private static function amounts($record, $paid): array
    {
        $row = (object)$record;
        $total = Decimal::readRequired($record, 'total');
        $paid = Decimal::of($paid);
        $payable = isset($row->total_payable) ? Decimal::readRequired($record, 'total_payable') : Decimal::of(Decimal::represent($total, 2));
        $balance = $payable->minus($paid)->simplified();
        $values = ['total'=>$total, 'total_payable'=>$payable, 'total_payment'=>$paid, 'total_to_pay'=>$balance,
            'total_subtraction'=>$paid->minus($payable), 'exact_balance'=>$total->minus($paid), 'settlement_adjustment'=>$payable->minus($total)];
        return array_merge($values, OutstandingSummary::equivalentValues($total,$balance,$row->currency_type_id,$row->exchange_rate_sale));
    }

    private static function detail($row, string $type, array $values, ?string $lastPayment, string $rate): array
    {
        $balance = $values['total_to_pay'];
        $due = !empty($row->date_of_due) ? Carbon::parse($row->date_of_due) : null;
        return array_merge([
            'id'=>$row->id, 'report_key'=>$type.':'.$row->id, 'user_id'=>$row->user_id ?? null,
            'date_of_issue'=>Carbon::parse($row->date_of_issue)->format('Y/m/d'),
            'date_of_due'=>$due ? $due->format('Y/m/d') : null,
            'supplier_id'=>$row->supplier_id,
            'creator_name'=>$row->creator_name ?? '',
            'supplier_name'=>$type === 'bank_loans' ? $row->bank_name.' - '.$row->bank_account_name : $row->supplier_name,
            'number_full'=>$type === 'purchase' ? $row->series.'-'.$row->number : $row->number,
            'type'=>$type, 'date_payment_last'=>$lastPayment ? Carbon::parse($lastPayment)->format('Y-m-d') : null,
            'delay_payment'=>$balance->isPositive() && $due && Carbon::now()->greaterThan($due) ? Carbon::now()->diffInDays($due) : null,
            'currency_type_id'=>$row->currency_type_id,
            'exchange_rate_sale'=>$rate,
            'calculation_snapshot'=>Decimal::snapshot($values),
        ], Decimal::values($values));
    }

    public static function summary(iterable $rows): array
    {
        return OutstandingSummary::summarize($rows);
    }

    private static function dates(array $filters): array
    {
        switch ($filters['period'] ?? null) {
            case 'month': return [Carbon::parse($filters['month_start'].'-01')->format('Y-m-d'), Carbon::parse($filters['month_start'].'-01')->endOfMonth()->format('Y-m-d')];
            case 'between_months': return [Carbon::parse($filters['month_start'].'-01')->format('Y-m-d'), Carbon::parse($filters['month_end'].'-01')->endOfMonth()->format('Y-m-d')];
            case 'date': return [$filters['date_start'], $filters['date_start']];
            case 'between_dates': return [$filters['date_start'], $filters['date_end']];
            default: return [null, null];
        }
    }
}
// ######## FIN CALCULOS EXACTOS SAB ########
