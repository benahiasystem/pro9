const {test}=require('node:test')
const assert=require('node:assert/strict')
const fs=require('node:fs'),vm=require('node:vm'),babel=require('@babel/core')

const code=babel.transformSync(fs.readFileSync('resources/js/helpers/confirm-invoice-source-price.js','utf8'),{
    configFile:false,babelrc:false,plugins:['@babel/plugin-transform-modules-commonjs']
}).code
const exportsObject={}
const load = require('./helpers/load-module.cjs')
const creation = load('resources/js/helpers/document-creation.js')
vm.runInNewContext(code,{exports:exportsObject,window:{salesDocumentsVes:true},
    require: name => name === './document-creation' ? creation : load('resources/js/helpers/payment-classification.js')})
const {confirmInvoiceSourcePrice}=exportsObject

test('delivery order invoices confirm the current rate without inventing an origin total',async()=>{
    for(const source of [{dispatch_id:'9'},{dispatches_relateds:['TT01-1','TT01-2']}]){
        let message='',posted=0
        const vmState={$http:{post:async(url,draft)=>{posted++;assert.equal(url,'/documents/source-price-preview');assert.equal(draft.document_type_id,'01');return {data:{data:{source_total:null,rate:'4',total:'2',applied:'0',balance:'2',confirmation:'signed'}}}}},
            $confirm:async text=>{message=text},$message:{error:()=>{throw new Error('unexpected error')}}}
        const result=await confirmInvoiceSourcePrice(vmState,{document_type_id:'01',...source})
        assert.equal(posted,1);assert.equal(result.source_price_confirmation,'signed')
        assert.match(message,/Tasa: Bs\. 4/);assert.doesNotMatch(message,/Origen: Bs\./)
    }
})

test('quotation confirmation refreshes suggested amounts without changing receipts, entered amounts or the draft', async()=>{
    for(const rate of ['120','80']) {
        const total = String(10 * Number(rate))
        const receipt={id:3,payment:'100',exchange_rate:'100'}
        const dollars={currency_type_id:'USD',original_amount:'2',payment:'200',exchange_rate:'100'}
        const suggested={currency_type_id:'VES',payment:'0',original_amount:'0'}
        const form={quotation_id:3,document_type_id:'01',payment_condition_id:'01',currency_type_id:'VES',
            total:'1000',payments:[receipt,dollars,suggested]}
        creation.suggestRemainingPayment(form,form.payments,{refreshSuggested:true})
        const state={$http:{post:async()=>({data:{data:{rate,total,reference:{source:'manual'},confirmation:'signed'}}})},$confirm:async()=>{}}
        const result=await confirmInvoiceSourcePrice(state,form)
        assert.equal(result.payments[0],receipt)
        assert.equal(result.payments[1].original_amount,'2')
        assert.equal(result.payments[1].payment,(2*Number(rate)).toFixed(2))
        assert.equal(result.payments[2].payment,(8*Number(rate)-100).toFixed(2))
        assert.equal(suggested.payment,'700.00')
        suggested.payment='99'
        assert.equal((await confirmInvoiceSourcePrice(state,form)).payments[2].payment,'99')
        const credit={...form,payment_condition_id:'02',payments:[receipt],fee:[{amount:'0'},{amount:'0'}]}
        creation.suggestInstallments(credit)
        const updated=await confirmInvoiceSourcePrice(state,credit)
        assert.equal(Number(updated.fee[0].amount)+Number(updated.fee[1].amount),Number(total)-100)
    }
})
