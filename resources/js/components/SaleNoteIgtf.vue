<template>
    <small v-if="error" class="d-block text-danger" role="alert">{{ error }}</small>
    <small v-else-if="quote" class="d-block" role="status">
        Principal USD {{ quote.original_amount }} · IGTF USD {{ quote.tax_amount }}
        · Recibir USD {{ gross }} · Vuelto USD {{ quote.change }}
    </small>
</template>

<script>
import {loadCalculationContext} from '../helpers/calculation-context'
import {localPaymentQuote} from '../helpers/local-payment-quote'
import {exactAmount} from '../helpers/exchange-rate-math'
import {isRecordedReceipt} from '../helpers/payment-classification'

export default {
    props: ['row', 'rows', 'methods', 'currency', 'rate', 'due'],
    data: () => ({context: null, error: '', requestId: 0}),
    computed: {
        active() {
            const method = this.methods.find(m => String(m.id) === String(this.row.payment_method_type_id))
            return !isRecordedReceipt(this.row) && method?.currency_type_id === 'USD' && method.collection_kind === 'cash'
        },
        entries() {
            return (this.rows || [this.row]).filter(p => isRecordedReceipt(p) || p.original_amount || p.payment)
        },
        dates() {
            return this.active ? [...new Set(this.entries.map(p => p.date_of_payment).filter(Boolean))].sort().join(',') : ''
        },
        quote() {
            if (!this.active || !this.context) return null
            try {
                return localPaymentQuote({principal_due: this.due, currency_type_id: this.currency,
                    exchange_rate_sale: this.rate, payments: this.entries}, this.context, this.context.methods, '80')
                    .payments[this.entries.indexOf(this.row)] || null
            } catch (_) { return null }
        },
        gross() {
            return exactAmount(this.quote.original_amount).plus(this.quote.tax_amount).plus(this.quote.change).final(2)
        },
    },
    watch: {
        dates: {immediate: true, async handler(dates) {
            const id = ++this.requestId
            this.context = null
            this.error = ''
            if (!dates) return
            try {
                const context = await loadCalculationContext(this.$http, {dates: dates.split(',')}, true)
                if (this.requestId === id) this.context = context
            } catch (_) {
                if (this.requestId === id) this.error = 'No se pudo verificar el IGTF del cobro.'
            }
        }},
        quote: {immediate: true, handler(value) {
            if (isRecordedReceipt(this.row)) return
            if (value) this.$set(this.row, 'quoted_tax_amount', value.tax_amount)
            else this.$delete(this.row, 'quoted_tax_amount')
        }},
    },
}
</script>
