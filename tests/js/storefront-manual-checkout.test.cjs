const {test}=require('node:test')
const assert=require('node:assert/strict')
const fs=require('node:fs'), vm=require('node:vm')
const parser=require('@babel/parser'), traverse=require('@babel/traverse').default
const generate=require('@babel/generator').default
const load=require('./helpers/load-module.cjs')
const {exactAmount}=load(require('node:path').resolve('resources/js/helpers/exchange-rate-math.js'))

function loadMethod(name,globals) {
    const tree=parser.parse(fs.readFileSync('modules/Ecommerce/Resources/assets/js/frontend/cart-app.js','utf8'),{sourceType:'module'})
    let method
    traverse(tree,{ObjectMethod(path) { if (path.node.key?.name===name) method=path.node }})
    assert.ok(method)
    return vm.runInNewContext(`({${generate(method).code}})[${JSON.stringify(name)}]`,globals)
}

test('el pedido usa el total confirmado del servidor y permite cancelar',async()=>{
    for (const confirmed of [false,true]) {
        const calls=[], dialogs=[]
        const globals={window:{__routes:{}},localStorage:{getItem:()=>JSON.stringify([{id:1}])},
            axios:{post:async (url,payload)=>{calls.push({url,payload:{...payload}});return {data:url.includes('preview')
                ? {success:true,subtotal:'9007199254740993.02',discount:'0.01',shipping:'0.00',rounding_adjustment:'0.00',total:'9007199254740993.01'}
                : {success:true,order:{id:1}}}}},
            swal:async options=>{dialogs.push(options);return {value:confirmed}},console}
        const run=loadMethod('paymentCash',globals)
        const ctx={allowPurchase:true,showPaymentLoading(){},hidePaymentLoading(){},getHeaderConfig(){return {}},
            getFormPaymentCash:async()=>({order_total:1,items:[{id:1}]}),saveContactDataUser(){},showPurchaseSuccess(){}}
        await run.call(ctx)
        assert.equal(calls.length,confirmed ? 2 : 1)
        assert.equal(calls[0].url,'/ecommerce/checkout/preview')
        assert.match(dialogs[0].text,/9007199254740993\.01/)
        if (confirmed) assert.equal(calls[1].payload.order_total,'9007199254740993.01')
    }
})

test('la pasarela se bloquea si el total visible y el importe enviado difieren',()=>{
    const run=loadMethod('gatewayPreviewMatches',{exactAmount})
    const notices=[]
    const ctx={checkoutPreviewState:'ready',checkoutPreview:{total:'38.00'},summary:{total:'37.99'},
        showSwalMessage:(...args)=>notices.push(args)}
    assert.equal(run.call(ctx),false)
    ctx.summary.total='38.00'; assert.equal(run.call(ctx),true)
    ctx.checkoutPreview.total='9007199254740993.01';ctx.summary.total=ctx.checkoutPreview.total
    assert.equal(run.call(ctx),false)
    ctx.checkoutPreviewState='loading'; assert.equal(run.call(ctx),false)
    assert.equal(notices.length,3)
})

test('una respuesta antigua no sustituye el resumen ni sus errores',async()=>{
    const pending=[]
    const run=loadMethod('refreshCheckoutPreview',{axios:{post:()=>new Promise((resolve,reject)=>pending.push({resolve,reject}))}})
    const ctx={records:[{id:1,cantidad:'1'}],isLoggedIn:false,appliedCoupon:null,isPickupMode:true,
        checkoutPreviewSequence:1,getHeaderConfig(){return {}}}
    const first=run.call(ctx,1)
    ctx.checkoutPreviewSequence=2; ctx.records[0].cantidad='2'
    const second=run.call(ctx,2)
    pending[1].resolve({data:{success:true,total:'2.00'}}); await second
    pending[0].resolve({data:{success:true,total:'1.00'}}); await first
    assert.equal(ctx.checkoutPreview.total,'2.00')
    assert.equal(ctx.checkoutPreviewState,'ready')
    ctx.checkoutPreviewSequence=3
    const third=run.call(ctx,3)
    pending[2].reject({response:{data:{message:'Seleccione zona de entrega.'}}}); await third
    assert.equal(ctx.checkoutPreview,null)
    assert.equal(ctx.checkoutPreviewState,'error')
    assert.equal(ctx.checkoutPreviewError,'Seleccione zona de entrega.')
})

test('el cupón se valida con productos del servidor y descarta un carrito modificado',async()=>{
    for (const changed of [false,true]) {
        let finish, payload
        const run=loadMethod('applyCoupon',{axios:{post:(url,data)=>{
            assert.equal(url,'/ecommerce/checkout/preview'); payload=data
            return new Promise(resolve=>{finish=resolve})
        }}})
        const ctx={couponField:' qa5 ',couponLoading:false,couponRequestId:0,records:[{id:4,cantidad:'3',sub_total:'0.01'}],
            isLoggedIn:false,getHeaderConfig(){return {}},calculateSummary(){this.recalculated=true}}
        const pending=run.call(ctx)
        assert.equal(payload.discount_coupon_code,'QA5')
        assert.equal(payload.items[0].cantidad,'3')
        assert.equal(payload.subtotal,undefined)
        if (changed) ctx.records[0].cantidad='4'
        finish({data:{success:true,discount:'1.80',coupon:{id:8,code:'QA5',free_shipping:false}}})
        await pending
        if (changed) {
            assert.equal(ctx.appliedCoupon,undefined)
            assert.match(ctx.couponMessage,/carrito cambió/i)
        } else {
            assert.equal(ctx.appliedCoupon.discount,'1.80')
            assert.equal(ctx.appliedCoupon.code,'QA5')
            assert.equal(ctx.recalculated,true)
        }
        assert.equal(ctx.couponLoading,false)
    }
})

test('un cupón de reemplazo inválido elimina el descuento anterior',async()=>{
    const run=loadMethod('applyCoupon',{axios:{post:async()=>{
        throw {response:{status:422,data:{message:'El cupón no está disponible.',errors:{coupon:['El cupón no está disponible.']}}}}
    }}})
    const ctx={couponField:'INVALIDO',couponLoading:false,couponRequestId:0,records:[{id:4,cantidad:'2'}],
        appliedCoupon:{id:8,code:'QARETIRO10',discount:'11.60'},isLoggedIn:false,
        getHeaderConfig(){return {}},calculateSummary(){this.recalculated=true}}
    await run.call(ctx)
    assert.equal(ctx.appliedCoupon,null)
    assert.equal(ctx.recalculated,true)
    assert.match(ctx.couponMessage,/no está disponible/i)
})

test('una respuesta 200 inesperada no descarta el cupón actual',async()=>{
    const run=loadMethod('applyCoupon',{axios:{post:async()=>({data:{success:false,message:'Respuesta no válida.'}})}})
    const coupon={id:8,code:'QARETIRO10',discount:'11.60'}
    const ctx={couponField:'QA-NUEVO',couponLoading:false,couponRequestId:0,records:[{id:4,cantidad:'2'}],
        appliedCoupon:coupon,isLoggedIn:false,getHeaderConfig(){return {}},calculateSummary(){this.recalculated=true}}
    await run.call(ctx)
    assert.equal(ctx.appliedCoupon,coupon)
    assert.equal(ctx.recalculated,undefined)
})

test('un cupón que deja de cumplir el mínimo se quita al recalcular el carrito',async()=>{
    const run=loadMethod('refreshCheckoutPreview',{axios:{post:async()=>{
        throw {response:{status:422,data:{message:'El monto no cumple los límites del cupón.',
            errors:{coupon:['El monto no cumple los límites del cupón.']}}}}
    }},exactAmount})
    const ctx={records:[{id:4,cantidad:'1'}],isLoggedIn:false,
        appliedCoupon:{id:8,code:'QARETIRO10',discount:'11.60'},checkoutPreviewSequence:1,
        checkoutPreview:null,checkoutPreviewState:'loading',checkoutPreviewError:'',couponMessage:null,
        getHeaderConfig(){return {}},calculateSummary(){this.recalculated=true}}
    await run.call(ctx,1)
    assert.equal(ctx.appliedCoupon,null)
    assert.equal(ctx.recalculated,true)
    assert.match(ctx.couponMessage,/límites del cupón/i)
})

test('el recálculo actualiza el descuento vigente del cupón sin iniciar otra consulta',async()=>{
    const run=loadMethod('refreshCheckoutPreview',{axios:{post:async()=>({data:{success:true,discount:'17.40',
        coupon:{id:8,code:'QARETIRO10',free_shipping:false},calculation_snapshot:{values:{discount:'17.40'}}}})},exactAmount})
    const ctx={records:[{id:4,cantidad:'3'}],isLoggedIn:false,
        appliedCoupon:{id:8,code:'QARETIRO10',discount:'11.60',discount_fraction:'11.60',free_shipping:false},
        checkoutPreviewSequence:1,checkoutPreview:null,checkoutPreviewState:'loading',checkoutPreviewError:'',
        getHeaderConfig(){return {}},calculateSummary(schedulePreview){this.recalculated=schedulePreview}}
    await run.call(ctx,1)
    assert.equal(ctx.appliedCoupon.discount,'17.40')
    assert.equal(ctx.appliedCoupon.discount_fraction,'17.40')
    assert.equal(ctx.checkoutPreviewState,'ready')
    assert.equal(ctx.recalculated,false)
})

test('un error temporal del preview no elimina un cupón válido',async()=>{
    const run=loadMethod('refreshCheckoutPreview',{axios:{post:async()=>{
        throw {response:{status:500,data:{message:'Error interno al calcular cupón.'}}}
    }}})
    const coupon={id:8,code:'QARETIRO10',discount:'11.60'}
    const ctx={records:[{id:4,cantidad:'2'}],isLoggedIn:false,appliedCoupon:coupon,
        checkoutPreviewSequence:1,checkoutPreview:null,checkoutPreviewState:'loading',checkoutPreviewError:'',
        getHeaderConfig(){return {}},calculateSummary(){this.recalculated=true}}
    await run.call(ctx,1)
    assert.equal(ctx.appliedCoupon,coupon)
    assert.equal(ctx.recalculated,undefined)
})

test('un rechazo tardío para un cupón anterior no altera el cupón vigente',async()=>{
    let reject
    const run=loadMethod('applyCoupon',{axios:{post:()=>new Promise((resolve,rejectPromise)=>{reject=rejectPromise})}})
    const ctx={couponField:'QA-INVALID-99',couponLoading:false,couponRequestId:0,records:[{id:4,cantidad:'2'}],
        appliedCoupon:{id:8,code:'QARETIRO10',discount:'11.60'},isLoggedIn:false,
        getHeaderConfig(){return {}},calculateSummary(){this.recalculated=true}}
    const pending=run.call(ctx)
    ctx.couponField='OTRO-CODIGO'
    ctx.records[0].cantidad='3'
    reject({response:{status:422,data:{message:'El cupón no está disponible.',errors:{coupon:['no disponible']}}}})
    await pending
    assert.equal(ctx.appliedCoupon.code,'QARETIRO10')
    assert.match(ctx.couponMessage,/carrito cambió/i)
    assert.equal(ctx.recalculated,undefined)
})
