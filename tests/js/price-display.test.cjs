const { test } = require('node:test')
const assert = require('node:assert/strict')
const path = require('node:path')
const load = require('./helpers/load-module.cjs')

const { formatDisplayPrice } = load(path.resolve('resources/js/helpers/price-display.js'))

test('visible unit prices use the exact snapshot and retain trailing zeros', () => {
    const row = {
        unit_price: '1.23455',
        calculation_snapshot: { values: { unit_price: { n: '24691', d: '20000' } } },
    }
    const before = JSON.stringify(row)

    assert.equal(formatDisplayPrice(row, 'unit_price', { decimals: 2 }), '1.23')
    assert.equal(formatDisplayPrice(row, 'unit_price', { decimals: 4 }), '1.2346')
    assert.equal(formatDisplayPrice(row, 'unit_price', { decimals: 10 }), '1.2345500000')
    assert.equal(JSON.stringify(row), before)
})

test('visible unit prices preserve symbols, localization and large prices', () => {
    assert.equal(formatDisplayPrice('Bs. 1,200.5', undefined, { decimals: 4, group: '.', separator: ',' }), 'Bs. 1.200,5000')
    assert.equal(formatDisplayPrice('9007199254740993.005'), '9007199254740993.01')
    assert.equal(formatDisplayPrice(''), '')
})

test('a purchase order sends the same amounts at every visual precision', () => {
    const fs = require('node:fs')
    const vm = require('node:vm')
    const vue = require('vue-template-compiler')
    const parser = require('@babel/parser')
    const generate = require('@babel/generator').default
    const source = fs.readFileSync('modules/Purchase/Resources/assets/js/views/purchase-orders/form.vue', 'utf8')
    const { script, template } = vue.parseComponent(source)
    const definition = parser.parse(script.content, { sourceType: 'module' }).program.body
        .find(node => node.type === 'ExportDefaultDeclaration').declaration
    const methods = definition.properties.find(node => node.key?.name === 'methods').value.properties
    const production = vm.runInNewContext('({' + methods
        .filter(node => ['calculateTotal', 'formatDecimal'].includes(node.key?.name))
        .map(node => generate(node).code).join(',') + '})')
    const row = { unit_price: '1.2345678', total: '3.7037034', total_value: '3.7037034', total_igv: '0',
        total_discount: '0', total_charge: '0', affectation_igv_type_id: '20' }

    assert.match(template.content, /displayUnitPrice\(row, 'unit_price'\)/)
    const payloads = [2, 4, 10].map(decimals => {
        const context = { ...production, form: { items: [row] }, decimal_quantity: 6, price_display_decimals: decimals }
        context.calculateTotal()
        return JSON.stringify(context.form)
    })
    assert.equal(new Set(payloads).size, 1)
    assert.equal(JSON.parse(payloads[0]).total, 3.703703)
})

test('a product price control renders its exact editing value on focus', async () => {
    const fs = require('node:fs')
    const vm = require('node:vm')
    const Vue = require('vue')
    const compiler = require('vue-template-compiler')
    const file = fs.readFileSync('resources/js/components/DisplayPriceInput.vue', 'utf8')
    const { script, template } = compiler.parseComponent(file)
    const definition = vm.runInNewContext(script.content.replace('export default', 'definition ='), { definition: null })
    const price = '1.234567890123'
    const seen = []
    const control = new Vue({
        ...definition,
        ...compiler.compileToFunctions(template.content),
        components: { 'el-input': { props: ['value'], render: create => create('input') } },
        propsData: { value: price },
        methods: { ...definition.methods, displayUnitPrice: amount => formatDisplayPrice(amount, undefined, { decimals: 4 }) },
    })
    control.$on('input', value => seen.push(value))
    control.$on('focus', () => seen.push('focus'))
    const displayed = () => control._render().componentOptions.propsData.value

    assert.equal(displayed(), '1.2346')
    control.onFocus({})
    await Vue.nextTick()
    assert.equal(displayed(), price)
    control.onBlur({})
    assert.equal(displayed(), '1.2346')
    assert.deepEqual(seen, ['focus'])
    assert.equal(control.value, price)
    control.$destroy()
})
