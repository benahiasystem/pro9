const {test} = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const vm = require('node:vm')
const compiler = require('vue-template-compiler')
const parser = require('@babel/parser')
const generate = require('@babel/generator').default

const file = 'resources/js/views/tenant/pos/partials/fast_payment.vue'
const component = compiler.parseComponent(fs.readFileSync(file, 'utf8'))
const ast = parser.parse(component.script.content, {sourceType: 'module'})
const methods = ast.program.body.find(node => node.type === 'ExportDefaultDeclaration').declaration.properties.find(node => node.key?.name === 'methods').value.properties
const extract = name => {
    const method = methods.find(node => node.key?.name === name)
    return vm.runInNewContext(`({${generate(method).code}}).${name}`, {
        moment: () => ({format: () => '2026-11-21', isSame: () => true}),
        posInvoiceQuantityError: () => null,
        withoutDraftRetentions: value => value,
    })
}

test('POS rápido descarta el POST si cambia solo el estado vigente de pago', async () => {
    const clickPayment = extract('clickPayment')
    const initial = {document_type_id: '01', total: '1', items: [{}], payments: [], series_id: 1, customer_id: 1,
        payment_condition_id: '01', date_of_issue: '2026-11-21'}
    let current = initial, resolvePost, cash = 0, cleaned = 0
    const warnings = [], events = []
    const ctx = {
        locked_submit: false, form: initial, paymentState: () => current, businessTurns: {active: false}, rowsItems: 1,
        config: {}, configuration: {}, resource: 'pos',
        refreshScaleTotals: () => true, validateRestrictSaleItemsCpe: () => ({success: true}),
        validateRestrictSellerDiscount: () => ({success: true}), asignPlateNumberToItems: async () => {},
        ensureFiscalPaymentsReady: async () => true, prepareCalculationSubmission: value => value,
        saveCashDocument: () => { cash++ }, cleanLocalStoragePayment: () => { cleaned++ },
        $eventHub: {$emit: (...args) => events.push(args)},
        $message: {warning: message => warnings.push(message), error: message => warnings.push(message)},
        $http: {post: () => new Promise(resolve => { resolvePost = resolve })},
    }
    const pending = clickPayment.call(ctx)
    await new Promise(resolve => setImmediate(resolve))
    assert.equal(typeof resolvePost, 'function')
    current = {...initial, payments: [{payment: '9'}]}
    resolvePost({data: {success: true, data: {id: 7, number_full: 'DEMO-7'}}})
    await pending
    assert.equal(ctx.form, initial)
    assert.equal(cash, 0)
    assert.equal(cleaned, 0)
    assert.equal(events.length, 0)
    assert.ok(warnings.some(message => message.includes('DEMO-7')))
})

test('POS rápido descarta el catálogo si cambia solo el estado vigente de pago', async () => {
    const getTables = extract('getTables')
    const form = {document_type_id: '01', payments: []}
    let current = form, resolveRequest, filtered = 0
    const ctx = {form, paymentState: () => current, resource: 'pos',
        $http: {get: () => new Promise(resolve => { resolveRequest = resolve })},
        filterSeries: () => { filtered++ }}
    const pending = getTables.call(ctx)
    await new Promise(resolve => setImmediate(resolve))
    assert.equal(typeof resolveRequest, 'function')
    current = {...form, payments: [{payment: '9'}]}
    resolveRequest({data: {series: [], payment_method_types: [], payment_destinations: []}})
    await pending
    assert.equal(ctx.form, form)
    assert.equal(filtered, 0)
    assert.equal(ctx.all_series, undefined)
    assert.equal(ctx.payment_method_types, undefined)
})
