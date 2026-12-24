// ######## INICIO COTIZACION LOCAL EXACTA ########
import {exactAmount as D, exactInput, exactValue, normalizeExchangeRate} from './exchange-rate-math'
import {splitTendered} from './tendered-receipt'
import {isRecordedReceipt} from './payment-classification'

const min = (a, b) => a.compare(b) < 0 ? a : D(b)
const max = (a, b) => a.compare(b) > 0 ? a : D(b)
const settled = value => D(D(value).final(2))
const tax = (net, rate) => settled(D(net).times(rate).dividedBy('100'))
function collectedTax(row) {
    if (row.igtf_status !== 'subject') return D('0')
    const input = row.inclusive
    return input && !input.capped && row.original_amount.compare(input.principal) === 0
        ? input.tax : tax(row.original_amount, row.percentage)
}
export function convertExact(amount, from, to, rate) {
    if (!['VES', 'USD'].includes(from) || !['VES', 'USD'].includes(to)) throw new Error('Seleccione una moneda válida.')
    if (from === to) return D(amount)
    const value = D(normalizeExchangeRate(rate))
    return from === 'USD' ? D(amount).times(value) : D(amount).dividedBy(value)
}
export function localPaymentDecision(row, context, methods, documentCurrency) {
    const date = row.date_of_payment
    const profile = context?.dates?.[date]
    if (!profile) throw new Error('Espere el contexto fiscal de la fecha del cobro.')
    const method = methods.find(value => String(value.id) === String(row.payment_method_type_id))
    if (!method || ![true, 1, '1'].includes(method.is_active) || !['cash', 'account'].includes(method.collection_kind)) throw new Error('Seleccione un método de pago activo.')
    const currency = row.currency_type_id || documentCurrency
    if (currency !== method.currency_type_id) throw new Error('La moneda del cobro debe coincidir con el método seleccionado.')
    const subject = profile.issuer_spe && currency === 'USD' && method.collection_kind === 'cash'
    return {profile, method, currency, status: subject ? 'subject' : 'not_applicable'}
}
function reason(row) {
    return row.reused ? 'Cobro ya registrado.' : row.igtf_status === 'subject' ? 'Cobro sujeto a IGTF.'
        : !row.issuerSpe ? 'El emisor no tiene un perfil de sujeto pasivo especial vigente.'
            : row.currency_type_id !== 'USD' ? 'El cobro no es en USD.' : 'El cobro tiene intermediación financiera.'
}
function normalize(row, request, context, methods, fiscalAllocation) {
    const reused = isRecordedReceipt(row)
    const decision = reused || !fiscalAllocation ? null : localPaymentDecision(row, context, methods, request.currency_type_id)
    const method = decision?.method || methods.find(value => String(value.id) === String(row.payment_method_type_id))
    if (!reused && (!method || ![true, 1, '1'].includes(method.is_active))) throw new Error('Seleccione un método de pago activo.')
    const currency = row.currency_type_id || request.currency_type_id
    if (!reused && currency !== method.currency_type_id) throw new Error('La moneda del cobro debe coincidir con el método seleccionado.')
    if (currency !== request.currency_type_id && (row.original_amount == null || row.exchange_rate == null)) throw new Error('Indique el importe y la tasa de la moneda recibida.')
    const rate = normalizeExchangeRate(row.exchange_rate ?? request.exchange_rate_sale)
    const status = decision?.status || 'not_applicable'
    const percentage = status === 'subject' ? context.rate : '0'
    if (status === 'subject' && (!context.enabled || D(percentage || '0').compare(0) <= 0)) throw new Error('Configure y habilite el IGTF antes de registrar pagos sujetos.')
    let original = D(exactInput(String(row.original_amount ?? row.payment)))
    let inclusive = null
    if (fiscalAllocation && !reused && Object.prototype.hasOwnProperty.call(row, 'tendered_amount')) {
        const gross = settled(exactInput(String(row.tendered_amount)))
        if (gross.compare(0) <= 0) throw new Error('Indique un total entregado positivo.')
        const split = splitTendered(gross.final(2), percentage)
        original = D(split.principal)
        inclusive = {gross, principalExact: split.principalExact, principal: original, tax: D(split.tax), rate: percentage, capped: false}
    }
    if (original.compare(0) <= 0 || settled(original).compare(0) <= 0) throw new Error('El importe recibido debe ser positivo y liquidable en céntimos.')
    original = settled(original)
    const converted = convertExact(original, currency, request.currency_type_id, rate)
    return {currency_type_id: currency, exchange_rate: rate, original_amount: original,
        payment: reused ? exactValue(row, 'payment') : settled(converted), change: D('0'),
        igtf_status: status, reused, cash: !reused && method?.collection_kind === 'cash', inclusive,
        issuerSpe: !!decision?.profile.issuer_spe, percentage, settlement: null}
}
function finish(rows, payable) {
    for (const row of rows) {
        const input = row.inclusive
        if (!input || row.reused) continue
        const net = row.original_amount
        if (rows.length === 1 && row.payment.compare(payable) === 0 && net.plus(tax(net, input.rate)).compare(input.gross) <= 0) input.capped = true
        const collected = collectedTax(row)
        row.change = input.gross.minus(net).minus(collected)
        if (row.change.compare(0) < 0) throw new Error('El total entregado no cubre el principal y su IGTF.')
        if (row.change.compare(0) > 0 && !row.cash) throw new Error('El total bancario debe coincidir con el principal y su IGTF, sin vuelto.')
    }
}
// ######## INICIO CONCILIACION DEL VUELTO CON IGTF ########
function reconcileTaxedTender(rows, payable, excess, cash) {
    if (rows.some(row => row.reused)) return excess
    let gross = D('0'), exactTax = D('0'), appliedTax = D('0'), taxedRow = null
    for (const row of rows) {
        const receivedTax = collectedTax(row)
        const convertedTax = convertExact(receivedTax, row.currency_type_id, 'VES', row.exchange_rate)
        exactTax = exactTax.plus(convertedTax)
        appliedTax = appliedTax.plus(settled(convertedTax))
        gross = gross.plus(convertExact(row.original_amount, row.currency_type_id, 'VES', row.exchange_rate)).plus(convertedTax)
        if (receivedTax.compare(0) > 0) taxedRow = row
    }
    if (!taxedRow || appliedTax.compare(settled(exactTax)) !== 0) return excess
    const change = settled(gross).minus(settled(payable.plus(exactTax)))
    if (change.compare(0) <= 0 || change.compare(cash) > 0 || change.compare(excess) === 0) return excess
    const adjusted = taxedRow.payment.plus(change.minus(excess))
    if (adjusted.compare(0) <= 0) return excess
    taxedRow.settlement = adjusted
    return change
}
// ######## FIN CONCILIACION DEL VUELTO CON IGTF ########
function allocateInvoice(rows, payable, currency, commercialTotal) {
    const sum = rows.reduce((total, row) => total.plus(row.payment), D('0'))
    // ######## INICIO PRIORIDAD DE VUELTO EN MONEDA DOCUMENTAL ########
    const excess = max(sum.minus(payable), '0')
    const cashInDocumentCurrency = rows.filter(row => row.cash && row.currency_type_id === currency)
        .reduce((total, row) => total.plus(min(row.payment, row.original_amount)), D('0'))
    const returnInDocumentCurrency = excess.compare(0) > 0 && excess.compare(excess.final(2)) === 0 &&
        cashInDocumentCurrency.compare(excess) >= 0
    // ######## FIN PRIORIDAD DE VUELTO EN MONEDA DOCUMENTAL ########
    const closing = rows.filter(row => currency === 'VES' && row.currency_type_id === 'USD' && row.cash).slice(-1)[0]
    if (closing && !returnInDocumentCurrency) {
        const remaining = payable.minus(sum.minus(closing.payment))
        if (remaining.compare(0) > 0) {
            const due = settled(convertExact(remaining, currency, 'USD', closing.exchange_rate))
            if (due.compare(0) > 0 && due.compare(closing.original_amount) <= 0) {
                const change = closing.original_amount.minus(due)
                if (change.compare(0) > 0) { closing.original_amount = due; closing.change = change }
                if (change.compare(0) > 0 || closing.payment.compare(remaining) !== 0) { closing.payment = remaining; closing.settlement = remaining }
                finish(rows, payable)
                return
            }
        }
    }
    let remaining = returnInDocumentCurrency && currency === 'VES' && payable.compare(commercialTotal) === 0
        ? reconcileTaxedTender(rows, payable, excess, cashInDocumentCurrency) : excess
    for (const row of rows) {
        if (!row.cash || remaining.compare(0) <= 0 || (returnInDocumentCurrency && row.currency_type_id !== currency)) continue
        const share = min(remaining, returnInDocumentCurrency ? min(row.payment, row.original_amount) : row.payment)
        const change = convertExact(share, currency, row.currency_type_id, row.exchange_rate)
        if (rows.length === 1 && settled(change).compare(0) === 0) row.settlement = row.payment.minus(share)
        else {
            if (change.compare(change.final(2)) !== 0) throw new Error('El vuelto convertido requiere un importe liquidable en céntimos.')
            if (change.compare(row.original_amount) > 0) throw new Error('El vuelto supera el efectivo recibido.')
            row.change = change; row.original_amount = row.original_amount.minus(change); row.payment = row.payment.minus(share)
        }
        remaining = remaining.minus(share)
    }
    if (remaining.compare(0) > 0) throw new Error('El exceso sólo puede devolverse desde el efectivo recibido.')
    finish(rows, payable)
}
function allocateSaleNote(rows, payable, currency) {
    const historical = rows.filter(row=>row.reused).reduce((sum,row)=>sum.plus(row.payment),D('0'))
    const target = payable.minus(historical)
    if (target.compare(0) < 0 || target.compare(target.final(2)) !== 0) throw new Error('El saldo después de los abonos debe ser no negativo y expresarse en céntimos.')
    let remaining = max(rows.filter(row=>!row.reused).reduce((total, row) => total.plus(row.payment), D('0')).minus(target), '0')
    // ######## INICIO VUELTO DE NOTA EN MONEDA DOCUMENTAL ########
    const localCash = rows.filter(row => row.cash && row.currency_type_id === currency)
        .reduce((total, row) => total.plus(row.payment), D('0'))
    const useLocalCash = localCash.compare(remaining) >= 0
    // ######## FIN VUELTO DE NOTA EN MONEDA DOCUMENTAL ########
    for (const row of rows) {
        if (!row.cash || remaining.compare(0) <= 0 || (useLocalCash && row.currency_type_id !== currency)) continue
        const share = min(remaining, row.payment)
        const change = convertExact(share, currency, row.currency_type_id, row.exchange_rate)
        if (change.compare(change.final(2)) !== 0) throw new Error('El vuelto no puede expresarse en céntimos de la moneda recibida; ajuste el importe.')
        if (change.compare(row.original_amount) > 0) throw new Error('El vuelto supera el importe recibido.')
        row.payment = row.payment.minus(share); row.change = change; row.original_amount = row.original_amount.minus(change)
        remaining = remaining.minus(share)
    }
    if (remaining.compare(0) > 0) throw new Error('El exceso sólo puede devolverse desde el efectivo recibido.')
}
export function localPaymentQuote(request, context, methods, kind = '01') {
    const fiscalAllocation = kind !== '80' || request.payments.some(row => row.tendered_amount != null ||
        methods.some(method => String(method.id) === String(row.payment_method_type_id) &&
            method.currency_type_id === 'USD' && method.collection_kind === 'cash'))
    const payable = D(request.principal_due_exact ?? exactInput(String(request.principal_due)))
    if (payable.compare(0) < 0) throw new Error('El saldo no puede ser negativo.')
    if (!fiscalAllocation && payable.compare(payable.final(2)) !== 0) throw new Error('El importe liquidable debe expresarse en céntimos.')
    const rows = request.payments.map(row => normalize(row, request, context, methods, fiscalAllocation))
    if (fiscalAllocation) allocateInvoice(rows, payable, request.currency_type_id, request.commercial_total_exact ?? payable)
    else allocateSaleNote(rows, payable, request.currency_type_id)
    let applied = D('0'), taxDocument = D('0')
    const received = {}, tendered = {}
    const taxBases = []
    let receivedTax = D('0')
    const payments = rows.map((row, index) => {
        const converted = convertExact(row.original_amount, row.currency_type_id, request.currency_type_id, row.exchange_rate)
        const collected = collectedTax(row)
        if (fiscalAllocation && !row.reused) row.payment = row.settlement ?? settled(converted)
        applied = applied.plus(row.payment)
        if (row.igtf_status === 'subject') {
            const split = row.inclusive
            const base = request.currency_type_id === 'USD' && split && !split.capped && row.original_amount.compare(split.principal) === 0
                ? D(split.principalExact) : row.payment
            taxBases[index] = base.fraction()
            // A sale note carries only tax actually collected in the payment currency.
            if (kind !== '80' || collected.compare(0) > 0) {
                taxDocument = taxDocument.plus(base.times(row.percentage).dividedBy(100))
            }
            receivedTax = receivedTax.plus(convertExact(collected, row.currency_type_id, request.currency_type_id, row.exchange_rate))
        }
        if (!row.reused) {
            const net = row.original_amount.plus(collected), money = row.currency_type_id
            received[money] = (received[money] || D('0')).plus(net)
            tendered[money] = (tendered[money] || D('0')).plus(net).plus(row.change)
        }
        return {currency_type_id: row.currency_type_id, original_amount: row.original_amount.final(2), payment: row.payment.decimal(), payment_exact:row.payment.fraction(),
            exchange_rate: row.exchange_rate, change: row.change.final(2), tax_amount: collected.final(2), igtf_status: row.igtf_status,
            reused: row.reused, reason: reason(row), settlement_adjustment: row.settlement === null ? null : row.payment.minus(converted).final(2),
            settlement_adjustment_exact: row.settlement === null ? null : row.payment.minus(converted).fraction()}
    })
    const totalExact = D(request.commercial_total_exact ?? payable.fraction()).plus(taxDocument)
    const totalPayable = settled(totalExact)
    const appliedTax = totalPayable.minus(settled(request.commercial_total_exact ?? payable))
    const balance = request.commercial_total_exact == null ? max(payable.minus(applied),'0')
        : max(totalPayable.minus(applied).minus(appliedTax).minus(request.settlements_exact || '0'),'0')
    const taxAdjustment = appliedTax.minus(receivedTax)
    return {payments, tax_bases_exact: taxBases, tax_adjustment: taxAdjustment.decimal(), principal_due: payable.final(2), principal_applied: applied.final(2), tax_in_document_currency: taxDocument.final(2),
        total_with_tax: totalPayable.final(2), total_with_tax_exact:totalExact.fraction(), balance:balance.final(2), balance_exact:balance.fraction(),
        settlement_adjustment_exact:totalPayable.minus(totalExact).fraction(),
        received_by_currency: Object.fromEntries(Object.entries(received).map(([key, amount]) => [key, amount.final(2)])),
        tendered_by_currency: Object.fromEntries(Object.entries(tendered).map(([key, amount]) => [key, amount.final(2)])),
        can_submit: true, igtf_enabled: context.enabled, igtf_rate: context.rate}
}
// A corrected summary is presentation only. Never replace the tendered inputs.
export function quoteFromCalculation(previous, summary) {
    const applied = summary.payments.reduce((sum, row) => sum.plus(row.payment_exact ?? row.payment), D('0'))
    const tax = summary.totals?.total != null && summary.total_with_tax_exact != null
        ? D(summary.total_with_tax_exact).minus(summary.totals.total)
        : summary.payments.reduce((sum, row) => sum.plus(convertExact(row.tax_amount, row.currency_type_id, summary.currency_type_id, row.exchange_rate)), D('0'))
    const received = {}, tendered = {}
    const payments = summary.payments.map((row,index) => {
        if (!row.reused) {
            const net = D(row.original_amount).plus(row.tax_amount), money = row.currency_type_id
            received[money] = (received[money] || D('0')).plus(net)
            tendered[money] = (tendered[money] || D('0')).plus(net).plus(row.change)
        }
        return {...previous.payments?.[index], ...row}
    })
    return {...previous, server_verified:true, tax_bases_exact: null, tax_adjustment: null, payments, principal_applied:applied.final(2), tax_in_document_currency:tax.final(2),
        igtf_enabled:summary.igtf_enabled,igtf_rate:summary.igtf_rate,
        total_with_tax:summary.total_with_tax, total_with_tax_exact:summary.total_with_tax_exact,
        balance:summary.balance, balance_exact:summary.balance_exact, settlement_adjustment_exact:summary.settlement_adjustment_exact,
        received_by_currency:Object.fromEntries(Object.entries(received).map(([key,value])=>[key,value.final(2)])),
        tendered_by_currency:Object.fromEntries(Object.entries(tendered).map(([key,value])=>[key,value.final(2)]))}
}
// ######## FIN COTIZACION LOCAL EXACTA ########
