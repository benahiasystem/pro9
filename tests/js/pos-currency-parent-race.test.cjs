const {test}=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),vue=require('vue-template-compiler'),parser=require('@babel/parser'),gen=require('@babel/generator').default;
for(const view of ['index','fast'])for(const change of ['blocked','replaced'])test(view+' no abre checkout si queda '+change+' durante sleep',async()=>{const s=vue.parseComponent(fs.readFileSync('resources/js/views/tenant/pos/'+view+'.vue','utf8')),ast=parser.parse(s.script.content,{sourceType:'module'}),method=ast.program.body.find(n=>n.type==='ExportDefaultDeclaration').declaration.properties.find(n=>n.key?.name==='methods').value.properties.find(n=>n.key?.name==='clickPayment'),click=vm.runInNewContext('({'+gen(method).code+'}).clickPayment',{ensurePosRate:()=>true,posInvoiceQuantityError:()=>null});let release,blocked=false,ctx={form:{document_type_id:'01',customer_id:1,total:'1',subtotal:'1',items:[{aux_quantity:1,total:1,quantity:1}]},establishment:{id:1},posBarcodePending:false,is_payment:false,isPaymentCurrencyBlocked:()=>blocked,loadPaymentForm:async()=>{},sleep:()=>new Promise(r=>{release=r}),$message:{warning(){},error(e){throw Error(e)}}};let pending=click.call(ctx);assert.equal(typeof release,'function');if(change==='blocked')blocked=true;else ctx.form={items:[],customer_id:2};release();await pending;assert.equal(ctx.is_payment,false);assert.equal(ctx.loading,false)});

test('POS conserva el carrito si no se puede descargar el formulario de pago', async () => {
    const source = vue.parseComponent(fs.readFileSync('resources/js/views/tenant/pos/index.vue', 'utf8'))
    const ast = parser.parse(source.script.content, { sourceType: 'module' })
    const methods = ast.program.body.find(n => n.type === 'ExportDefaultDeclaration')
        .declaration.properties.find(n => n.key?.name === 'methods')
    const method = methods.value.properties.find(n => n.key?.name === 'clickPayment')
    const click = vm.runInNewContext('({' + gen(method).code + '}).clickPayment',
        { ensurePosRate: () => true, posInvoiceQuantityError: () => null })
    const draft = { document_type_id: '01', customer_id: 1, total: '1', subtotal: '1',
        items: [{ aux_quantity: 1, total: 1, quantity: 1 }] }
    let error
    const ctx = {
        form: draft, establishment: { id: 1 }, is_payment: false,
        isPaymentCurrencyBlocked: () => false, sleep: async () => {},
        loadPaymentForm: async () => { throw Error('network') },
        $message: { error: text => { error = text } }
    }
    await click.call(ctx)
    assert.match(error, /formulario de pago/)
    assert.equal(ctx.form, draft)
    assert.equal(ctx.form.items.length, 1)
    assert.equal(ctx.loading, false)
    assert.equal(ctx.is_payment, false)
    ctx.loadPaymentForm = async () => {}
    await click.call(ctx)
    assert.equal(ctx.is_payment, true)
})
