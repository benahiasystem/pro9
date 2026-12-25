import {rateMultiply, exactAmount, exactSum, exactValue, allocateExact} from './exchange-rate-math'
import {isRecordedReceipt} from './payment-classification'

// UI creation flows never carry received retentions, including restored drafts.
export function withoutDraftRetentions(form) {
    const result = {...form}
    for (const key of ['iva_retention_prevision', 'islr_retention_prevision', 'received_retentions']) delete result[key]
    return result
}

// ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
export function paymentConditionPayload(form) {
    const condition = form.payment_condition_id
    return {...form, payment_condition_id: condition === '03' ? '02' : condition,
        fee: condition === '01' ? [] : form.fee}
}

// New cash drafts remain editable when switching back, but credit may only
// carry receipts that were already recorded by an earlier operation.
export function invoicePaymentsForCondition(form) {
    const payments = form.payments || []
    return ['02', '03'].includes(form.payment_condition_id) ? payments.filter(isRecordedReceipt) : payments
}
// ######## FIN CLASIFICACION DE COBROS Y CAJA ########

export function collectionTarget(form) {
    // Read the original reactive property even when total_payable was added later
    // to a legacy Vue 2 draft; otherwise the cached target can remain stale.
    const total = form.total ?? '0'
    const amount = exactAmount(form.total_payable ?? total)
    return amount.compare(0) < 0 ? '0.00' : amount.final(2)
}


// Suggested amounts belong to the open form, never to persisted receipts or payloads.
const suggestedPayments = new WeakMap()
const editedPayments = new WeakSet()
const suggestedInstallments = new WeakMap()

/** Invoice edit rollback preserves suggestion ownership on the original rows. */
export function captureCreationSuggestions(form) {
    const payments=(form.payments || []).map(row=>({row,suggestion:suggestedPayments.get(row),edited:editedPayments.has(row)}))
    const installments=(form.fee || []).map(row=>({row,suggestion:suggestedInstallments.get(row)}))
    return () => {
        for (const {row,suggestion,edited} of payments) {
            if (suggestion===undefined) suggestedPayments.delete(row);else suggestedPayments.set(row,suggestion)
            if (edited) editedPayments.add(row);else editedPayments.delete(row)
        }
        for (const {row,suggestion} of installments) {
            if (suggestion===undefined) suggestedInstallments.delete(row);else suggestedInstallments.set(row,suggestion)
        }
    }
}

// Only replace amounts still owned by the suggestion; entered and saved
// installments remain untouched when receipts or document totals change.
export function suggestInstallments(form, target = null) {
    try {
        target = target ?? collectionTarget(form)
        const rows = form.fee || []
        const available = []
        const fixed = []
        for (const row of rows) {
            const previous = suggestedInstallments.get(row)
            const unchanged = previous !== undefined && String(row.amount) === previous
            if (row.id == null && (unchanged || (previous === undefined && exactValue(row, 'amount').compare(0) === 0))) available.push(row)
            else fixed.push(row)
        }
        if (!available.length) return
        const balance = exactAmount(target).minus(exactSum((form.payments || []).map(row => exactValue(row, 'payment'))))
            .minus(exactSum(fixed.map(row => exactValue(row, 'amount'))))
        const amounts = allocateExact(balance.compare(0) > 0 ? balance : '0', available.map(() => '1'), 2)
        available.forEach((row, index) => {
            row.amount = amounts[index]
            row.allocation_weight = '1'
            suggestedInstallments.set(row, String(row.amount))
        })
    } catch (error) {
        // While typing an incomplete decimal, keep the last valid suggestions.
    }
}

// Recalculate only untouched suggestions on a copy of the confirmed invoice.
export function confirmedCollection(form, total, rate) {
    const payments = (form.payments || []).map(row => {
        if (isRecordedReceipt(row)) return row
        const copy = {...row}
        if (row.currency_type_id === 'USD' && row.original_amount != null && form.currency_type_id === 'VES') {
            copy.payment = rateMultiply(row.original_amount, rate, 2)
        }
        if (suggestedPayments.has(row)) suggestedPayments.set(copy, suggestedPayments.get(row))
        if (editedPayments.has(row)) editedPayments.add(copy)
        return copy
    })
    const fee = (form.fee || []).map(row => {
        const copy = {...row}
        if (suggestedInstallments.has(row)) suggestedInstallments.set(copy, suggestedInstallments.get(row))
        return copy
    })
    const confirmed = {...form, payments, fee, total, total_payable: total}
    if (form.payment_condition_id === '01') suggestRemainingPayment(confirmed, payments, {refreshSuggested:true})
    else suggestInstallments(confirmed, total)
    return confirmed
}

export function markPaymentEdited(payment) {
    suggestedPayments.delete(payment)
    editedPayments.add(payment)
}

export function suggestRemainingPayment(form, payments = form.payments || [], {refreshSuggested = false} = {}) {
    const last = payments[payments.length - 1]
    if (!last || isRecordedReceipt(last)) return
    const previous = refreshSuggested && suggestedPayments.get(last)
    if (refreshSuggested && (editedPayments.has(last) || last.id != null || last.document_id != null)) return
    // A nonzero amount is editable automatically only while it is still our suggestion.
    if (previous && (last.payment !== previous.amount || form.currency_type_id !== previous.documentCurrency)) {
        markPaymentEdited(last)
        return
    }
    if (!previous && exactValue(last, 'payment').compare(0) !== 0) return
    // A payment in another currency requires an explicit amount in that currency.
    if (last.currency_type_id && last.currency_type_id !== form.currency_type_id) return
    const entered = exactSum(payments.slice(0, -1).map(row => exactValue(row, 'payment')))
    const remaining = exactAmount(collectionTarget(form)).minus(entered)
    last.payment = remaining.compare(0) > 0 ? remaining.final(2) : '0.00'
    if (refreshSuggested) {
        suggestedPayments.set(last, {amount: last.payment, documentCurrency: form.currency_type_id})
        if (last.currency_type_id === form.currency_type_id && last.original_amount != null) last.original_amount = last.payment
    }
    if (last.calculation_snapshot?.values?.payment) {
        last.calculation_snapshot = {...last.calculation_snapshot, values: {...last.calculation_snapshot.values, payment: exactAmount(last.payment).fraction()}}
    }
}
