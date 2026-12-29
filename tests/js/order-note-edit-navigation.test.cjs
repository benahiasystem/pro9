const {test} = require('node:test')
const assert = require('node:assert/strict')
const {readFileSync} = require('node:fs')
const vm = require('node:vm')
const babel = require('@babel/core')
const compiler = require('vue-template-compiler')

test('El pedido en edición conserva su tasa, moneda, sucursal y partidas al llegar desde otro formulario', async () => {
    const source = readFileSync('modules/Order/Resources/assets/js/views/order_notes/form_edit.vue','utf8')
    const {script} = compiler.parseComponent(source)
    const exports = {}
    const empty = new Proxy({}, {get:()=>()=>({})})
    vm.runInNewContext(babel.transformSync(script.content, {
        configFile:false, babelrc:false, plugins:['@babel/plugin-transform-modules-commonjs'],
    }).code, {exports,require:()=>empty,_:require('lodash')})
    const original = exports.default
    const row = {quantity:'2.50', unit_price:'12.34567890'}
    const record = {id:1, establishment_id:2, currency_type_id:'USD', exchange_rate_sale:'44.87654321',
        date_of_issue:'2025-07-12', date_of_due:'2025-07-18', items:[row]}
    const calls = []
    const vmForm = {
        ...original.methods,
        initForm(){this.form={items:[]}},
        allCustomers(){}, reloadDataCustomers(){}, getPercentageIgv(){},
        calculateTotal(){assert.equal(this.form.items[0],row)},
        changeDateOfIssue(){assert.fail('La tasa de hoy no debe competir con la tasa guardada')},
        changeCurrencyType(){assert.fail('La apertura conserva las partidas originales')},
        resource:'order-notes',resourceId:1,
        $eventHub:{$on(){}},
        $http:{async get(url) {
            calls.push(url)
            if (url.endsWith('/tables')) return {data:{currency_types:[{id:'VES'},{id:'USD'}],
                establishments:[{id:1},{id:2}],payment_method_types:[]}}
            return {data:{data:{order_note:record}}}
        }},
    }
    await original.created.call(vmForm)
    assert.deepEqual(calls,['/order-notes/tables','/order-notes/record/1'])
    assert.equal(vmForm.form.exchange_rate_sale,record.exchange_rate_sale)
    assert.equal(vmForm.form.date_of_due,record.date_of_due)
    assert.equal(vmForm.currency_type.id,'USD')
    assert.equal(vmForm.establishment.id,2)
    assert.equal(vmForm.form.items[0],row)
})
