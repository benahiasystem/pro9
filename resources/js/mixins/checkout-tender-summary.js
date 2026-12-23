import {exactAmount, exactSum, normalizeExchangeRate} from '../helpers/exchange-rate-math'
import {isRecordedReceipt} from '../helpers/payment-classification'

// ######## INICIO TOTAL ENTREGADO EN POS Y GARAGE ########
export default {
    computed: {
        checkoutReceipts() {
            return (this.form.payments || []).map(row => this.paymentReceiptDetail(row))
        },
        checkoutTenderedTotal() {
            const currency = this.form.currency_type_id
            try {
                const amounts = this.checkoutReceipts.map((receipt, index) => {
                    const amount = exactAmount(receipt.tendered)
                    if (receipt.currency === currency) return amount
                    const rate = normalizeExchangeRate(this.form.payments[index].exchange_rate)
                    return receipt.currency === 'USD' ? amount.times(rate) : amount.dividedBy(rate)
                })
                return exactSum(amounts).final(2)
            } catch (_) {
                return '—'
            }
        },
        checkoutSingleTendered() {
            if ((this.checkoutAmountLocked ?? this.singleAmountLocked) || this.checkoutReceipts.length !== 1) return null
            const {tendered} = this.checkoutReceipts[0]
            return tendered === '—' ? null : tendered
        },
    },
    watch: {
        checkoutSingleTendered(value) {
            if (value === null) return
            // Preserve the user's text while typing, including a trailing decimal point.
            try {
                const input = String(this.enter_amount ?? '').trim().replace(/\.$/, '')
                if (exactAmount(input || '0').final(2) === value) return
            } catch (_) { /* Replace an obsolete entry with the current receipt. */ }
            this.enter_amount = value
        },
    },
    methods: {
        isRecordedReceipt,
        // ######## INICIO IMPORTE Y DETALLE EN MONEDA RECIBIDA ########
        paymentReceiptDetail(row) {
            const method = (this.payment_method_types || []).find(value => String(value.id) === String(row.payment_method_type_id))
            const currency = row.currency_type_id || method?.currency_type_id || this.form.currency_type_id
            const quoteRows = this.fiscalQuoteRows.filter(value => {
                try { return exactAmount(value.payment || '0').compare(0) > 0 } catch (_) { return false }
            })
            const quoteReady = this.igtfQuote && !this.igtfQuoteLoading && !this.igtfQuoteError &&
                this.igtfQuoteKey === this.fiscalQuoteKey
            const quoted = quoteReady ? this.igtfQuote.payments[quoteRows.indexOf(row)] : null
            const receipt = quoted && !quoted.reused ? quoted : row
            const sameCurrency = currency === this.form.currency_type_id
            const detail = {currency, tendered:'—', principal:'—', tax:'—', total:'—', equivalent:'—'}
            try {
                const principal = receipt.original_amount ?? (sameCurrency ? row.payment : null)
                const entered = row.tendered_original_amount ?? row.tendered_amount ??
                    (!isRecordedReceipt(row) && !this.fiscalPaymentsApplicable
                        ? row.original_amount ?? (sameCurrency ? row.payment : null)
                        : null)
                if (entered != null && entered !== '') detail.tendered = exactAmount(entered).final(2)
                if (principal == null || principal === '') return detail
                const net = exactAmount(principal)
                detail.principal = net.final(2)
                if (detail.tendered === '—') detail.tendered = net.final(2)
                const tax = receipt.tax_amount ?? (this.fiscalPaymentsApplicable && !isRecordedReceipt(row) ? null : '0')
                if (tax == null) return detail
                const total = net.plus(tax)
                detail.tax = exactAmount(tax).final(2)
                detail.total = total.final(2)
                if (entered == null || entered === '') {
                    const change = receipt === quoted ? quoted.change ?? '0' : '0'
                    detail.tendered = total.plus(change).final(2)
                }
                if (currency === 'USD') detail.equivalent = `Bs. ${total.times(normalizeExchangeRate(receipt.exchange_rate ?? row.exchange_rate)).final(2)}`
            } catch (_) { /* Los importes sin datos válidos quedan sin equivalencia. */ }
            return detail
        },
        // ######## FIN IMPORTE Y DETALLE EN MONEDA RECIBIDA ########
    },
}
// ######## FIN TOTAL ENTREGADO EN POS Y GARAGE ########
