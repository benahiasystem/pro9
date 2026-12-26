const {test} = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs'), vm = require('node:vm')
const babel = require('@babel/core'), compiler = require('vue-template-compiler')
const exactRuntime = require('./support/exact-runtime.cjs')

function component(file) {
    const parsed = compiler.parseComponent(fs.readFileSync(file,'utf8'))
    assert.deepEqual(compiler.compile(parsed.template.content).errors,[])
    const output = {}
    vm.runInNewContext(babel.transformSync(parsed.script.content,{configFile:false,babelrc:false,plugins:['@babel/plugin-transform-modules-commonjs']}).code,
        {exports:output, AbortController, moment:require('moment'), localStorage:{getItem:()=>null},
            require:name=>name === 'query-string' ? require(name) : exactRuntime(name) || (name.includes('vuex') ? {mapState:()=>({}),mapActions:()=>({})} : {})})
    return output.default
}

test('receivables use global exact summaries and preserve the server arrears and row fractions', async () => {
    const c = component('modules/Finance/Resources/assets/js/views/unpaid/index.vue')
    const row = {id:1,total_to_pay:'0',arrears:'0.123456789012',calculation_snapshot:{version:1,values:{total_to_pay:{n:'1',d:'10000000000000'}}}}
    const summary = {VES_balance:'1.000000000001',USD_balance:'2',VES_total:'500',USD_total:'10',count:501}
    const ctx = {resource:'finances/unpaid',recordsSequence:0,pagination:{},getQueryParameters:()=>'',
        $http:{get:async()=>({data:{data:[row],summary,meta:{per_page:50,total:501},configuration:{apply_arrears:true,arrears_amount:'999'}}})}}
    await c.methods.loadUnpaid.call(ctx)
    assert.equal(c.computed.getCurrentBalance.call(ctx),'1.000000000001')
    assert.equal(c.computed.getTotalRowsUnpaid.call(ctx),501)
    assert.equal(ctx.records[0].arrears,'0.123456789012')
    assert.equal(c.methods.isPositiveBalance.call(ctx,row),true)
})

test('payables and consolidated sales templates expose exact server values without assets', () => {
    const row={settlement_adjustment:'0',calculation_snapshot:{version:1,values:{settlement_adjustment:{n:'-1',d:'10000000000000'}}}}
    for (const file of ['to_pay','unpaid']) {
        const c=component(`modules/Finance/Resources/assets/js/views/${file}/index.vue`)
        assert.equal(c.methods.hasSettlementAdjustment(row),true)
        assert.equal(c.methods.settlementAdjustmentText(row),'-1/10000000000000')
        assert.equal(c.methods.hasSettlementAdjustment({settlement_adjustment:'0'}),false)
    }
    component('modules/Report/Resources/assets/js/views/sales_consolidated/index.vue')
})

test('dashboard debtor groups operate on retained fractions and stock shows all business decimals', () => {
    const debtors = component('modules/Dashboard/Resources/assets/js/views/partials/Debtors.vue')
    const debt = (n,d) => ({total_to_pay:'0.333333333333',status:'vencido',calculation_snapshot:{version:1,values:{total_to_pay:{n,d}}}})
    const rows = [debt('1','3'),debt('2','3')]
    const total = debtors.computed.urgentTotal.call({urgentDebts:rows})
    assert.equal(exactRuntime('exchange-rate-math').exactAmount(total).decimal(),'1')
    const groups = debtors.computed.dateGroups.call({visibleDebts:rows})
    assert.equal(exactRuntime('exchange-rate-math').exactAmount(groups[0].total).decimal(),'1')
    assert.equal(debtors.filters.dbMoney(total),'1')
    assert.equal(debtors.filters.dbMoney('0.123456789012'),'0,123456789012')
    assert.equal(debtors.filters.dbMoney('999999999999999999.99'),'999.999.999.999.999.999,99')
    const stock = component('modules/Dashboard/Resources/assets/js/views/partials/LowStock.vue')
    assert.equal(stock.methods.stockText({stock:'0.123456789012'}),'0.123456789012')
})

function outstandingScreen(view = 'unpaid') {
    const c = component(`modules/Finance/Resources/assets/js/views/${view}/index.vue`)
    const pending = [], errors = [], events = new Map()
    const ctx = {
        ...c.data.call({initialEstablishments:[{id:3},{id:7}]}), ...c.methods, activeEstablishmentId:7,
        $http:{
            get:(url,options)=>new Promise((resolve,reject)=>pending.push({url,options,resolve,reject})),
            post:(url,body,options)=>new Promise((resolve,reject)=>pending.push({url,body,options,resolve,reject}))
        },
        $nextTick:callback=>Promise.resolve().then(callback),
        $eventHub:{$on:(event,fn)=>events.set(event,fn), $off:event=>events.delete(event)},
        $message:{error:message=>errors.push(message)}, $refs:{}
    }
    for (const key of Object.keys(c.methods)) ctx[key] = c.methods[key].bind(ctx)
    return {c,ctx,pending,errors,events}
}

function pageResponse(id, page=1, last=4) {
    return {data:{data:[{id}],summary:{count:100},meta:{current_page:page,per_page:25,last_page:last,total:100}}}
}

test('unpaid loads the initial branch directly and defers catalogs and dialogs until requested', async () => {
    const {c,ctx,pending,events} = outstandingScreen()
    c.created.call(ctx)
    assert.equal(pending.length,1)
    assert.match(pending[0].url,/unpaid\/records\?/)
    assert.match(pending[0].url,/establishment_id=7/)
    assert.equal(ctx.mountSaleNotePayments,false)
    assert.equal(ctx.mountDocumentPayments,false)
    ctx.toggleInformation()
    assert.equal(pending[1].url,'/finances/unpaid/filter')
    assert.equal(pending[1].options.params.remote_customers,1)
    pending[1].resolve({data:{users:[],web_platforms:[],payment_method_types:[]}})
    await new Promise(setImmediate)
    ctx.toggleInformation()
    ctx.toggleInformation()
    assert.equal(pending.length,2)
    ctx.clickSaleNotePayment(3)
    assert.equal(ctx.mountSaleNotePayments,true)
    assert.equal(ctx.showDialogSaleNotePayments,false)
    await new Promise(setImmediate)
    assert.equal(ctx.showDialogSaleNotePayments,true)
    events.get('reloadData')()
    assert.equal(pending.length,3)
    c.beforeDestroy.call(ctx)
    assert.equal(events.size,0)
    assert.ok(pending[2].options.signal.aborted)
})

test('changing a customer resets the page and rejects obsolete results and errors', async () => {
    const {ctx,pending,errors} = outstandingScreen()
    ctx.initForm()
    const first = ctx.loadUnpaid(4)
    ctx.form.customer_id = 21
    ctx.changeCustomerUnpaid(21)
    assert.match(pending[0].url,/page=4/)
    assert.match(pending[1].url,/page=1/)
    assert.match(pending[1].url,/customer_id=21/)
    assert.ok(pending[0].options.signal.aborted)
    pending[1].resolve(pageResponse(21))
    await new Promise(setImmediate)
    pending[0].resolve(pageResponse(20,4))
    await first
    assert.equal(ctx.records[0].id,21)
    assert.equal(ctx.pagination.current_page,1)
    const older = ctx.loadUnpaid(2), newer = ctx.loadUnpaid(3)
    pending[2].reject(new Error())
    await older
    assert.equal(ctx.loading,true)
    assert.equal(errors.length,0)
    pending[3].reject(new Error())
    await newer
    assert.equal(ctx.loading,false)
    assert.equal(ctx.records.length,0)
    assert.equal(ctx.summary.count,undefined)
    assert.equal(errors.length,1)
})

test('customer search retains only the latest response and falls back after settling the last page', async () => {
    const {ctx,pending} = outstandingScreen()
    const old = ctx.searchCustomers('A'), current = ctx.searchCustomers('AB')
    pending[1].resolve({data:[{id:2}]})
    await current
    pending[0].resolve({data:[{id:1}]})
    await old
    assert.equal(ctx.customers[0].id,2)
    assert.ok(pending[0].options.signal.aborted)
    const reload = ctx.loadUnpaid(4)
    pending[2].resolve(pageResponse(1,4,3))
    await new Promise(setImmediate)
    assert.match(pending[3].url,/page=3/)
    pending[3].resolve(pageResponse(2,3,3))
    await reload
    assert.equal(ctx.pagination.current_page,3)
    assert.equal(ctx.records[0].id,2)
})

function payablePage(id, current=1, total=101) {
    return {data:{records:[{id}],summary:{count:total,VES_balance:'1.000000000001'},meta:{current_page:current,per_page:50,total}}}
}

test('payables open on the active branch, defer filters and refresh only after payment changes', async () => {
    const {c,ctx,pending,events} = outstandingScreen('to_pay')
    c.created.call(ctx)
    assert.equal(pending.length,1)
    assert.equal(pending[0].url,'/finances/to-pay/records')
    assert.equal(pending[0].body.establishment_id,7)
    assert.equal(pending[0].body.withBankLoan,undefined)
    pending[0].resolve(payablePage(1))
    await new Promise(setImmediate)
    assert.equal(c.computed.getCurrentBalance.call(ctx),'1.000000000001')
    ctx.toggleInformation()
    assert.equal(pending[1].options.params.remote_suppliers,1)
    ctx.form.establishment_id = 5
    pending[1].resolve({data:{establishments:[{id:0}],users:[]}})
    await new Promise(setImmediate)
    assert.equal(ctx.form.establishment_id,5)
    assert.equal(ctx.reportFilters().withBankLoan,undefined)
    for (const type of ['purchase','expense','bank_loans']) {
        ctx.openPayments({type,id:7})
        assert.equal(ctx.paymentType,type)
        assert.equal(ctx.showPayments,false)
        await new Promise(setImmediate)
        assert.equal(ctx.showPayments,true)
        ctx.showPayments = false
    }
    assert.equal(pending.length,2)
    ctx.pagination.current_page = 3
    const refreshed = events.get('reloadDataToPay')()
    assert.equal(pending[2].body.page,3)
    pending[2].resolve(payablePage(null,3,100))
    await new Promise(setImmediate)
    assert.equal(pending[3].body.page,2)
    pending[3].resolve(payablePage(51,2,100))
    await refreshed
    assert.equal(ctx.records[0].id,51)
    c.beforeDestroy.call(ctx)
    assert.equal(events.size,0)
})

test('payables ignore old supplier and page responses and clear failed results', async () => {
    const {ctx,pending,errors} = outstandingScreen('to_pay')
    ctx.initForm()
    const a=ctx.searchSuppliers('abc'), b=ctx.searchSuppliers('abcd')
    pending[1].resolve({data:[{id:2}]})
    await b
    pending[0].resolve({data:[{id:1}]})
    await a
    assert.equal(ctx.suppliers[0].id,2)
    const oldPage=ctx.loadToPay(2)
    ctx.form.supplier_id=2
    const latest=ctx.changeSupplier(2)
    assert.ok(pending[2].options.signal.aborted)
    assert.equal(pending[3].body.page,1)
    assert.equal(pending[3].body.supplier_id,2)
    pending[3].resolve(payablePage(20))
    await latest
    pending[2].resolve(payablePage(10,2))
    await oldPage
    assert.equal(ctx.records[0].id,20)
    const failed=ctx.loadToPay()
    pending[4].reject(new Error())
    await failed
    assert.equal(ctx.records.length,0)
    assert.equal(ctx.summary.count,undefined)
    assert.equal(ctx.loading,false)
    assert.equal(errors.length,1)
})

test('both screens follow a sidebar branch change and keep all-branch loans optional', () => {
    for (const view of ['unpaid','to_pay']) {
        const {c,ctx,pending,events} = outstandingScreen(view)
        c.created.call(ctx)
        events.get('establishmentChanged')('3')
        assert.equal(pending.length,2)
        assert.equal(ctx.form.establishment_id,3)
        if (view === 'unpaid') assert.match(pending[1].url,/establishment_id=3/)
        else {
            assert.equal(pending[1].body.establishment_id,3)
            ctx.form.establishment_id = 0
            assert.equal(ctx.reportFilters().withBankLoan,1)
        }
        c.beforeDestroy.call(ctx)
        assert.equal(events.size,0)
    }
})

test('only successful payment writes start a coordinated refresh for the same user', () => {
    const channels = [], notifications = [], events = [], exports = {}
    class BroadcastChannel {
        constructor(key) { this.key = key; channels.push(this) }
        postMessage(message) {
            notifications.push(message)
            for (const target of channels) if (target !== this && target.key === this.key) target.onmessage({data:message})
        }
    }
    const source = fs.readFileSync('resources/js/helpers/outstanding-sync.js','utf8')
    vm.runInNewContext(babel.transformSync(source,{configFile:false,babelrc:false,plugins:['@babel/plugin-transform-modules-commonjs']}).code,{exports,BroadcastChannel,setTimeout,clearTimeout,window:{addEventListener(){}}})
    const interceptors = []
    for (const [tab,user] of [['origin','1'],['dashboard','1'],['other','2']]) {
        exports.syncOutstanding({interceptors:{response:{use:fn=>interceptors.push(fn)}}},{$emit:event=>events.push([tab,event])},user)
    }
    const send = (url,method='post',success=true) => {
        const response = {config:{url,method},data:{success,payment:'50'}}
        assert.equal(interceptors[0](response),response)
    }
    send('/document_payments','post',false)
    send('/document_payments','get')
    send('/finances/to-pay/records')
    send('/document_payments/quote')
    assert.deepEqual(events,[])
    for (const path of ['/document_payments','/sale_note_payments','/purchase-payments','/expense-payments','/loan-payments']) send(path)
    send('/purchase-payments/42','delete')
    assert.deepEqual(notifications.map(msg=>msg.type),Array(6).fill('prepare'))
    assert.ok(notifications.every(msg=>Object.keys(msg).sort().join(',')==='collection,id,type'))
    assert.deepEqual(notifications.map(msg=>msg.collection),[true,true,false,false,false,false])
    assert.deepEqual(events,Array(6).fill([['origin','outstandingChanged'],['dashboard','outstandingChanged']]).flat())
})

test('successful commercial writes notify tabs, including only completed fiscal annulments', () => {
    const {isDocumentChange} = require('./helpers/load-module.cjs')('resources/js/helpers/outstanding-sync.js')
    const check = (method,url,success=true,status) => isDocumentChange({
        config:{method,url}, data:{success,fiscal_emission:{annulment:{status}}}
    })
    for (const [method,url] of [
        ['post','/documents'],['post','/documents/13/update'],['post','/sale-notes'],
        ['post','/sale-notes/anulate/20'],['post','/purchases'],['post','/purchases/update'],
        ['get','/purchases/anular/25'],['get','/purchases/delete/25'],['delete','/documents/delete_document/13']
    ]) {
        assert.equal(check(method,url),true,url)
        assert.equal(check(method,url,false),false,url)
    }
    for (const action of ['annul','query-annulment-hka','complete-annulment']) {
        const url='/documents/23/'+action
        assert.equal(check('post',url,true,'remote_confirmed'),false)
        assert.equal(check('post',url,true,'completed'),true)
    }
    for (const url of ['/documents/payment-quote','/sale-notes/email','/purchases/records','/dashboard/widgets/data']) {
        assert.equal(check('post',url),false)
    }
    assert.equal(check('get','/purchases'),false)
})

test('the slowest tab releases prepared balances together and superseded rounds are discarded',async()=>{
    const peers=[], timers=[], exports={}, reads=[], commits=[]
    class BroadcastChannel {
        constructor(){peers.push(this)}
        postMessage(data){for(const peer of peers) if(peer!==this) peer.onmessage({data})}
    }
    const source=fs.readFileSync('resources/js/helpers/outstanding-sync.js','utf8')
    vm.runInNewContext(babel.transformSync(source,{configFile:false,babelrc:false,plugins:['@babel/plugin-transform-modules-commonjs']}).code,{
        exports,BroadcastChannel,window:{addEventListener(){}},setTimeout:(fn,ms)=>{if(ms===180)timers.push(fn)},clearTimeout:()=>{}
    })
    let write
    for (const view of ['form','dashboard','unpaid','to-pay']) {
        exports.syncOutstanding({interceptors:{response:{use:fn=>{if(view==='form')write=fn}}}},{
            $emit(event,register) {
                if(view==='form')return
                const ready=register()
                reads.push(async()=>{if(await ready()) commits.push(view)})
            }
        },'12')
    }
    const submit=()=>write({data:{success:true},config:{url:'/purchases',method:'post'}})
    submit()
    timers.shift()()
    const first=reads[1]()
    await Promise.resolve()
    assert.deepEqual(commits,[])
    submit()
    timers.shift()()
    await Promise.all([first,reads[0](),reads[2]()])
    const early=[reads[4](),reads[5]()]
    await Promise.resolve()
    assert.deepEqual(commits,[])
    await Promise.all([...early,reads[3]()])
    assert.deepEqual(commits.sort(),['dashboard','to-pay','unpaid'])
})
