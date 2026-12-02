// ######## INICIO PRESENTACION DEL SALDO EN DIALOGO POS ########
import {quotePaymentDialog, suggestDialogReceipt} from '../helpers/pos-dialog-payment'
import {exactAmount, normalizeExchangeRate} from '../helpers/exchange-rate-math'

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
            return {paid: this.dialogMoney(quote?.principal_applied), missing: this.dialogMoney(quote?.balance)}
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
