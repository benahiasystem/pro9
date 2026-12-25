<?php

namespace App\Support\Exact;

use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

// ######## INICIO CALCULOS EXACTOS SAB ########
/** Common exact receivables for screens, dashboards, accounting and exports. */
final class Receivables
{
    public const EXPORT_FIELDS = ['total','total_payable','total_payment','total_credit_notes','retention_amount',
        'guarantee_amount','refund_amount','total_to_pay','exact_balance','settlement_adjustment',
        'total_ves_equivalent','balance_ves_equivalent','arrears'];
    // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
    public static function invoiceKpiDataset(): ReportDataset
    {
        return self::dataset(['source_type'=>'document'], true, true);
    }
    // ######## FIN MONEDA DEL MEDIO DE COBRO ########
    public static function dataset(array $filters, bool $all = false, bool $documentKpiScope = false): ReportDataset
    {
        return ReadSnapshot::run(DB::connection('tenant'), function () use ($filters, $all, $documentKpiScope) {
            return new ReportDataset(self::rows($filters, self::settings(), Carbon::now(), $all, $documentKpiScope));
        });
    }

    public static function summaryForFilters(array $filters): array
    {
        return ReadSnapshot::run(DB::connection('tenant'), function () use ($filters) {
            return OutstandingSummary::summarize((function () use ($filters) {
                foreach (self::rows($filters, self::settings(), Carbon::now(), compactRows: true) as $row) {
                    yield $row['amounts'] + ['currency_type_id'=>$row['currency_type_id']];
                }
            })());
        });
    }

    private static function settings(): array
    {
        $raw = DB::connection('tenant')->table('configurations')->value('finances');
        return $raw ? JsonDecimals::decode($raw) : ['apply_arrears'=>false, 'arrears_amount'=>'0'];
    }

    /** Keep only IDs grouped by delay. Both passes see the same payments and due dates. */
    public static function page(array $filters, int $limit, int $page, string $path): array
    {
        if ($limit < 1 || $limit > 500 || $page < 1) throw new \InvalidArgumentException('Paginación fuera de rango.');
        return ReadSnapshot::run(DB::connection('tenant'), function () use ($filters, $limit, $page, $path) {
            $settings = self::settings();
            $now = Carbon::now();
            $groups = $buffer = [];
            // Reuse up to one batch of exact operands within this request only.
            $summary = OutstandingSummary::summarize((function () use ($filters, $settings, $now, &$groups, &$buffer) {
                foreach (self::rows($filters, $settings, $now, compactRows: true) as $row) {
                    $groups[$row['delay_payment']][$row['type']][] = $row['id'];
                    if (count($buffer) < 500) $buffer[$row['type'].':'.$row['id']] = [$row['amounts'], $row['last_payment']];
                    yield $row['amounts'] + ['currency_type_id'=>$row['currency_type_id']];
                }
            })());

            // Preserve the stable dataset order within each delay (documents, then sale notes, by ID).
            ksort($groups, SORT_NUMERIC);
            $skip = ($page - 1) * $limit;
            $selected = $keys = [];
            foreach ($groups as $types) {
                foreach ($types as $type => $group) {
                    if ($skip >= count($group)) {
                        $skip -= count($group);
                        continue;
                    }
                    foreach (array_slice($group, $skip, $limit - count($keys)) as $id) {
                        $key = $type.':'.$id;
                        $selected[$type][$id] = $buffer[$key] ?? null;
                        $keys[] = $key;
                    }
                    if (count($keys) === $limit) break 2;
                    $skip = 0;
                }
            }
            unset($groups, $buffer);
            $details = [];
            foreach (self::rows($filters, $settings, $now, selected: $selected) as $row) {
                $details[$row['report_key']] = $row;
            }
            $rows = array_map(static fn($key) => $details[$key], $keys);
            return [new LengthAwarePaginator($rows, $summary['count'], $limit, $page, ['path'=>$path]), $summary, $settings];
        });
    }

    private static function rows(array $filters, array $settings, Carbon $now, bool $all = false,
        bool $documentKpiScope = false, bool $compactRows = false, ?array $selected = null): \Generator
    {
        // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
        if ($documentKpiScope && (!$all || ($filters['source_type'] ?? null) !== 'document')) {
            throw new \InvalidArgumentException('El indicador requiere únicamente facturas y su alcance de usuario.');
        }
        // ######## FIN MONEDA DEL MEDIO DE COBRO ########
        if (isset($filters['source_type']) && !in_array($filters['source_type'],['document','sale_note'],true)) {
            throw new \InvalidArgumentException('Origen de cuenta por cobrar no soportado.');
        }
        $db = DB::connection('tenant');
        $user = auth()->user();
        if (!$user) throw new \Illuminate\Auth\AuthenticationException();
        foreach (['document'=>['documents','document_items','document_id'], 'sale_note'=>['sale_notes','sale_note_items','sale_note_id']] as $type=>[$table,$lineTable,$foreign]) {
            if (isset($filters['source_type']) && $filters['source_type'] !== $type) continue;
            if ($selected !== null && empty($selected[$type])) continue;
            $query = $db->table($table)->join('persons','persons.id','=',$table.'.customer_id')
                ->join('users','users.id','=',$table.'.user_id')
                ->whereIn($table.'.state_type_id',['01','03','05','07','13'])
                ->select(array_map(fn($field)=>$table.'.'.$field, ['id','total','total_payable','calculation_snapshot',
                    'currency_type_id','exchange_rate_sale']));
            if (!$compactRows) {
                $query->addSelect(array_map(fn($field)=>$table.'.'.$field, ['customer_id','user_id','series','number','date_of_issue','purchase_order']))
                    ->addSelect('persons.name as customer_name','users.name as username');
            }
            if ($type === 'document') $query->leftJoin('invoices','invoices.document_id','=','documents.id')
                ->whereIn('documents.document_type_id',['01','08'])->addSelect('invoices.date_of_due as due_at',
                    'documents.document_type_id','documents.control_number','documents.fiscal_emission_mode');
            else $query->where('sale_notes.total_canceled',false)->where(function ($scope) {
                $scope->where(function ($unconverted) { $unconverted->where('sale_notes.changed',false)->whereNull('sale_notes.document_id'); })
                    ->orWhereIn('sale_notes.document_id',DB::connection('tenant')->table('documents')->select('id')->whereIn('state_type_id',['09','11']));
            })->addSelect('sale_notes.due_date as due_at');
            // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
            if ($documentKpiScope) {
                $query->where('documents.document_type_id','01');
                if ($user->type !== 'admin') $query->where(fn($q)=>$q->where('documents.user_id',$user->id)->orWhere('documents.seller_id',$user->id));
            }
            // ######## FIN MONEDA DEL MEDIO DE COBRO ########
            if (!empty($filters['customer_id'])) $query->where($table.'.customer_id',$filters['customer_id']);
            if (!$all) {
                if ($user->type !== 'admin') $query->where($table.'.establishment_id',$user->establishment_id);
                elseif (empty($filters['stablishmentUnpaidAll'])) $query->where($table.'.establishment_id', $filters['establishment_id'] ?? $user->establishment_id);
                if ($user->type !== 'admin') $query->where($table.'.user_id',$user->id);
                elseif ($user->type === 'admin' && !empty($filters['user_id'])) $query->where($table.'.user_id',$filters['user_id']);
                foreach (['payment_method_type_id'] as $field) if (!empty($filters[$field])) $query->where($table.'.'.$field,$filters[$field]);
                if (isset($filters['purchase_order'])) $query->where($table.'.purchase_order',$filters['purchase_order']);
                [$start,$end] = self::dates($filters);
                $due = $type === 'document' ? 'invoices.date_of_due' : 'sale_notes.due_date';
                if ($start !== null) $query->whereBetween(($filters['date_type'] ?? '') === 'due' ? $due : $table.'.date_of_issue', [$start,$end]);
                if (($filters['estado'] ?? '') === 'vigente') $query->whereDate($due,'>=',$now->toDateString());
                elseif (($filters['estado'] ?? '') === 'vencido') $query->whereDate($due,'<',$now->toDateString());
                if (!empty($filters['web_platform_id'])) $query->whereExists(function ($q) use ($lineTable,$foreign,$table,$filters) {
                    $q->selectRaw('1')->from($lineTable)->join('items','items.id','=',$lineTable.'.item_id')
                        ->whereColumn($lineTable.'.'.$foreign,$table.'.id')->where('items.web_platform_id',$filters['web_platform_id']);
                });
            }
            if ($selected !== null) $query->whereIn($table.'.id', array_keys($selected[$type]));
            $last = 0;
            do {
                $batch = (clone $query)->where($table.'.id','>',$last)->orderBy($table.'.id')->limit(500)->get();
                if ($batch->isEmpty()) break;
                $ids = $batch->pluck('id')->all();
                $missing = $selected === null ? $ids : array_filter($ids, fn($id) => !isset($selected[$type][$id]));
                [$payments,$paymentDates] = $missing ? self::payments($db,$type,$missing) : [[], []];
                $credits = $retentions = $funds = $adjustments = $refunds = $guides = [];
                if ($type === 'document') {
                    // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
                    if ($missing) [$credits,$retentions,$funds,$adjustments,$refunds] = self::documentAdjustments($db,$missing);
                    // ######## FIN MONEDA DEL MEDIO DE COBRO ########
                    if (!$compactRows) {
                        foreach ($db->table('dispatches')->whereIn('reference_document_id',$ids)->lazyById(500) as $guide) {
                            $guides[$guide->reference_document_id][] = ['id'=>$guide->id,'external_id'=>$guide->external_id,
                                'number'=>\App\Services\Fiscal\FiscalIdentity::numberFull($guide->series,$guide->number),
                                'date_of_issue'=>Carbon::parse($guide->date_of_issue)->format('Y-m-d'),
                                'date_of_shipping'=>Carbon::parse($guide->date_of_shipping)->format('Y-m-d'),
                                'download_external_pdf'=>route('tenant.download.external_id',['model'=>'dispatch','type'=>'pdf','external_id'=>$guide->external_id])];
                        }
                    }
                }
                $platforms = [];
                if (!$compactRows) {
                    $platformQuery = $db->table($lineTable)->join('items','items.id','=',$lineTable.'.item_id')
                        ->join('web_platforms','web_platforms.id','=','items.web_platform_id')->whereIn($lineTable.'.'.$foreign,$ids)
                        ->select($lineTable.'.id',$lineTable.'.'.$foreign,'web_platforms.id as platform_id','web_platforms.name');
                    foreach ($platformQuery->lazyById(500,$lineTable.'.id','id') as $platform) {
                        $platforms[$platform->$foreign][$platform->platform_id] = ['id'=>$platform->platform_id,'name'=>$platform->name];
                    }
                }
                foreach ($batch as $row) {
                    $last = $row->id;
                    $id = $row->id;
                    if (isset($selected[$type][$id])) {
                        [$amounts, $lastPayment] = $selected[$type][$id];
                    } else {
                        $zero = Decimal::of(0);
                        $fund = Decimal::max(0,($funds[$id] ?? $zero)->minus($adjustments[$id] ?? $zero));
                        $amounts = self::amounts($row, $type, $payments[$id] ?? $zero, $credits[$id] ?? $zero,
                            $retentions[$id] ?? $zero, $fund, $refunds[$id] ?? $zero);
                        $lastPayment = $paymentDates[$id] ?? null;
                    }
                    if (!$amounts['total_to_pay']->isPositive()) continue;
                    if ($compactRows) {
                        yield ['id'=>$id, 'type'=>$type, 'currency_type_id'=>$row->currency_type_id,
                            'amounts'=>$amounts, 'last_payment'=>$lastPayment,
                            'delay_payment'=>self::delay($row, $now)];
                        continue;
                    }
                    $dto = self::detail($row, $type, $amounts, $lastPayment, $settings, $now);
                    $dto['guides'] = $guides[$id] ?? [];
                    $dto['web_platforms'] = array_values($platforms[$id] ?? []);
                    yield $dto;
                }
            } while (count($batch) === 500);
        }
    }

    public static function row($row, string $type, $paid, $credits, $retentions, $fund, $refunds, ?string $lastPayment, array $settings = []): array
    {
        return self::detail($row, $type, self::amounts($row, $type, $paid, $credits, $retentions, $fund, $refunds),
            $lastPayment, $settings, Carbon::now());
    }

    private static function amounts($row, string $type, $paid, $credits, $retentions, $fund, $refunds): array
    {
        $total = Decimal::readRequired($row,'total');
        $payable = isset($row->total_payable) ? Decimal::readRequired($row,'total_payable') : $total;
        if ($type !== 'document' || $row->document_type_id !== '01') { $credits = Decimal::of(0); $refunds = Decimal::of(0); }
        $balance = $payable->minus($credits)->minus($paid)->minus($retentions)->minus($fund)->plus($refunds)->simplified();
        return ['total'=>$total,'total_payable'=>$payable,'total_payment'=>Decimal::of($paid),'total_credit_notes'=>Decimal::of($credits),
            'retention_amount'=>Decimal::of($retentions),'guarantee_amount'=>Decimal::of($fund),'refund_amount'=>Decimal::of($refunds),
            'total_to_pay'=>$balance] + OutstandingSummary::equivalentValues($total,$balance,$row->currency_type_id,$row->exchange_rate_sale);
    }

    private static function delay($row, Carbon $now): int
    {
        if (empty($row->due_at)) return 0;
        $due = Carbon::parse($row->due_at);
        return $now->greaterThan($due) ? $now->diffInDays($due) : 0;
    }

    private static function detail($row, string $type, array $values, ?string $lastPayment, array $settings, Carbon $now): array
    {
        $total = $values['total'];
        $payable = $values['total_payable'];
        $balance = $values['total_to_pay'];
        $due = !empty($row->due_at) ? Carbon::parse($row->due_at) : null;
        $delay = $balance->isPositive() ? self::delay($row, $now) : 0;
        $arrears = !empty($settings['apply_arrears']) ? Decimal::of(Decimal::input($settings['arrears_amount'],'finances.arrears_amount'))->multipliedBy((string)$delay) : Decimal::of(0);
        $values += ['total_subtraction'=>$balance,'exact_balance'=>$balance->plus($total)->minus($payable),
            'settlement_adjustment'=>$payable->minus($total),'arrears'=>$arrears];
        $identity = \App\Services\Fiscal\FiscalIdentity::forDocument((new \App\Models\Tenant\Document())->setRawAttributes((array)$row));
        return array_merge([
            'id'=>$row->id,'report_key'=>$type.':'.$row->id,'type'=>$type,
            'document_type_id'=>$type === 'document' ? $row->document_type_id : null,
            'date_of_issue'=>Carbon::parse($row->date_of_issue)->format('d-m-Y'),'date_of_due'=>$due ? $due->format('d/m/Y') : null,
            'due_date_iso'=>$due ? $due->format('Y-m-d') : null,
            'date_payment_last'=>$lastPayment,'delay_payment'=>$delay,'customer_id'=>$row->customer_id,'customer_name'=>$row->customer_name,
            'difference_days'=>$due ? Carbon::parse($row->date_of_issue)->diffInDays($due) : null,
            'number_full'=>$identity['number_full'],'fiscal_identity'=>$type === 'document' ? $identity : null,
            'user_id'=>$row->user_id,'username'=>$row->username,'purchase_order'=>$row->purchase_order ?? null,
            'currency_type_id'=>$row->currency_type_id,'exchange_rate_sale'=>$row->exchange_rate_sale,
            'calculation_snapshot'=>Decimal::snapshot($values),
        ],Decimal::values($values));
    }

    // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
    /** Caller owns the consistent read; operands are loaded once per batch. */
    public static function balancesForDocuments($documents): array
    {
        $documents = collect($documents);
        $ids = $documents->pluck('id')->unique()->values()->all();
        if (!$ids) return [];
        if (count($ids) > 500) throw new \InvalidArgumentException('El lote de saldos excede 500 documentos.');
        $db = DB::connection('tenant');
        [$payments] = self::payments($db,'document',$ids);
        [$credits,$retentions,$funds,$adjustments,$refunds] = self::documentAdjustments($db,$ids);
        $balances = [];
        foreach ($documents as $document) {
            $id = $document->id;
            $zero = Decimal::of(0);
            if ($document->document_type_id === '07' || ($document->document_type_id === '08' && $document->isVoidedOrRejected())) {
                $balances[$id] = $zero;
                continue;
            }
            $total = $document->total_payable === null ? $document->exactValue('total') : $document->exactValue('total_payable');
            $fund = Decimal::max(0,($funds[$id] ?? $zero)->minus($adjustments[$id] ?? $zero));
            $balance = $total->minus($payments[$id] ?? $zero)->minus($retentions[$id] ?? $zero)->minus($fund);
            if ($document->document_type_id === '01') $balance = $balance->minus($credits[$id] ?? $zero)->plus($refunds[$id] ?? $zero);
            $balances[$id] = $balance->simplified();
        }
        return $balances;
    }

    private static function documentAdjustments($db, array $ids): array
    {
        $credits = [];
        $query = $db->table('documents as nc')->join('notes','notes.document_id','=','nc.id')
            ->whereIn('notes.affected_document_id',$ids)->where('nc.document_type_id','07')
            ->whereNotIn('nc.state_type_id',['09','11'])->select('nc.id','nc.total','nc.total_payable','nc.calculation_snapshot','notes.affected_document_id'); // notes.document_id is unique; no JSON equality is needed.
        foreach ($query->lazyById(500,'nc.id','id') as $row) {
            $id = $row->affected_document_id;
            $value = isset($row->total_payable) ? Decimal::readRequired($row,'total_payable') : Decimal::readRequired($row,'total');
            $credits[$id] = ($credits[$id] ?? Decimal::of(0))->plus($value)->simplified();
        }
        return [
            $credits,
            self::sums($db->table('document_received_retentions')->whereIn('document_id',$ids),'document_id','applied_amount'),
            self::sums($db->table('document_guarantee_funds')->whereIn('document_id',$ids),'document_id','amount'),
            self::sums($db->table('document_note_adjustments')->whereIn('affected_document_id',$ids)->where('kind','fund')->where('status','applied'),'affected_document_id','amount'),
            self::sums($db->table('document_note_refunds')->whereIn('affected_document_id',$ids)->where('component','principal')->whereNull('reversed_at'),'affected_document_id','amount'),
        ];
    }
    // ######## FIN MONEDA DEL MEDIO DE COBRO ########

    private static function sums($query, string $foreign, string $field): array
    {
        $sums = [];
        foreach ($query->select('id',$foreign,$field,'calculation_snapshot')->lazyById(500) as $row) {
            $id = $row->$foreign;
            $sums[$id] = ($sums[$id] ?? Decimal::of(0))->plus(Decimal::readRequired($row,$field))->simplified();
        }
        return $sums;
    }

    private static function payments($db, string $type, array $ids): array
    {
        $table = $type === 'document' ? 'document_payments' : 'sale_note_payments';
        $foreign = $type === 'document' ? 'document_id' : 'sale_note_id';
        $query = $db->table($table)->whereIn($foreign,$ids)->select('id',$foreign,'date_of_payment','payment','calculation_snapshot');
        if ($type === 'document') $query->whereNull('reversed_at');
        $sums = $dates = [];
        foreach ($query->lazyById(500) as $row) {
            $id = $row->$foreign;
            $sums[$id] = ($sums[$id] ?? Decimal::of(0))->plus(Decimal::readRequired($row,'payment'))->simplified();
            if (!isset($dates[$id]) || strcmp((string)$row->date_of_payment,$dates[$id]) > 0) $dates[$id] = (string)$row->date_of_payment;
        }
        return [$sums,$dates];
    }

    private static function dates(array $filters): array
    {
        switch ($filters['period'] ?? null) {
            case 'month': return [Carbon::parse($filters['month_start'].'-01')->format('Y-m-d'),Carbon::parse($filters['month_start'].'-01')->endOfMonth()->format('Y-m-d')];
            case 'between_months': return [Carbon::parse($filters['month_start'].'-01')->format('Y-m-d'),Carbon::parse($filters['month_end'].'-01')->endOfMonth()->format('Y-m-d')];
            case 'date': return [$filters['date_start'],$filters['date_start']];
            case 'between_dates':
            case 'last_week': return [$filters['date_start'],$filters['date_end']];
            default: return [null,null];
        }
    }
}
// ######## FIN CALCULOS EXACTOS SAB ########
