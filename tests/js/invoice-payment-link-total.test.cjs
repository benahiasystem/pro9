const assert = require('node:assert/strict')
const fs = require('node:fs')
const test = require('node:test')
const vm = require('node:vm')
const babel = require('@babel/core')
const {parseComponent} = require('vue-template-compiler')
const exactRuntime = require('./support/exact-runtime.cjs')

function component(name) {
    const source = fs.readFileSync('resources/js/views/tenant/documents/partials/' + name + '.vue', 'utf8')
    const {script} = parseComponent(source)
    const exportsForTest = {}
    const code = babel.transformSync(script.content, {
        configFile: false,
        babelrc: false,
        plugins: ['@babel/plugin-transform-modules-commonjs'],
    }).code
    vm.runInNewContext(code, {exports: exportsForTest, require: name => name.endsWith('/document-payment-draft')
        ? require('./helpers/load-module.cjs')('resources/js/helpers/document-payment-draft.js')
        : exactRuntime(name) ?? {}, _: require('lodash')})
    return exportsForTest.default
}
const getPayment = values => component('dialog_link_payment').methods.getPayment.call(values)

test('invoice payment links convert to bolivars before rounding once to cents', () => {
    assert.equal(String(getPayment({currencyTypeId: 'USD', payment: '0.29', exchangeRateSale: '1.5'})), '0.44')
    assert.equal(String(getPayment({currencyTypeId: 'USD', payment: '900719925474099.31', exchangeRateSale: '10'})), '9007199254740993.1')
})

test('invoice payment links preserve the bolivar amount and tolerate an unloaded dialog', () => {
    assert.equal(getPayment({currencyTypeId: 'VES', payment: '1.20', exchangeRateSale: '1.5'}), '1.20')
    assert.equal(getPayment({}), '')
})

test('a new VES payment link requires a positive decimal in the supported range', () => {
    const {methods, computed} = component('payments')
    const date = '2026-11-25'
    const ctx = {documentId: 7, document: {currency_type_id: 'VES', total_difference: '999999999999999999'},
        paymentContext: {dates: {[date]: {issuer_spe: false}}},
        payment_method_types: [{id: '01', is_active: true, collection_kind: 'cash', currency_type_id: 'VES'}],
        validateDraft: methods.validateDraft, $set: (row, field, value) => { row[field] = value }}
    for (const [input, expected] of [['0.01', '0.01'], ['9007199254740993.01', '9007199254740993.01'],
        ['0.000000000001', null], ['0', null], ['-0.01', null], ['abc', null], ['0x10', null],
        ['true', null], ['0.0000000000001', null]]) {
        ctx.draft = {date_of_payment: date, exchange_rate: '1', tendered_amount: input, errors: {},
            payment_destination_id: 1, payment_method_type_id: '01', currency_type_id: 'VES'}
        ctx.showDialogLink = false
        ctx.documentPayment = null
        ctx.draftEvaluation = computed.draftEvaluation.call(ctx)
        ctx.draftQuote = computed.draftQuote.call(ctx)
        methods.showDialogLinkPayment.call(ctx, ctx.draft)
        assert.equal(ctx.showDialogLink, expected !== null, input)
        assert.equal(ctx.documentPayment?.payment ?? null, expected, input)
    }
})

test('the invoice warehouse selector distinguishes adjacent bigint identifiers', async () => {
    const {create} = component('select_warehouses').methods
    const warehouses = [12, '9007199254740992', '9007199254740993'].map(warehouse_id => ({warehouse_id, checked: false}))
    for (const [isUpdateWarehouseId, expected] of [['12', 12], ['9007199254740993', '9007199254740993'], [9007199254740992, undefined]]) {
        await create.call({warehouses, isUpdateWarehouseId})
        assert.equal(warehouses.find(row => row.checked)?.warehouse_id, expected)
    }
})
