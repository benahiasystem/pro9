const {test} = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const vm = require('node:vm')
const compiler = require('vue-template-compiler')
const babel = require('@babel/core')

function component(file, get) {
    const source = compiler.parseComponent(fs.readFileSync('modules/Report/Resources/assets/js/components/' + file + '.vue', 'utf8'))
    assert.deepEqual(compiler.compile(source.template.content).errors, [])
    const output = {}
    vm.runInNewContext(babel.transformSync(source.script.content, {
        configFile:false, babelrc:false, plugins:['@babel/plugin-transform-modules-commonjs']
    }).code, {exports:output, require:name=>name.endsWith('.vue') ? {} : require(name)})
    const c = output.default
    const ctx = {...c.data(), ...c.methods, resource:'reports/sales-consolidated', errors:[], $http:{get}}
    ctx.$message = {error:message=>ctx.errors.push(message)}
    for (const [name, getter] of Object.entries(c.computed)) Object.defineProperty(ctx, name, {get:getter})
    if (ctx.initForm) ctx.initForm()
    return ctx
}

const response = id => ({data:{data:[{id}], summary:{quantity:'1', total_sale:'50'}, meta:{current_page:1}}})

test('search resets pagination and the applied query keeps each selected list exactly once', async () => {
    const calls = []
    const ctx = component('DataTableSalesConsolidated', async url=>{calls.push(url); return response(1)})
    ctx.pagination.current_page = 4
    ctx.form.user_id = [2,3]
    ctx.form.document_type_id = ['07','80']
    await ctx.getRecordsByFilter()
    const query = new URLSearchParams(calls[0].split('?')[1])
    assert.equal(query.get('page'), '1')
    assert.deepEqual(query.getAll('user_id'), ['[2,3]'])
    assert.deepEqual(query.getAll('document_type_id'), ['["07","80"]'])
    ctx.form.user_id.push(4)
    await ctx.getRecords(2)
    assert.equal(new URLSearchParams(calls[1].split('?')[1]).get('user_id'), '[2,3]')
    await ctx.clickDownload('excel')
    ctx.clickTotalByItem()
    assert.equal(calls.length, 2)
    assert.equal(ctx.showDialog, false)
})

test('a late response cannot replace a newer search and failures release the button', async () => {
    const pending = []
    const ctx = component('DataTableSalesConsolidated', ()=>new Promise((resolve,reject)=>pending.push({resolve,reject})))
    const first = ctx.getRecordsByFilter()
    ctx.form.series = 'NV'
    const next = ctx.getRecordsByFilter()
    pending[1].resolve(response(2))
    await next
    pending[0].resolve(response(1))
    await first
    assert.equal(ctx.records[0].id, 2)
    const failed = ctx.getRecordsByFilter()
    pending[2].reject(new Error())
    await failed
    assert.equal(ctx.loading_submit, false)
    assert.equal(ctx.records.length, 0)
    assert.equal(ctx.errors.length, 1)
})

test('product dialog clears prior rows on error and avoids invalid delivery quantities', async () => {
    const ctx = component('partials/totals_by_item', async ()=>{throw new Error()})
    ctx.records = [{item_id:1, quantity:'2'}]
    assert.equal(ctx.canGenerateGuide, true)
    ctx.records.push({item_id:1, quantity:'3'})
    assert.equal(ctx.canGenerateGuide, false)
    ctx.records = [{item_id:1, quantity:'-1'}]
    assert.equal(ctx.canGenerateGuide, false)
    await ctx.getRecords()
    assert.equal(ctx.loading, false)
    assert.equal(ctx.records.length, 0)
    assert.equal(ctx.errors.length, 1)
})

test('product view opens first and detail reuses applied filters, resets pages and selects its own export routes', async () => {
    const calls = []
    const ctx = component('DataTableSalesConsolidated', async url => {
        calls.push(url)
        if (!url.includes('/records?')) return {data:{type:'application/json', text:async ()=>'{}'}}
        return {data:{...response(1).data, page_total:'50.00', period:{product_count:7, display:{total_sale:'120.00'}}}}
    })
    ctx.$message.success = () => {}
    ctx.form.series = 'F01'
    await ctx.getRecordsByFilter()
    assert.equal(ctx.isProducts, true)
    assert.match(calls[0], /view=products&page=1/)
    assert.equal(ctx.period.product_count, 7)
    assert.equal(ctx.totals_sale, '50.00')
    for (const type of ['excel','pdf','ticket','ticket80']) {
        await ctx.clickDownload(type)
        assert.ok(calls.at(-1).includes('/' + type + '-totals?'))
    }
    ctx.pagination.current_page = 3
    await ctx.changeView('detail')
    assert.equal(ctx.isProducts, false)
    assert.match(calls.at(-1), /view=detail&page=1/)
    for (const type of ['pdf','excel']) {
        await ctx.clickDownload(type)
        assert.ok(calls.at(-1).includes('/' + type + '?'))
    }
    assert.ok(calls.every(url => url.includes('series=F01')))
    ctx.form.series = 'NV'
    await ctx.changeView('products')
    assert.equal(ctx.view, 'detail')
    assert.equal(ctx.money('123456789012345678.01'), '123.456.789.012.345.678,01')
})
