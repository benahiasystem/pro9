const {test} = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const vm = require('node:vm')
const compiler = require('vue-template-compiler')
const parser = require('@babel/parser')
const generate = require('@babel/generator').default
const load = require('./helpers/load-module.cjs')
const {isExactPositive, isExactPositiveInteger} = load(path.resolve('resources/js/helpers/exact-commercial.js'))

const file = 'resources/js/views/tenant/pos/partials/fast_payment_garage.vue'
const component = compiler.parseComponent(fs.readFileSync(file, 'utf8'))
const ast = parser.parse(component.script.content, {sourceType: 'module'})
const methods = ast.program.body.find(node => node.type === 'ExportDefaultDeclaration').declaration.properties.find(node => node.key?.name === 'methods').value.properties
const extract = name => {
    const method = methods.find(node => node.key?.name === name)
    return vm.runInNewContext(`({${generate(method).code}}).${name}`, {
        moment: () => ({format: () => '2026-11-21', isSame: () => true}),
        isExactPositive,
        isExactPositiveInteger,
        posInvoiceQuantityError: () => null,
        withoutDraftRetentions: load(path.resolve('resources/js/helpers/document-creation.js')).withoutDraftRetentions,
    })
}

test('Garage mantiene el estado vigente al confirmar una nota de venta', async () => {
    const clickPayment = extract('clickPayment')
    const form = {document_type_id: '80', total: '1', items: [{quantity: '1', unit_type_id: 'UND'}], payments: [],
        series_id: 1, customer_id: 1, payment_condition_id: '01', date_of_issue: '2026-11-21'}
    let cashDocument
    const events = []
    const ctx = {
        locked_submit: false, form, paymentState: () => form, businessTurns: {active: false}, rowsItems: 1,
        configuration: {show_terms_condition_pos: false}, resource: 'pos', settlementPaymentBlocked: false,
        refreshScaleTotals: () => true, ensureFiscalPaymentsReady: async () => true,
        prepareCalculationSubmission: value => value, saveCashDocument: () => { cashDocument = ctx.form_cash_document },
        cleanLocalStoragePayment() {}, autoSendPdfMail() {}, initDataComponent() {},
        $eventHub: {$emit: (...args) => events.push(args)}, $emit() {},
        $message: {warning: message => assert.fail(message), error: message => assert.fail(message)},
        $http: {post: async () => ({data: {success: true, data: {id: 17, number_full: 'NV-17'}}})},
    }
    await clickPayment.call(ctx)
    assert.deepEqual(JSON.parse(JSON.stringify(cashDocument)), {document_id: null, sale_note_id: 17, require_existing_cash_link: true})
    assert.equal(events[0][0], 'saleSuccess')
    assert.equal(events[0][1], form)
})

test('Garage no cancela si paymentState ya apunta a otro borrador', async () => {
    const clickCancel = extract('clickCancel')
    const draft = {payments: []}
    let confirmed = 0, cleaned = 0
    const ctx = {form: draft, paymentState: () => ({payments: [{payment: '9'}]}), locked_submit: false,
        $confirm: async () => { confirmed++ }, cleanLocalStoragePayment: () => { cleaned++ },
        $eventHub: {$emit() {}}, $message: {success() {}}}
    await clickCancel.call(ctx)
    assert.equal(confirmed, 0)
    assert.equal(cleaned, 0)
})

test('Garage no cancela si paymentState cambia durante la confirmación', async () => {
    const clickCancel = extract('clickCancel')
    const draft = {payments: []}
    let current = draft, resolveConfirm, cleaned = 0
    const ctx = {form: draft, paymentState: () => current, locked_submit: false,
        $confirm: () => new Promise(resolve => { resolveConfirm = resolve }), cleanLocalStoragePayment: () => { cleaned++ },
        $eventHub: {$emit() {}}, $message: {success() {}}}
    const pending = clickCancel.call(ctx)
    current = {payments: [{payment: '9'}]}
    resolveConfirm(true)
    await pending
    assert.equal(ctx.form, draft)
    assert.equal(cleaned, 0)
})

test('Garage no cancela si solo se reemplaza form durante la confirmación', async () => {
    const clickCancel = extract('clickCancel')
    const draft = {payments: []}, replacement = {payments: [{payment: '9'}]}
    let cleaned = 0
    const ctx = {form: draft, paymentState: () => draft, locked_submit: false,
        $confirm: async () => { ctx.form = replacement }, cleanLocalStoragePayment: () => { cleaned++ },
        $eventHub: {$emit() {}}, $message: {success() {}}}
    await clickCancel.call(ctx)
    assert.equal(ctx.form, replacement)
    assert.equal(cleaned, 0)
})

test('Garage no limpia si solo se reemplaza form durante la espera de cancelación', async () => {
    const clickCancel = extract('clickCancel')
    const draft = {payments: []}, replacement = {payments: [{payment: '9'}]}
    let cleaned = 0, emitted = 0
    const ctx = {form: draft, paymentState: () => draft, locked_submit: false,
        $confirm: async () => true, sleep: async milliseconds => {
            assert.equal(milliseconds, 400)
            ctx.form = replacement
        }, cleanLocalStoragePayment: () => { cleaned++ },
        $eventHub: {$emit() { emitted++ }}, $message: {success() {}}}
    await clickCancel.call(ctx)
    assert.equal(ctx.form, replacement)
    assert.equal(cleaned, 0)
    assert.equal(emitted, 0)
})
