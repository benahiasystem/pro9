// ######## INICIO PRESENTACION DEL SALDO EN DIALOGO POS ########
import {quotePaymentDialog, suggestDialogReceipt} from '../helpers/pos-dialog-payment'
import {exactAmount, normalizeExchangeRate} from '../helpers/exchange-rate-math'
import {isRecordedReceipt} from '../helpers/payment-classification'

const suggestedRows = new WeakSet()
const rowKeys = new WeakMap()
let nextRowKey = 0

export default {
    computed: {
        dialogExchangeRate() {
            try {
                return exactAmount(normalizeExchangeRate(this.exchangeRateSale)).decimal(8)
            } catch (_) {
                return 'No disponible'
            }
        },
        dialogPaymentQuote() {
            if (!this.showDialog) return null
            return quotePaymentDialog(this.fiscalQuoteRequest(this.draftPayments), this.draftPayments,
                this.localCalculationContext, this.documentTypeId)
        },
        dialogPaymentProgress() {
            const quote = this.dialogPaymentQuote
            const paid = quote ? exactAmount(quote.principal_applied).plus(quote.tax_in_document_currency).final(2) : null
            return {paid: this.dialogMoney(paid), missing: this.dialogMoney(quote?.balance)}
        },
    },
    watch: {
        localCalculationContext(context) {
            const row = this.draftPayments[this.draftPayments.length - 1]
            if (context && row && suggestedRows.has(row) && exactAmount(row.payment || '0').compare(0) === 0) this.applyDialogSuggestion(row)
        },
    },
    methods: {
        dialogRowKey(row) {
            if (!rowKeys.has(row)) rowKeys.set(row, ++nextRowKey)
            return rowKeys.get(row)
        },
        dialogMoney(amount) {
            if (amount == null) return '—'
            return `${this.currencyTypeId === 'USD' ? '$' : 'Bs.'} ${amount}`
        },
        isFullBolivarPayment(row) {
            try {
                const total = exactAmount(this.paymentTotal?.() ?? this.total)
                return total.compare(0) > 0 && total.compare(row.tendered_amount ?? row.payment) === 0
            } catch (_) {
                return false
            }
        },
        shouldSuggestFullPayment(row, methodId) {
            if (!this.useLocalCalculations || this.documentTypeId !== '01' || this.currencyTypeId !== 'VES' ||
                (this.paymentConditionId || '01') !== '01' || this.draftPayments.length !== 1 || isRecordedReceipt(row)) return false

            const method = this.receiptMethods.find(item => String(item.id) === String(methodId))
            if (method?.collection_kind !== 'cash') return false
            if (row.currency_type_id === 'VES' && method.currency_type_id === 'USD') return this.isFullBolivarPayment(row)
            if (row.currency_type_id !== 'USD' || method.currency_type_id !== 'VES') return false

            // Inspect the original USD quote before replacing its method. The gross
            // cents include IGTF and cannot be converted back to the invoice total.
            const previous = this.receiptMethods.find(item => String(item.id) === String(row.payment_method_type_id))
            const quote = this.dialogPaymentQuote
            return previous?.collection_kind === 'cash' && quote?.payments.length === 1 &&
                quote.payments[0].change === '0.00' && exactAmount(quote.balance_exact).compare(0) === 0
        },
        changePaymentMethodType(index, methodId) {
            const row = this.draftPayments[index]
            const suggest = this.shouldSuggestFullPayment(row, methodId)
            this.$set(row, 'payment_method_type_id', methodId)
            if (suggest) this.markDialogSuggestion(row)
            else this.refreshDialogSuggestedMethod(row)
            this.clearIncompatiblePaymentDestinations([row])
        },
        markDialogSuggestion(row) {
            suggestedRows.add(row)
            this.applyDialogSuggestion(row)
        },
        markDialogReceiptEdited(row) {
            suggestedRows.delete(row)
        },
        refreshDialogSuggestedMethod(row) {
            if (suggestedRows.has(row)) this.applyDialogSuggestion(row, true)
        },
        applyDialogSuggestion(row, changedMethod = false) {
            if (['02', '03'].includes(this.paymentConditionId) || !this.isCurrentPaymentDraft()) return
            const method = this.receiptMethods.find(value => String(value.id) === String(row.payment_method_type_id))
            const others = this.draftPayments.filter(value => value !== row)
            const proposal = suggestDialogReceipt(this.fiscalQuoteRequest(others), others,
                this.localCalculationContext, this.documentTypeId, row, method)
            if (changedMethod && !proposal) {
                this.$set(row, 'payment', '0')
                this.$set(row, 'original_amount', null)
                if (this.documentTypeId !== '80') this.$set(row, 'tendered_amount', '')
            }
            if (proposal) Object.entries(proposal).forEach(([key, value]) => this.$set(row, key, value))
        },
    },
}
// ######## FIN PRESENTACION DEL SALDO EN DIALOGO POS ########
