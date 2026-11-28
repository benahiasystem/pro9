const {test} = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const vm = require('node:vm')
const compiler = require('vue-template-compiler')
const parser = require('@babel/parser')
const generate = require('@babel/generator').default
const load = require('./helpers/load-module.cjs')
const {calculateRowItem} = load(path.resolve('resources/js/helpers/functions.js'))
const {ensurePosRate} = load(path.resolve('resources/js/helpers/pos-exchange-rate.js'))
const {applyInvoiceCheckoutDiscount, checkoutTotals, isExactPositiveInteger, isExactPositive} = load(path.resolve('resources/js/helpers/exact-commercial.js'))
const {exactAmount} = load(path.resolve('resources/js/helpers/exchange-rate-math.js'))
const {applyPosScalePrices} = load(path.resolve('resources/js/helpers/pos-scale-prices.js'))
const {suggestRemainingPayment} = load(path.resolve('resources/js/helpers/document-creation.js'))

test('POS valida cantidades con decimal exacto, incluso sobre el entero seguro', () => {
    assert.equal(isExactPositiveInteger('9007199254740992.1'), false)
    assert.equal(isExactPositiveInteger('9007199254740993'), true)
    assert.equal(isExactPositiveInteger('0.5'), false)
    assert.equal(isExactPositive('9007199254740992.1'), true)
    assert.equal(isExactPositive('0'), false)
    assert.equal(isExactPositive('cantidad'), false)
})

for (const file of ['index.vue', 'fast.vue', 'garage.vue']) {
    const component = compiler.parseComponent(fs.readFileSync(`resources/js/views/tenant/pos/${file}`, 'utf8'))
    const ast = parser.parse(component.script.content, {sourceType: 'module'})
    const methods = ast.program.body.find(node => node.type === 'ExportDefaultDeclaration').declaration.properties.find(node => node.key.name === 'methods').value
    for (const name of ['blurCalculateQuantity', 'blurCalculateQuantity2']) {
        const method = methods.properties.find(node => node.key?.name === name)
        if (!method) continue
        const run = vm.runInNewContext(`({${generate(method).code}})[${JSON.stringify(name)}]`, {calculateRowItem, ensurePosRate, _: require('lodash')})
        test(`${file}: ${name} conserva la tasa al cambiar la cantidad en ambas monedas`, () => {
            const comparisons = [['USD', 'VES', '10', '250']]
            if (process.env.SAB_TEST_INVOICES_VES_ONLY !== '1') comparisons.push(['VES', 'USD', '125', '20'])
            for (const [source, target, price, expected] of comparisons) {
                const initial = {item: {id: 1, currency_type_id: source, unit_price: price, has_igv: true},
                    affectation_igv_type_id: '10', affectation_igv_type: {id:'10',free:false},
                    quantity: '1', discounts: [], charges: [], attributes: [], warehouse_id: 1}
                const row = calculateRowItem(initial, target, '12.5')
                row.quantity = '2'
                const ctx = {form: {items:[row], currency_type_id: target, exchange_rate_sale: '12.5'},
                    config: {}, percentage_igv: '0.16', calculateTotal() {}, setFormPosLocalStorage() {}}
                run.call(ctx, 0)
                assert.equal(ctx.form.items[0].total, expected)
                assert.equal(ctx.form.items[0].price_input.currency_type_id, source)
                assert.equal(ctx.form.items[0].price_input.amount, price)
            }
            assert.deepEqual(compiler.compile(component.template.content).errors, [])
        })
    }
    const editName = file === 'index.vue' ? 'changeRowTotal' : file === 'garage.vue' ? 'changeRowTotalGarage' : null
    if (editName) {
        const method = methods.properties.find(node => node.key?.name === editName)
        const exactAmount = load(path.resolve('resources/js/helpers/exchange-rate-math.js')).exactAmount
        const run = vm.runInNewContext(`({${generate(method).code}})[${JSON.stringify(editName)}]`, {calculateRowItem, exactAmount, ensurePosRate, _: require('lodash')})
        test(`${file}: editar el total conserva el precio ingresado y su moneda documental`, () => {
            const input = {item:{id:1,currency_type_id:'USD',unit_price:'10',has_igv:true},
                affectation_igv_type_id:'10',affectation_igv_type:{id:'10',free:false},
                quantity:'2',discounts:[],charges:[],attributes:[],warehouse_id:1}
            const row=calculateRowItem(input,'VES','12.5')
            row.total='300'
            const ctx={form:{items:[row],currency_type_id:'VES',exchange_rate_sale:'12.5'},config:{},percentage_igv:'0.16',
                calculateTotal(){},setFormPosLocalStorage(){},$message:{error(){}}}
            run.call(ctx,0)
            assert.equal(ctx.form.items[0].total,'300')
            assert.equal(ctx.form.items[0].price_input.currency_type_id,'VES')
            const changeQuantity=methods.properties.find(node=>node.key?.name==='blurCalculateQuantity2')
            const rerun=vm.runInNewContext(`({${generate(changeQuantity).code}}).blurCalculateQuantity2`, {calculateRowItem, ensurePosRate, _: require('lodash')})
            ctx.form.items[0].quantity='3'
            rerun.call(ctx,0)
            assert.equal(ctx.form.items[0].total,'450')
            ctx.form.items[0].total='1'
            run.call(ctx,0)
            assert.equal(ctx.form.items[0].total,'1')
            assert.equal(ctx.form.items[0].price_input.amount.n,'1')
            assert.equal(ctx.form.items[0].price_input.amount.d,'3')
        })
    }
}

for (const file of ['fast_payment.vue', 'fast_payment_garage.vue', 'payment.vue']) {
    const component = compiler.parseComponent(fs.readFileSync(`resources/js/views/tenant/pos/partials/${file}`, 'utf8'))
    const ast = parser.parse(component.script.content, {sourceType: 'module'})
    const methods = ast.program.body.find(node => node.type === 'ExportDefaultDeclaration').declaration.properties.find(node => node.key.name === 'methods').value
    const names = ['inputDiscountAmount', 'changeEnabledDiscount', 'reCalculateTotal', 'calculatePayments', 'refreshScaleTotals', 'clickPayment']
    const source = methods.properties.filter(node => names.includes(node.key.name)).map(node => generate(node).code).join(',')
    const run = vm.runInNewContext(`({${source}})`, {
        applyInvoiceCheckoutDiscount, checkoutTotals, exactAmount, suggestRemainingPayment, applyPosScalePrices, invoiceDiscountByDraft:new WeakMap(),
    })

    function checkout(total, mode = 'amount') {
        const errors = []
        return {
            ...run, errors, enabled_discount: true,
            ...(file === 'payment.vue' ? {is_discount_amount: mode === 'amount'} : {discount_type: mode === 'amount' ? '01' : '02'}),
            form: {document_type_id:'01', total, items:[{affectation_igv_type_id:'20',total_base_igv:total,total_value:total}], discounts:[]},
            $message: {error(message) { errors.push(message) }},
        }
    }

    test(`${file}: el descuento de factura usa la base original y conserva otros ajustes`, async () => {
        const state = checkout('100')
        state.form.discounts = [{discount_type_id:'05', amount:'2'}]
        state.form.payments = [{payment:'1.10', currency_type_id:'VES'}]
        state.form.currency_type_id = 'VES'
        state.enabledPointSystem = true
        const points = []
        state.setTotalPointsBySale = () => points.push(state.form.total)
        state.discount_amount = '9.'
        assert.equal(state.inputDiscountAmount(), true)
        assert.equal(state.form.total, '89')
        state.discount_amount = '95'
        assert.equal(state.inputDiscountAmount(), true)
        assert.equal(state.form.total, '3')

        state.discount_amount = '99'
        const discounts = state.form.discounts
        assert.equal(state.inputDiscountAmount(), false)
        assert.equal(state.form.discounts, discounts)
        assert.equal(state.form.total, '3')
        await state.clickPayment()
        assert.equal(state.errors.length, 2)
        state.discount_amount = '98'
        assert.equal(state.inputDiscountAmount(), false)
        state.discount_amount = '100'
        assert.equal(state.inputDiscountAmount(), false)
        state.discount_amount = '100.000000000001'
        assert.equal(state.inputDiscountAmount(), false)
        state.discount_amount = '9x'
        assert.equal(state.inputDiscountAmount(), false)
        state.enabled_discount = false
        state.changeEnabledDiscount()
        assert.equal(state.form.total, '98')
        assert.deepEqual(Array.from(state.form.discounts, row => row.discount_type_id), ['05'])
        assert.equal(state.form.payments[0].payment, '1.10')
        assert.deepEqual(points, ['89','3','98'])
    })

    test(`${file}: el descuento monetario conserva los doce decimales sobre importes grandes`, () => {
        const state = checkout('999999999999999999.999999999999')
        state.discount_amount = '999999999999999998.999999999999'
        assert.equal(state.inputDiscountAmount(), true)
        assert.equal(state.form.total, '1')
        assert.equal(state.form.discounts[0].amount, state.discount_amount)
    })

    test(`${file}: el descuento con IVA incluido se valida contra su base gravada`, () => {
        const state = checkout('116')
        state.configuration = {global_discount_type_id:'02', exact_discount:true}
        state.form.items = [{affectation_igv_type_id:'10', total_base_igv:'100', total_value:'100', total_igv:'16'}]
        state.discount_amount = '114.84'
        assert.equal(state.inputDiscountAmount(), true)
        assert.equal(state.form.discounts[0].amount, '99')
        assert.equal(state.form.total_igv, '0.16')
        assert.equal(state.form.total, '1.16')
        state.discount_amount = '116'
        assert.equal(state.inputDiscountAmount(), false)
        assert.equal(state.form.total, '1.16')

        state.form.discounts.push({discount_type_id:'04', amount:'60'})
        state.discount_amount = '58'
        assert.equal(state.inputDiscountAmount(), false)
        assert.equal(state.form.total_igv, '0.16')
    })

    if (file !== 'fast_payment.vue') {
        test(`${file}: el porcentaje de factura se aplica a la base y no se compara como monto`, () => {
            const state = checkout('5', 'percentage')
            state.discount_amount = '9'
            assert.equal(state.inputDiscountAmount(), true)
            assert.equal(state.form.discounts[0].amount, '0.45')
            assert.equal(state.form.total, '4.55')
            state.discount_amount = '100.000000000001'
            assert.equal(state.inputDiscountAmount(), false)
            assert.equal(state.form.total, '4.55')
        })
    }

    if (file === 'fast_payment_garage.vue' || file === 'payment.vue') {
        test(`${file}: el descuento monetario de notas compara decimales y no texto`, () => {
            const state = checkout('100')
            state.form.document_type_id = '80'
            state.discount_amount = '9'
            state.deleteDiscountGlobal = () => {}
            assert.equal(state.inputDiscountAmount(), undefined)
            assert.deepEqual(state.errors, [])
            assert.equal(state.form.total, '91')

            state.form.total = '99'
            state.discount_amount = '100'
            assert.equal(state.inputDiscountAmount(), undefined)
            assert.match(state.errors.at(-1), /menor al total/)
            assert.equal(state.form.total, '99')

            state.form.items = [{affectation_igv_type_id:'20',total_base_igv:'9007199254740993',total_value:'9007199254740993'}]
            state.form.total = '9007199254740993'
            state.discount_amount = '9007199254740992'
            assert.equal(state.inputDiscountAmount(), undefined)
            assert.equal(state.form.total, '1')

            state.form.items = [{affectation_igv_type_id:'20',total_base_igv:'0.000000000002',total_value:'0.000000000002'}]
            state.form.total = '0.000000000002'
            state.discount_amount = '0.000000000001'
            assert.equal(state.inputDiscountAmount(), undefined)
            assert.equal(state.form.total, '0.000000000001')
        })

        test(`${file}: el modo porcentual de nota se aplica sobre la base exacta`, () => {
            const state = checkout('200', 'percentage')
            state.form.document_type_id = '80'
            state.form.items = [{affectation_igv_type_id:'20',total_base_igv:'200',total_value:'200'}]
            state.discount_amount = '10'
            state.deleteDiscountGlobal = () => {}
            assert.equal(state.inputDiscountAmount(), undefined)
            assert.deepEqual(state.errors, [])
            assert.equal(state.form.discounts.at(-1).amount, '20')
            assert.equal(state.form.total, '180')

            if (file === 'fast_payment_garage.vue') {
                const smallTotal = checkout('10', 'percentage')
                smallTotal.form.document_type_id = '80'
                smallTotal.form.items = [{affectation_igv_type_id:'20',total_base_igv:'10',total_value:'10'}]
                smallTotal.discount_amount = '20'
                smallTotal.deleteDiscountGlobal = () => {}
                assert.equal(smallTotal.inputDiscountAmount(), undefined)
                assert.deepEqual(smallTotal.errors, [])
                assert.equal(smallTotal.form.discounts.at(-1).amount, '2')
                assert.equal(smallTotal.form.total, '8')
            }
        })

        test(`${file}: notas rechazan descuentos negativos, inválidos o superiores a 100% sin alterar el total`, () => {
            for (const [amount, mode] of [['-1','amount'],['1x','amount'],['101','percentage']]) {
                const state = checkout('100', mode)
                state.form.document_type_id = '80'
                state.discount_amount = amount
                state.deleteDiscountGlobal = () => {}
                const originalDiscounts = state.form.discounts
                state.inputDiscountAmount()
                assert.equal(state.errors.length, 1, `${amount} ${mode}`)
                assert.equal(state.form.total, '100', `${amount} ${mode}`)
                assert.equal(state.form.discounts, originalDiscounts, `${amount} ${mode}`)
            }
        })

        test(`${file}: un error al recalcular el descuento conserva ajustes anteriores`, () => {
            const state = checkout('116')
            state.form.document_type_id = '08'
            state.form.items = [{affectation_igv_type_id:'10',quantity:'1',unit_price:'116',total_value:'116',total:'116',
                total_taxed:'100',total_base_igv:'100',total_igv:'16',total_discount:'0',discounts:[]}]
            state.form.discounts = [{discount_type_id:'03',amount:'1'}]
            state.configuration = {global_discount_type_id:'02'}
            state.discount_type = '01'
            state.is_discount_amount = true
            state.discount_amount = '110'
            assert.equal(state.inputDiscountAmount(), undefined)
            assert.deepEqual(Array.from(state.form.discounts,row=>row.discount_type_id), ['03'])
            assert.equal(state.form.total, '116')
            assert.match(state.errors[0], /descuento/i)
        })
    }
}

test('remounting the POS invoice checkout preserves its original discount mode and amount', () => {
    const component = compiler.parseComponent(fs.readFileSync('resources/js/views/tenant/pos/partials/payment.vue', 'utf8'))
    const body = parser.parse(component.script.content, {sourceType:'module'}).program.body
    const definition = body.find(node => node.type === 'ExportDefaultDeclaration').declaration.properties
    const methods = definition.find(node => node.key.name === 'methods').value.properties
    const names = ['inputDiscountAmount','changeEnabledDiscount','reCalculateTotal','calculatePayments','selectDocumentType','refreshScaleTotals','back']
    const draftState = body.find(node => node.declarations?.some(entry => entry.id.name === 'invoiceDiscountByDraft'))
    const hooks = [definition.find(node => node.key.name === 'data'), ...methods.filter(node => names.includes(node.key.name))]
    const view = vm.runInNewContext(`${draftState ? generate(draftState).code : ''}\n({${hooks.map(node => generate(node).code).join(',')}})`,
        {applyInvoiceCheckoutDiscount, checkoutTotals, suggestRemainingPayment, applyPosScalePrices})

    function mount(form) {
        return {...view, ...view.data.call({form}), form, percentageIgv:'0.16', configuration:{global_discount_type_id:'03'},
            inputAmount(){}, filterSeries(){}, $emit(event, value){this.closed = event === 'update:is_payment' && value === false},
            $message:{error(message){assert.fail(message)}}}
    }

    for (const isAmount of [true, false]) {
        const row = calculateRowItem({
            item:{id:1, unit_price:'120', currency_type_id:'VES', has_igv:true},
            quantity:'1', unit_price:'120', affectation_igv_type_id:'20', discounts:[], charges:[],
            price_input:{amount:'120', currency_type_id:'VES', includes_iva:true},
        }, 'VES', '1', '0.16')
        row._pos_scale_prices = {invoice:{n:'120',d:'1'}, saleNote:{n:'99',d:'1'}}
        const form = {document_type_id:'01', currency_type_id:'VES', exchange_rate_sale:'1',
            items:[row], discounts:[], charges:[{charge_type_id:'50',amount:'5'}], payments:[]}
        const state = mount(form)
        state.enabled_discount = true
        state.is_discount_amount = isAmount
        state.discount_amount = '10'
        assert.equal(state.inputDiscountAmount(), true)
        assert.equal(form.total, isAmount ? '115' : '113')
        state.back()
        assert.equal(state.closed, true)

        assert.equal(mount({...form}).enabled_discount, false)
        form.currency_type_id = 'USD'
        assert.equal(mount(form).enabled_discount, false)
        form.currency_type_id = 'VES'
        const reopened = mount(form)
        assert.equal(reopened.enabled_discount, true)
        assert.equal(reopened.is_discount_amount, isAmount)
        assert.equal(reopened.discount_amount, '10')
        assert.equal(reopened.selectDocumentType('80'), true)
        assert.equal(form.total, isAmount ? '94' : '94.1')
        assert.equal(reopened.selectDocumentType('01'), true)
        assert.equal(form.total, isAmount ? '115' : '113')
        assert.equal(form.discounts[0].amount_exact.n, isAmount ? '10' : '12')
        assert.equal(form.charges[0].amount, '5')

        reopened.enabled_discount = false
        reopened.changeEnabledDiscount()
        assert.equal(form.total, '125')
        assert.equal(form.discounts.length, 0)
        assert.equal(mount(form).enabled_discount, false)
        assert.equal(mount({...form}).enabled_discount, false)
    }
})

test('Garage cambia una venta mixta a USD con la tasa de la captura y conserva lo recibido en Bs.', async () => {
    const component = compiler.parseComponent(fs.readFileSync('resources/js/views/tenant/pos/garage.vue', 'utf8'))
    const ast = parser.parse(component.script.content, {sourceType: 'module'})
    const methods = ast.program.body.find(node => node.type === 'ExportDefaultDeclaration').declaration.properties.find(node => node.key.name === 'methods').value
    const {convertExact} = load(path.resolve('resources/js/helpers/local-payment-quote.js'))
    const {exactAmount, exactValue} = load(path.resolve('resources/js/helpers/exchange-rate-math.js'))
    const {documentTotals} = load(path.resolve('resources/js/helpers/exact-document.js'))
    const {isRecordedReceipt} = load(path.resolve('resources/js/helpers/payment-classification.js'))
    const extracted = ['selectCurrencyType', 'changeCurrencyType'].map(name => generate(methods.properties.find(method => method.key?.name === name)).code)
    const actions = vm.runInNewContext(`({${extracted.join(',')}})`, {
        calculateRowItem, ensurePosRate, convertExact, exactAmount, exactValue, isRecordedReceipt, documentTotals, _: require('lodash'),
    });
    const rate = '915.74760000'
    const row = (id, currency, price, quantity) => ({
        ...calculateRowItem({item: {id, currency_type_id: currency, unit_price: price},
            affectation_igv_type_id: '10', quantity}, 'VES', rate),
        unit_type_id: 'UND',
    })
    const ctx = {...actions, currency_types: [{id: 'VES', symbol: 'Bs.'}, {id: 'USD', symbol: '$'}],
        form: {currency_type_id: 'VES', exchange_rate_sale: rate,
            items: [row(1, 'USD', '50', '6'), row(2, 'VES', '150', '10')],
            payments: [{currency_type_id: 'VES', payment: '150', original_amount: '150', exchange_rate: rate}]},
        percentage_igv: '0.16', calculateTotal() { Object.assign(this.form, documentTotals(this.form.items)) },
        setFormPosLocalStorage(form = this.form) { this.saved = JSON.parse(JSON.stringify(form)) },
        $message: {error(message) { throw Error(message) }},
    }
    ctx.calculateTotal()
    assert.equal(ctx.form.total_payable, '276224.28')
    await ctx.selectCurrencyType()
    assert.equal(ctx.form.currency_type_id, 'USD')
    assert.equal(ctx.currency_type.symbol, '$')
    assert.equal(ctx.form.items[0].total, '300')
    assert.equal(exactAmount(ctx.form.items[1].total).final(2), '1.64')
    assert.equal(ctx.form.items[1].unit_type_id, 'UND')
    assert.equal(ctx.form.total_payable, '301.64')
    assert.equal(ctx.form.payments[0].currency_type_id, 'VES')
    assert.equal(ctx.form.payments[0].original_amount, '150')
    assert.equal(ctx.form.payments[0].payment, '0.16')
    assert.equal(ctx.saved.total_payable, '301.64')
    await ctx.selectCurrencyType()
    assert.equal(ctx.form.total_payable, '276224.28')
    assert.equal(ctx.form.payments[0].payment, '150.00')
    const errors = []
    ctx.$message.error = message => errors.push(message)
    for (const adjust of [
        form => { form.discounts = [{amount:'10'}] },
        form => { form.charges = [{amount:'10'}] },
        form => { form.total_prepayment = '0.001' },
        form => { form.items[0].discounts = [{is_amount:true, amount:'10'}] },
        form => { form.items[0].charges = [{from_global_distribution:true, amount:'10'}] },
    ]) {
        const original = JSON.parse(JSON.stringify(ctx.form))
        adjust(ctx.form)
        const before = JSON.stringify(ctx.form)
        assert.equal(ctx.changeCurrencyType('USD'), false)
        assert.equal(JSON.stringify(ctx.form), before)
        ctx.form = original
    }
    assert.equal(errors.length, 5)
});
