const {test} = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs'), path = require('node:path'), vm = require('node:vm')
const babel = require('@babel/core'), compiler = require('vue-template-compiler'), Vue = require('vue')
const cache = new Map()
function load(file) {
    file = path.resolve(file)
    if (cache.has(file)) return cache.get(file)
    const exports = {}
    cache.set(file, exports)
    let source = fs.readFileSync(file, 'utf8')
    if (file.endsWith('.vue')) {
        const component = compiler.parseComponent(source)
        assert.deepEqual(compiler.compile(component.template.content).errors, [])
        source = component.script.content
    }
    const code = babel.transformSync(source, {configFile:false,babelrc:false,plugins:['@babel/plugin-transform-modules-commonjs']}).code
    vm.runInNewContext(code, {exports,window:{salesDocumentsVes:true},moment:()=>({format:()=>date}),require(name) {
        if (name === 'vue') return Vue
        if (name.startsWith('vuex')) return {mapState:()=>({}),mapActions:()=>({})}
        if (name.endsWith('.vue') || name.endsWith('/functions') || name.includes('editable-row-items')) return {}
        if (name.startsWith('@')) return load('resources/js/' + name.slice(1) + '.js')
        if (name.startsWith('.')) return load(path.resolve(path.dirname(file),name + '.js'))
        return {}
    }})
    return exports
}
const form = load('resources/js/views/tenant/sale_notes/form.vue').default
const methods = ['USD','VES'].map((currency_type_id,i)=>({id:String(i+1),currency_type_id,collection_kind:'cash',is_active:true}))
methods.push({id:'3',currency_type_id:'USD',collection_kind:'account',is_active:true})
const date = '2026-10-26'
const context = {enabled:true,rate:'3',methods,dates:{[date]:{issuer_spe:true}}}
const response = (value=context)=>({data:{data:value}})
const flush = ()=>new Promise(resolve=>setImmediate(resolve))
function row(amount, method='1') {
    return {draftKey:method, payment_method_type_id:method, date_of_payment:date, payment_destination_id:'cash',
        original_amount:amount, currency_type_id:methods[method-1].currency_type_id, payment:amount}
}
function create(total, payments, currency='USD', rate='100', request=async()=>response()) {
    const view = new Vue({
        mixins:form.mixins.slice(0,2),draftPaymentTarget:form.draftPaymentTarget,
        data:()=>({payment_method_types:methods,payment_destinations:[{id:'cash'}],config:{},resource:'sale-notes',form:{customer_id:1,
            currency_type_id:currency,exchange_rate_sale:rate,total,total_payable:total,payments,payment_condition_id:'01',fee:[]}}),
        methods:form.methods,
        beforeCreate(){this.$http={post:request};this.$message={error(){}}}
    })
    payments.forEach(p=>view.markDraftPaymentEdited(p))
    return view
}
test('creation transmits the gross tender once and calculates net paid, tax and change',async()=>{
    const view = create('100',[row('110')])
    await flush()
    assert.equal(view.noteTender.quote.total_with_tax,'103.00')
    assert.equal(view.noteTender.rows[0].change,'7.00')
    assert.equal(view.draftPaymentSummary.paid,'USD 100.00')
    const posts=[]
    view.$http.post=async(url,data)=>{
        if (url === '/documents/calculation-context') return response()
        posts.push({url,data})
        return {data:{success:false}}
    }
    await Promise.all([view.submit(),view.submit()])
    await flush()
    assert.equal(posts.length,1)
    assert.equal(posts[0].url,'/sale-notes')
    assert.equal(posts[0].data.payments[0].tendered_amount,'110')
    assert.equal(posts[0].data.payments[0].quoted_tax_amount,'3.00')
    view.form.payments[0].original_amount='103'
    assert.equal(view.noteTender.rows[0].change,'0.00')
    assert.equal(view.form.total,'100')
    view.$destroy()
})
test('credit installments deduct only net principal and cash cannot close short',async()=>{
    const view=create('60',[row('60')])
    await flush()
    assert.equal(view.validate_payments().error_by_item,1)
    assert.equal(view.draftPaymentSummary.missing,'USD 1.75')
    view.form.payment_condition_id='02'
    view.form.fee=[{amount:'0'}]
    view.calculateFee()
    assert.equal(view.form.fee[0].amount,'1.75')
    assert.equal(view.validate_payments().acum_total.final(2),'58.25')
    view.form.payments[0].original_amount='0.17'
    assert.equal(view.noteTender.rows[0].tax_amount,'0.00')
    assert.equal(view.noteTender.quote.balance,'59.83')
    view.$destroy()
})
test('mixed payments and currency conversion preserve tender and exact rate',async()=>{
    const view=create('1870.96',[row('935.48','2'),row('1.03')],'VES','935.4819')
    await flush()
    for(let i=0;i<2;i++) {
        assert.equal(view.noteTender.quote.balance,'0.00')
        assert.equal(view.noteTender.rows[1-i].tax_amount,'0.03')
        assert.equal(view.noteTender.rows[i].tax_amount,'0.00')
        view.form.payments.reverse()
    }
    view.form.payments.splice(0,1)
    view.form.total_payable='54266.91'
    view.form.exchange_rate_sale='904.44850000'
    view.form.payments[0].original_amount='70'
    assert.equal(view.noteTender.rows[0].change,'8.20')
    assert.equal(view.noteTender.rows[0].tax_amount,'1.80')
    assert.equal(view.noteTender.quote.balance,'0.00')
    view.$destroy()
})
test('late context, failed request, retry and edit mode',async()=>{
    const requests=[]
    const view=create('100',[row('100')],'USD','100',()=>new Promise((resolve,reject)=>requests.push({resolve,reject})))
    assert.equal(view.validate_payments().error_by_item,1)
    const next='2026-10-27'
    view.form.payments[0].date_of_payment=next
    await flush()
    requests[1].reject(new Error('offline'))
    await flush()
    requests[0].resolve(response())
    await flush()
    assert.match(view.noteTender.error,/No se pudo/)
    const retry=view.refreshTenderContext()
    requests[2].resolve(response({...context,dates:{[next]:{issuer_spe:false}}}))
    await retry
    assert.equal(view.noteTender.rows[0].tax_amount,'0.00')
    view.$set(view.form,'id',42)
    assert.equal(view.noteTender,null)
    view.$destroy()
})
test('suggestions subtract net payments and update after a method change',async()=>{
    const view=create('100',[row('51.50')])
    await flush()
    const next=row('', '3')
    view.form.payments.push(next)
    await flush()
    assert.equal(next.original_amount,'50.00')
    assert.equal(view.noteTender.rows[1].tax_amount,'0.00')
    assert.equal(view.noteTender.quote.balance,'0.00')
    next.payment_method_type_id='1'
    await flush()
    assert.equal(next.original_amount,'51.50')
    assert.equal(view.noteTender.quote.total_with_tax,'103.00')
    assert.equal(view.noteTender.quote.balance,'0.00')
    view.$destroy()
})
test('disabled tax blocks a subject receipt while an account remains usable',async()=>{
    const view=create('100',[row('100')],'USD','100',async()=>response({...context,enabled:false}))
    await flush()
    assert.match(view.noteTender.error,/habilite el IGTF/)
    view.form.payments[0].payment_method_type_id='3'
    assert.equal(view.noteTender.quote.total_with_tax,'100.00')
    assert.equal(view.validate_payments().error_by_item,0)
    view.$destroy()
})
test('the document rounds the commercial fraction and tax together',async()=>{
    const view=create('100.16',[row('103.16')])
    await flush()
    view.form.total='100.164'
    assert.equal(view.noteTender.rows[0].tax_amount,'3.00')
    assert.equal(view.noteTender.totalToCollect,'103.17')
    assert.equal(view.noteTender.adjustment,'-0.01')
    assert.equal(view.noteTender.quote.received_by_currency.USD,'103.16')
    assert.equal(view.noteTender.quote.balance,'0.00')
    view.$destroy()
})
test('a recorded receipt stays intact and empty drafts do not shift the tax to a different row',async()=>{
    const recorded={id:42,payment:'20',currency_type_id:'USD',payment_method_type_id:'1'}
    const view=create('100',[recorded,row('82.40')])
    await flush()
    view.form.payments.splice(1,0,row(''))
    assert.equal(view.noteTender.inputs.length,2)
    assert.equal(view.noteTender.inputs[0],recorded)
    assert.equal(view.noteTender.rows[2].tax_amount,'2.40')
    assert.equal(view.noteTender.totalToCollect,'102.40')
    assert.equal(view.noteTender.quote.balance,'0.00')
    assert.equal(view.draftPaymentSummary.paid,'USD 100.00')
    assert.equal(recorded.tendered_amount,undefined)
    view.$destroy()
})
test('a changed payment during validation cancels the sale request',async()=>{
    const view=create('100',[row('103')])
    await flush()
    let sent=false
    view.$http.post=async()=>{sent=true}
    const submit=view.submit()
    view.form.payments[0].original_amount='99'
    await submit
    assert.equal(sent,false)
    view.$destroy()
})
test('cash settlement distinguishes a USD closing receipt from unpayable VES change',async()=>{
    const noSpe=async()=>response({...context,dates:{[date]:{issuer_spe:false}}})
    const view=create('232',[row('100')],'VES','3',noSpe)
    await flush()
    assert.equal(view.noteTender.rows[0].change,'22.67')
    assert.equal(view.noteTender.rows[0].settlement_adjustment,'0.01')
    assert.equal(view.noteTender.quote.balance,'0.00')
    view.$destroy()
    const reverse=create('232',[row('1000','2')],'USD','3.333',noSpe)
    await flush()
    assert.match(reverse.noteTender.error,/vuelto convertido/)
    reverse.$destroy()
})

test('compact sale note summary keeps exact mixed tenders, USD change and tax separate', async () => {
    const view = create('94922.26', [row('110'), row('47461.13', '2')], 'VES', '949.2226')
    await flush()
    assert.equal(view.paymentDisplay(view.draftPaymentSummary.paid), 'VES 94,922.26')
    assert.equal(view.paymentDisplay(view.draftPaymentSummary.missing), 'VES 0.00')
    assert.equal(view.paymentDisplay('Bs. 123456789012345678.01'), 'Bs. 123,456,789,012,345,678.01')
    assert.equal(view.paymentDisplay('—'), '—')
    assert.equal(view.noteTender.rows[0].tax_amount, '1.50')
    assert.equal(view.noteTender.rows[0].change, '58.50')
    assert.equal(view.noteTender.rows[1].tax_amount, '0.00')
    assert.equal(view.noteTender.totalToCollect, '96346.09')
    assert.equal(view.form.payments[0].original_amount, '110')
    view.$destroy()
})

test('creation renders the sale, IGTF, payable and dual-currency change from the live quote', async () => {
    const source = compiler.parseComponent(fs.readFileSync('resources/js/views/tenant/sale_notes/form.vue', 'utf8'))
    const template = source.template.content.match(/<table [^\n]*class="[^"]*note-totals"[^>]*>[\s\S]*?<\/table>/)[0]
    const view = create('94922.26', [row('110'), row('47461.13', '2')], 'VES', '949.2226')
    Object.assign(view.$options, compiler.compileToFunctions(template))
    view.currency_type = {symbol: 'Bs.'}
    view.total_global_charge = 0
    const text = node => node.text || (node.children || []).map(text).join(' ')
    const render = () => text(view._render()).replace(/\s+/g, ' ')
    assert.equal(view.noteTotals, null)
    await flush()
    assert.match(render(), /Total de la venta: Bs. 94922.26 IGTF: Bs. 1423.83 Total a pagar: Bs. 96346.09 Vuelto: 55529.52 VES ⇄ \$ 58.50/)
    view.form.payments[0].original_amount = '51.50'
    assert.match(render(), /Vuelto: 0.00 VES ⇄ \$ 0.00/)
    view.form.payments.splice(0, 1)
    view.form.payments[0].original_amount = '94922.26'
    assert.match(render(), /IGTF: Bs. 0.00 Total a pagar: Bs. 94922.26 Vuelto: 0.00 VES ⇄ \$ 0.00/)
    view.form.payments.splice(0)
    assert.equal(view.noteTotals.igtf, '0.00')
    assert.equal(view.noteTotals.payable, '94922.26')
    view.$destroy()
})

test('USD note displays the VES equivalent and keeps the exact commercial total for rounding', async () => {
    const view = create('100', [row('110')], 'USD', '949.2226')
    await flush()
    assert.equal(view.noteTotals.change, '7.00')
    assert.equal(view.noteTotals.equivalent, 'Bs. 6644.56')
    assert.equal(view.noteTotals.igtf, '3.00')
    assert.equal(view.noteTotals.payable, '103.00')
    view.form.total = '100.164'
    view.form.total_payable = '100.16'
    view.form.payments[0].original_amount = '103.16'
    assert.equal(view.noteTotals.payable, '103.17')
    view.$destroy()
})

test('replacing exact totals refreshes IGTF and change without editing the tender', async () => {
    const view = create('0', [])
    view.clickAddPayment = () => {}
    view.initInputPerson = () => {}
    view.initForm()
    view.form.exchange_rate_sale = '949.2226'
    const receipt = row('110')
    view.form.payments.push(receipt)
    view.markDraftPaymentEdited(receipt)
    const setTotal = (amount, n) => {
        const fraction = {n, d: '100'}
        Object.assign(view.form, {total: amount, total_payable: amount,
            calculation_snapshot: {values: {total: fraction, total_payable: fraction}}})
    }
    setTotal('94922.26', '9492226')
    await flush()
    assert.equal(view.noteTotals.payable, '97769.93')
    assert.equal(view.noteTotals.equivalent, '$ 7.00')
    setTotal('47461.13', '4746113')
    assert.equal(view.noteTotals.igtf, '1423.83')
    assert.equal(view.noteTotals.payable, '48884.96')
    assert.equal(view.noteTotals.equivalent, '$ 58.50')
    assert.equal(receipt.original_amount, '110')
    view.$destroy()
})

test('change selector defaults to cash, validates mixed lines and never submits a stale distribution', async () => {
    const receipt = row('110')
    const view = create('100', [receipt])
    await flush()
    assert.equal(view.noteChangeReceipts.length, 1)
    assert.equal(view.validate_payments().inputs[0].change_disbursements[0].amount, '7.00')
    const lines = [{payment_method_type_id:'1', amount:'2.00'}, {payment_method_type_id:'2', amount:'500.00'}]
    view.$set(receipt, 'change_disbursements', lines)
    const result = view.validate_payments()
    assert.equal(result.inputs[0].change_disbursements[1].amount, '500.00')
    assert.equal(result.inputs[0].quoted_tax_amount, '3.00')
    receipt.original_amount = '109'
    assert.match(view.validate_payments().message, /cubrir el vuelto/)
    receipt.original_amount = '103'
    assert.equal(view.noteChangeReceipts.length, 0)
    assert.equal(view.validate_payments().inputs[0].change_disbursements, undefined)
    view.$destroy()
})
