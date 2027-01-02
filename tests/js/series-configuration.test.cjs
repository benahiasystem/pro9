const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const compiler = require('vue-template-compiler');
const babel = require('@babel/core');
const source = fs.readFileSync('resources/js/views/tenant/establishments/partials/series.vue', 'utf8');
const parsed = compiler.parseComponent(source);
const exported = {};
vm.runInNewContext(babel.transformSync(parsed.script.content, {configFile:false, babelrc:false, plugins:['@babel/plugin-transform-modules-commonjs']}).code, {exports: exported});
const component = exported.default;
const methods = component.methods;
const types = [
    {key:'invoice', document_type_id:'01', prefix:'FF', category:'basic', sort_order:1},
    {key:'credit', document_type_id:'07', prefix:'FC', category:'basic', sort_order:2},
    {key:'dispatch', document_type_id:'09', prefix:'TT', category:'advanced', sort_order:3},
    {key:'sale_note', document_type_id:'80', prefix:'NV', category:'internal', sort_order:4},
];
function context() {
    const ctx = {establishmentId:1, seriesTypes:types, $message:{success(){},error(){}}, $emit(){}};
    for (const [name, fn] of Object.entries(methods)) ctx[name] = fn.bind(ctx);
    Object.assign(ctx, component.data.call(ctx));
    ctx.seriesTypes=types;
    for (const [name, fn] of Object.entries(component.computed)) Object.defineProperty(ctx,name,{get:() => fn.call(ctx)});
    return ctx;
}
test('six original sections filter the same series records and preserve catalog order', () => {
    for (const name of ['Todos','Básico','Avanzado','Interno','Dedicado','Contingencia']) assert.ok(source.includes('>'+name+'<') || source.includes('</span>'+name+'<'));
    const ctx = context();
    ctx.records = [{id:1, category:'basic', number:'FF01', sort_order:1}, {id:2, category:'advanced', number:'TT01', sort_order:3}, {id:3,category:'internal', number:'NV01', sort_order:4}, {id:4,category:'basic',number:'FF02',dedicated:true,sort_order:1},{id:5,category:'basic',number:'0001',contingency:true,sort_order:1}];
    for (const [filter,count] of [['all',5],['basic',2],['advanced',1],['internal',1],['dedicated',1],['contingency',1]]) {
        ctx.filter=filter;
        assert.equal(ctx.visibleRecords.length,count);
    }
});
test('create stays in same window, normalizes series and sends only local configuration', async () => {
    const ctx=context(); const requests=[];
    ctx.form={seriesTypeKey:'credit',number:'fc02',mode:'manual',correlative:100,emission:'normal',error:''}; ctx.creating=true;
    ctx.$http={post:async (url,data)=>{requests.push({url,data});return {data:{success:true,message:'Guardado'}}}, get:async url=>{requests.push({url});return {data:{data:[]}}}};
    await ctx.confirmCreate();
    assert.equal(requests[0].url,'/series');
    assert.equal(requests[0].data.number,'FC02');
    assert.equal(requests[0].data.correlative,100);
    assert.equal(requests[0].data.document_type_id,'07');
    assert.ok(requests.every(r=>r.url.startsWith('/series')));
    assert.equal(ctx.creating,false);
    assert.equal(ctx.saving,false);
});
test('cancel does not write and rejected creation keeps the draft', async () => {
    const ctx=context(); ctx.creating=true;
    ctx.form={seriesTypeKey:'invoice',number:'FF01',correlative:100,emission:'normal'};
    ctx.$http={post:async()=>{throw {response:{status:422,data:{errors:{number:['Serie duplicada']}}}}}};
    await ctx.confirmCreate();
    assert.equal(ctx.form.number,'FF01'); assert.equal(ctx.form.correlative,100);
    assert.equal(ctx.form.error,'Serie duplicada'); assert.equal(ctx.creating,true);
    ctx.cancelCreate(); assert.equal(ctx.creating,false);assert.equal(ctx.form.number,'');
});
test('dedicated section reloads groups and selectable series without HKA requests', async () => {
    const ctx=context(); const calls=[];
    ctx.$http={get:async url=>{calls.push(url);return {data:{data:[],available_series:[],modules:[]}}}};
    ctx.setFilter('dedicated');
    await Promise.resolve();
    assert.deepEqual(calls,['/series/groups/records/1','/series/groups/tables/1']);
    assert.equal(ctx.filter,'dedicated');
});
test('used series remain visibly locked and all modalities share the original dialog', () => {
    assert.ok(source.includes(':disabled="row.in_use"'));
    const parent=fs.readFileSync('resources/js/views/tenant/establishments/index.vue','utf8');
    assert.ok(parent.includes("'./partials/series.vue'"));
    assert.ok(!parent.includes('fiscal-numbering.vue'));
    assert.ok(!source.includes('fiscal_profiles') && !source.includes('Asignar controles'));
    assert.equal(compiler.compile(parsed.template.content).errors.length,0);
});

test('new series scrolls its inline editor into view without writes', () => {
    const ctx=context(); const calls=[];
    ctx.$nextTick=callback=>callback();
    ctx.$refs={seriesEditor:{scrollIntoView:options=>calls.push(options.block)}};
    ctx.refreshNumber=()=>{};
    ctx.clickNew();
    assert.equal(ctx.creating,true);
    assert.deepEqual(calls,['nearest']);
    assert.equal(ctx.form.seriesTypeKey,'invoice');
});


test('optional series starts empty and changing emission never requests an automatic code', () => {
    const ctx=context();
    ctx.$nextTick=callback=>callback(); ctx.$refs={};
    ctx.$http={get(){throw new Error('Must not request next-code');}};
    ctx.clickNew();
    assert.equal(ctx.form.number,'');
    assert.equal(ctx.form.correlative,1);
    assert.equal(Object.hasOwn(ctx.form,'mode'),false);
    ctx.form.emission='contingency'; ctx.onEmissionChange();
    assert.equal(ctx.form.number,'');
    assert.ok(!source.includes('next-code'));
    assert.ok(!source.includes('label="auto"') && !source.includes('label="manual"'));
});

test('blank series saves normally, labels explain internal numbering, and nullable records sort', async () => {
    const ctx=context(); const calls=[];
    ctx.form={seriesTypeKey:'invoice',number:'   ',correlative:1,emission:'normal'};
    ctx.$http={post:async(url,data)=>{calls.push(data); return {data:{success:true}}},get:async()=>({data:{data:[]}})};
    await ctx.confirmCreate();
    assert.equal(calls[0].number,'');
    assert.equal(calls[0].correlative,1);
    ctx.records=[{id:1,number:null,sort_order:1},{id:2,number:'FF01',sort_order:1},{id:3,number:'',sort_order:1}];
    assert.equal(ctx.visibleRecords.length,3);
    assert.ok(source.includes('Número'));
    assert.ok(!source.includes('Factura N°'));
    assert.ok(source.includes(':maxlength="20"'));
    assert.ok(source.includes('numeración interna del sistema'));
    assert.ok(source.includes('@focus=') && source.includes('@click="$refs.tableNumberHelp.doShow()"'));
    assert.ok(source.includes("row.number || ''"));
});

test('document references accept 20 characters and reject longer or malformed series', () => {
    const source = fs.readFileSync('resources/js/views/tenant/dispatches/Carrier/partials/DialogReferenceDocument.vue','utf8');
    const parsed = compiler.parseComponent(source);
    const exported = {};
    vm.runInNewContext(babel.transformSync(parsed.script.content,{configFile:false,babelrc:false,plugins:['@babel/plugin-transform-modules-commonjs']}).code,{exports:exported});
    const ctx={form:{serie:' abcdefghijklmnop1234 '},errors:{},$set:(object,key,value)=>object[key]=value,$delete:(object,key)=>delete object[key]};
    Object.assign(ctx,exported.default.methods);
    assert.equal(ctx.validateField('serie'),true);
    assert.equal(ctx.form.serie,'ABCDEFGHIJKLMNOP1234');
    ctx.form.serie='ab-CD-01';
    assert.equal(ctx.validateField('serie'),true);
    assert.equal(ctx.form.serie,'AB-CD-01');
    for(const invalid of ['A'.repeat(21),'ABC DEF','ABC_DEF']) {
        ctx.form.serie=invalid;
        assert.equal(ctx.validateField('serie'),false);
        assert.ok(ctx.errors.serie.includes('20'));
    }
});


test('series accepts both letter cases, numbers and hyphens but never posts other characters', async () => {
    const ctx=context(); const calls=[];
    ctx.$http={post:async(url,data)=>{calls.push(data); return {data:{success:true}}},get:async()=>({data:{data:[]}})};
    for(const code of ['ab-CD-012', '-', 'AB-CD123456789012345', '']) {
        ctx.form={seriesTypeKey:'invoice',number:code,correlative:1,emission:'normal'};
        await ctx.confirmCreate();
        assert.equal(calls.at(-1).number,code.toUpperCase());
    }
    const count=calls.length;
    for(const code of ['AB_CD','AB.CD','AB/CD','AB CD','áBC','ABC@','ABC😀','A'.repeat(21)]) {
        ctx.form={seriesTypeKey:'invoice',number:code,correlative:1,emission:'normal'};
        await ctx.confirmCreate();
        assert.equal(calls.length,count);
        assert.ok(ctx.form.error.includes('guiones'));
    }
});

test('IVA: el alta y la edición rechazan correlativos inválidos sin truncar ni enviar', async () => {
    const ctx = context();
    ctx.seriesTypes = [{key:'iva', document_type_id:'20', category:'advanced'}];
    ctx.form = {seriesTypeKey:'iva', number:'QA-IVA', emission:'normal'};
    const sent = [];
    ctx.$http = {post:async (_, data)=>{sent.push(data);return {data:{success:true}}}};
    ctx.getData = async () => {};
    for (const value of ['', 0, -1, 1.5, 2147483648, '1e21', '42abc']) {
        ctx.form.correlative = value;
        await ctx.confirmCreate();
        assert.match(ctx.form.error, /entero entre 1 y 2147483647/);
        assert.equal(ctx.form.correlative, value);
        await ctx.updateCorrelative({id:2, correlative:value});
    }
    assert.equal(sent.length, 0);
    await ctx.updateCorrelative({id:2, correlative:'2147483647'});
    assert.equal(sent[0].correlative, 2147483647);
});
