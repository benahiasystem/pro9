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

test('only the standard POS dialog shows the header rate and both dialogs hide row rate inputs', () => {
    const fs = require('node:fs')
    const {dialogExchangeRate} = load('resources/js/mixins/pos-dialog-payments.js').default.computed
    assert.equal(dialogExchangeRate.call({exchangeRateSale: '928.54540000'}), '928.5454')
    assert.equal(dialogExchangeRate.call({exchangeRateSale: '0'}), 'No disponible')
    for (const file of ['multiple_payment.vue', 'multiple_payment_garage.vue']) {
        const source = fs.readFileSync('resources/js/views/tenant/pos/partials/' + file, 'utf8')
        if (file === 'multiple_payment_garage.vue') {
            assert.match(source, /<el-dialog :title="titleDialog"/)
            assert.doesNotMatch(source, /Tasa VES por USD|dialogExchangeRate/)
        } else assert.match(source, /slot="title"[\s\S]*?Tasa VES por USD <strong>{{ dialogExchangeRate }}/)
        assert.match(source, /<igtf-payment-fields hide-rate-input/)
        assert.match(source, /<receipt-currency-fields hide-rate-input hide-applied-amount/)
        assert.match(source, /<el-tooltip v-else[\s\S]*?:content="'Importe aplicado: /)
        assert.match(source, /<tfoot[^>]*>[\s\S]*?<td><button[^>]*>\+ Agregar pago<\/button><\/td>[\s\S]*?<td colspan="2"><\/td>[\s\S]*?<td class="text-(?:start|end)" aria-live="polite">/)
        if (file === 'multiple_payment_garage.vue') {
            assert.match(source, /<td class="text-start" aria-live="polite">\s*<div class="d-flex flex-wrap gap-2">/)
        }
    }
})

// ######## INICIO PARIDAD DE COBRO POS Y FACTURACION ########
for (const [lastTender, paid, missing, total] of [['1.02', '1967.52', '25.22', '1992.74'], ['1.04', '1986.84', '6.47', '1993.31']]) {
    test(`POS and invoicing agree on the fiscal balance with a final USD tender of ${lastTender}`, () => {
        const fiscalSettings = load('resources/js/mixins/fiscal-payment-settings.js').default
        const dialog = load('resources/js/mixins/pos-dialog-payments.js').default
        const rate = '937.3539'
        const rows = [[usd, '0.55'], [ves, '500'], [usd, lastTender]].map(([method, amount]) => ({
            date_of_payment: date, payment_method_type_id: method.id, currency_type_id: method.currency_type_id,
            payment: amount, original_amount: amount, tendered_amount: amount, exchange_rate: rate,
        }))
        const invoice = {total: '1950', currency_type_id: 'VES', exchange_rate_sale: rate}
        const common = {useLocalCalculations: true, payment_method_types: [ves, usd]}
        const web = fiscalSettings.methods.fiscalQuoteRequest.call({...common, form: invoice}, rows)
        const pos = fiscalSettings.methods.fiscalQuoteRequest.call({...common, form: {}, paymentState: () => invoice,
            documentTypeId: '01', total: '1950', currencyTypeId: 'VES', exchangeRateSale: rate}, rows)
        assert.deepEqual(pos, web)
        const quote = quotePaymentDialog(pos, rows, {...context, enabled: true, dates: {[date]: {issuer_spe: true}}}, '01')
        assert.equal(quote.total_with_tax, total)
        assert.deepEqual({...dialog.computed.dialogPaymentProgress.call({dialogPaymentQuote: quote, dialogMoney: value => value})},
            {paid, missing})
    })
}
// ######## FIN PARIDAD DE COBRO POS Y FACTURACION ########

// ######## INICIO VUELTO EXACTO EN EFECTIVO VES ########
test('mixed invoice returns the extra Bs. 100 from VES cash without changing the USD tenders', () => {
    const rate = '937.3539'
    const rows = [[usd, '0.55'], [ves, '600.00'], [usd, '1.02'], [ves, '25.22']].map(([method, amount]) => ({
        date_of_payment: date, payment_method_type_id: method.id, currency_type_id: method.currency_type_id,
        payment: amount, original_amount: amount, tendered_amount: amount, exchange_rate: rate,
    }))
    const quote = quotePaymentDialog({...request, principal_due:'1950', commercial_total_exact:'1950',
        exchange_rate_sale:rate, payments:rows}, rows, {...context, enabled:true, dates:{[date]:{issuer_spe:true}}}, '01')
    assert.equal(quote.total_with_tax, '1992.74')
    assert.equal(quote.balance, '0.00')
    assert.deepEqual(Array.from(quote.payments, row => row.change), ['0.00','100.00','0.00','0.00'])
    const summary = load('resources/js/mixins/payment-settlement-summary.js').default
    assert.equal(summary.computed.localSettlementDisplay.call({useLocalCalculations:true, igtfQuote:quote,
        form:{currency_type_id:'VES', exchange_rate_sale:rate}}).text, '100.00 VES ⇄ $ 0.11')
    const {calculationPayload} = load('resources/js/helpers/calculation-expectation.js')
    const form = {document_type_id:'01', payment_condition_id:'01', currency_type_id:'VES',
        exchange_rate_sale:rate, total:'1950', payments:rows}
    for (const file of ['payment.vue', 'fast_payment_garage.vue']) {
        const source = require('node:fs').readFileSync('resources/js/views/tenant/pos/partials/' + file, 'utf8')
        const enabled = /cashChangeOutflows: true/.test(source)
        assert.ok(enabled)
        const payload = calculationPayload(form, quote, 'test', null, [ves, usd], [{id:'cash', cash_id:42}], enabled)
        assert.deepEqual(JSON.parse(JSON.stringify(payload.payments.map(row => row.change_disbursements ?? []))),
            [[], [{payment_method_type_id:ves.id, amount:'100.00', reference:''}], [], []])
        const movement = payload.expected_calculation.payments[1].change_disbursements[0]
        assert.equal(movement.currency_type_id, 'VES')
        assert.equal(movement.amount, '100.00')
    }
    assert.ok(rows.every(row => !row.change_disbursements))
})
// ######## FIN VUELTO EXACTO EN EFECTIVO VES ########
