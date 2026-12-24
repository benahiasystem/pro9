<?php
namespace App\Services\Fiscal;

use App\Models\Tenant\{Company, Document, DocumentPayment, Establishment, Person, PaymentMethodType};
use App\Services\Payments\ReceiptChange;
use App\Services\SalesCustomerIdentityPolicy;
use Illuminate\Support\Str;
use App\Support\Exact\Decimal as D;
use App\Support\Venezuela\IdentityDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// ######## INICIO PERSISTENCIA FISCAL VENEZUELA ########
final class FiscalDocumentPersistence
{
    public static function issuer(Company $company, array $establishment): array
    {
        return array_merge(array_intersect_key($establishment, array_flip(['country_id','address','email','telephone','web_address'])),
            $company->only(['number','name','trade_name','logo','identity_document_type_id']));
    }

    public static function initialize(Document $document, Company $company): void
    {
        $establishment = Establishment::findOrFail($document->establishment_id);
        $document->establishment = \App\CoreFacturalo\Requests\Inputs\Common\EstablishmentInput::set($establishment->id);
        $person = Person::findOrFail($document->customer_id);
        $document->customer = array_replace((array)$document->customer, $person->only(['number','name','identity_document_type_id','external_identity_type','email','telephone']));
        $document->customer = self::withHkaIdentity((array) $document->customer);
        $document->issuer = self::issuer($company, (array) $document->establishment);
        $date = \Carbon\Carbon::parse($document->date_of_issue)->format('Y-m-d');
        $document->issuer = array_replace($document->issuer, ['fiscal_profile'=>FiscalProfileService::at($company, $date)]);
        $document->customer = self::withHkaIdentity(array_replace((array)$document->customer, ['fiscal_profile'=>FiscalProfileService::at($person, $date)]));
        if (!empty($document->issuer['fiscal_profile']) && !$document->issuer['fiscal_profile']['commercial_activity']) FiscalAmounts::error('issuer', 'El emisor no tiene actividad comercial habilitada.');
        $document->exchange_rate_date = $document->exchange_rate_date ?? $document->date_of_issue;
        $document->exchange_rate_source = $document->exchange_rate_source ?? 'manual';
        $document->exchange_rate_sale = \App\Services\ExchangeRates\ExchangeRateMath::rate($document->exchange_rate_sale, 'exchange_rate_sale');
        FiscalAmounts::convert(1, $document->currency_type_id, 'VES', $document->exchange_rate_sale);
    }

    public static function withHkaIdentity(array $customer): array
    {
        $type = $customer['identity_document_type_id'] ?? '';
        if ($type === 'ND') {
            $customer['fiscal_profile'] = [];
            $customer['hka_identity_code'] = $customer['external_identity_type'] ?? null;
            return $customer;
        }
        $profile = (array)($customer['fiscal_profile'] ?? []);
        if (!empty($profile['rif'])) {
            $customer['fiscal_profile'] = $profile;
            $customer['hka_identity_code'] = substr($profile['rif'], 0, 1);
            return $customer;
        }
        $customer['hka_identity_code'] = preg_match('/^([VJEGCR])[-0-9]/i', $customer['number'] ?? '', $match)
            ? strtoupper($match[1]) : IdentityDocument::code($type);
        return $customer;
    }

    public static function line(array $line, bool $exportation = false, ?array $frozenComponents=null, ?bool $frozenIsSet=null): array
    {
        unset($line['source_sale_note_items']);
        $affectation = $line['affectation_igv_type_id'] ?? null;
        if (!in_array($affectation, $exportation ? ['EXP'] : ['10','20'], true)) FiscalAmounts::error('items', $exportation ? 'Seleccione Exportación — IVA 0 %.' : 'Seleccione Gravado o Exento.');
        if ($exportation && ($line['item']['unit_type_id'] ?? '') === 'SERV') FiscalAmounts::error('items', 'La exportación de servicios no está habilitada.');
        validator($line, ['quantity'=>'required|numeric|min:0', 'unit_price'=>'required|numeric|min:0'])->validate();
        $percentage = $affectation === '10' ? \App\Support\Venezuela\Localization::exactTaxPercentage() : 0;
        // ######## INICIO CALCULOS EXACTOS SAB ########
        $declaredOtherTaxes = $line['total_other_taxes'] ?? '0';
        // An exponent cannot turn nonzero digits into zero.
        if (!is_scalar($declaredOtherTaxes)
            || preg_match('/\A[+-]?(?:0+(?:\.0*)?|\.0+)(?:[eE][+-]?[0-9]+)?\z/', trim((string) $declaredOtherTaxes)) !== 1) {
            FiscalAmounts::error('items.total_other_taxes', 'Los tributos adicionales deben registrarse en el detalle del documento.');
        }
        // Fixed line discounts may carry the previous fraction after their
        // displayed amount has been edited. Preserve a matching original; a new
        // valid decimal takes precedence over a stale positive original.
        foreach ($line['discounts'] ?? [] as $index => $discount) {
            $discount = (array) $discount;
            $distributed = !empty($discount['from_global_distribution']);
            if (empty($discount['is_amount']) && !$distributed) continue;
            $original = $discount['amount_exact'] ?? $discount['amount_without_rounded'] ?? null;
            if ($original === null || !isset($discount['amount'])) continue;
            $field = 'items.discounts.amount';
            $decimal = D::of(D::input($discount['amount'], $field));
            $fraction = D::inputRational($original, $field);
            // The legacy distribution sent a cents amount alongside the unrounded value.
            $matchesProjection = $decimal->isEqualTo(D::represent($fraction))
                || ($distributed && !isset($discount['amount_exact']) && $decimal->isEqualTo(D::represent($fraction, 2)));
            if (!$fraction->isNegative() && !$matchesProjection) {
                $discount['amount_exact'] = D::fraction($decimal);
                $line['discounts'][$index] = $discount;
            }
        }
        $line = \App\Support\Exact\LineCalculation::fromRecord($line, $percentage);
        // ######## FIN CALCULOS EXACTOS SAB ########
        $rateCode = in_array($affectation, ['20', 'EXP'], true) ? 'E' : (['8'=>'R','16'=>'G','31'=>'A'][(string)$percentage] ?? null);
        $line['iva_rate'] = ['code'=>$rateCode,'percentage'=>$percentage];
        if (isset($line['item_id'])) $line=FiscalNoteInventory::capture($line,$frozenComponents,$frozenIsSet);
        unset($line['item']['cod_digemid']);
        $line['item']['hka_unit_code'] = DB::connection('tenant')->table('cat_unit_types')->where('id', $line['item']['unit_type_id'])->where('active',1)->value('hka_code');
        if (!$line['item']['hka_unit_code']) FiscalAmounts::error('items.unit_type_id','Seleccione una unidad activa con equivalencia HKA.');
        return $line;
    }

    public static function affectedInvoiceSnapshot(Document $invoice): array
    {
        $snapshot = $invoice->only(['document_type_id', 'series', 'number', 'date_of_issue', 'total', 'control_number', 'currency_type_id', 'exchange_rate_sale']);
        $snapshot['calculation_snapshot'] = D::snapshot(['total' => D::readRequired($invoice, 'total')]);
        return $snapshot;
    }

    public static function fiscalData(Document $document, array $input = []): void
    {
        $db = $document->getConnection();
        $relatedIgtf=($document->note->note_debit_type_id ?? null) === 'IGTF' && !empty($document->note->effect_snapshot['invoice_fiscal_data']);
        $inherits=FiscalNote::ordinary($document) || $relatedIgtf;
        if ($document->note && $document->note->affected_document_id) {
            $affected = Document::findOrFail($document->note->affected_document_id);
            if (\App\Services\ExportInvoicePolicy::isExport($affected->invoice->operation_type_id ?? '')) FiscalAmounts::error('note', 'Las notas de exportación todavía no están habilitadas.');
            if (!$inherits && \App\Services\SpecialTaxRegimePolicy::applies($affected)) FiscalAmounts::error('note', 'Las notas vinculadas a regímenes especiales todavía no están habilitadas.');
            if (!$inherits && \App\Services\ThirdPartyInvoicePolicy::isThirdParty($affected)) FiscalAmounts::error('note', 'Las notas de facturas por cuenta de terceros todavía no están habilitadas.');
            if ($affected->document_type_id !== '01' || $affected->customer_id !== $document->customer_id || $affected->establishment_id !== $document->establishment_id || $affected->fiscal_environment !== $document->fiscal_environment || $affected->currency_type_id !== $document->currency_type_id) FiscalAmounts::error('note','La factura afectada debe corresponder al cliente, sucursal, ambiente y moneda de la nota.');
            $document->note->data_affected_document = self::affectedInvoiceSnapshot($affected);
            $document->note->save();
        }
        if ($inherits) {
            $original=$document->note->effect_snapshot['invoice_fiscal_data'] ?? [];
            $input=array_replace($original,$input);
        }
        self::assertNoSecrets($input);
        $snapshot = [];
        $operation = $document->invoice->operation_type_id ?? '0101';
        if (\App\Services\ExportInvoicePolicy::isExport($operation)) {
            $snapshot['operation_type'] = (array) $db->table('cat_operation_types')->where('id', $operation)->where('active', 1)->first();
            if (empty($snapshot['operation_type'])) FiscalAmounts::error('operation_type_id', 'Seleccione un INCOTERM activo.');
        }
        foreach (['provider_type_id' => 'cat_providers_types', 'transaction_type_id' => 'cat_transactions_types', 'special_tax_regime_id' => 'cat_special_tax_regime'] as $key => $table) {
            $id = $input[$key] ?? ($key === 'transaction_type_id' ? '01' : null);
            if ($inherits && $key !== 'transaction_type_id') {
                if (isset($original['catalog_snapshot'][$key])) $snapshot[$key]=$original['catalog_snapshot'][$key];
                continue;
            }
            if ($id !== null) {
                $row = $db->table($table)->where('id', $id)->where('active', 1)->first();
                if (!$row) FiscalAmounts::error('fiscal_data.'.$key, 'Seleccione un valor fiscal activo.');
                if ($key === 'special_tax_regime_id') \App\Services\SpecialTaxRegimePolicy::description($id, (array) $row);
                $snapshot[$key] = (array) $row;
            }
        }
        $document->fiscal_data()->updateOrCreate(['document_id' => $document->id], [
            'provider_type_id' => $input['provider_type_id'] ?? null,
            'transaction_type_id' => $input['transaction_type_id'] ?? '01',
            'special_tax_regime_id' => $input['special_tax_regime_id'] ?? null,
            'catalog_snapshot' => $snapshot, 'third_party' => $input['third_party'] ?? null,
            'third_party_person_id' => $input['third_party_person_id'] ?? null,
            'conditional_data' => $input['conditional_data'] ?? null,
        ]);
        $document->emission()->firstOrCreate(['document_id' => $document->id], [
            'fiscal_environment' => $document->fiscal_environment, 'operation_key' => (string) Str::uuid(),
            // Capture intent once; retries and later configuration changes cannot opt old documents in.
            'response' => ['auto_send_requested' => optional(\App\Models\Tenant\Configuration::first())->auto_send_hka ?? true],
        ]);
    }

    public static function applySettlements(Document $document,array $input): void
    {
        validator($input,['iva_retention_prevision'=>'nullable|array','islr_retention_prevision'=>'nullable|array','received_retentions'=>'nullable|array','received_retentions.*'=>'array'])->validate();
        IvaRetentionService::savePrevision($document, $input['iva_retention_prevision'] ?? null);
        IslrRetentionService::savePrevision($document,$input['islr_retention_prevision'] ?? null);
        foreach ($input['received_retentions'] ?? [] as $retention) self::retention($document,$retention);
        if (!empty($input['guarantee_fund'])) {
            $g=validator($input['guarantee_fund'],['amount'=>'required|numeric|min:0','base'=>'required|numeric|min:0','percentage'=>'required|numeric|min:0|max:100'])->validate();
            foreach ($g as $field => &$value) $value=D::input($value, 'guarantee_fund.'.$field);
            unset($value);
            $expected=D::of($g['base'])->multipliedBy(D::of($g['percentage']))->dividedBy(100);
            if (!D::of($g['amount'])->isEqualTo(D::of(D::represent($expected)))) FiscalAmounts::error('guarantee_fund','El importe no coincide con la base y porcentaje del fondo.');
            $document=$document->fresh();
            if ($expected->isGreaterThan($document->exactBalance()->plus($document->exactGuaranteeAmount()))) FiscalAmounts::error('guarantee_fund','El fondo supera el saldo disponible.');
            $g['amount']=$expected;
            $document->guarantee_fund()->updateOrCreate(['document_id'=>$document->id],$g);
        }
        if ($document->document_type_id !== '07' && $document->fresh()->exactBalance()->isNegative()) FiscalAmounts::error('document','Las aplicaciones superan el saldo del documento.');
        self::updateSettlementState($document);
    }

    /** A forecast reserves the expected net collection without settling the debt. */
    public static function freeFormCashShortfall(Document $document, $outstanding): \Brick\Math\BigRational
    {
        if ($document->document_type_id !== '01' || $document->fiscal_emission_mode !== 'free_form'
            || $document->payment_condition_id !== '01') return D::of(0);
        $pending=D::of($outstanding);
        $data=$document->fresh()->fiscal_data;
        foreach (['IVA'=>'iva_retention_prevision','ISLR'=>'islr_retention_prevision'] as $kind=>$field) {
            $forecast=$data->$field ?? null;
            if (!is_array($forecast) || empty($forecast['eligible'])) continue;
            $applied=D::sum($document->received_retentions()->where('tax_kind',$kind)->where('application_status','applied')
                ->get()->map(fn ($row)=>$row->exactValue('applied_amount')));
            $pending=$pending->minus(D::max(0,D::readRequired($forecast,'amount')->minus($applied)));
        }
        return D::max(0,D::of(D::represent($pending,2)));
    }

    public static function assertFreeFormCashCollection(Document $document, $outstanding, $previousShortfall = 0, bool $editing = false): void
    {
        if (self::freeFormCashShortfall($document,$outstanding)->isGreaterThan(D::of($previousShortfall)))
            FiscalAmounts::error('payments',$editing
                ? 'La edición no puede aumentar el importe pendiente de una factura al contado. Ajuste las partidas para mantener el saldo anterior.'
                : 'Una factura al contado requiere cobrar el total, descontadas las retenciones previstas y el fondo de garantía. Seleccione crédito si queda saldo por cobrar.');
    }

    public static function assertNoSecrets(array $data): void
    {
        foreach ($data as $key=>$value) {
            if (preg_match('/(?:token|jwt|password|clave|credential|secret)/i',(string)$key)) FiscalAmounts::error('fiscal_data','No se guardan credenciales ni tokens en datos fiscales.');
            if (is_array($value)) self::assertNoSecrets($value);
        }
    }

    public static function assertMutable(Document $document): void
    {
        $status = $document->emission()->value('status');
        if ($status && $status !== 'not_requested') FiscalAmounts::error('document', 'El documento tiene una operación fiscal preparada y no puede editarse.');
    }

    public static function otherTaxes(Document $document, array $taxes): void
    {
        $document->taxes()->where('tax_kind','OTI')->delete();
        foreach ($taxes as $input) {
            $data = validator($input, ['code'=>'required|string|max:32|regex:/^[A-Za-z0-9_-]+$/','percentage'=>'required|numeric|min:0|max:100','base'=>'required|numeric|min:0'])->validate();
            $base = D::of(D::input($data['base'], 'taxes.base'));
            $percentage = D::of(D::input($data['percentage'], 'taxes.percentage'));
            $amount = $base->multipliedBy($percentage)->dividedBy(100);
            $values = ['base'=>$base, 'percentage'=>$percentage, 'amount'=>$amount,
                'base_ves'=>D::convert($base,$document->currency_type_id,'VES',$document->exchange_rate_sale),
                'amount_ves'=>D::convert($amount,$document->currency_type_id,'VES',$document->exchange_rate_sale)];
            $data = D::values($values) + ['code'=>$data['code'],'tax_kind'=>'OTI','calculation_snapshot'=>D::snapshot($values)];
            $document->taxes()->create($data);
        }
    }

    public static function revalueOtherTaxes(Document $document): void
    {
        foreach ($document->taxes()->where('tax_kind', 'OTI')->get() as $tax) {
            $tax->setExactValues([
                'base_ves' => D::convert($tax->exactValue('base'), $document->currency_type_id, 'VES', $document->exchange_rate_sale),
                'amount_ves' => D::convert($tax->exactValue('amount'), $document->currency_type_id, 'VES', $document->exchange_rate_sale),
            ])->save();
        }
    }

    public static function summarize(Document $document): void
    {
        // ######## INICIO CALCULOS EXACTOS SAB ########
        ExactDocumentSummary::save($document);
        // ######## FIN CALCULOS EXACTOS SAB ########
    }

    public static function payment(Document $document, array $input, bool $initial = false, ?array $initialAmounts = null): DocumentPayment
    {
        return $document->getConnection()->transaction(function () use ($document, $input, $initial, $initialAmounts) {
            validator($input, ['date_of_payment'=>'required|date_format:Y-m-d', 'exception_basis'=>'nullable|string|max:255', 'financial_intermediation'=>'nullable|in:none,financial_institution'])->validate();
            if (!$initial && isset($input['change']) && !D::of(D::input($input['change'], 'change'))->isZero()) {
                FiscalAmounts::error('change', 'El vuelto se calcula al recibir efectivo, no puede enviarse en un abono posterior.');
            }
            $company = Company::query()->lockForUpdate()->firstOrFail();
            $document = Document::query()->lockForUpdate()->findOrFail($document->id);
            NoteAnnulment::assertNotBusy($document);
            if ($document->isVoidedOrRejected() || ($document->document_type_id !== '01' && !($document->document_type_id === '08' && FiscalNote::ordinary($document)))) FiscalAmounts::error('document','Sólo se cobran facturas vigentes.');
            $key = $input['operation_key'] ?? (string) Str::uuid();
            if (!Str::isUuid($key)) FiscalAmounts::error('operation_key', 'Use un UUID válido.');
            // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
            $existing = DocumentPayment::where('operation_key', $key)->lockForUpdate()->first();
            $laterTendered = !$initial && !$existing && array_key_exists('tendered_amount', $input);
            $receiptOrigin = !$existing && $initial ? \App\Services\Payments\ConvertedReceipt::resolve($document, $input) : null;
            if ($receiptOrigin) {
                $input['reference'] = $receiptOrigin['reference'];
                $input['exchange_rate_source'] = $receiptOrigin['exchange_rate_source'];
                $input['exchange_rate_date'] = $receiptOrigin['exchange_rate_date'];
            }
            $lockedMethod = null;
            if (!$existing && !$receiptOrigin) {
                $lockedMethod = \App\Services\Payments\MethodCurrency::validateNew($input['payment_method_type_id'] ?? null,
                    (string)$document->currency_type_id, $input, $document->getConnection(), acceptTendered: $laterTendered);
                // ######## INICIO INTERMEDIACION AUTOMATICA DEL COBRO ########
                $input = \App\Services\Payments\Classification::withFinancialIntermediation($input, $lockedMethod);
                // ######## FIN INTERMEDIACION AUTOMATICA DEL COBRO ########
            }
            // ######## FIN MONEDA DEL MEDIO DE COBRO ########
            $date = \Carbon\Carbon::parse($input['date_of_payment'] ?? now())->format('Y-m-d');
            $issuer = $existing->fiscal_context['issuer'] ?? FiscalProfileService::at($company, $date);
            $buyer = $existing->fiscal_context['buyer'] ?? FiscalProfileService::at(Person::findOrFail($document->customer_id), $date);
            if ($existing) {
                // ######## INICIO RETIRADA DE EXCEPCION ADMINISTRATIVA IGTF ########
                $input = RecordedPaymentAmounts::context($existing, $input);
                // ######## FIN RETIRADA DE EXCEPCION ADMINISTRATIVA IGTF ########
                $decision = $existing->fiscal_context['decision'] ?? [];
                // ######## INICIO INTERMEDIACION AUTOMATICA DEL COBRO ########
                // An omitted value on a retry comes from its frozen decision, never today's method.
                $input['financial_intermediation'] = $input['financial_intermediation'] ?? ($decision['financial_intermediation'] ?? null);
                // ######## FIN INTERMEDIACION AUTOMATICA DEL COBRO ########
                if (($input['financial_intermediation'] ?? null) !== ($decision['financial_intermediation'] ?? null)
                    || ($input['exception_basis'] ?? null) !== ($decision['exception_basis'] ?? null)) FiscalAmounts::error('operation_key', 'La operación ya existe con otro contexto fiscal.');
            } elseif ($receiptOrigin) {
                // The commercial source already owns this real receipt; conversion cannot perceive it again.
                $decision = ['igtf_status'=>'not_applicable', 'financial_intermediation'=>$input['financial_intermediation'] ?? null, 'reason'=>'reused_receipt'];
                $input['igtf_status'] = 'not_applicable';
                unset($input['exemption_reason'], $input['exception_basis']);
            } else {
                $decision = SpecialTaxpayerPolicy::payment($issuer, $input, $input['currency_type_id'] ?? $document->currency_type_id, $date);
            }
            $input['igtf_status'] = $input['igtf_status'] ?? ($decision['igtf_status'] ?? 'not_applicable');
            if ($laterTendered) {
                if (isset($input['quoted_igtf_rate']) && !D::of(D::input($input['quoted_igtf_rate'], 'quoted_igtf_rate'))->isEqualTo(D::of($company->igtf_rate ?? 0))) {
                    FiscalAmounts::error('quoted_igtf_rate', 'La tasa de IGTF cambió. Revise el cobro y vuelva a confirmarlo.');
                }
                $input = \App\Services\Payments\TenderedReceipt::prepare($input, (bool)$company->igtf_enabled, $company->igtf_rate);
            }
            // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
            // ######## FIN MONEDA DEL MEDIO DE COBRO ########
            // ######## INICIO RETIRADA DE EXCEPCION ADMINISTRATIVA IGTF ########
            // ######## INICIO NETO CERO TRAS VUELTO ########
            // This context is built by the initial-invoice server allocation, not the request.
            $fullyReturned = $initial && !$existing && !$receiptOrigin && $initialAmounts !== null
                && isset($initialAmounts['received_change'], $initialAmounts['original_amount'])
                && D::of($initialAmounts['received_change'])->isPositive()
                && D::of($initialAmounts['received_change'])->isEqualTo(D::of($initialAmounts['original_amount']));
            $values = $existing ? RecordedPaymentAmounts::forRetry($existing, $input, $document->currency_type_id, $document->exchange_rate_sale)
                : FiscalAmounts::payment($input, $document->currency_type_id, $document->exchange_rate_sale, (bool)$company->igtf_enabled, $company->igtf_rate, $fullyReturned);
            // ######## FIN NETO CERO TRAS VUELTO ########
            if ($initial && !$existing && !$receiptOrigin && $initialAmounts !== null) {
                $values = \App\Services\Payments\TenderedReceipt::withAllocation($values, $initialAmounts['inclusive_input'] ?? null);
            }
            if ($laterTendered) {
                $balance = $document->exactBalance(true);
                if (isset($input['quoted_balance']) && !$balance->isEqualTo(D::of($input['quoted_balance']))) {
                    FiscalAmounts::error('quoted_balance', 'El saldo cambió. Revise el cobro y vuelva a confirmarlo.');
                }
                $values = ReceiptChange::settleClosingBalance($values, $balance);
                $allocation = $input['_tendered_input'];
                $applied = D::readRequired($values, 'payment');
                if (!$applied->isPositive()) {
                    FiscalAmounts::error('tendered_amount', 'El total entregado no cubre un importe aplicable al saldo.');
                }
                // The initial-invoice split can leave actual change when it caps the tax on a full payment.
                $taxComparison = D::readRequired($values, 'tax_amount')->compareTo(D::of($allocation['tax']));
                if ($applied->isGreaterThan($balance) || ($applied->isEqualTo($balance) && $taxComparison < 0)) {
                    FiscalAmounts::error('tendered_amount', 'El total entregado supera lo necesario para liquidar el saldo sin vuelto.');
                }
                if ($applied->isEqualTo($balance) && $taxComparison === 0) {
                    $allocation['tax_capped'] = true;
                }
                $values = \App\Services\Payments\TenderedReceipt::withAllocation($values, $allocation);
                $values['calculation_snapshot']['values']['requested_total_tendered'] = $allocation['requested'];
                $values['calculation_snapshot']['values']['total_tendered'] = $allocation['total'];
            }
            // ######## FIN RETIRADA DE EXCEPCION ADMINISTRATIVA IGTF ########
            if (isset($input['quoted_tax_amount']) && !D::of(D::input($input['quoted_tax_amount'], 'quoted_tax_amount'))->isEqualTo(D::of($values['tax_amount']))) {
                FiscalAmounts::error('quoted_tax_amount', 'El IGTF cambió desde la evaluación. Revise el cobro y vuelva a confirmarlo.');
            }
            // Only the internal initial-invoice caller supplies the independently calculated gross input.
            if ($initial && !$existing && !$receiptOrigin && $initialAmounts !== null) {
                if (isset($initialAmounts['settlement_payment'])) {
                    $values = \App\Services\Payments\ReceiptChange::withSettlement($values, $initialAmounts['settlement_payment']);
                }
                foreach (['requested_amount', 'cash_adjustment'] as $field) {
                    $values['calculation_snapshot']['values'][$field] = $initialAmounts[$field];
                }
                foreach (['requested_total_tendered', 'total_tendered'] as $field) {
                    if (isset($initialAmounts[$field])) $values['calculation_snapshot']['values'][$field] = $initialAmounts[$field];
                }
                if (isset($initialAmounts['received_change'])) {
                    $values['calculation_snapshot']['values']['tendered_original_amount'] = $initialAmounts['original_amount'];
                    $values['calculation_snapshot']['values']['received_change'] = $initialAmounts['received_change'];
                }
            }
            if ($existing) {
                if ($existing->document_id !== $document->id || $existing->reversed_at ||
                    !\App\Support\Exact\Decimal::of($existing->original_amount)->isEqualTo(\App\Support\Exact\Decimal::of($values['original_amount'])) || $existing->currency_type_id !== $values['currency_type_id'] ||
                    \App\Services\ExchangeRates\ExchangeRateMath::rate($existing->exchange_rate) !== $values['exchange_rate'] || $existing->exemption_reason !== $values['exemption_reason'] ||
                    $existing->date_of_payment->format('Y-m-d') !== ($input['date_of_payment'] ?? '') ||
                    $existing->reference !== ($input['reference'] ?? null) ||
                    $existing->exchange_rate_source !== $values['exchange_rate_source'] ||
                    optional($existing->exchange_rate_date)->format('Y-m-d') !== ($values['exchange_rate_date'] ? \Carbon\Carbon::parse($values['exchange_rate_date'])->format('Y-m-d') : null) ||
                    $existing->igtf_status !== $values['igtf_status'] || $existing->payment_method_type_id !== ($input['payment_method_type_id'] ?? null)) {
                    FiscalAmounts::error('operation_key', 'La operación ya existe con otros datos.');
                }
                // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
                $destination = isset($input['payment_destination_id']) ? $existing->global_payment()->lockForUpdate()->first() : null;
                // ######## FIN MONEDA DEL MEDIO DE COBRO ########
                if ($destination) {
                    $cash = $destination->destination_type === \App\Models\Tenant\Cash::class;
                    if (($input['payment_destination_id']==='cash') !== $cash || (!$cash && (string)$destination->destination_id !== (string)$input['payment_destination_id'])) FiscalAmounts::error('operation_key','La operación ya existe con otro destino.');
                }
                if (array_key_exists('change_disbursements', $input)) {
                    if (!is_array($input['change_disbursements'])) FiscalAmounts::error('change_disbursements', 'Indique la distribución del vuelto.');
                    \App\Services\Payments\ChangeDisbursement::register($existing, $input['change_disbursements']);
                }
                return $existing;
            }
            if (!$receiptOrigin) PaymentMethodType::assertActiveForPayment($input['payment_method_type_id'] ?? null);
            if (!$initial && D::readRequired($values, 'tax_amount')->isPositive()) self::assertLaterIgtfAvailable($document);
            $method = $lockedMethod ?? PaymentMethodType::findOrFail($input['payment_method_type_id']);
            if ($document->document_type_id === '07') FiscalAmounts::error('document','Las NC no reciben cobros; utilice Registrar devolución.');
            // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
            $balance = $balance ?? $document->exactBalance(true);
            // ######## FIN MONEDA DEL MEDIO DE COBRO ########
            $values=ReceiptChange::settleClosingBalance($values,$balance);
            if (!$initial && D::readRequired($values, 'payment')->isGreaterThan($balance)) FiscalAmounts::error('payment', 'El pago supera el saldo disponible.');
            if ($initial && $document->emission()->where('status', '!=', 'not_requested')->exists()) FiscalAmounts::error('emission','No se modifican los pagos de una operación preparada.');
            if (!empty($input['id']) && !$receiptOrigin) FiscalAmounts::error('id', 'Revierta el pago y registre uno nuevo; no se editan pagos contabilizados.');
            validator($input, ['date_of_payment'=>'required|date','exchange_rate_source'=>'nullable|string|max:255','exchange_rate_date'=>'nullable|date','exemption_reason'=>'nullable|string|max:255'])->validate();
            $fields = array_intersect_key($input, array_flip(['date_of_payment','payment_method_type_id','reference','payment_received','change']));

            if ($initial && D::readRequired($values, 'payment')->isGreaterThan($balance)) {
                $residual = D::readRequired($values, 'payment')->minus($balance);
                $cashResidual = D::convert($residual, $document->currency_type_id, $values['currency_type_id'], $values['exchange_rate']);
                if (D::of(D::represent($cashResidual, 2))->isZero()) {
                    $values['payment'] = D::represent($balance);
                    $values['calculation_snapshot']['values']['payment'] = D::fraction($balance);
                    $values['calculation_snapshot']['values']['payment_adjustment'] = D::fraction($balance->minus(D::of($values['calculation_snapshot']['values']['converted_principal'])));
                }
            }
            // Only ConvertedReceipt can supply the locked source's fiscal snapshot.
            $prior = $receiptOrigin['sale_note_igtf'] ?? null;
            if ($prior) {
                $values = ReceiptChange::withSettlement($values, $receiptOrigin['applied_principal']);
                unset($receiptOrigin['applied_principal']);
                $issuer = $prior['issuer'];
                $decision = $prior['decision'];
                $values['igtf_status'] = $decision['igtf_status'];
                $values['calculation_snapshot']['values'] = array_replace($values['calculation_snapshot']['values'], $receiptOrigin['tax_values']);
                $values['tax_amount'] = D::represent(D::readRequired($values, 'tax_amount'), 2, true);
                // Older notes could store a positive documentary amount for a zero-cent collection.
                if (D::readRequired($values, 'tax_amount')->isZero()) {
                    $values['calculation_snapshot']['values']['document_tax'] = D::fraction(D::of(0));
                }
                unset($receiptOrigin['tax_values'], $receiptOrigin['sale_note_igtf']);
            }
            $context = $document->getConnection()->getSchemaBuilder()->hasColumn('document_payments', 'fiscal_context')
                ? ['fiscal_context'=>['issuer'=>$issuer, 'buyer'=>$buyer, 'decision'=>$decision, 'date'=>$date]] : [];
            $payment = $document->payments()->create($values + $fields + $context + [
                // ######## INICIO TRAZABILIDAD CONFIGURACION DEL MEDIO ########
                'operation_key' => $key, 'payment_method_snapshot' => $receiptOrigin
                    ? ($receiptOrigin['method_snapshot'] ?? $method->only(['id','description','hka_code','collection_kind','currency_type_id','cash_currency_type_id','is_cash','is_credit']))
                    : (\App\Services\Payments\Classification::snapshot($method) + $method->only(['is_cash','is_credit'])),
                // ######## FIN TRAZABILIDAD CONFIGURACION DEL MEDIO ########
                ]);
            if ($receiptOrigin) {
                if (!$prior && D::readRequired($values,'tax_amount')->isPositive()) FiscalAmounts::error('source_sale_note_payment_id','La reutilización de un cobro no genera otro IGTF.');
                $sourceMethod=$receiptOrigin['method_snapshot'] ?? $payment->payment_method_snapshot;
                unset($receiptOrigin['method_snapshot']);
                $payment->payment_method_snapshot=array_merge($sourceMethod,['receipt_origin'=>$receiptOrigin]);
                $payment->save();
            }
            $invoiceTax = $prior ? D::readRequired($values, 'document_tax')
                : ($initial ? FiscalAmounts::invoiceIgtf($values, $company->igtf_rate, $document->currency_type_id) : null);
            if (($invoiceTax ?? D::readRequired($values, 'tax_amount'))->isPositive()) {
                $target = $initial ? $document : self::igtfNote($document, $payment);
                $taxBase = isset($values['calculation_snapshot']['values']['tax_base_exact'])
                    ? D::readRequired($values, 'tax_base_exact') : D::readRequired($values, 'original_amount');
                $base = $initial ? FiscalAmounts::invoiceIgtfBase($values, $document->currency_type_id)
                    : D::convert($taxBase, $values['currency_type_id'], $target->currency_type_id, $values['exchange_rate']);
                $receivedTax = D::convert(D::readRequired($values, 'tax_amount'), $values['currency_type_id'], $target->currency_type_id, $values['exchange_rate']);
                $tax = $invoiceTax ?? $receivedTax;
                $previousPayable = $initial ? D::readRequired($target, 'total_payable') : D::of(0);
                $target->taxes()->create(['document_payment_id' => $payment->id, 'tax_kind' => 'IGTF', 'code' => 'IGTF',
                    'percentage' => $prior['rate'] ?? $company->igtf_rate, 'base' => $base, 'amount' => $tax,
                    'base_ves' => D::convert($base, $target->currency_type_id, 'VES', $values['exchange_rate']),
                    'amount_ves' => D::convert($tax, $target->currency_type_id, 'VES', $values['exchange_rate'])]);
                self::summarize($target);
                // ######## INICIO CALCULOS EXACTOS SAB ########
                // Settle the cumulative total once, including any fractional cents from previous rows.
                $appliedTax = $initial ? D::readRequired($target, 'total_payable')->minus($previousPayable)
                    : D::of(D::represent($tax, 2));
                $derivedValues = ['original_amount'=>$payment->exactValue('tax_amount'), 'payment'=>$appliedTax,
                    'tax_amount'=>D::of(0), 'converted_principal'=>$receivedTax, 'document_tax'=>$tax,
                    'payment_adjustment'=>$appliedTax->minus($receivedTax)];
                $target->payments()->create(['date_of_payment'=>$payment->date_of_payment,'payment_method_type_id'=>$payment->payment_method_type_id,
                        'currency_type_id'=>$payment->currency_type_id,'exchange_rate'=>$payment->exchange_rate,
                        'original_amount'=>$payment->tax_amount,'payment'=>D::represent($appliedTax),'tax_amount'=>0,'receipt_parent_id'=>$payment->id,
                        'calculation_snapshot'=>D::snapshot($derivedValues),
                        'operation_key'=>(string) Str::uuid(),'payment_method_snapshot'=>$prior ? $sourceMethod : $payment->payment_method_snapshot]);
                // ######## FIN CALCULOS EXACTOS SAB ########
                self::updateSettlementState($target);
                if (!$initial && HkaIgtfNote::applies($target)) HkaIgtfNote::afterCommit($target);
            }
            // ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
            // ######## INICIO DESEMBOLSOS DE VUELTO ########
            if (array_key_exists('change_disbursements', $input)) {
                if (!$initial || $receiptOrigin || !is_array($input['change_disbursements'])) {
                    FiscalAmounts::error('change_disbursements', 'El reparto del vuelto corresponde a un cobro nuevo al crear el comprobante.');
                }
                \App\Services\Payments\ChangeDisbursement::register($payment, $input['change_disbursements']);
            }
            // ######## FIN DESEMBOLSOS DE VUELTO ########
            \App\Services\Payments\ReceiptDestination::attach($payment,$input);
            // ######## FIN CLASIFICACION DE COBROS Y CAJA ########
            self::updateSettlementState($document);
            return $payment;
        });
    }

    public static function assertLaterIgtfAvailable(Document $document): void
    {
        if (\App\Services\ExportInvoicePolicy::isExport($document->invoice->operation_type_id ?? '')) {
            FiscalAmounts::error('payment', 'El IGTF de un cobro posterior requiere una nota de exportación; ese flujo todavía no está habilitado.');
        }
        if (!FiscalNote::ordinary($document) && \App\Services\SpecialTaxRegimePolicy::applies($document)) FiscalAmounts::error('payment', 'El IGTF posterior requiere una nota vinculada a régimen especial; ese flujo todavía no está habilitado.');
        if (!FiscalNote::ordinary($document) && \App\Services\ThirdPartyInvoicePolicy::isThirdParty($document)) FiscalAmounts::error('payment', 'El IGTF de un cobro posterior requiere una nota por cuenta de terceros; ese flujo todavía no está habilitado.');
        if (!app(\App\Services\SeriesResolver::class)->usableQuery($document->establishment_id)->where('document_type_id', '08')->exists()) {
            FiscalAmounts::error('series', 'Configure una serie autorizada de Nota de débito para registrar IGTF posterior.');
        }
    }

    private static function igtfNote(Document $invoice, DocumentPayment $payment): Document
    {
        $series = app(\App\Services\SeriesResolver::class)->usableQuery($invoice->establishment_id)->where('document_type_id', '08')->first();
        if (!$series) FiscalAmounts::error('series', 'Configure una serie autorizada de Nota de débito para registrar IGTF posterior.');
        SalesCustomerIdentityPolicy::assertCustomerAllowed($invoice->customer_id);
        $note = new Document($invoice->only(['user_id','establishment_id','establishment','customer_id','customer','currency_type_id','exchange_rate_sale','exchange_rate_source','exchange_rate_date','seller_id']));
        $note->forceFill(['external_id' => (string) Str::uuid(), 'fiscal_environment' => $invoice->fiscal_environment,
            'fiscal_emission_mode'=>$invoice->fiscal_emission_mode, 'payment_condition_id'=>'01',
            'exchange_rate_sale'=>$payment->exchange_rate, 'exchange_rate_source'=>$payment->exchange_rate_source,
            'exchange_rate_date'=>$payment->exchange_rate_date ?? $payment->date_of_payment,
            'group_id' => '01', 'document_type_id' => '08', 'series' => $series->number, 'number' => '#',
            'date_of_issue' => $payment->date_of_payment->format('Y-m-d'), 'time_of_issue' => now()->format('H:i:s'),
            'state_type_id' => '01', 'total' => 0, 'total_value' => 0, 'total_igv' => 0,
            'additional_information' => 'IGTF del pago '.$payment->operation_key]);
        $note->save();
        // New-document initialization uses current settings; this adjustment belongs to the frozen invoice.
        $note->forceFill(['fiscal_emission_mode'=>$invoice->fiscal_emission_mode, 'fiscal_environment'=>$invoice->fiscal_environment]);
        $note->issuer = array_replace($invoice->issuer, ['fiscal_profile'=>$payment->fiscal_context['issuer'] ?? []]);
        $note->customer = self::withHkaIdentity(array_replace((array)$invoice->customer, ['fiscal_profile'=>$payment->fiscal_context['buyer'] ?? []]));
        $note->save();
        $reference=FiscalNote::ordinary($invoice) ? $invoice->note->affected_document : $invoice;
        $note->note()->create(['note_type' => 'debit', 'note_debit_type_id' => 'IGTF', 'note_description' => 'IGTF sobre pago posterior',
            'effect_snapshot'=>FiscalNote::ordinary($invoice) ? ['invoice_fiscal_data'=>$invoice->fiscal_data->only(['provider_type_id','special_tax_regime_id','catalog_snapshot','third_party','third_party_person_id'])] : null,
            'affected_document_id' => $reference->id, 'data_affected_document' => self::affectedInvoiceSnapshot($reference)]);
        $note->unsetRelation('note');
        self::fiscalData($note, ['transaction_type_id' => '98']);
        return $note;
    }

    public static function retention(Document $document, array $input)
    {
        if (($input['tax_kind'] ?? '') === 'IVA') return IvaRetentionService::store($document, $input);
        if (($input['tax_kind'] ?? '') === 'ISLR' && IslrRetentionService::available($document)) return IslrRetentionService::store($document,$input);
        return self::retentionValidated($document, $input);
    }

    public static function retentionValidated(Document $document, array $input, ?\App\Models\Tenant\DocumentReceivedRetention $existing = null)
    {
        return $document->getConnection()->transaction(function () use ($document, $input, $existing) {
            Company::query()->lockForUpdate()->firstOrFail();
            $document = Document::query()->lockForUpdate()->findOrFail($document->id);
            $data = validator($input, [
                'tax_kind'=>'required|in:IVA,ISLR', 'voucher_number'=>'required|string|max:100', 'voucher_date'=>'required|date',
                'agent_id'=>'required|integer', 'concept_id'=>'nullable|string|max:4', 'base'=>'required|numeric|gt:0',
                'percentage'=>'required|numeric|gt:0|max:100', 'subtrahend'=>'nullable|numeric|min:0',
                'amount'=>'required|numeric|gt:0', 'currency_type_id'=>'required|in:VES,USD', 'exchange_rate'=>'required|numeric|gt:0',
                'attachment'=>'required|string|max:255', 'agent_rif'=>'required|string|max:12',
                'invoice_control'=>'required|string|max:32', 'invoice_number'=>'required|string|max:40',
                'fiscal_context'=>'nullable|array',
            ])->validate();
            if ($document->received_retentions()->applied()->where('tax_kind',$data['tax_kind'])->where('agent_id',$data['agent_id'])->where('voucher_number',$data['voucher_number'])->when($existing, fn($q) => $q->where('id','!=',$existing->id))->exists()) FiscalAmounts::error('voucher_number','El comprobante ya está registrado.');
            foreach (['base','percentage','subtrahend','amount'] as $field) $data[$field] = D::input($data[$field] ?? 0, $field);
            $data['exchange_rate'] = \App\Services\ExchangeRates\ExchangeRateMath::rate($data['exchange_rate']);
            if ($data['amount']<=0 || $data['base']<=0 || $data['exchange_rate']<=0) FiscalAmounts::error('amount','Importes y tasa deben ser positivos con la precisión del sistema.');
            $agent = Person::findOrFail($data['agent_id']);
            if ($agent->id !== $document->customer_id) FiscalAmounts::error('agent_id', 'El agente debe ser el cliente de la factura.');
            $date = \Carbon\Carbon::parse($data['voucher_date'])->format('Y-m-d');
            if ($date < $document->date_of_issue->format('Y-m-d') || $date > now()->format('Y-m-d')) FiscalAmounts::error('voucher_date', 'El comprobante debe ser posterior o igual a la factura y no futuro.');
            $buyer = FiscalProfileService::at($agent, $date);
            $issuer = FiscalProfileService::at(Company::firstOrFail(), $date);
            if (($buyer['rif'] ?? '') !== $data['agent_rif']) FiscalAmounts::error('agent_rif', 'El RIF del comprobante debe corresponder al perfil vigente del agente.');
            if (!$document->control_number || $data['invoice_control'] !== $document->control_number || $data['invoice_number'] !== $document->number_full) FiscalAmounts::error('invoice_control', 'El comprobante debe referir al número y control fiscal real de la factura.');
            $context = validator($input['fiscal_context'] ?? [], [
                'iva_100_basis'=>'nullable|in:'.implode(',', SpecialTaxpayerPolicy::FULL_IVA),
                'evidence_reference'=>'nullable|string|max:255', 'exclusion'=>'nullable|string|max:255',
                'concept_basis'=>'nullable|string|max:255',
                'public_operation_scope'=>'nullable|in:subject,excluded', 'public_scope_reference'=>'nullable|string|max:255',
            ])->validate();
            $proposal = SpecialTaxpayerPolicy::retention($issuer, $buyer, $date, $context);
            if ($data['tax_kind'] === 'IVA') {
                if (!$proposal['eligible']) FiscalAmounts::error('agent_id', 'El perfil o la operación no acreditan retención IVA.');
                if (!D::of($data['percentage'])->isEqualTo(D::of($proposal['percentage'])) || $data['subtrahend'] != 0) FiscalAmounts::error('percentage', 'La retención IVA debe usar 75 % o 100 % según su fundamento, sin sustraendo.');
                if ($proposal['percentage'] === 100 && empty($context['evidence_reference']) && empty($issuer['evidence_reference'])) FiscalAmounts::error('fiscal_context', 'El 100 % requiere referencia de evidencia.');
                if (!preg_match('/^[0-9]{14}$/D', $data['voucher_number']) || substr($data['voucher_number'],0,6) !== str_replace('-', '', substr($date,0,7))) FiscalAmounts::error('voucher_number', 'El comprobante IVA requiere AAAAMM y ocho dígitos consecutivos.');
            } elseif (!$proposal['islr_eligible']) FiscalAmounts::error('agent_id', 'El perfil no acredita facultad ISLR para el concepto aplicable.');
            if ($data['tax_kind'] === 'ISLR' && empty($data['concept_id'])) FiscalAmounts::error('concept_id', 'Indique el concepto ISLR.');
            if (!empty($data['concept_id']) && !DB::connection('tenant')->table('cat_retention_concept')->where('id',$data['concept_id'])->exists()) FiscalAmounts::error('concept_id', 'Concepto ISLR inválido.');
            $concept = null;
            if ($data['tax_kind'] === 'ISLR') {
                if ($data['concept_id'] === '001') FiscalAmounts::error('concept_id', 'Las retenciones salariales no corresponden a una factura de venta propia.');
                if (empty($context['concept_basis']) || empty($context['evidence_reference'])) FiscalAmounts::error('fiscal_context', 'Indique el fundamento del concepto ISLR aplicable y su evidencia; SPE no determina ISLR.');
                $concept = (array) DB::connection('tenant')->table('cat_retention_concept')->where('id',$data['concept_id'])->first();
            }
            $expected = D::of($data['base'])->multipliedBy(D::of($data['percentage']))->dividedBy(100)->minus(D::of($data['subtrahend'] ?? 0));
            if ($expected->isNegative()) $expected = D::of(0);
            if (!D::of(D::represent($expected, 2))->isEqualTo(D::of(D::represent($data['amount'], 2)))) FiscalAmounts::error('amount','El importe no coincide con base, porcentaje y sustraendo.');
            $applied = D::convert($data['amount'], $data['currency_type_id'], $document->currency_type_id, $data['exchange_rate']);
            if ($document->document_type_id !== '01' || $document->isVoidedOrRejected()) FiscalAmounts::error('document','Sólo se retiene una factura vigente.');
            if ($applied->isGreaterThan(D::of(ReceivedRetentionService::settlementLimit($document))->plus('0.005'))) FiscalAmounts::error('amount','La retención supera el saldo disponible.');
            if ($data['tax_kind']==='IVA') {
                $fiscalIva = D::convert($document->exactValue('total_igv'),$document->currency_type_id,'VES',$document->exchange_rate_sale);
                $retainedVes = $document->received_retentions()->where('tax_kind','IVA')->applied()->get()->map(fn($row)=>D::convert($row->exactValue('amount'),$row->currency_type_id,'VES',$row->exchange_rate))->pipe(fn($rows)=>D::sum($rows));
                $available = $fiscalIva->multipliedBy(D::of($proposal['percentage']))->dividedBy(100)->minus($retainedVes);
                if (D::convert($data['base'],$data['currency_type_id'],'VES',$data['exchange_rate'])->isGreaterThan($fiscalIva->plus('0.01'))
                    || D::convert($data['amount'],$data['currency_type_id'],'VES',$data['exchange_rate'])->isGreaterThan($available->plus('0.01'))) FiscalAmounts::error('base','La retención supera el IVA fiscal conservado de la factura.');
            }
            if ($data['tax_kind'] === 'ISLR' && D::convert($data['base'],$data['currency_type_id'],'VES',$data['exchange_rate'])->isGreaterThan(D::convert($document->exactValue('total_value'),$document->currency_type_id,'VES',$document->exchange_rate_sale)->plus('0.01'))) FiscalAmounts::error('base', 'La base ISLR supera el valor neto facturado.');
            if (!empty($data['attachment'])) {
                $prefix = 'received_retentions/'.$document->id.'/';
                // ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
                if (!str_starts_with($data['attachment'], $prefix) || str_contains($data['attachment'],'..') || !app(\App\Services\Storage\TenantStorage::class)->disk()->exists($data['attachment'])) FiscalAmounts::error('attachment','Adjunto inválido para esta factura y tenant.');
                // ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
            }
            unset($data['agent_rif'], $data['invoice_control'], $data['invoice_number'], $data['fiscal_context']);
            $data['fiscal_context'] = ['issuer'=>$issuer,'buyer'=>$buyer,'proposal'=>$proposal,'operation'=>$context,
                'concept'=>$concept,
                'invoice_control'=>$document->control_number,'invoice_number'=>$document->number_full,'actor_id'=>$existing->fiscal_context['actor_id'] ?? auth()->id()];
            $values = $data + ['agent' => $agent->only(['number','name','identity_document_type_id','address']) + ['fiscal_profile'=>$buyer], 'agent_number'=>$buyer['rif'],'applied_amount'=>$applied,
                'calculation_snapshot'=>D::snapshot(['base'=>$data['base'],'percentage'=>$data['percentage'],'amount'=>$data['amount'],'applied_amount'=>$applied,'expected_amount'=>$expected],$input)];
            if ($existing) { $existing->fill($values)->save(); $retention = $existing; }
            else $retention=$document->received_retentions()->create($values);
            self::updateSettlementState($document);
            return $retention;
        });
    }

    public static function reverse(DocumentPayment $payment, string $reason): void
    {
        $payment->getConnection()->transaction(function () use ($payment, $reason) {
            Company::query()->lockForUpdate()->firstOrFail();
            $document = Document::query()->lockForUpdate()->findOrFail($payment->document_id);
            NoteAnnulment::assertNotBusy($document);
            $payment = DocumentPayment::query()->lockForUpdate()->findOrFail($payment->id);
            if (\App\Models\Tenant\DocumentNoteRefund::where('document_payment_id',$payment->id)->whereNull('reversed_at')->exists()) FiscalAmounts::error('payment','Revierta las devoluciones asociadas antes de revertir este cobro.');
            if ($payment->receipt_parent_id) FiscalAmounts::error('payment','Revierta el pago que originó este cargo IGTF.');
            if ($payment->reversed_at) return;
            if (trim($reason)==='') FiscalAmounts::error('reason','Indique el motivo de reversión.');
            // ######## INICIO DESEMBOLSOS DE VUELTO ########
            if ($payment->getConnection()->getSchemaBuilder()->hasTable('document_change_disbursements')) {
                foreach ($payment->change_disbursements()->lockForUpdate()->get() as $disbursement) {
                    if (!$disbursement->reversed_at) $disbursement->forceFill(['reversed_at'=>now()])->save();
                }
            }
            // ######## FIN DESEMBOLSOS DE VUELTO ########
            $payment->cashDocumentPayments()->delete();
            $payment->forceFill(['reversed_at'=>now(),'reversal_reason'=>$reason,'reversed_by'=>auth()->id()])->save();
            DocumentPayment::where('receipt_parent_id',$payment->id)->update(['reversed_at'=>now(),'reversal_reason'=>$reason,'reversed_by'=>auth()->id()]);
            $tax = \App\Models\Tenant\DocumentTax::where('document_payment_id',$payment->id)->first();
            if ($tax) {
                $target = Document::findOrFail($tax->document_id);
                if ($target->id === $document->id) {
                    // Never rewrite the issued invoice when reversing its collection.
                    $target->additional_information = implode('|', array_merge((array)$target->additional_information, ['Pago IGTF revertido: '.$payment->operation_key.' '.$reason]));
                } else {
                    self::assertMutable($target);
                    $target->state_type_id = '11';
                    $target->additional_information = implode('|', array_merge((array)$target->additional_information, ['Reversión: '.$reason]));
                }
                $target->save();
            }
            self::updateSettlementState($document);
        });
    }

    public static function updateSettlementState(Document $document): void
    {
        // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
        $document=Document::withoutEagerLoads()->lockForUpdate()->findOrFail($document->id);
        $document->total_canceled=$document->exactBalance(true)->isLessThanOrEqualTo(0);
        // ######## FIN MONEDA DEL MEDIO DE COBRO ########
        if ($document->isDirty('total_canceled')) $document->save();
    }
}
// ######## FIN PERSISTENCIA FISCAL VENEZUELA ########
