const test = require('node:test')
const assert = require('node:assert/strict')
const load = require('./helpers/load-module.cjs')
const {salesRate} = load(require('node:path').resolve('resources/js/mixins/sales-rate.js'))
function cashier(post) {
    return {...salesRate.methods, form:{items:[],date_of_issue:'2026-12-24'},
        $http:{post}, $set:(o,k,v)=>o[k]=v, $nextTick:async()=>{}, $message:{error:assert.fail,warning:()=>{}}}
}
test('ventas: primera línea, escaneo concurrente y siguiente carrito',async()=>{
    let requests=0
    const vm=cashier(async (_,body)=>({data:{rate:String(120+5*requests++),claim:body.reserve?'id'+requests:null}}))
    assert.equal(await vm.searchExchangeRateByDate(vm.form.date_of_issue),'120')
    await Promise.all([vm.prepareSalesRate(),vm.prepareSalesRate()])
    vm.form.items.push({})
    assert.equal(vm.form.exchange_rate_sale,'125')
    await vm.prepareSalesRate()
    assert.equal(requests,2)
    vm.form.items=[]
    await vm.prepareSalesRate()
    assert.equal(vm.form.exchange_rate_sale,'130')
    assert.equal(vm.form.sales_rate_claim_id,'id3')
})
test('ventas: un carrito reemplazado descarta la respuesta anterior',async()=>{
    const vm=cashier(async()=>({data:{rate:'130',claim:'old'}}))
    const pending=vm.prepareSalesRate()
    vm.form={...vm.form}
    assert.equal(await pending,false)
    assert.equal(vm.form.sales_rate_claim_id,undefined)
})
test('ventas: contingencia autorizada conserva el modo y muestra la advertencia',async()=>{
    const requests=[]
    const vm=cashier(async(url,body)=>{
        requests.push({url,body})
        return {data:requests.length===1 ? {mode:'bcv_eur',can_set_temporary:true,needs_temporary:true,version:4} :
            {source:'temporary',warning:true,date:'2026-12-24',rate:'110',claim:'new'}}
    })
    vm.$prompt=async()=>({value:'110'})
    let message
    vm.$message.warning=text=>message=text
    assert.equal(await vm.prepareSalesRate(),true)
    assert.equal(requests[1].url,'/sales-rates/temporary')
    assert.equal(requests[1].body.mode,'bcv_eur')
    assert.match(message,/temporal/)
})

test('POS: la reserva sustituye la consulta inicial y vaciar la caja invalida la respuesta pendiente',async()=>{
    const vm=cashier(async()=>({data:{rate:'130',claim:'first'}}))
    Object.assign(vm,{posRatePending:true,_posRateRequest:1,posCartGeneration:0})
    assert.equal(await vm.prepareSalesRate(),true)
    assert.equal(vm.posRatePending,false)
    assert.equal(vm._posRateRequest,2)
    const pending=vm.prepareSalesRate()
    vm.posCartGeneration++
    assert.equal(await pending,false)
})

function rateCard() {
    const compiler = require('vue-template-compiler')
    const Vue = require('vue')
    const source = compiler.parseComponent(require('node:fs').readFileSync(
        'resources/js/views/tenant/configurations/partials/sales_rate.vue', 'utf8'))
    const script = require('@babel/core').transformSync(source.script.content, {
        configFile:false, babelrc:false, plugins:['@babel/plugin-transform-modules-commonjs']
    }).code
    const output = {}
    require('node:vm').runInNewContext(script, {exports:output, require:()=>load('resources/js/helpers/exchange-rate-math.js')})
    return new Vue({...output.default, ...compiler.compileToFunctions(source.template.content)})
}

test('configuración: la tasa manual abre su campo en la opción elegida y muestra la hora de Caracas', () => {
    const card = rateCard()
    const nodes = node => [node, ...(node.children || []).flatMap(nodes)]
    for (const mode of ['bcv_usd', 'bcv_eur', 'manual']) {
        card.mode = mode
        const tree = nodes(card._render())
        const choices = tree.filter(n => n.data?.attrs?.type === 'radio')
        assert.equal(choices.length, 3)
        assert.deepEqual(choices.filter(n => n.data.domProps.checked).map(n => n.data.domProps.value), [mode])
        const selected = tree.find(n => n.data?.class?.selected)
        const field = n => n.data?.attrs?.id === 'sales-manual-rate'
        assert.equal(tree.some(field), mode === 'manual')
        assert.equal(nodes(selected).some(field), mode === 'manual')
    }
    card.saved = {updated_at:'2026-12-24T00:05:00-04:00'}
    assert.equal(card.updatedAt, '24/12/2026 · 12:05 a. m.')
    card.saved = {updated_at:'2026-12-24T13:30:00-04:00'}
    assert.equal(card.updatedAt, '24/12/2026 · 1:30 p. m.')
})

test('la referencia seleccionada se muestra antes de guardar y una respuesta tardía no reemplaza el valor manual', async()=>{
    const card = rateCard()
    let finish
    card.$http = {get: async (url, options) => {
        assert.equal(options.params.preview,'bcv_eur')
        return new Promise(resolve=>{finish=resolve})
    }}
    card.saved={mode:'bcv_usd', rate:'100.00000000'}
    card.mode='bcv_usd'
    await card.$nextTick()
    assert.equal(card.previewText,'Bs. 100,00')
    card.mode='bcv_eur'
    await card.$nextTick()
    assert.equal(card.selectedLabel,'Euro BCV')
    assert.equal(card.previewText,'Consultando…')
    card.mode='manual'
    card.value='125,50'
    finish({data:{rate:'135.12345678'}})
    await new Promise(resolve=>setImmediate(resolve))
    assert.equal(card.previewText,'Bs. 125,50')
    card.value='0'
    assert.equal(card.previewText,'Valor inválido')
    card.value=''
    assert.match(card.previewText,/Ingresa/)
    card.mode='bcv_eur'
    assert.equal(card.previewText,'Bs. 135,12345678')
    assert.equal(card.changed,true)
    assert.equal(card.saved.mode,'bcv_usd')
})
