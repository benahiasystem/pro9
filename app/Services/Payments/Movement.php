<?php

namespace App\Services\Payments;

use App\Models\Tenant\{Cash, BankAccount, DocumentPayment, DocumentNoteRefund, DocumentChangeDisbursement, PaymentMethodType, SaleNoteChangeDisbursement, SaleNotePayment};
use App\Support\Exact\Decimal as D;
use Modules\Expense\Models\ExpensePayment;
use Modules\Finance\Models\GlobalPayment;
use Modules\Finance\Models\PaymentCommission;
use Modules\Pos\Models\CashTransaction;

// ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
/** One adapter for actual money. Documentary allocation is never a cash receipt. */
final class Movement
{
    /** Remove dependent commission records only when demo documents are deleted. */
    public static function deleteCommissionForDemo(GlobalPayment $source): void
    {
        $db = $source->getConnection();
        $ids = $db->table('payment_commissions')->where('source_global_payment_id', $source->id)->pluck('id');
        if ($ids->isEmpty()) return;
        $db->table('global_payments')->where('payment_type', PaymentCommission::class)->whereIn('payment_id', $ids)->delete();
        $db->table('payment_commissions')->whereIn('id', $ids)->delete();
    }

    public static function createCommission(GlobalPayment $global): void
    {
        $context = $global->report_context;
        if ($global->payment instanceof PaymentCommission || ($context['direction'] ?? null) !== 'income'
            || ($context['method']['collection_kind'] ?? null) !== 'account'
            || ($context['method']['catalog'] ?? null) !== 'payment_method_types') return;
        $row = self::row($global);
        if (!$row) return;
        $calculation = BankCommission::calculate(D::readRequired($row, 'amount'),
            $context['method']['commission_percentage'] ?? null, $context['method']['minimum_commission'] ?? null);
        if (D::of($calculation['amount'])->isZero()) return;
        $commission = new PaymentCommission([
            'source_global_payment_id' => $global->id,
            'currency_type_id' => $row['currency_type_id'],
            'date_of_payment' => $row['date'],
            'amount' => $calculation['amount'],
        ]);
        $commission->calculation_snapshot = $calculation['calculation_snapshot'];
        $commission->save();
        $commission->setRelation('sourceMovement', $global);
        $movement = $commission->global_payment()->make([
            'destination_id' => $global->destination_id, 'destination_type' => $global->destination_type,
            'user_id' => $global->user_id, 'fiscal_environment' => $global->fiscal_environment,
        ]);
        $movement->setRelation('payment', $commission);
        $movement->save();
    }

    public static function preload($payments): void
    {
        $payments->pluck('payment')->filter()->groupBy(fn($model)=>get_class($model))->each(function($models) {
            $models=new \Illuminate\Database\Eloquent\Collection($models->all());
            $first=$models->first();
            if ($first instanceof PaymentCommission) {
                $models->loadMissing('sourceMovement.payment');
                return;
            }
            if ($first instanceof DocumentChangeDisbursement) $models->loadMissing('document_payment');
            $relation=$first instanceof CashTransaction ? 'cash' : 'associated_record_payment';
            if ($first instanceof \Modules\Hotel\Models\HotelRentItemPayment) $relation.='.hotel_rent';
            if (method_exists($first,explode('.',$relation)[0])) $models->loadMissing($relation);
        });
    }

    public static function beforeSourceChange($source, bool $deleting = false): void
    {
        if (!method_exists($source,'global_payment') || $source instanceof CashTransaction) return;
        if (!$source->getConnection()->getSchemaBuilder()->hasTable('global_payments')) return;
        $transactional=$source->getConnection()->transactionLevel() > 0;
        if ($transactional) {
            // Match the association lock order and observe movements committed after an earlier snapshot.
            $source->newQuery()->withoutEagerLoads()->whereKey($source->getKey())->lockForUpdate()->firstOrFail();
        }
        $globalQuery=$source->global_payment();
        if ($transactional) $globalQuery->lockForUpdate();
        $global=$globalQuery->first();
        if ($deleting && $source instanceof \App\Models\Tenant\SaleNotePayment
            && DocumentPayment::where('payment_method_snapshot->receipt_origin->type',\App\Models\Tenant\SaleNotePayment::class)->where('payment_method_snapshot->receipt_origin->id',(string)$source->id)->whereNull('reversed_at')->lockForUpdate()->get(['id'])->isNotEmpty()) Classification::error('payment','El cobro fue reutilizado en una factura y no puede revertirse desde la nota de venta.');
        // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
        if ($deleting && $source instanceof \App\Models\Tenant\SaleNotePayment
            && \Modules\Hotel\Models\HotelRentItemPayment::where('source_sale_note_payment_id', $source->id)->lockForUpdate()->get(['id'])->isNotEmpty()) {
            Classification::error('payment', 'El cobro está vinculado a un alojamiento y no puede eliminarse desde la nota de venta.');
        }
        // ######## FIN MONEDA DEL MEDIO DE COBRO ########
        if (!$global || ($global->report_context['version'] ?? null) !== 2) {
            if (!$deleting && $source instanceof \App\Models\Tenant\SaleNotePayment
                && !empty($source->getOriginal('payment_method_snapshot')['receipt_origin'])
                && $source->isDirty(['payment','payment_method_type_id','currency_type_id','exchange_rate','original_amount',
                    'date_of_payment','reference','sale_note_id','payment_method_snapshot','calculation_snapshot'])) {
                Classification::error('payment','La aplicación de un cobro registrado es inmutable; elimínela y vuelva a aplicarla.');
            }
            return;
        }
        if ($deleting && $source instanceof \Modules\Sale\Models\QuotationPayment) {
            QuotationReceipt::assertUnused($source);
        }
        if ($deleting && $source instanceof \Modules\Sale\Models\TechnicalServicePayment) {
            CommercialSourceReceipt::assertUnused($source, 'technical_service');
        }
        if (!$deleting) {
            if ($source->isDirty(['payment','payment_method_type_id','expense_method_type_id','currency_type_id','exchange_rate','original_amount','tax_amount','date_of_payment','reference','payment_method_snapshot','calculation_snapshot',
                'document_id','sale_note_id','purchase_id','expense_id','income_id','quotation_id','contract_id','technical_service_id','hotel_rent_item_id','bank_loan_id',
                'amount','date_of_movement','destiny_id','destiny_type','origin_id','origin_type'])) Classification::error('payment','Revierta el cobro y registre uno nuevo para modificar importes, moneda, medio o fecha.');
            return;
        }
        $movements = [$global];
        if ($source instanceof SaleNotePayment && ($source->calculation_snapshot['cash_change_disbursement'] ?? false)) {
            $change = $source->change_disbursement_movement()->lockForUpdate()->first();
            if ($change) $movements[] = $change;
            if (isset($source->calculation_snapshot['change_plan'])) {
                $ids = $source->change_disbursements()->lockForUpdate()->pluck('id');
                foreach (GlobalPayment::where('payment_type', \App\Models\Tenant\SaleNoteChangeLine::class)
                    ->whereIn('payment_id', $ids)->lockForUpdate()->get() as $line) {
                    $movements[] = $line;
                }
            }
        }
        foreach ($movements as $movement) {
            $context = $movement->report_context;
            $context['reversal'] = ['date'=>date('Y-m-d H:i:s'),'user_id'=>auth()->id(),'reason'=>'Eliminación del registro comercial',
                'amounts'=>self::row($movement)['calculation_snapshot'] ?? null];
            $source->getConnection()->table('global_payments')->where('id',$movement->id)
                ->update(['report_context'=>json_encode($context,JSON_THROW_ON_ERROR)]);
        }
    }

    public static function capture(GlobalPayment $global): void
    {
        $db = $global->getConnection();
        if ($db->transactionLevel() === 0) throw new \LogicException('El movimiento financiero requiere una transacción.');
        $source = $global->payment;
        if (!$source) Classification::error('payment', 'No existe el pago del movimiento financiero.');
        if ($source instanceof PaymentCommission) {
            $origin = $source->sourceMovement;
            if (!$origin || $origin->destination_type !== BankAccount::class
                || $global->destination_type !== $origin->destination_type || (string)$global->destination_id !== (string)$origin->destination_id) {
                Classification::error('payment', 'La comisión requiere el movimiento bancario original.');
            }
            $context = $origin->report_context;
            unset($context['commercial_origin']);
            $context['direction'] = 'egress';
            $context['method']['description'] = 'Comisión bancaria · '.$context['method']['description'];
            $context['commission_source_id'] = $origin->id;
            $global->cash_session_id = $origin->cash_session_id;
            $global->report_context = $context;
            return;
        }
        if ($source instanceof DocumentPayment && ($source->receipt_parent_id || !empty($source->payment_method_snapshot['receipt_origin']))) Classification::error('payment', 'Un recibo derivado no representa otra recepción de dinero.');
        if ($source instanceof \App\Models\Tenant\SaleNotePayment && !empty($source->payment_method_snapshot['receipt_origin'])) {
            Classification::error('payment', 'Una aplicación de un cobro previo no representa otra recepción de dinero.');
        }
        if ($source instanceof \App\Models\Tenant\TransferAccountPayment) { self::captureTransfer($global,$source); return; }
        $opening = $source instanceof CashTransaction;
        $parent = $opening ? $source->cash : ($source->associated_record_payment ?? $source);
        if ($source instanceof \Modules\Hotel\Models\HotelRentItemPayment) $parent=$parent->hotel_rent;
        $currency = $source->currency_type_id ?? ($source instanceof \Modules\Hotel\Models\HotelRentItemPayment ? $parent->getDefaultCurrency() : $parent->currency_type_id);
        if (!in_array($currency, ['VES','USD'], true)) Classification::error('currency_type_id', 'El movimiento debe identificar su moneda recibida VES/USD.');
        // Use a current locking read even if a relation was previously loaded in an older transaction snapshot.
        $method = $opening ? null : ($source instanceof ExpensePayment ? $source->expense_method_type
            : ($global->relationLoaded('lockedReceiptMethods')
                ? $global->getRelation('lockedReceiptMethods')->find($db, $source->payment_method_type_id)
                : PaymentMethodType::query()->lockForUpdate()->find($source->payment_method_type_id)));
        if (!$opening && !$method) Classification::error('payment_method_type_id', 'El movimiento requiere un medio de pago clasificado.');
        $classification = $opening
            ? ['catalog'=>'cash_transactions', 'id'=>(string)$source->payment_method_type_id, 'description'=>'Saldo inicial '.$currency,
                'collection_kind'=>'cash', 'currency_type_id'=>$currency, 'cash_currency_type_id'=>$currency, 'is_cash'=>true, 'is_credit'=>false]
            : Classification::snapshot($method, $source instanceof ExpensePayment ? 'expense_method_types' : 'payment_method_types');
        $kind = $classification['collection_kind'];
        if (!in_array($kind, ['cash','account'], true)) Classification::error('payment_method_type_id', 'Crédito y medios sin clasificar no registran dinero recibido.');
        if ($source instanceof \Modules\Expense\Models\BankLoanPayment && $kind !== 'account') Classification::error('payment_method_type_id', 'El pago del préstamo requiere un medio bancario.');
        if ($method instanceof PaymentMethodType && !$method->is_active) Classification::error('payment_method_type_id', 'El medio de pago está inactivo.');
        // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
        // This contract governs receipts; supplier payments, loan disbursements
        // and refunds retain their own accounting and historical currency rules.
        $isReceipt = !in_array($source->getTable(), ['purchase_payments', 'purchase_settlement_payments', 'bank_loan_payments', 'document_note_refunds'], true);
        if ($method instanceof PaymentMethodType && $isReceipt) {
            MethodCurrency::assertMatches((string) $method->currency_type_id, $currency);
            MethodCurrency::assertActiveCurrencies($db, [$currency]);
        }
        // ######## FIN MONEDA DEL MEDIO DE COBRO ########
        if ($classification['cash_currency_type_id'] && $classification['cash_currency_type_id'] !== $currency) Classification::error('currency_type_id', 'La moneda recibida no coincide con la moneda del efectivo seleccionado.');

        $cash = null;
        if ($kind === 'cash') {
            if ($global->destination_type !== Cash::class) Classification::error('payment_destination_id', 'El efectivo requiere destino caja.');
            $cash = Cash::query()->whereKey($global->destination_id)->lockForUpdate()->first();
        } else {
            if ($global->destination_type !== BankAccount::class) Classification::error('payment_destination_id', 'Seleccione la cuenta donde se recibió o desembolsó el dinero.');
            if ($method instanceof PaymentMethodType && (!$method->bank_account_id || (string) $method->bank_account_id !== (string) $global->destination_id)) {
                Classification::error('payment_destination_id', 'El destino debe ser la cuenta configurada en el método.');
            }
            $account = BankAccount::query()->whereKey($global->destination_id)->lockForUpdate()->first();
            if (!$account || !(bool)$account->status || $account->currency_type_id !== $currency) Classification::error('payment_destination_id', 'La cuenta debe existir en el tenant y tener la misma moneda del pago.');
            $classification['bank_id'] = $account->bank_id;
            $classification['bank_account_number'] = $account->number;
            $classification['bank_name'] = $account->bank_id === null ? null : $db->table('banks')->where('id', $account->bank_id)->value('description');
            $user = $global->user_id ?? $parent->user_id;
            $cash = \App\Services\Sellnow\CashContext::current() ?? Cash::query()->where('user_id', $user)->where('state', true)->lockForUpdate()->first();
        }
        if ($cash && (!(bool)$cash->state)) Classification::error('cash', 'El turno no está abierto con la nueva clasificación.');
        if ($kind === 'cash' && !$cash) Classification::error('cash', 'Abra una caja antes de registrar efectivo.');
        $person=$parent->customer ?? $parent->supplier ?? null;
        $party=is_string($person) ? $person : (string)data_get($person,'name','');
        $global->cash_session_id = $cash?->id;
        $direction = $source instanceof SaleNoteChangeDisbursement || in_array($source->getTable(), ['purchase_payments','purchase_settlement_payments','expense_payments','bank_loan_payments','document_note_refunds','document_change_disbursements','sale_note_change_lines'], true) ? 'egress' : 'income';
        $context = ['version'=>2, 'method'=>$classification, 'currency_type_id'=>$currency,
            'destination_label'=>$kind === 'cash' ? 'Caja' : trim((string)$account->description).' · '.$currency,
            'exchange_rate'=>(string)($source->exchange_rate ?? $parent->exchange_rate_sale ?? '1.00000000'),
            'direction'=>$direction, 'opening'=>$opening,
            'party'=>$party, 'number'=>(string)($opening ? $source->description : ($parent->number_full ?? $parent->number ?? '')),
            'date'=>substr((string)($source->getRawOriginal('date_of_payment') ?? $source->date ?? $parent->date_of_issue ?? date('Y-m-d')),0,10)];
        if ($source->wasRecentlyCreated && $source instanceof SaleNotePayment && !($source instanceof SaleNoteChangeDisbursement)
            && $source->getRawOriginal('original_amount') !== null
            && is_string($parent->issuer_rif) && trim($parent->issuer_rif) !== ''
            && \Illuminate\Support\Str::isUuid((string) $parent->external_id)) {
            $context['sale_note_origin'] = [
                'version' => 1,
                'note_id' => (string) $parent->getKey(),
                'note_generation' => hash('sha256', strtolower($parent->external_id)),
                'issuer_rif' => $parent->issuer_rif,
                'payment_id' => (string) $source->getKey(),
                'note_currency' => $parent->currency_type_id,
                'applied' => D::fraction(D::readRequired($source, 'payment')),
                'received' => D::fraction(D::readRequired($source, 'original_amount')),
            ];
        }
        if ($source->wasRecentlyCreated && ($source instanceof \Modules\Sale\Models\QuotationPayment ||
            $source instanceof \Modules\Sale\Models\TechnicalServicePayment)) {
            // SAB has one issuer per tenant. An ambiguous or historical
            // configuration cannot establish who received this money.
            $issuers = $db->table('companies')->orderBy('id')->limit(2)->get(['id', 'number']);
            if ($issuers->count() === 1 && isset($parent->id, $parent->customer_id)) {
                $issuer = $issuers->first();
                $context['commercial_origin'] = [
                    'version' => 1, 'company_id' => (string) $issuer->id, 'issuer_rif' => (string) $issuer->number,
                    'payment_id' => (string) $source->id, 'owner_id' => (string) $parent->id,
                    'customer_id' => (string) $parent->customer_id,
                ];
            }
        }
        $global->report_context = $context;
    }

    private static function captureTransfer(GlobalPayment $global, $source): void
    {
        if (!in_array($global->destination_type,[Cash::class,BankAccount::class],true)) Classification::error('destination','Destino financiero inválido.');
        $destination=$global->destination_type::query()->whereKey($global->destination_id)->lockForUpdate()->firstOrFail();
        $cash=$destination instanceof Cash ? $destination : Cash::where('user_id',$source->user_id)->where('state',true)->lockForUpdate()->first();
        if ($destination instanceof Cash && (!$destination->state)) Classification::error('cash','La caja del traslado debe estar abierta.');
        // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
        $currency=$source->currency_type_id ?? ($destination instanceof BankAccount ? $destination->currency_type_id : null);
        if (!in_array($currency,['VES','USD'],true)) {
            Classification::error('currency_type_id','El traslado debe identificar una moneda activa.');
        }
        MethodCurrency::assertActiveCurrencies($source->getConnection(), [$currency]);
        if ($destination instanceof BankAccount && $destination->currency_type_id !== $currency) {
            Classification::error('currency_type_id','La moneda del traslado debe coincidir con la de la cuenta destino.');
        }
        // ######## FIN MONEDA DEL MEDIO DE COBRO ########
        $global->cash_session_id=$cash?->id;
        $global->report_context=['version'=>2,'method'=>['catalog'=>'transfer_account_payments','id'=>'transfer','description'=>'Traslado entre cuentas','collection_kind'=>$destination instanceof Cash ? 'cash' : 'account','cash_currency_type_id'=>null],
            'currency_type_id'=>$currency,'exchange_rate'=>'1.00000000','direction'=>D::readRequired($source,'amount')->isNegative() ? 'egress' : 'income',
            'opening'=>false,'number'=>'TR-'.$source->id,'date'=>substr((string)$source->date_of_movement,0,10)];
    }

    public static function row(GlobalPayment $global): ?array
    {
        $context = $global->report_context;
        if (($context['version'] ?? null) !== 2 || isset($context['reversal'])) return null;
        $source = $global->payment;
        if (!$source) throw new \RuntimeException('Falta el origen del movimiento '.$global->id);
        if ($source instanceof PaymentCommission && (!$source->sourceMovement || !self::row($source->sourceMovement))) return null;
        if ($source instanceof DocumentChangeDisbursement && (!$source->document_payment || $source->document_payment->reversed_at)) return null;
        if ($source->reversed_at || ($source instanceof DocumentPayment && $source->receipt_parent_id)) return null;
        $parent = $source instanceof CashTransaction ? $source->cash : ($source->associated_record_payment ?? $source);
        if ($source instanceof \Modules\Hotel\Models\HotelRentItemPayment) $parent=$parent->hotel_rent;
        if (method_exists($parent, 'isVoidedOrRejected') && $parent->isVoidedOrRejected()) return null;
        if ($source instanceof PaymentCommission) {
            $principal=D::readRequired($source, 'amount'); $tax=D::of(0);
        } elseif ($source instanceof \App\Models\Tenant\TransferAccountPayment) {
            $principal=D::readRequired($source,'amount')->abs();$tax=D::of(0);
        } elseif ($source instanceof DocumentPayment) {
            $principal = D::readRequired($source, 'original_amount');
            if (($source->fiscal_context['change_disbursement']['version'] ?? null) === 1) $principal = $principal->plus(D::readRequired($source, 'change'));
            $tax = D::readRequired($source, 'tax_amount');
        } elseif ($source instanceof DocumentNoteRefund) {
            $principal = D::readRequired($source, 'original_amount'); $tax = D::of(0);
        } elseif ($source instanceof SaleNoteChangeDisbursement) {
            $principal = D::readRequired($source, 'received_change'); $tax = D::of(0);
        } elseif ($source instanceof SaleNotePayment && $source->getRawOriginal('original_amount') !== null) {
            $principal = D::readRequired($source, !empty($source->calculation_snapshot['cash_change_disbursement'])
                ? 'tendered_original_amount' : 'original_amount');
            $tax = \App\Services\Fiscal\SaleNoteIgtf::tax($source);
        // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
        } elseif ($source->getRawOriginal('original_amount') !== null) {
            $principal = D::readRequired($source, 'original_amount'); $tax = D::of(0);
        // ######## FIN MONEDA DEL MEDIO DE COBRO ########
        } else {
            $principal = D::readRequired($source, 'payment'); $tax = D::of(0);
        }
        $amount = $principal->plus($tax);
        if ($amount->isNegative()) Classification::error('payment', 'El movimiento financiero no puede ser negativo.');
        return ['id'=>$global->id, 'source'=>$global->payment_type.':'.$global->payment_id,
            'cash_session_id'=>$global->cash_session_id, 'destination_id'=>$global->destination_id, 'destination_type'=>$global->destination_type,
            'destination_label'=>$context['destination_label'] ?? ($context['method']['collection_kind']==='cash' ? 'Caja' : 'Cuenta #'.$global->destination_id),
            'method'=>$context['method'], 'currency_type_id'=>$context['currency_type_id'], 'direction'=>$context['direction'],
            'party'=>$context['party'] ?? '', 'opening'=>$context['opening'], 'date'=>$context['date'], 'number'=>$context['number'], 'exchange_rate'=>$context['exchange_rate'],
            'amount'=>D::represent($amount), 'principal'=>D::represent($principal), 'tax'=>D::represent($tax),
            'calculation_snapshot'=>D::snapshot(['amount'=>$amount,'principal'=>$principal,'tax'=>$tax])];
    }
}
// ######## FIN CLASIFICACION DE COBROS Y CAJA ########
