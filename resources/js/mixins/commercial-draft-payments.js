// ######## INICIO CAPTURA DE COBROS COMERCIALES ########
import {appliedReceiptAmount, exactInput, normalizeExchangeRate} from '../helpers/exchange-rate-math'
import {suggestDraftPayment, summarizeDraftPayments} from '../helpers/draft-payment-balance'
import {isRecordedReceipt, paymentMethodCurrency} from '../helpers/payment-classification'

const editedAmounts = new WeakSet()

export default {
    data: () => ({draftPaymentSequence: 0}),
    computed: {
        draftPaymentRows() {
            return this.form?.[this.$options.draftPaymentCollection || 'payments'] || []
        },
        draftPaymentInput() {
            const form = this.form || {}
            return [
                form.total, form.total_payable, form.calculation_snapshot, form.currency_type_id,
                form.exchange_rate_sale, this.payment_method_types,
                this.draftPaymentRows.map(row => [row, row.payment_method_type_id, row.original_amount, row.payment]),
            ]
        },
        draftPaymentSummary() {
            const summary = summarizeDraftPayments(this.draftSummaryRows(), this.form || {}, this.$options.draftPaymentTarget)
            const symbol = this.currency_type?.symbol || this.form?.currency_type_id
            return {
                paid: summary.paid === null ? '—' : `${symbol} ${summary.paid}`,
                missing: summary.missing === null ? '—' : `${symbol} ${summary.missing}`,
            }
        },
    },
    watch: {
        draftPaymentInput: 'refreshDraftPaymentSuggestion',
    },
    methods: {
        draftSummaryRows() {
            return this.draftPaymentRows
        },
        registerDraftPayment(row) {
            this.$set(row, 'draftKey', `draft-${++this.draftPaymentSequence}`)
            this.$set(row, 'original_amount', '')
        },
        markDraftPaymentEdited(row) {
            editedAmounts.add(row)
        },
        changeDraftPaymentMethod(row) {
            if (isRecordedReceipt(row)) return
            row.payment_destination_id = null
            const currency = paymentMethodCurrency(this.payment_method_types, row.payment_method_type_id)
            if (currency === row.currency_type_id) return
            editedAmounts.delete(row)
            this.$set(row, 'currency_type_id', currency)
            this.$set(row, 'original_amount', this.suggestDraftRow(row, currency))
            this.$set(row, 'payment', null)
        },
        suggestDraftRow(row, currency) {
            const form = {...this.form, payments: this.draftPaymentRows}
            return suggestDraftPayment(form, currency, row, this.$options.draftPaymentTarget)
        },
        refreshDraftPaymentSuggestion() {
            const row = this.draftPaymentRows[this.draftPaymentRows.length - 1]
            if (!row?.draftKey || isRecordedReceipt(row) || editedAmounts.has(row)) return
            const currency = paymentMethodCurrency(this.payment_method_types, row.payment_method_type_id)
            const received = this.suggestDraftRow(row, currency)
            if (row.original_amount !== received) this.$set(row, 'original_amount', received)
        },
        draftPaymentPayload(rows = this.draftPaymentRows) {
            return rows.flatMap(row => {
                if (!row.draftKey || isRecordedReceipt(row)) return [row]
                const {draftKey, ...input} = row
                if (!editedAmounts.has(row) && !input.original_amount && !input.reference && !input.filename) return []

                const currency = paymentMethodCurrency(this.payment_method_types, input.payment_method_type_id)
                if (!currency) throw new Error('Seleccione un método de pago válido.')
                input.currency_type_id = currency
                input.exchange_rate = normalizeExchangeRate(this.form.exchange_rate_sale)
                input.original_amount = exactInput(String(input.original_amount ?? ''))
                const applied = appliedReceiptAmount(input, this.form.currency_type_id)
                if (applied.compare(0) <= 0) throw new Error('El importe aplicado debe ser positivo.')
                input.payment = applied.final(2)
                return [input]
            })
        },
        validatedDraftPaymentPayload(rows) {
            try {
                return this.draftPaymentPayload(rows)
            } catch (error) {
                this.$message.error(error.message)
                return null
            }
        },
    },
}
// ######## FIN CAPTURA DE COBROS COMERCIALES ########
