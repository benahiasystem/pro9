const {test} = require('node:test')
const assert = require('node:assert/strict')
const {methods} = require('./support/pos-invoice-runtime.cjs')

for (const [selected, defaultNote] of [['80', false], ['01', true]]) {
    test('Venta rápida conserva el tipo ' + selected + ' al elegir cliente', () => {
        const vm = {
            ...methods('garage', ['setDocType', 'changeCustomer']),
            form: {customer_id: 15},
            all_customers: [{id: 15}],
            configuration: {default_document_type_80: defaultNote},
            $refs: {},
            setLocalStorageIndex() {},
            setFormPosLocalStorage() {},
        }
        vm.changeCustomer()
        assert.equal(vm.form.document_type_id, defaultNote ? '80' : '01')
        const payment = {
            ...methods('partials/fast_payment_garage', ['handleFn113']),
            form: vm.form,
            $emit(event, type) {
                assert.equal(event, 'select-document-type')
                vm.setDocType(type)
            },
        }
        payment.handleFn113()
        assert.equal(vm.explicitDocType, true)
        vm.form.customer_id = 17
        vm.all_customers.push({id: 17})
        vm.changeCustomer()
        assert.equal(vm.form.document_type_id, selected)
        assert.equal(vm.customer.id, 17)
    })
}

test('El siguiente cobro empieza sin importes de la venta anterior', () => {
    const vm = {
        ...methods('partials/fast_payment_garage', ['cleanPayments', 'initDataComponent']),
        payments: [{payment: '116'}],
        amount: '116',
        enter_amount: '120',
        difference: '4',
        userTouchedAmount: true,
        _garageSuggestion: {payment: '116'},
    }
    vm.initDataComponent()
    assert.equal(vm.payments.length, 0)
    assert.equal(vm.enter_amount, 0)
    assert.equal(vm.amount, 0)
    assert.equal(vm.difference, 0)
    assert.equal(vm.userTouchedAmount, false)
    assert.equal(vm._garageSuggestion, null)
})

test('Recargar distingue una factura inicial de una elección manual incluso sin artículos', () => {
    const load = require('./helpers/load-module.cjs')
    const {resolve} = require('node:path')
    const storage = new Map()
    const bindings = {
        localStorage: {getItem: key => storage.get(key), setItem: (key, value) => storage.set(key, value)},
        ...load(resolve('resources/js/helpers/pos-exchange-rate.js')),
        ...load(resolve('resources/js/helpers/document-creation.js')),
    }
    const create = () => ({
        ...methods('garage', ['setDocType', 'changeCustomer', 'getFormPosLocalStorage', 'setFormPosLocalStorage'], bindings),
        form: {items: [], document_type_id: '01', customer_id: 3},
        all_customers: [{id: 3}],
        configuration: {default_document_type_80: true},
        $refs: {},
        initDateTimeIssue() {},
        changeExchangeRate() {},
        setLocalStorageIndex() {},
    })
    const fresh = create()
    fresh.setFormPosLocalStorage()
    const restored = create()
    restored.getFormPosLocalStorage()
    restored.changeCustomer()
    assert.equal(restored.form.document_type_id, '80')
    restored.setDocType('01')
    const manual = create()
    manual.getFormPosLocalStorage()
    manual.changeCustomer()
    assert.equal(manual.form.document_type_id, '01')
    assert.equal('_pos_explicit_doc_type' in manual.form, false)
})
