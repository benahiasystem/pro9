// ######## INICIO SALDOS DE COBROS COMERCIALES ########
import {appliedReceiptAmount, exactAmount, exactValue, normalizeExchangeRate} from './exchange-rate-math'
import {isRecordedReceipt} from './payment-classification'

function draftPaidAmount(payments) {
    return payments.reduce((sum, row) => {
        if (row.draftKey && !isRecordedReceipt(row) && (row.original_amount == null || row.original_amount === '')) return sum
        return sum.plus(draftPaymentAmount(row))
    }, exactAmount(0))
}

export function summarizeDraftPayments(payments, form, totalField = 'total') {
    try {
        const paid = draftPaidAmount(payments)
        const missing = draftPaymentTarget(form, totalField).minus(paid)
        return {paid: paid.final(2), missing: missing.compare(0) > 0 ? missing.final(2) : '0.00'}
    } catch (_) {
        return {paid: null, missing: null}
    }
}

export function suggestDraftPayment(form, currency, excludedRow = null, totalField = 'total') {
    if (!['VES', 'USD'].includes(currency)) return ''
    try {
        const paid = draftPaidAmount(form.payments.filter(row => row !== excludedRow))
        const missing = draftPaymentTarget(form, totalField).minus(paid)
        const target = floorToCents(missing)
        if (target.compare(0) <= 0) return ''
        if (currency === form.currency_type_id) return target.final(2)

        const rate = normalizeExchangeRate(form.exchange_rate_sale)
        const converted = currency === 'USD' ? target.dividedBy(rate) : target.times(rate)
        const receipt = {currency_type_id: currency, exchange_rate: rate, original_amount: converted.final(2)}
        if (exactAmount(receipt.original_amount).compare(0) <= 0) return ''
        // A cent in the received currency can apply more than one documentary cent.
        if (appliedReceiptAmount(receipt, form.currency_type_id).compare(target) > 0) {
            receipt.original_amount = floorToCents(converted).final(2)
        }
        return appliedReceiptAmount(receipt, form.currency_type_id).compare(0) > 0 ? receipt.original_amount : ''
    } catch (_) {
        return ''
    }
}

function draftPaymentTarget(form, totalField) {
    // Track the reactive total even when an exact snapshot was added by a legacy Vue form.
    const total = form[totalField]
    return exactAmount(form.calculation_snapshot?.values?.[totalField] ?? total ?? 0)
}

function floorToCents(amount) {
    const rounded = exactAmount(amount.final(2))
    return rounded.compare(amount) > 0 ? rounded.minus('0.01') : rounded
}

export function draftPaymentAmount(row) {
    return isRecordedReceipt(row) || (!row.draftKey && row.calculation_snapshot?.values?.payment)
        ? exactValue(row, 'payment') : exactAmount(row.payment)
}

// ######## FIN SALDOS DE COBROS COMERCIALES ########
