// ######## INICIO SALDO SUGERIDO EN POS Y GARAGE ########
import {appliedReceiptAmount, exactAmount, normalizeExchangeRate} from './exchange-rate-math'
import {suggestDraftPayment} from './draft-payment-balance'
import {localPaymentDecision, localPaymentQuote} from './local-payment-quote'
import {isRecordedReceipt} from './payment-classification'
import {totalTendered} from './tendered-receipt'

// ######## INICIO CONSERVAR TOTAL ENTREGADO AL ABRIR PAGOS ########
export function preserveDialogTender(rows, documentType) {
    if (!['01', '80'].includes(documentType)) return
    for (const row of rows) {
        if (isRecordedReceipt(row) || row.tendered_amount == null || String(row.tendered_amount).trim() === '') continue
        // An existing gross amount drives the calculation when the fiscal fields mount.
        row._tendered_edited = true
    }
}
// ######## FIN CONSERVAR TOTAL ENTREGADO AL ABRIR PAGOS ########

export function paymentDialogBaseline(form, total) {
    if (!form || (form.payments != null && !Array.isArray(form.payments)) || typeof total !== 'function') return null
    return JSON.stringify([form.payments ?? [], form.payment_condition_id, form.currency_type_id,
        form.exchange_rate_sale, form.customer_id, form.document_type_id, total()])
}

export function quotePaymentDialog(request, rows, context, kind) {
    if (!request || !context) return null
    try {
        for (const row of rows) {
            if (isRecordedReceipt(row)) continue
            const entered = row._tendered_edited ? row.tendered_amount : row.original_amount ?? row.payment
            if (entered != null && entered !== '' && exactAmount(entered).compare(0) !== 0 &&
                exactAmount(row.payment).compare(0) <= 0) return null
        }
        return localPaymentQuote(request, context, context.methods, kind)
    } catch (_) {
        return null
    }
}

export function suggestDialogReceipt(request, otherRows, context, kind, row, method) {
    if (!method || !context) return null
    try {
        const rate = normalizeExchangeRate(request.exchange_rate_sale)
        const quote = quotePaymentDialog(request, otherRows, context, kind)
        if (!quote) return null
        const currency = method.currency_type_id
        const received = suggestDraftPayment({
            total: quote.balance_exact, payments: [],
            currency_type_id: request.currency_type_id, exchange_rate_sale: rate,
        }, currency)
        if (!received) return null
        const amounts = {currency_type_id: currency, exchange_rate: rate, original_amount: received}
        amounts.payment = appliedReceiptAmount(amounts, request.currency_type_id).final(2)
        if (['01', '08', '80'].includes(kind)) {
            const decision = localPaymentDecision({...row, ...amounts}, context, context.methods, request.currency_type_id)
            if (decision.status === 'subject' && (!context.enabled || exactAmount(context.rate).compare(0) <= 0)) return null
            amounts.igtf_status = decision.status
            amounts.tendered_amount = totalTendered(received, decision.status === 'subject' ? context.rate : '0')
        }
        return amounts
    } catch (_) {
        return null
    }
}
// ######## FIN SALDO SUGERIDO EN POS Y GARAGE ########
