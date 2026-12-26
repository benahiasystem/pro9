const {test} = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const compiler = require('vue-template-compiler')
const parser = require('@babel/parser')
const generate = require('@babel/generator').default
const math = require('./helpers/load-module.cjs')(path.resolve('resources/js/helpers/exchange-rate-math.js'))

function component(file) {
    const sfc = compiler.parseComponent(fs.readFileSync(file, 'utf8'))
    assert.deepEqual(compiler.compile(sfc.template.content).errors, [])
    const ast = parser.parse(sfc.script.content, {sourceType:'module'})
    return ast.program.body.find(n => n.type === 'ExportDefaultDeclaration').declaration.properties
}

function methods(file, key, names) {
    const section = component(file).find(n=>n.key?.name === key).value
    const selected = section.properties.filter(node=>!names || names.includes(node.key?.name))
    return Function('exactAmount', 'return ({'+selected.map(n=>generate(n).code).join(',')+'})')(math.exactAmount)
}

test('seller defaults add only the available keys and preserve existing permissions', async () => {
    const tree = (keys, checked) => ({getNode: id=>keys.includes(id), setChecked(id,value,deep) {
        assert.equal(deep,false)
        checked.add(id)
    }})
    const selected = new Set([50, '50-7'])
    const ctx = {...methods('resources/js/views/tenant/users/form1.vue','methods',['applySellerDefaults','onProfileChange']),
        $refs:{treeLeft:tree([1,'1-15','1-8','1-2'], selected),treeRight:tree([12,'12-16'], selected)},
        recordId:42,form:{type:'seller'},sellerDefaults:[1,'1-15','1-8',12,'12-16'], $nextTick:async()=>{},updateSelectAllState(){}}
    ctx.onProfileChange('seller')
    await Promise.resolve()
    assert.equal(selected.size,2)
    await ctx.applySellerDefaults()
    await ctx.applySellerDefaults()
    assert.deepEqual([...selected],[50,'50-7',1,'1-15','1-8',12,'12-16'])
    selected.clear()
    ctx.recordId=null
    ctx.onProfileChange('seller')
    await new Promise(resolve=>setImmediate(resolve))
    assert.deepEqual([...selected],ctx.sellerDefaults)
})

test('cash dialog requires a reason, refreshes stale balances and never sends duplicate closes', async () => {
    const file = 'resources/js/components/CashReconciliation.vue'
    const requests = []
    const ctx = {...methods(file,'methods'),resource:'cash', $message:{success(){}},$emit(){},$eventHub:{$emit(){}},
        $http:{get: async url=>({data:{cash_id:3,expected:{VES:requests.length?'9':'10',USD:'0'}}}),
            post: async (url,data)=>{
                requests.push({url,data})
                if (requests.length === 1) throw {response:{status:409,data:{message:'Revisar'}}}
                return {data:{success:true}}
            }}}
    for (const [key,get] of Object.entries(methods(file,'computed'))) Object.defineProperty(ctx,key,{get})
    await ctx.open(3)
    assert.equal(ctx.valid,false)
    ctx.counted={VES:'9,999999999999',USD:'0'}
    assert.equal(ctx.amounts[0].difference,'-0.000000000001')
    assert.equal(ctx.valid,false)
    ctx.reason='Vuelto'
    await ctx.confirm()
    assert.equal(ctx.error,'Revisar')
    assert.equal(ctx.counted.VES,'9,999999999999')
    assert.equal(ctx.expected.VES,'9')
    ctx.counted.VES='9'
    await Promise.all([ctx.confirm(),ctx.confirm()])
    assert.equal(requests.length,2)
    assert.deepEqual(requests[1],{url:'/cash/close/3',data:{expected:{VES:'9',USD:'0'},counted:{VES:'9',USD:'0'},reason:null}})
    assert.equal(ctx.visible,false)
})

test('all cash closing screens mount the shared dialog',()=>{
    for(const file of ['resources/js/components/HeaderCloseCash.vue','resources/js/views/tenant/cash/index.vue',
        'modules/Restaurant/Resources/assets/js/views/cash/index.vue','modules/Restaurant/Resources/assets/js/views/cash/filter-pos.vue']) {
        component(file)
        assert.match(fs.readFileSync(file,'utf8'),/<cash-reconciliation ref="closing"/)
    }
})
