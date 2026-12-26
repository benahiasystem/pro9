const {test}=require('node:test')
const assert=require('node:assert/strict')
const fs=require('node:fs'),vm=require('node:vm'),babel=require('@babel/core'),compiler=require('vue-template-compiler')
function load(file){
    const parsed=compiler.parseComponent(fs.readFileSync(file,'utf8'))
    assert.deepEqual(compiler.compile(parsed.template.content).errors,[])
    const exported={}
    vm.runInNewContext(babel.transformSync(parsed.script.content,{configFile:false,babelrc:false,plugins:['@babel/plugin-transform-modules-commonjs']}).code,
        {exports:exported,require:name=>require('./support/exact-runtime.cjs')(name)||{}})
    return exported.default
}
const component=load('resources/js/views/system/payments/index.vue')
test('central payment records keep their original decimal text for editing',async()=>{
    const record={id:1,amount:'123.123456789012'}
    const ctx={resource:'payment-orders',filters:{},$http:{get:async()=>({data:{data:[record],pays:[]}})}}
    await component.methods.getRecords.call(ctx)
    assert.equal(ctx.records[0].amount,'123.123456789012')
})
test('central display rounds from the fraction without changing the editable value',()=>{
    const record={amount:'0.495',calculation_snapshot:{values:{amount:{n:'4949999999999999999',d:'10000000000000000000'}}}}
    assert.equal(component.methods.money(record,'amount'),'0.49')
    assert.equal(record.amount,'0.495')
})
test('tenant account templates use the same exact amount projection',()=>{
    for(const file of ['resources/js/views/tenant/account/configuration.vue','resources/js/views/tenant/account/payment_index.vue']) load(file)
})

test('tenant payment links require a payable order, an actual URL and an available gateway',()=>{
    const {canPay}=load('resources/js/views/tenant/account/payment_index.vue').methods
    for (const gateway_enabled of [false,true]) {
        for (const order_state_id of [1,2,3,4]) {
            for (const payment_url of [null,'/pago/example']) {
                assert.equal(canPay.call({gateway_enabled},{order_state_id,payment_url}),
                    gateway_enabled && !!payment_url && [1,3].includes(order_state_id))
            }
        }
    }
})

test('fixed asset direct links open the existing dialog only for administrators',()=>{
    const page=load('modules/Purchase/Resources/assets/js/views/fixed_asset_items/index.vue')
    for(const [typeUser,openForm,initialId,visible] of [
        ['admin',true,null,true], ['admin',true,9,true],
        ['admin',false,null,false], ['seller',true,9,false],
    ]){
        const ctx={typeUser,openForm,initialId,showDialog:false,clickCreate:page.methods.clickCreate}
        page.mounted.call(ctx)
        assert.equal(ctx.showDialog,visible)
        if(visible)assert.equal(ctx.recordId,initialId)
    }
})
