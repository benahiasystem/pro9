// ######## INICIO REGRESION SALDO SUGERIDO POS ########
const {test} = require('node:test')
const assert = require('node:assert/strict')
const load = require('./helpers/load-module.cjs')
const {paymentDialogBaseline, quotePaymentDialog, suggestDialogReceipt} = load('resources/js/helpers/pos-dialog-payment.js')

const date = '2026-12-01'
const ves = {id: 'cash-ves', is_active: true, currency_type_id: 'VES', collection_kind: 'cash'}
const usd = {id: 'cash-usd', is_active: true, currency_type_id: 'USD', collection_kind: 'cash'}
const draft = {date_of_payment: date, payment_method_type_id: ves.id, currency_type_id: 'VES',
    payment: '1953.01', original_amount: '1953.01', exchange_rate: '928.5454'}
const request = {principal_due: '1957.00', currency_type_id: 'VES', exchange_rate_sale: '928.5454', payments: [draft]}
const context = {enabled: false, rate: '3', dates: {[date]: {issuer_spe: false}}, methods: [ves, usd]}

for (const kind of ['01', '80']) {
    test(`payment dialog suggests the exact balance for document ${kind}`, () => {
        const quote = quotePaymentDialog(request, [draft], context, kind)
        assert.equal(quote.principal_applied, '1953.01')
        assert.equal(quote.balance, '3.99')
        const row = {date_of_payment: date, payment_method_type_id: ves.id}
        const amounts = suggestDialogReceipt(request, [draft], context, kind, row, ves)
        assert.equal(amounts.original_amount, '3.99')
        if (kind === '01') assert.equal(amounts.tendered_amount, '3.99')
        const rows = [draft, {...row, ...amounts}]
        assert.equal(quotePaymentDialog({...request, payments: rows}, rows, context, kind).balance, '0.00')
        assert.equal(suggestDialogReceipt(request, [draft], context, kind, row, null), null)
        assert.equal(suggestDialogReceipt(request, [draft], null, kind, row, ves), null)
        assert.equal(suggestDialogReceipt({...request, exchange_rate_sale: '0'}, [draft], context, kind, row, ves), null)
    })
}

test('USD suggestions respect cents and use the POS fiscal context for total tendered', () => {
    const row = {date_of_payment: date, payment_method_type_id: usd.id}
    const fiscal = {...context, enabled: true, dates: {[date]: {issuer_spe: true}}}
    assert.equal(suggestDialogReceipt(request, [draft], fiscal, '01', row, usd), null)
    const opened = {...request, principal_due: '235.00', payments: [], exchange_rate_sale: '10'}
    const amounts = suggestDialogReceipt(opened, [], fiscal, '01', row, usd)
    assert.equal(amounts.payment, '235.00')
    assert.equal(amounts.original_amount, '23.50')
    assert.equal(amounts.tendered_amount, '24.21')
    assert.equal(suggestDialogReceipt(opened, [], {...fiscal, enabled: false}, '01', row, usd), null)
    const mixed = {...row, ...amounts}
    assert.equal(quotePaymentDialog({...opened, payments: [mixed]}, [mixed], fiscal, '01').balance, '0.00')
})

test('cross-currency suggestions leave a visible remainder when rounding upward would overpay', () => {
    const open = {...request, principal_due: '100', payments: []}
    const row = {date_of_payment: date, payment_method_type_id: usd.id}
    const amounts = suggestDialogReceipt(open, [], context, '80', row, usd)
    assert.equal(amounts.original_amount, '0.10')
    assert.equal(amounts.payment, '92.85')
    const rows = [{...row, ...amounts}]
    assert.equal(quotePaymentDialog({...open, payments: rows}, rows, context, '80').balance, '7.15')
})

test('a blank row preserves progress and invalid typed tender cannot suggest a balance', () => {
    const blank = {payment: '', original_amount: null}
    assert.equal(quotePaymentDialog(request, [draft, blank], context, '01').balance, '3.99')
    const invalid = {...blank, _tendered_edited: true, tendered_amount: 'inválido'}
    assert.equal(quotePaymentDialog(request, [draft, invalid], context, '01'), null)
})

test('dialog identity includes the live payments, rate, condition and total', () => {
    const live = {payments: [draft], payment_condition_id: '01', currency_type_id: 'VES', exchange_rate_sale: '10'}
    const before = paymentDialogBaseline(live, () => '1957')
    assert.notEqual(paymentDialogBaseline(live, () => '2000'), before)
    assert.notEqual(paymentDialogBaseline({...live, exchange_rate_sale: '11'}, () => '1957'), before)
    assert.notEqual(paymentDialogBaseline({...live, payments: []}, () => '1957'), before)
    assert.notEqual(paymentDialogBaseline({...live, payment_condition_id: '02'}, () => '1957'), before)
})
// ######## FIN REGRESION SALDO SUGERIDO POS ########

test('both POS dialogs display the document rate as text and hide the row rate inputs', () => {
    const fs = require('node:fs')
    const {dialogExchangeRate} = load('resources/js/mixins/pos-dialog-payments.js').default.computed
    assert.equal(dialogExchangeRate.call({exchangeRateSale: '928.54540000'}), '928.5454')
    assert.equal(dialogExchangeRate.call({exchangeRateSale: '0'}), 'No disponible')
    for (const file of ['multiple_payment.vue', 'multiple_payment_garage.vue']) {
        const source = fs.readFileSync('resources/js/views/tenant/pos/partials/' + file, 'utf8')
        assert.match(source, /slot="title"[\s\S]*?Tasa VES por USD <strong>{{ dialogExchangeRate }}/)
        assert.match(source, /<igtf-payment-fields hide-rate-input/)
        assert.match(source, /<receipt-currency-fields hide-rate-input hide-applied-amount/)
        assert.match(source, /<el-tooltip v-else[\s\S]*?:content="'Importe aplicado: /)
        assert.match(source, /<tfoot[^>]*>[\s\S]*?<td><button[^>]*>\+ Agregar pago<\/button><\/td>[\s\S]*?<td colspan="2"><\/td>[\s\S]*?<td class="text-end" aria-live="polite">/)
    }
})
