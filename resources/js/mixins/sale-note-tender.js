import {defaultChangeDisbursements, validateChangeDisbursements} from '../helpers/change-disbursements'
import {loadCalculationContext} from '../helpers/calculation-context'
import {exactAmount, exactValue} from '../helpers/exchange-rate-math'
import {convertExact, localPaymentDecision, localPaymentQuote} from '../helpers/local-payment-quote'
import {isRecordedReceipt} from '../helpers/payment-classification'
import {totalTendered} from '../helpers/tendered-receipt'
import {suggestDraftPayment} from '../helpers/draft-payment-balance'

// Only the creation form accepts gross tenders. Keep the editable amounts separate
// from the net payments used for the balance and installment suggestions.
export default {
    data: () => ({tenderContext: null, tenderError: '', tenderGeneration: 0}),
    computed: {
        creatingNote() {
            return !this.id && !this.form.id
        },
        tenderDates() {
            if (!this.creatingNote) return ''
            return [...new Set((this.form.payments || []).filter(row => !isRecordedReceipt(row))
                .map(row => row.date_of_payment).filter(Boolean))].sort().join(',')
        },
        noteTender() {
            if (!this.creatingNote || !this.form.payments?.length) return null
            return this.quoteNotePayments(this.form.payments)
        },
        noteChangeReceipts() {
            return Object.entries(this.noteTender?.rows || {})
                .filter(([, payment]) => exactAmount(payment.change).compare(0) > 0)
                .map(([index, payment]) => ({index: Number(index), payment, row: this.form.payments[index]}))
        },
        noteTotals() {
            if (!this.creatingNote || this.noteTender?.error) return null
            const currency = this.form.currency_type_id
            const other = currency === 'VES' ? 'USD' : 'VES'
            const quote = this.noteTender?.quote
            const change = (quote?.payments || []).reduce((sum, payment) =>
                sum.plus(convertExact(payment.change, payment.currency_type_id, currency, payment.exchange_rate)),
                exactAmount('0'))
            let equivalent = '—'
            try {
                const converted = convertExact(change, currency, other, this.form.exchange_rate_sale)
                equivalent = (other === 'USD' ? '$ ' : 'Bs. ') + converted.final(2)
            } catch (_) { /* Sin una tasa válida solo se muestra el vuelto documental. */ }
            return {
                igtf: quote?.tax_in_document_currency ?? '0.00',
                payable: this.noteTender?.totalToCollect ?? exactValue(this.form, 'total').final(2),
                change: change.final(2),
                equivalent,
            }
        },
    },
    watch: {
        tenderDates: {immediate: true, handler: 'refreshTenderContext'},
        tenderContext() { this.refreshDraftPaymentSuggestion() },
    },
    methods: {
        noteChangeInputs(tender) {
            const inputs = tender.inputs.slice()
            for (const {index, payment, row} of this.noteChangeReceipts) {
                const args = [payment, this.payment_method_types, this.payment_destinations, this.form.establishment_id]
                const lines = row.change_disbursements ?? defaultChangeDisbursements(...args)
                const result = validateChangeDisbursements(lines, ...args)
                if (!result.valid) throw new Error(result.message)
                const position = tender.inputPositions[index]
                inputs[position] = {...inputs[position], change_disbursements: lines.map(line => ({...line}))}
            }
            return inputs
        },
        quoteNotePayments(payments) {
            try {
                const inputs = [], pending = [], positions = [], inputPositions = {}
                let paid = exactAmount('0')
                for (const [index, row] of payments.entries()) {
                    const [input] = this.draftPaymentPayload([row])
                    if (!input) continue
                    if (isRecordedReceipt(row)) {
                        paid = paid.plus(exactValue(row, 'payment'))
                        inputs.push(input)
                    } else {
                        const tender = {...input, tendered_amount: input.original_amount}
                        // Empty drafts and previously recorded receipts have different positions in the payload.
                        delete tender.change_disbursements
                        inputPositions[index] = inputs.length
                        inputs.push(tender)
                        pending.push(tender)
                        positions.push(index)
                    }
                }
                if (!pending.length) return null
                if (!this.tenderContext || this.tenderContext.datesKey !== this.tenderDates) {
                    return {error: this.tenderError || 'Espere la verificación del IGTF.'}
                }
                const previouslyPaid = paid
                const due = exactValue(this.form, 'total_payable').minus(previouslyPaid)
                const context = this.tenderContext.value
                const quote = localPaymentQuote({principal_due_exact: due.fraction(), currency_type_id: this.form.currency_type_id,
                    exchange_rate_sale: this.form.exchange_rate_sale, payments: pending}, context, context.methods, '80')
                const rows = {}
                quote.payments.forEach((part, index) => {
                    pending[index].quoted_tax_amount = part.tax_amount
                    rows[positions[index]] = part
                    paid = paid.plus(part.payment_exact)
                })
                // The receipt settles cents, but the document total uses the original
                // commercial fraction plus the exact tax (CalculationExpectation).
                const tax = exactAmount(quote.total_with_tax_exact).minus(due)
                const totalToCollect = exactValue(this.form, 'total').plus(tax).final(2)
                const currency = this.form.currency_type_id
                const singleCurrency = pending.every(row => row.currency_type_id === currency)
                const adjustment = singleCurrency
                    ? previouslyPaid.plus(quote.balance_exact).plus(quote.received_by_currency[currency]).minus(totalToCollect).final(2)
                    : '0.00'
                return {inputs, inputPositions, rows, paid, quote, totalToCollect, adjustment}
            } catch (error) {
                return {error: error.message}
            }
        },
        async refreshTenderContext() {
            const datesKey = this.tenderDates
            const generation = ++this.tenderGeneration
            this.tenderContext = null
            this.tenderError = ''
            if (!datesKey) return
            try {
                const value = await loadCalculationContext(this.$http, {dates: datesKey.split(',')}, true)
                if (generation === this.tenderGeneration) this.tenderContext = {datesKey, value}
            } catch (_) {
                if (generation === this.tenderGeneration) this.tenderError = 'No se pudo verificar el IGTF.'
            }
        },
        suggestDraftRow(row, currency) {
            const others = this.draftPaymentRows.filter(item => item !== row)
            const previous = this.creatingNote && others.length ? this.quoteNotePayments(others) : null
            if (previous?.error) return ''
            const payments = previous ? [{payment: previous.paid.fraction()}] : others
            const principal = suggestDraftPayment({...this.form, payments}, currency, null, 'total_payable')
            if (!principal || !this.creatingNote || !this.tenderContext) return principal
            try {
                const context = this.tenderContext.value
                const decision = localPaymentDecision({...row, currency_type_id: currency}, context, context.methods, this.form.currency_type_id)
                return decision.status === 'subject' && context.enabled ? totalTendered(principal, context.rate) : principal
            } catch (_) {
                return principal
            }
        },
    },
}
