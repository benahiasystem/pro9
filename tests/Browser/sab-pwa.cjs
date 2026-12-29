// Optional synthetic lab. The fixture and service must be on the same internal Docker network.
const { chromium } = require('playwright-core'),
    fs = require('node:fs'),
    path = require('node:path')
const { execFileSync } = require('node:child_process')
const container = process.env.SAB_QA_CONTAINER
if (!/^sab-pgtest-[a-f0-9]{12}-[a-z0-9]+$/.test(container))
    throw Error('Se requiere el contenedor de pruebas')
const docker = (...args) => execFileSync('docker', args, { encoding: 'utf8' }).trim()
const info = JSON.parse(docker('inspect', container))[0]
const networks = Object.values(info.NetworkSettings.Networks)
if (networks.length !== 1 || !JSON.parse(docker('network', 'inspect', networks[0].NetworkID))[0].Internal)
    throw Error('La red debe ser interna')
const fixture = docker('logs', container).match(
    /BROWSER_FIXTURE http:\/\/qa-forma-libre\.localhost:\d+ (\/tmp\/sab-browser-[a-f0-9]{12})/
)
if (!fixture) throw Error('Falta la confirmación de arranque de BrowserFreeFormFixtureTest')
const assert = require('node:assert/strict')
const origin = 'https://piloto.benahia.com'
const backend = 'http://' + networks[0].IPAddress + ':8997'
const webBuild = fs.realpathSync(process.env.SAB_TEST_WEB_BUILD || 'public/build')
const mountedBuild = info.Mounts.find(mount=>mount.Destination==='/var/www/sab/public/build')
if (mountedBuild) assert.equal(fs.realpathSync(mountedBuild.Source),webBuild,'Laravel y Chrome deben usar la misma compilación web')
function packaged(build) {
    const root = fs.realpathSync(build)
    const read = name => {
        const file = fs.realpathSync(path.join(root, name))
        assert.ok(file.startsWith(root + '/'))
        return fs.readFileSync(file)
    }
    const worker = read('sw.js').toString()
    const assets = JSON.parse(worker.match(/^const assets = (.+)$/m)[1])
    const mime = {html:'text/html', js:'application/javascript', css:'text/css', png:'image/png',
        webmanifest:'application/manifest+json', woff:'font/woff', ttf:'font/ttf'}
    const files = {'/sab-pwa/sw.js':['application/javascript',worker]}
    for (const url of Object.keys(assets)) {
        assert.match(url, /^\/sab-pwa\/(?:assets\/)?[\w.-]+$/)
        const type = mime[path.extname(url).slice(1)]
        assert.ok(type)
        files[url] = [type,read(url.slice('/sab-pwa/'.length))]
    }
    files['/sab-pwa/'] = files['/sab-pwa/index.html']
    const manifest = JSON.parse(files['/sab-pwa/manifest.webmanifest'][1].toString())
    assert.equal(manifest.scope, '/sab-pwa/')
    assert.equal(manifest.start_url, manifest.scope)
    assert.equal(manifest.display, 'standalone')
    assert.ok(files['/sab-pwa/frame.html'])
    return {files,assets}
}

function fromSource() {
    const source = require('vue-template-compiler').parseComponent(fs.readFileSync('resources/js/sab-pwa/App.vue', 'utf8'))
    const files = {
        '/sab-pwa/': ['text/html', '<div id="app"></div><script src="/sab-pwa/vue.js"></script><script type="module" src="/sab-pwa/app.js"></script>'],
        '/sab-pwa/icon-192.png': ['image/png', fs.readFileSync('resources/js/sab-pwa/static/icon-192.png')],
        '/sab-pwa/vue.js': ['application/javascript', fs.readFileSync(require.resolve('vue/dist/vue.js'))],
        '/sab-pwa/company.mjs': ['application/javascript', fs.readFileSync('resources/js/sab-pwa/company.mjs')],
        '/sab-pwa/app.js': ['application/javascript', source.script.content.replace('export default', 'const App =') +
            '\nApp.template = ' + JSON.stringify(source.template.content) +
            '\ndocument.head.appendChild(document.createElement("style")).textContent=' + JSON.stringify(source.styles[0].content) +
            '\nnew Vue({render:h=>h(App)}).$mount("#app")'],
    }

    files['/sab-pwa/tenant.mjs'] = ['application/javascript', fs.readFileSync('resources/js/sab-pwa/tenant.mjs')]
    files['/sab-pwa/frame.html'] = ['text/html', fs.readFileSync('resources/js/sab-pwa/static/frame.html')]

    const { createHash } = require('node:crypto')
    const assets = Object.fromEntries(Object.entries(files).map(([key, [, body]]) => [
        key === '/sab-pwa/' ? '/sab-pwa/index.html' : key,
        'sha256-' + createHash('sha256').update(body).digest('base64'),
    ]))
    files['/sab-pwa/index.html'] = files['/sab-pwa/']
    files['/sab-pwa/sw.js'] = ['application/javascript', fs.readFileSync('resources/js/sab-pwa/worker.js','utf8')
        .replace('__VERSION__','test').replace('__ASSETS__',JSON.stringify(assets)).replace('__MODULES__','{}')]

    return {files,assets}
}
const {files,assets} = process.env.SAB_TEST_PWA_BUILD ? packaged(process.env.SAB_TEST_PWA_BUILD) : fromSource()

const publicModules = new Set([
    '/css/pos.css', '/liveapp/assets/styles.css', '/porto-ecommerce/assets/css/bootstrap.min.css',
    '/porto-ecommerce/assets/css/style.min.css', '/porto-ecommerce/assets/css/custom.css',
    '/porto-ecommerce/assets/css/rating.css', '/porto-ecommerce/assets/font-awesome/css/fontawesome-all.min.css',
    '/porto-light/css/styles_orders.css',
])
async function run() {
    const preview = process.env.SAB_PWA_PREVIEW === '1'
    const browser = await chromium.launch({ headless: !preview, executablePath: '/usr/bin/google-chrome',
        args: ['--disable-background-networking', '--host-resolver-rules=MAP * ~NOTFOUND'] })
    try {
        const context = await browser.newContext({ serviceWorkers: 'allow', viewport: preview ? null : {width:1440,height:960} })
        const errors = [], calls = [], rejectedInvoices = []
        const pending = new Set()
        let usersChecked = false
        let ledgerMonths = []
        let verifiedAdjustment
        let lastActivity = 0
        const settle = async () => {
            const deadline = Date.now() + 55000
            while (pending.size || Date.now() - lastActivity < 850) {
                if (Date.now() > deadline) throw Error('Respuestas de SAB pendientes')
                await new Promise(resolve => setTimeout(resolve, 120))
            }
        }
        const auth = JSON.parse(docker('exec', container, 'cat', fixture[1] + '/browser-cookies.json'))
        const ordinary = await browser.newContext({viewport:{width:1440,height:960}})
        await ordinary.addCookies([{name:'sab_exact_http_session',value:auth.web,url:origin}])
        let disconnected = false
        const intercept = async route => {
            const req = route.request()
            if (disconnected) return route.abort('internetdisconnected')
            const url = new URL(req.url())
            if (url.origin !== origin) return route.abort()
            if (/^\/(build|templates|liveapp\/assets|porto-ecommerce|porto-restaurant|porto-light|logo|js|css|fonts|images|img|json|vendor)\/.+\.(js|mjs|css|json|woff2?|ttf|svg|png|jpg)$/i.test(url.pathname)) {
                const bundled = url.pathname.startsWith('/build/')
                const root = bundled ? webBuild : fs.realpathSync('public')
                const file = path.join(root, bundled ? url.pathname.slice(7) : url.pathname)
                if (fs.existsSync(file) && fs.realpathSync(file).startsWith(root + '/')) return route.fulfill({path:file})
            }
            const file = files[url.pathname]
            if (file) return route.fulfill({contentType: file[0], body: file[1]})
            pending.add(req)
            const headers = await req.allHeaders()
            try {
                if (process.env.SAB_MODULE_NAVIGATION && url.pathname === '/items' && headers['x-sab-module']) {
                    await new Promise(resolve=>setTimeout(resolve,650))
                }
                const response = await route.fetch({url: backend + url.pathname + url.search, maxRedirects: 0,
                    headers: {...headers, host: url.host, 'x-forwarded-proto': 'https'}})
                if (process.env.SAB_QUERY_TEST && headers['x-sab-pwa'] && ['/order-notes/search-items/','/purchases/search-items/'].includes(url.pathname)
                    && url.searchParams.get('input')==='MOCK-ITEM-VES-001' && response.ok()) {
                    for (const [query,status] of [
                        ['input=ab',422], ['input=MOCK-ITEM-VES-001&items_id[]=1',403],
                        ['input=MOCK-ITEM-VES-001&search_by_barcode=1',200]
                    ]) {
                        const probe = await route.fetch({url:backend+url.pathname+'?'+query,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'}})
                        assert.equal(probe.status(),status)
                        assert.match(probe.headers()['cache-control'],/no-store/)
                        if (status===200) assert.deepEqual((await probe.json()).items,[])
                    }
                    console.log('Búsqueda validada por código, longitud y parámetros',url.pathname)
                }
                if (process.env.SAB_QUERY_TEST && headers['x-sab-pwa'] && req.method()==='POST'
                    && url.pathname==='/contracts' && response.ok()) {
                    const form = req.postDataJSON()
                    const id = (await response.json()).data.id
                    for (const [patch,status] of [
                        [{id},422], [{quotation_id:1},422], [{establishment_id:999999},403],
                        [{customer_id:999999},404], [{payments:[{payment:116}]},422],
                        [{items:form.items.map(row=>({...row,warehouse_id:999999}))},403],
                        [{items:form.items.map(row=>({...row,item:{...row.item,description:'<b>QA</b>'}}))},422]
                    ]) {
                        const rejected = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData:{...form,...patch}})
                        assert.equal(rejected.status(),status)
                        assert.match(rejected.headers()['cache-control'],/no-store/)
                    }
                    console.log('Contrato validado con siete rechazos')
                }
                if (process.env.SAB_SETTLEMENT_BLOCK && headers['x-sab-pwa'] && url.pathname==='/purchase-settlements/tables' && response.ok()) {
                    assert.deepEqual((await response.json()).document_types_invoice,[])
                    for (const type of ['04','01']) {
                        const denied = await route.fetch({url:backend+'/purchase-settlements',maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},method:'POST',postData:{document_type_id:type}})
                        assert.equal(denied.status(),422)
                        assert.ok(Object.hasOwn((await denied.json()).errors,'document_type_id'))
                        assert.match(denied.headers()['cache-control'],/no-store/)
                    }
                    console.log('Liquidación fiscal inactiva y sustitución rechazadas')
                }
                if (process.env.SAB_PREFERENCES_TEST && headers['x-sab-pwa'] && req.method()==='POST'
                    && ['/configurations/price-display-decimals','/whatsapp-bot/commands'].includes(url.pathname) && response.ok()) {
                    const form = req.postDataJSON()
                    const probes = url.pathname==='/whatsapp-bot/commands'
                        ? [{evolution_webhook_token:'QA-NEGATIVA'}, {bot_trigger_command:'QA espacio'}]
                        : [{price_display_decimals:1},{price_display_decimals:11},{decimal_quantity:3}]
                    for (const patch of probes) {
                        const denied = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData:{...form,...patch}})
                        assert.equal(denied.status(),422)
                        assert.match(denied.headers()['cache-control'],/no-store/)
                    }
                }
                if (process.env.SAB_NOTE_SAVE && headers['x-sab-pwa'] && req.method()==='GET'
                    && /^\/sale-notes\/record\/[1-9]\d*$/.test(url.pathname) && !url.search && response.ok()) {
                    for (const format of ['a5','ticket','ticket_58']) {
                        const print = await route.fetch({url:backend+url.pathname+'?preview='+format,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'}})
                        assert.equal(print.status(),200)
                        assert.match(print.headers()['cache-control'],/no-store/)
                        const bytes = await print.body()
                        assert.equal(bytes.subarray(0,5).toString(),'%PDF-')
                        const content = execFileSync('pdftotext',['-','-'],{input:bytes,encoding:'utf8'})
                        assert.ok(content.replace(/[\s-]/g,'').includes('MOCKPRODUCTO'),'Falta la descripción del producto en el PDF '+format)
                    }
                    console.log('PDF A5 y tickets 80 y 58 mm verificados')
                    for (const [target,status] of [[url.pathname+'?preview=otro',404],['/sale-notes/record/999999',404]]) {
                        const denied = await route.fetch({url:backend+target,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'}})
                        assert.equal(denied.status(),status)
                        assert.match(denied.headers()['cache-control'],/no-store/)
                    }
                }
                if (process.env.SAB_NOTE_SAVE && headers['x-sab-pwa'] && req.method()==='POST'
                    && url.pathname==='/sale-notes' && response.ok() && (await response.json()).success) {
                    const form = req.postDataJSON()
                    const id = (await response.json()).data.id
                    for (const [patch,status] of [
                        [{id},403], [{document_type_id:'03'},422], [{document_type_id:'01'},422],
                        [{series_id:999999},403], [{establishment_id:999999},403], [{customer_id:999999},404],
                        [{order_note_id:1},403], [{quotation_id:1},403],
                        [{items:form.items.map(line=>({...line,warehouse_id:999999}))},403],
                        [{items:form.items.map(line=>({...line,item:{...line.item,id:999999}}))},422],
                        [{payments:form.payments.map(row=>({...row,payment_destination_id:999999}))},422],
                        [{payments:form.payments.map(row=>({...row,temp_path:'QA-LOCAL'}))},422],
                        [{payments:[]},422], [{total:101},422]
                    ]) {
                        const denied = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData:{...form,...patch}})
                        assert.equal(denied.status(),status,'Barrera de nota de venta '+Object.keys(patch)[0])
                        assert.match(denied.headers()['cache-control'],/no-store/)
                    }
                    console.log('Nota de venta validada con catorce rechazos')
                }
                if (process.env.SAB_TEMPLATE_TEST && headers['x-sab-pwa'] && req.method()==='POST' && response.ok()
                    && ['/bussiness_turns','/configurations/changeFormat','/configurations/templates/ticket/update'].includes(url.pathname)) {
                    const business = url.pathname==='/bussiness_turns'
                    const probes = business ? [[{id:999999},422],[{active:true},422]] :
                        [[{establishment:999999},403],[{formats:'../ensayo'},422],[{enabled:true},422]]
                    for (const [patch,status] of probes) {
                        const denied = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData:{...req.postDataJSON(),...patch}})
                        assert.equal(denied.status(),status)
                        assert.match(denied.headers()['cache-control'],/no-store/)
                    }
                    console.log('Configuración validada',url.pathname,probes.length)
                }
                if (process.env.SAB_MILL_TEST && headers['x-sab-pwa'] && req.method()==='POST' && url.pathname==='/mill-production' && response.ok()) {
                    const form = req.postDataJSON()
                    const row = form.items[0]
                    for (const [patch,status] of [[{user_id:999999},422],[{warehouse_id:999999},422],[{establishment_id:999999},403],
                        [{items:[{...row,unit_id:999999}]},422],[{items:[{...row,quantity:11}]},422],
                        [{items:[{...row,quantity:13,total_height:13}]},422],[{items:[{...row,item_id:999999}]},403],
                        [{items:[row,row]},422],[{name:form.name},409]]) {
                        const denied = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},
                            postData:{...form,name:form.name+'-alterada',...patch}})
                        if (denied.status()!==status) console.error('Molino denegado',Object.keys(patch)[0],denied.status())
                        assert.equal(denied.status(),status)
                        assert.match(denied.headers()['cache-control'],/no-store/)
                    }
                    console.log('Molienda con ocho rechazos y repetición 409')
                }
                if (process.env.SAB_TASK_TEST && headers['x-sab-pwa'] && req.method()==='POST' && url.pathname==='/tasks' && response.ok()) {
                    const submitted = req.postDataJSON()
                    for (const [patch,status] of [[{class:'QAinexistente'},403],[{execution_time:'25:61:00'},422],
                        [{tenant_id:1},422],[{uuid:'id-de-ensayo'},422],[{},409]]) {
                        const denied = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData:{...submitted,...patch}})
                        assert.equal(denied.status(),status)
                        assert.match(denied.headers()['cache-control'],/no-store/)
                    }
                    console.log('Agenda con cinco rechazos verificados')
                }
                if (process.env.SAB_HOTEL_ITEM_TEST && url.pathname.endsWith('/rent/products/store') && response.ok()) {
                    const data = req.postDataJSON()
                    const row = data.products[0]
                    const options = {url:backend+url.pathname,maxRedirects:0,
                        headers:{...headers,host:url.host,'x-forwarded-proto':'https'}}
                    for (const [patch,status] of [[{establishment_id:999999},403],[{sale_note_id:1},422],
                        [{operation_key:null},422],[{total:'0.01'},422],
                        ...[{payment_status:'PAID'},{id:1},{item_id:999999},{quantity:0},{total:'0.01'},
                            {price_input:{...row.price_input,amount:'0.01'}}].map(change=>[{products:[{...row,...change}]},422])]) {
                        const denied = await route.fetch({...options,postData:{...data,...patch}})
                        assert.equal(denied.status(),status,'Rechazo de cambio en consumo '+Object.keys(patch)[0])
                        assert.match(denied.headers()['cache-control'],/no-store/)
                    }
                    const retried = await route.fetch({...options,postData:data})
                    assert.equal(retried.status(),200)
                    assert.equal((await retried.json()).sale_note_id,null)
                    console.log('Consumo con diez rechazos y reintento sin cobro')
                }
                if (process.env.SAB_HOTEL_CLOSE_TEST && url.pathname.endsWith('/rent/checkout/operation') && response.ok()) {
                    const original = req.postDataJSON()
                    const invoice = original.document
                    const initial = await response.json()
                    assert.equal(initial.data.document_type_id,'80')
                    const options = {url:backend+url.pathname,maxRedirects:0,
                        headers:{...headers,host:url.host,'x-forwarded-proto':'https'}}
                    for (const [patch,status] of [[{hotel_rent_id:999999},403],[{customer_id:999999},403],
                        [{establishment_id:999999},403],[{document_type_id:'01'},422],[{series_id:999999},403],
                        [{source_module:'WEB'},403],[{id:initial.data.id},403],[{number:'123'},403],
                        [{payments:invoice.payments.map(row=>({...row,payment_destination_id:999999}))},422]]) {
                        const denied = await route.fetch({...options,postData:{...original,document:{...invoice,...patch}}})
                        if (denied.status()!==status) console.error('Cierre de habitación',Object.keys(patch)[0],denied.status())
                        assert.equal(denied.status(),status)
                        assert.match(denied.headers()['cache-control'],/no-store/)
                    }
                    const replay = await route.fetch({...options,postData:original})
                    assert.equal(replay.status(),200)
                    assert.equal((await replay.json()).data.id,initial.data.id)
                    const other = await route.fetch({...options,postData:{...original,operation_key:require('node:crypto').randomUUID()}})
                    assert.equal(other.status(),422)
                    console.log('Cierre con cobro repetido, diez rechazos y una sola nota')
                }
                if (process.env.SAB_DELIVERY_TEST && headers['x-sab-pwa'] && url.pathname==='/dispatches' && req.method()==='POST' && response.ok()) {
                    const order = req.postDataJSON()
                    const id = (await response.json()).data.id
                    for (const [patch,status] of [[{establishment_id:999999},403],[{id},422],[{document_type_id:'01'},403],
                        [{series:'TQ88'},403],[{customer_id:999999},403],[{number:999},403],[{reference_document_id:1},422],
                        [{items:order.items.map(row=>({...row,item_id:999999}))},403],
                        [{transfer_reason_type_id:'04'},422]]) {
                        const denied = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData:{...order,...patch}})
                        if (denied.status()!==status) console.error('Entrega',Object.keys(patch)[0],denied.status())
                        assert.equal(denied.status(),status)
                        assert.match(denied.headers()['cache-control'],/no-store/)
                    }
                    const replay = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                        headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData:order})
                    assert.equal(replay.status(),200)
                    assert.equal((await replay.json()).data.id,id)
                    console.log('Entrega validada con nueve rechazos y reintento idempotente')
                }
                if (process.env.SAB_FISCAL_NOTE_TEST && headers['x-sab-pwa'] && url.pathname==='/documents' && req.method()==='POST' && response.ok()) {
                    const form = req.postDataJSON()
                    const send = postData=>route.fetch({url:backend+url.pathname,maxRedirects:0,
                        headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData})
                    for (const [patch,status] of [[{establishment_id:999999},403],[{customer_id:999999},403],
                        [{affected_document_id:999999},404],[{series_id:999999},403],[{number:'999'},403],
                        [{operation_type_id:'9999'},403],[{items:[{...form.items[0],affected_document_item_id:999999}]},403]]) {
                        const denied = await send({...form,...patch})
                        assert.equal(denied.status(),status,Object.keys(patch)[0])
                        assert.match(denied.headers()['cache-control'],/no-store/)
                    }
                    const replay = await send(form)
                    assert.equal(replay.status(),200)
                    assert.equal((await replay.json()).data.id,(await response.json()).data.id)
                    verifiedAdjustment = form.document_type_id
                    console.log('Nota validada con siete rechazos y reintento idempotente')
                }
                if (process.env.SAB_SHOP_TEST && headers['x-sab-pwa'] && url.pathname==='/mi_tienda_pe/save' && response.ok()) {
                    const config = (await response.json()).configurationMiTienda
                    for (const [patch,status] of [[{autogenerate:true},422],[{id:9999999},403],[{establishment_id:999999},403],
                        [{currency_type_id:'ZZZ'},404],[{series_document_ft_id:999999},404],[{payment_destination_id:999999},404]]) {
                        const denied = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData:{...config,...patch}})
                        if (denied.status()!==status) console.error('Tienda',Object.keys(patch)[0],denied.status())
                        assert.equal(denied.status(),status)
                        assert.match(denied.headers()['cache-control'],/no-store/)
                    }
                    console.log('Tienda validada con seis rechazos')
                }
                if (process.env.SAB_WEBHOOK_TEST && headers['x-sab-pwa'] && url.pathname==='/configurations/webhooks/store' && response.ok()) {
                    const form = req.postDataJSON()
                    for (const [patch,status] of [[{is_active:true},422],[{id:99999999},404],[{url:'https://example.invalid/ensayo?token=qa'},422],[{events:['evento.inexistente']},422]]) {
                        const denied = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData:{...form,...patch}})
                        assert.equal(denied.status(),status,'Validación de webhook '+Object.keys(patch)[0]+' '+denied.status())
                        assert.match(denied.headers()['cache-control'],/no-store/)
                    }
                    console.log('Webhook validado con cuatro rechazos')
                }
                if (process.env.SAB_PURCHASE_SAVE && headers['x-sab-pwa'] && req.method()==='POST'
                    && ['/purchases','/purchases/update'].includes(url.pathname) && response.ok() && (await response.json()).success) {
                    const body = req.postDataJSON()
                    const id = (await response.json()).data.id
                    const edit = url.pathname.endsWith('/update')
                    const altered = patch => ({items:body.items.map(row=>({...row,...patch}))})
                    let probeNumber = 800000 + Number(body.number)
                    for (const [patch,status] of [
                        [{id:edit ? 999999 : id},edit ? 404 : 422], [{establishment_id:999999},403],
                        [{supplier_id:999999},404], [{payments:[{}]},422], [{purchase_order_id:1},422],
                        [{fee:[{}]},422], [{state_type_id:'11'},422], [altered({warehouse_id:999999}),403],
                        [altered({update_purchase_price:true}),422], [altered({update_price:true}),422],
                        [altered({lots:[{series:'QA'}]}),422], [altered({id:999999}),422],
                        [{total:'50.01',number:edit ? body.number : Number(body.number)+800000},422]
                    ]) {
                        const denied = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData:{...body,number:edit ? body.number : ++probeNumber,...patch}})
                        assert.equal(denied.status(),status,'Validación de compra '+Object.keys(patch.items?.[0]||patch).filter(k=>!patch.items || JSON.stringify(patch.items[0][k])!==JSON.stringify(body.items[0][k])).join(',')+' '+denied.status())
                        assert.match(denied.headers()['cache-control'],/no-store/)
                    }
                    if (!edit) {
                        const duplicate = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData:body})
                        assert.equal(duplicate.status(),409)
                        assert.match(duplicate.headers()['cache-control'],/no-store/)
                    }
                    console.log('Compra validada con trece rechazos',edit ? 'edición' : 'alta y repetición 409')
                }
                if (process.env.SAB_ASSET_SAVE && headers['x-sab-pwa'] && req.method()==='POST'
                    && url.pathname==='/fixed-asset/purchases' && response.ok()) {
                    const form = req.postDataJSON()
                    const id = (await response.json()).data.id
                    for (const [patch,status] of [
                        [{id},422], [{establishment_id:999999},403], [{supplier_id:999999},404],
                        [{payments:[{}]},422], [{total:51},422], [{items:form.items.map(row=>({...row,id:1}))},422],
                        [{items:form.items.map(row=>({...row,fixed_asset_item_id:999999}))},422],
                        [{items:form.items.map(row=>({...row,quantity:2}))},422],
                        [{items:form.items.map(row=>({...row,item:{...row.item,description:'QA ajeno'}}))},422]
                    ]) {
                        const denied = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData:{...form,...patch}})
                        assert.equal(denied.status(),status,'Validación del activo '+Object.keys(patch)[0])
                        assert.match(denied.headers()['cache-control'],/no-store/)
                    }
                    console.log('Compra de activo validada con nueve rechazos')
                }
                if (process.env.SAB_THEME_TEST && headers['x-sab-pwa'] && req.method()==='POST'
                    && url.pathname==='/app/configurations' && response.ok()) {
                    for (const patch of [{theme_color:'invalido'},{primary_color:'red;display:none'}]) {
                        const rejected = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData:{...req.postDataJSON(),...patch}})
                        assert.equal(rejected.status(),422)
                        assert.match(rejected.headers()['cache-control'],/no-store/)
                    }
                }
                if (process.env.SAB_BUY_QUOTE_TEST && headers['x-sab-pwa'] && req.method()==='POST'
                    && url.pathname==='/purchase-quotations' && response.ok()) {
                    const form = req.postDataJSON()
                    const created = (await response.json()).data.id
                    for (const [patch,status] of [
                        [{id:created},422], [{establishment_id:999999},403], [{user_id:999999},422],
                        [{suppliers:[{supplier_id:999999}]},422], [{suppliers:[...form.suppliers,...form.suppliers]},422],
                        [{payments:[{}]},422], [{items:form.items.map(row=>({...row,quantity:0}))},422],
                        [{items:form.items.map(row=>({...row,item_id:999999}))},422],
                        [{items:form.items.map(row=>({...row,purchase_quotation_id:created}))},422]
                    ]) {
                        const invalid = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData:{...form,...patch}})
                        assert.equal(invalid.status(),status)
                        assert.match(invalid.headers()['cache-control'],/no-store/)
                    }
                    console.log('Cotización de compra validada con nueve rechazos')
                }
                if (process.env.SAB_BUY_ORDER_TEST && headers['x-sab-pwa'] && req.method()==='POST'
                    && url.pathname==='/purchase-orders' && response.ok()) {
                    const body = req.postDataJSON()
                    const id = (await response.json()).data.id
                    for (const [patch,status] of [
                        [{id},422], [{attached_temp_path:'QA-ADJUNTO'},422], [{establishment_id:999999},403],
                        [{supplier_id:999999},404], [{payments:[{}]},422], [{purchase_quotation_id:999999},404],
                        [{items:body.items.map(line=>({...line,warehouse_id:999999}))},403],
                        [{total:'55.26'},422], [{items:body.items.map(line=>({...line,purchase_order_id:id}))},422]
                    ]) {
                        const denied = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData:{...body,...patch}})
                        assert.equal(denied.status(),status,'Validación de orden '+Object.keys(patch)[0])
                        assert.match(denied.headers()['cache-control'],/no-store/)
                    }
                    if (body.purchase_quotation_id) {
                        for (const [patch,status] of [
                            [{items:body.items.map(line=>({...line,quantity:4}))},422],
                            [{supplier_id:999999},404],
                            [{items:body.items.map(line=>({...line,warehouse_id:999999}))},403]
                        ]) {
                            const denied = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                                headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData:{...body,...patch}})
                            assert.equal(denied.status(),status)
                            assert.match(denied.headers()['cache-control'],/no-store/)
                        }
                    }
                    console.log('Orden de compra validada con nueve rechazos')
                }
                if (process.env.SAB_INCOME_TEST && headers['x-sab-pwa'] && req.method()==='POST'
                    && url.pathname==='/finances/income' && response.ok()) {
                    const form = req.postDataJSON()
                    const id = (await response.json()).data.id
                    for (const [patch,status] of [
                        [{id},422], [{establishment_id:999999},403], [{total:'24.00'},422], [{payments:[]},422],
                        [{payments:form.payments.map(row=>({...row,payment_destination_id:999999}))},422],
                        [{payments:form.payments.map(row=>({...row,payment_method_type_id:'QA-9999'}))},403],
                        [{payments:form.payments.map(row=>({...row,original_amount:'23.16'}))},422],
                        [{items:form.items.map(line=>({...line,total:'23.151'}))},422]
                    ]) {
                        const denied = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData:{...form,...patch}})
                        assert.equal(denied.status(),status)
                        assert.match(denied.headers()['cache-control'],/no-store/)
                    }
                    console.log('Ingreso validado con ocho rechazos')
                }
                if (process.env.SAB_EXPENSE_TEST && headers['x-sab-pwa'] && req.method()==='POST'
                    && url.pathname==='/expenses' && response.ok()) {
                    const form = req.postDataJSON()
                    const id = (await response.json()).data.id
                    for (const [patch,status] of [
                        [{id},422], [{establishment_id:999999},403], [{supplier_id:999999},404],
                        [{payments:[{payment:17.25}]},422], [{total:'17.26'},422],
                        [{items:form.items.map(line=>({...line,total:'17.251'}))},422],
                        [{items:form.items.map(line=>({...line,description:'<b>QA</b>'}))},422]
                    ]) {
                        const rejected = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData:{...form,...patch}})
                        assert.equal(rejected.status(),status)
                        assert.match(rejected.headers()['cache-control'],/no-store/)
                    }
                    console.log('Gasto validado con siete rechazos')
                }
                if (process.env.SAB_LOAN_TEST && headers['x-sab-pwa'] && req.method()==='POST'
                    && url.pathname==='/bank_loan' && response.ok()) {
                    const form = req.postDataJSON()
                    const id = (await response.json()).data.id
                    for (const [change,status] of [
                        [{id},422], [{establishment_id:999999},403], [{bank_account_id:999999},404],
                        [{payments:[{payment:100}]},422], [{total:'101.00'},422],
                        [{fee:form.fee.map((row,i)=>i ? row : {...row,amount:'33.33'})},422],
                        [{items:form.items.map(row=>({...row,total_interest:'0.011'}))},422]
                    ]) {
                        const denied = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData:{...form,...change}})
                        assert.equal(denied.status(),status)
                        assert.match(denied.headers()['cache-control'],/no-store/)
                    }
                    console.log('Préstamo validado con siete rechazos')
                }
                if (process.env.SAB_QUERY_TEST && headers['x-sab-pwa'] && req.method()==='POST'
                    && url.pathname==='/order-notes/update' && response.ok()) {
                    const form = req.postDataJSON()
                    for (const [change,status] of [
                        [{previous_prepayment_count:form.previous_prepayment_count+1},422],
                        [{items:form.items.map(line=>({...line,id:999999}))},422],
                        [{establishment_id:999999},403], [{id:999999},404]
                    ]) {
                        const rejected = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},
                            postData:{...form,...change,observation:'No debe persistir'}})
                        assert.equal(rejected.status(),status)
                        assert.match(rejected.headers()['cache-control'],/no-store/)
                    }
                    console.log('Edición de pedido comprobada con cuatro rechazos')
                }
                if (process.env.SAB_QUERY_TEST && headers['x-sab-pwa'] && req.method()==='POST'
                    && url.pathname==='/order-notes' && response.ok()) {
                    const form = req.postDataJSON()
                    const id = (await response.json()).data.id
                    for (const [patch,status] of [
                        [{id},422], [{establishment_id:999999},403], [{customer_id:999999},404],
                        [{prepayments:[{payment:116}]},422],
                        ...(form.prepayments.length ? [
                            [{prepayments:form.prepayments.map(row=>({...row,payment_destination_id:999999}))},422],
                            [{prepayments:form.prepayments.map(row=>({...row,payment:'117.00',original_amount:'117'}))},422]
                        ]:[]),
                        [{items:form.items.map(row=>({...row,warehouse_id:999999}))},403],
                        [{items:form.items.map(row=>({...row,item_id:999999}))},422]
                    ]) {
                        const probe = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData:{...form,...patch}})
                        assert.equal(probe.status(),status)
                        assert.match(probe.headers()['cache-control'],/no-store/)
                    }
                    console.log('Rechazos comprobados en pedido',form.prepayments.length ? 8 : 6)
                }
                if (process.env.SAB_QUERY_TEST && headers['x-sab-pwa'] && req.method()==='POST'
                    && url.pathname==='/sale-opportunities' && response.ok() && !req.postDataJSON().id) {
                    const form = req.postDataJSON()
                    const id = (await response.json()).data.id
                    for (const [patch,status] of [
                        [{id},422], [{id,external_id:'11111111-1111-4111-8111-111111111111'},403], [{files:[{}]},422], [{establishment_id:999999},403], [{customer_id:999999},404],
                        [{items:form.items.map(item=>({...item,warehouse_id:999999}))},403],
                        [{items:form.items.map(item=>({...item,item:{...item.item,description:'<b>QA</b>'}}))},422]
                    ]) {
                        const denied = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData:{...form,...patch}})
                        assert.equal(denied.status(),status)
                        assert.match(denied.headers()['cache-control'],/no-store/)
                    }
                    console.log('Oportunidad: siete solicitudes inválidas rechazadas')
                }
                if (headers['x-sab-pwa'] && /^\/sale-opportunities\/record\/[0-9]+$/.test(url.pathname) && response.ok()) {
                    const record = (await response.json()).data.sale_opportunity
                    assert.ok(!['user','person','customer','establishment','api_token'].some(key=>Object.hasOwn(record,key)))
                }
                if (headers['x-sab-pwa'] && url.pathname==='/users/records' && response.ok()) {
                    const rows = Object.values((await response.json()).data)
                    assert.ok(rows.length && rows.every(row=>!Object.hasOwn(row,'api_token')))
                    usersChecked = true
                }
                if (headers['x-sab-pwa'] && url.pathname==='/accounting_ledger/record' && response.ok()) {
                    ledgerMonths = (await response.json()).months.map(month=>month.description)
                }
                if (process.env.SAB_QUERY_TEST && headers['x-sab-pwa'] && url.pathname==='/inventory-review/records' && response.ok()) {
                    for (const key of ['establishment_id','warehouse_id']) {
                        const other = new URL(url)
                        other.searchParams.set(key,'999999')
                        const denied = await route.fetch({url:backend+other.pathname+other.search,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'}})
                        assert.equal(denied.status(),403)
                        assert.match(denied.headers()['cache-control'],/no-store/)
                    }
                }
                if ((process.env.SAB_POS_INVOICE || process.env.SAB_FORM_INVOICE) && headers['x-sab-pwa'] && req.method()==='POST'
                    && url.pathname==='/documents' && response.ok() && (await response.json()).success) {
                    const invoice = req.postDataJSON()
                    for (const [name,patch,expected] of [
                        ['otra sucursal',{establishment_id:999999},403],
                        ['numeración manual',{number:'9988'},403],
                        ['cliente ajeno',{customer_id:999999},403],
                        ['serie ajena',{series_id:999999},403],
                        ['otro almacén',{items:invoice.items.map(row=>({...row,warehouse_id:999999}))},403],
                        ['tipo de nota',{document_type_id:'07'},403],
                        ['reenvío',{},409]
                    ]) {
                        const blocked = await route.fetch({url:backend+url.pathname,maxRedirects:0,
                            headers:{...headers,host:url.host,'x-forwarded-proto':'https'},postData:{...invoice,...patch}})
                        assert.equal(blocked.status(),expected,name)
                        assert.match(blocked.headers()['cache-control'],/no-store/)
                        rejectedInvoices.push(blocked.status())
                    }
                }
                if (process.env.SAB_POS_INVOICE && headers['x-sab-pwa'] && url.pathname==='/pos/status_configuration') {
                    assert.deepEqual(Object.keys(await response.json()).sort(),['printer_name_documents','show_convert_cpe_pos'])
                }
                if (headers['x-sab-pwa'] && response.status() === 422) {
                    const validation = await response.json().catch(() => ({}))
                    console.log('Validación', url.pathname, Object.keys(validation.errors || validation))
                }
                if (headers['x-sab-pwa']) calls.push([req.method(),url.pathname,response.status()])
                if (headers['x-sab-pwa'] || response.status() >= 400)
                    console.log(req.method(), url.pathname, response.status(), response.headers()['x-sab-view'] || '')
                if (headers['x-sab-pwa'] && (!response.ok() || !response.headers()['cache-control']?.includes('no-store')))
                    errors.push(url.pathname)
                return await route.fulfill({response})
            } catch (error) {
                if (process.env.SAB_FORM_INVOICE && url.pathname==='/documents') console.error('Factura',error.message.slice(0,145))
                if (process.env.SAB_MILL_TEST && url.pathname==='/mill-production') console.error('Validación de molino',error.message.slice(0,87))
                if (process.env.SAB_HOTEL_ITEM_TEST && url.pathname.endsWith('/rent/products/store')) console.error('Registro QA',error.message.slice(0,122))
                if (process.env.SAB_HOTEL_CLOSE_TEST && url.pathname.endsWith('/rent/checkout/operation')) console.error('Checkout QA',error.message.slice(0,108))
                if (process.env.SAB_DELIVERY_TEST && url.pathname==='/dispatches') console.error('Orden de entrega QA',error.message.slice(0,108))
                if (process.env.SAB_WEBHOOK_TEST && url.pathname.startsWith('/configurations/webhooks/')) console.error('Prueba de webhook',error.message.slice(0,145))
                if (process.env.SAB_PURCHASE_SAVE && url.pathname.startsWith('/purchases')) console.error('Prueba de compra',error.message.slice(0,155))
                if (process.env.SAB_NOTE_SAVE && url.pathname.startsWith('/sale-notes/')) console.error('Vista de nota',error.message.slice(0,136))
                await route.abort().catch(() => {})
                if (!page.isClosed() && !disconnected && !req.frame()?.isDetached()) errors.push('Red '+url.pathname)
            } finally {
                pending.delete(req)
                lastActivity = Date.now()
            }
        }
        await ordinary.route('**/*',intercept)
        await context.route('**/*',intercept)
        const page = await context.newPage()
        page.on('pageerror', e => {console.log('Error',e.message);errors.push(e.message)})
        page.on('console', m => {
            if (m.type() !== 'error') return
            const message = m.text().slice(0,160)
            console.log(message)
            if (/^(TypeError|ReferenceError|SyntaxError|RangeError):/.test(message)) errors.push(message.split('\n')[0])
        })
        page.setDefaultTimeout(45000)
        await page.goto(origin + '/sab-pwa/')
        await page.waitForFunction(() => !!navigator.serviceWorker.controller)
        const frame = page.frameLocator('iframe[title=SAB]')
        // A compact response keeps the frame. A standalone or incompatible view replaces it.
        const transitionDone = (previous, path, timeout=24000) => page.waitForFunction(({previous,path})=>{
            const next=document.querySelector('.tenant[aria-busy="false"] iframe[title=SAB]')
            if (!next || next.inert || next!==previous && previous.isConnected) return false
            return next.contentWindow.location.href===new URL(path,location.origin).href
        },{previous,path},{timeout})
        const signIn = async (email = 'qa-forma-libre@example.test') => {
            await page.getByRole('button',{name:'Continuar'}).click()
            await frame.locator('.tenant-login #email').fill(email)
            await frame.locator('#password').fill('sab-temporal-qa')
            await frame.locator('.login-submit').click()
        }
        const standalone = {
            '/lista': 'h1.title',
            '/search': '#main-wrapper .card-body form',
            '/pos?fullscreen=1': '.pos .pos-toolbar__scanner-switch',
            '/full_suscription/plans/1': '.pricing-card .pricing-name',
            '/item-editor-tag': '.container-tag-editor #labelCanvas',
            '/items/show-item-detail/2': '.invoice .el-tabs__item',
            '/live-app': '#demo-form input[placeholder="Correo electrónico"]:visible',
        }
        if (process.env.SAB_MODULE_NAVIGATION) {
            await signIn()
            await frame.locator('#main-wrapper').waitFor()
            await settle()
            const shell = page.frames().find(f=>f.url()===origin+'/dashboard')
            assert.ok(shell)
            const walk = async path => {
                const begin = Date.now()
                const next = page.waitForResponse(r=>new URL(r.url()).pathname + new URL(r.url()).search === path && r.headers()['x-sab-view'],{timeout:24000})
                await shell.evaluate(path=>location.assign(path),path)
                const response = await next
                assert.equal(response.status(),200,path)
                assert.equal(response.headers()['x-sab-view'],'module',path)
                assert.match(response.headers()['cache-control'],/no-store/)
                const screen = await response.json()
                assert.ok(screen.nodes.length || screen.variant === 'mobile')
                console.log('Variante', path, screen.variant)
                await page.locator('.tenant[aria-busy="false"]').waitFor({state:'attached',timeout:18000})
                assert.equal(shell.url(),origin+path)
                assert.equal(shell.isDetached(),false)
                assert.equal(await page.locator('iframe[title=SAB]').count(),1)
                if (screen.variant === 'mobile') {
                    await shell.frameLocator('iframe[title=LiveApp]').locator('#demo-form input[type=email], #demo-form input[placeholder="Correo electrónico"]').first().waitFor()
                } else {
                    assert.ok(await shell.locator('#main-wrapper').innerText().then(x=>x.trim().length>0))
                }
                console.log('Módulo local',path,(await response.body()).length,Date.now()-begin)
                await settle()
            }
            if (!process.env.SAB_STANDALONE) {
                const initial = walk('/items')
                await page.locator('.sab-transition').waitFor({state:'visible',timeout:4000})
                assert.equal(await page.locator('iframe[title=SAB][inert]').count(),1)
                assert.ok(await shell.locator('.dashboard').isVisible())
                await initial
                await shell.locator('.tenant-table-card, .page-header, .card').first().waitFor()
                await walk('/persons/customers')
                await walk('/items')
                await walk('/dashboard')
                await shell.locator('.dashboard').waitFor()
                await walk('/users')
                await walk('/items')
                const previous = calls.filter(([,p])=>p==='/users/records').length
                await shell.evaluate(()=>window.$eventHub.$emit('reloadData'))
                await settle()
                assert.equal(calls.filter(([,p])=>p==='/users/records').length,previous)
                await walk('/brands')
            } else {
                const checkMenu = async () => {
                    assert.ok(await shell.locator('#sidebar-left').isVisible())
                    assert.ok(await shell.locator('header.header').first().isVisible())
                    assert.equal(await page.locator('.sab-return').count(), 0)
                }
                await walk('/pos')
                await shell.locator('.pos .pos-toolbar__scanner-switch').waitFor()
                const pos = await shell.locator('.pos').first().elementHandle()
                await walk('/pos?fullscreen=1')
                assert.ok(await pos.evaluate(el=>el.isConnected && el.closest('#main-wrapper').classList.contains('content-body-r')))
                assert.ok(await shell.locator('#sidebar-left').isHidden())
                assert.ok(await shell.locator('header.header').first().isHidden())
                await page.locator('.sab-return').click()
                await page.waitForFunction(()=>document.querySelector('.tenant[aria-busy=false] iframe')?.contentWindow.location.pathname==='/pos' && !document.querySelector('.tenant iframe').contentWindow.location.search)
                assert.ok(await pos.evaluate(el=>el.isConnected && el.closest('#main-wrapper').classList.contains('content-body')))
                await checkMenu()
                await walk('/items')
                for (const [path, selector] of Object.entries(standalone)) {
                    await walk(path)
                    const root = path==='/live-app' ? shell.frameLocator('iframe[title=LiveApp]') : shell
                    await root.locator(selector).first().waitFor({timeout:12000})
                    if (path==='/item-editor-tag') {
                        assert.ok(await shell.evaluate(()=>!!(window.JsBarcode && window.jspdf?.jsPDF && window.html2canvas)))
                    }
                    assert.ok(await shell.locator('#sidebar-left').isHidden())
                    await page.locator('.sab-return').click()
                    await page.waitForFunction(()=>document.querySelector('.tenant[aria-busy=false] iframe')?.contentWindow.location.pathname==='/items')
                    await checkMenu()
                    assert.ok(!shell.isDetached())
                    await settle()
                }
            }
            const urls = await page.evaluate(async()=>{
                const cache = (await caches.keys()).find(key=>key.startsWith('sab-pwa-ui-'))
                return (await (await caches.open(cache)).keys()).map(req=>new URL(req.url).pathname)
            })
            assert.ok(urls.every(path=>Object.hasOwn(assets,path) || path.startsWith('/build/assets/') || publicModules.has(path) || /^\/liveapp\/assets\/[a-f0-9]+\.main\.js$/.test(path)))
            assert.ok(urls.some(path=>path.startsWith('/build/assets/')) || !process.env.SAB_TEST_PWA_BUILD)
            await context.setOffline(true)
            await page.waitForFunction(()=>!document.querySelector('iframe'))
            assert.equal(await page.locator('iframe').count(),0)
            assert.deepEqual(errors,[])
            console.log('Navegación sin reemplazar el menú, caché pública y bloqueo sin red verificados')
            return
        }
        if (preview) {
            await signIn()
            await frame.locator('.tenant-app-layout, #app, .page-header').first().waitFor({state:'attached'})
            await settle()
            assert.ok(calls.some(([method,path,status])=>method==='GET' && path==='/dashboard' && status===200))
            await page.bringToFront()
            console.log('Vista local de ensayo. Usa solo esta ventana de Chrome. Cierra la ventana para terminar.')
            await new Promise(resolve=>{
                const timer = setTimeout(resolve, 25*60*1000)
                const finish = ()=>{ clearTimeout(timer); resolve() }
                browser.once('disconnected',finish)
                page.once('close',finish)
            })
            return
        }
        if (process.env.SAB_SELLER) {
            await signIn('seller@example.test')
            await frame.locator('#seller-greeting').waitFor()
            assert.match(await frame.locator('#seller-greeting').innerText(), /Vendedor QA/)
            await settle()
            assert.deepEqual(errors, [])
            assert.equal(await frame.locator('a[href$="/users"]').count(), 0)
            assert.equal(await frame.locator('body').evaluate(async body =>
                (await body.ownerDocument.defaultView.fetch('/users', {headers:{Accept:'application/json'}})).status),403)
            assert.deepEqual(errors, ['/users'])
            await frame.locator('#logout-form').first().evaluate(form => form.submit())
            await page.locator('#company:enabled').waitFor()
            console.log('Acceso y cierre de vendedor en Dashboard original')
            return
        }
        await signIn()
        await frame.locator('html.tenant-app-layout').waitFor()
        await frame.locator('#sidebar-left').waitFor()
        if (process.env.SAB_ITEM_CATALOGS) {
            await settle()
            for (const slug of ['colors','item-size','item-mold-cavities','item-mold-property','item-package-measurements',
                'item-prodcut-family','item-status','item-units-business','item-units-per-package']) {
                const path = '/extra_info_items/'+slug
                const previous = await page.locator('iframe[title=SAB]').elementHandle()
                await frame.locator('body').evaluate((el,p)=>el.ownerDocument.defaultView.location.assign(p),path)
                await transitionDone(previous,path)
                const add = frame.locator('.page-header button').filter({hasText:'Nuevo'}).first()
                await add.waitFor()
                await settle()
                const dialog = frame.locator('.el-dialog:visible').filter({hasText:'Guardar'}).first()
                const input = dialog.locator('input:visible').first()
                const name = 'QA'+Date.now()
                let id = 0
                for (const title of [name,name+'B']) {
                    const open = id ? frame.locator('tbody tr').filter({hasText:name}).first().locator('button.btn-info') : add
                    await open.click({timeout:7000})
                    await input.waitFor()
                    await settle()
                    assert.equal(await input.inputValue(),id ? name : '')
                    await input.fill(title)
                    const [res] = await Promise.all([
                        page.waitForResponse(r=>r.url()===origin+path+'/save/'+id,{timeout:15000}),
                        dialog.locator('button').filter({hasText:'Guardar'}).click()
                    ])
                    assert.equal(res.status(),id ? 200 : 201)
                    const data = await res.json()
                    assert.ok(data.id>0)
                    if (id) assert.equal(data.id,id)
                    assert.equal(data.name,title)
                    id = data.id
                    await dialog.waitFor({state:'hidden',timeout:10000})
                    await settle()
                    await frame.locator('tbody tr').filter({hasText:title}).first().waitFor({timeout:6000})
                }
                assert.deepEqual(errors,[])
                console.log('Inventario verificado',path,id)
            }
            await frame.locator('#logout-form').first().evaluate(form=>form.submit())
            await page.locator('#company:enabled').waitFor()
            assert.deepEqual(errors,[])
            console.log('OK datos adicionales',browser.version())
            return
        }
        if (process.env.SAB_CATALOGS) {
            for (const [path,catalog,card] of [
                ['/list-attributes','atributos'],
                ['/list-item-affectations','afectaciones'],
                ['/list-bank-accounts','cuentas'],
                ['/list-currencies','monedas'],
                ['/list-payment-methods','metodos-cobro','credit-card'],
                ['/list-incomes','gastos-motivos','cash-banknote-minus'],
                ['/list-incomes','ingresos-motivos','cash-banknote-plus'],
                ['/list-vouchers-type','gastos-tipos','file-minus'],
                ['/list-vouchers-type','ingresos-tipos','file-plus'],
                ['/list-payment-methods','gastos-metodos','wallet'],
                ['/list-platforms','plataformas-lista'],
                ['/suscription/grade_section','grados'], ['/suscription/grade_section','secciones'],
                ['/transports','vehiculos'], ['/drivers','conductores'], ['/dispatchers','transportistas'],
                ['/documentary-procedure/actions','tramites-acciones'],
                ['/documentary-procedure/documents','tramites-documentos'],
                ['/documentary-procedure/requirements','tramites-requisitos'],
                ['/documentary-procedure/status','tramites-estados'],
                ['/categories','categorias'], ['/list-banks','bancos'],
                ['/web-platforms','plataformas'], ['/person-types','tipos-cliente'],
            ]) {
                if (process.env.SAB_CATALOGS !== '1' && !process.env.SAB_CATALOGS.split(',').includes(catalog)) continue
                await settle()
                const previous = await page.locator('iframe[title=SAB]').elementHandle()
                await frame.locator('body').evaluate((el,p)=>el.ownerDocument.defaultView.location.assign(p),path)
                await transitionDone(previous,path)
                if (catalog === 'afectaciones') {
                    const control = frame.locator('tbody tr').filter({hasText:/Gravado/i}).locator('.el-switch')
                    await control.waitFor({timeout:18000})
                    await settle()
                    assert.ok(await control.evaluate(el=>el.classList.contains('is-checked')))
                    const [response] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname==='/item-affectations-igv/active/10/0' && r.request().method()==='POST'),
                        control.click({timeout:5000})
                    ])
                    assert.equal(response.status(),200)
                    const result = await response.json()
                    assert.equal(result.success,false)
                    assert.match(result.message,/asociada a productos/)
                    await settle()
                    assert.ok(await control.evaluate(el=>el.classList.contains('is-checked')))
                    const records = await frame.locator('body').evaluate(async el=>{
                        const res = await el.ownerDocument.defaultView.fetch('/item-affectations-igv/records',{headers:{Accept:'application/json'}})
                        return res.json()
                    })
                    assert.equal(records.find(row=>row.id==='10').active,true)
                    assert.deepEqual(errors,[])
                    console.log('Desactivación rechazada y estado conservado',path)
                    continue
                }
                if (catalog === 'monedas') {
                    const row = frame.locator('tbody tr').filter({has:frame.getByText('VES',{exact:true})})
                    await row.waitFor({timeout:15000})
                    const original = await row.locator('td').allInnerTexts()
                    const popup = frame.locator('.el-dialog:visible').filter({hasText:'Editar Moneda'})
                    let previousName = original[2]
                    for (const description of ['Moneda QA '+Date.now(),original[2]]) {
                        const [read] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname==='/currency_types/record/VES'),
                            row.locator('button.btn-info').click()
                        ])
                        assert.equal(read.status(),200)
                        const fields = popup.locator('input:visible')
                        await fields.first().waitFor({timeout:6000})
                        await settle()
                        assert.equal(await fields.first().inputValue(),'VES')
                        assert.ok(await fields.first().evaluate(el=>el.readOnly))
                        assert.equal(await fields.nth(1).inputValue(),previousName)
                        await fields.nth(1).fill(description)
                        const [saved] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname==='/sab-ui/monedas/guardar' && r.request().method()==='POST'),
                            popup.locator('button[type=submit]').click()
                        ])
                        assert.equal(saved.status(),200)
                        assert.equal((await saved.json()).success,true)
                        await popup.waitFor({state:'hidden'})
                        await row.getByText(description,{exact:true}).waitFor()
                        const expected = [...original]
                        expected[2] = description
                        assert.deepEqual((await row.locator('td').allInnerTexts()).slice(1),expected.slice(1))
                        previousName = description
                    }
                    await settle()
                    assert.deepEqual(errors,[])
                    console.log('Moneda editada y restaurada',path)
                    continue
                }
                if (card) {
                    await frame.locator('.table-icon--'+card+' button:visible').filter({hasText:/Nuevo/}).first().click({timeout:12000})
                } else if (path === '/suscription/grade_section') {
                    const card = catalog==='grados' ? '.table-icon--school' : '.table-icon--layout-grid'
                    await frame.locator(card+' .card-header button').first().click({timeout:15000})
                } else {
                    await frame.locator('button:visible').filter({hasText:/Nuevo/}).first().click()
                }
                const popup = frame.locator('.el-dialog:visible').filter({hasText:'Guardar'}).first()
                const fields = popup.locator('input:visible:not([disabled]):not([readonly])')
                const named = ['conductores','transportistas'].includes(catalog)
                const attribute = catalog === 'atributos'
                if (attribute) await fields.first().fill('QA'+Date.now())
                const account = catalog === 'cuentas'
                if (account) {
                    await settle()
                    for (const title of ['Banco','Moneda','Sucursal']) {
                        const field = popup.locator('.form-group').filter({has:frame.getByText(title,{exact:true})}).locator('.el-select input')
                        if (title==='Sucursal' && !await field.count()) continue
                        await field.click({timeout:5000})
                        await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item:visible').first().click({timeout:8000})
                        await frame.locator('.el-select-dropdown:visible').first().waitFor({state:'hidden',timeout:6000})
                        assert.ok(await field.inputValue(),title)
                    }
                    await popup.locator('.form-group').filter({hasText:'Número'}).locator('input').fill('0000'+Date.now())
                }
                const payment = catalog === 'metodos-cobro'
                if (payment) {
                    await fields.first().fill('QZ')
                    await popup.locator('.el-select input').first().click()
                    await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item').filter({hasText:/^Efectivo físico$/}).first().click({timeout:5000})
                    const fiscal = popup.locator('input[placeholder="Seleccione un medio fiscal"]')
                    if (await fiscal.count()) {
                        await fiscal.click()
                        await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item').filter({hasText:/^99 - /}).first().click({timeout:5000})
                    }
                }
                const input = payment || account || attribute ? popup.locator('.form-group').filter({hasText:/Descripción/i}).locator('input').first() : named ? popup.locator('input[dusk=name], [dusk=name] input').first() : fields.first()
                if (catalog === 'vehiculos') {
                    await fields.nth(1).fill('Modelo QA')
                    await fields.nth(2).fill('Marca QA')
                }
                if (named) {
                    const texts = popup.locator('input:visible:not(.el-select__input)')
                    await texts.nth(1).fill(catalog==='conductores' ? '9001002' : 'J000000009')
                    await texts.nth(3).fill(catalog==='conductores' ? 'QA123' : 'Laboratorio')
                    if (catalog==='conductores') await popup.locator('input[dusk=telephone], [dusk=telephone] input').first().fill('04120000000')
                }
                const prefix = attribute ? origin + '/tribute_concept_types' : account ? origin + '/bank_accounts' : payment ? origin + '/sab-ui/payment-method-types' : origin + '/sab-ui/' + (catalog==='plataformas-lista' ? 'plataformas' : catalog) + '/'
                const save = async (name,editing=false) => {
                    await input.fill(name)
                    const method = editing && (payment || catalog.startsWith('tramites-')) ? 'PUT' : 'POST'
                    const result = page.waitForResponse(r=>r.url().startsWith(prefix) && r.request().method()===method,{timeout:15000})
                    await popup.locator('button[type=submit]').click()
                    const response = await result
                    assert.equal(response.status(),200)
                    assert.equal((await response.json()).success,true)
                    await popup.waitFor({state:'hidden'})
                    const row = frame.locator('tbody tr').filter({hasText:name}).first()
                    await row.waitFor({timeout:12000})
                    return row
                }
                const name = catalog==='vehiculos' ? 'QA'+String(Date.now()).slice(-5) : 'QA'+Date.now()
                const added = await save(name)
                if (catalog === 'tipos-cliente') {
                    const found = await frame.locator('body').evaluate(async (el,name)=>{
                        const result = await el.ownerDocument.defaultView.fetch('/person-types/records?value='+name,{headers:{Accept:'application/json'}})
                        return (await result.json()).data.some(row=>row.description===name)
                    },name)
                    assert.equal(found,true)
                }
                const procedure = ['tramites-acciones','tramites-documentos'].includes(catalog)
                if (procedure) {
                    const filter = frame.locator('input[placeholder="Filtrar por nombre"]:visible')
                    for (const term of [name+'-missing',name,'']) {
                        await filter.fill(term)
                        const [response] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===path && r.request().resourceType()==='xhr',{timeout:12000}),
                            filter.press('Enter')
                        ])
                        assert.equal(response.status(),200)
                        const {data} = await response.json()
                        assert.ok(Array.isArray(data))
                        assert.equal(data.some(row=>row.name===name),!term || term===name)
                        await added.waitFor({state:term && term!==name ? 'detached' : 'visible',timeout:5000})
                    }
                }
                await added.locator(procedure ? 'button.el-button--success' : 'button.btn-info').click()
                await input.evaluate((el,name)=>new Promise((resolve,reject)=>{
                    const end = Date.now()+12000
                    const check = ()=>el.value===name ? resolve() : Date.now()>end ? reject(Error('Registro sin cargar')) : setTimeout(check,100)
                    check()
                }),name)
                const edited = await save(name+'B',true)
                if (['tramites-estados','plataformas','plataformas-lista'].includes(catalog)) {
                    await settle()
                    assert.deepEqual(errors,[])
                    console.log('Catálogo editado',path)
                    continue
                }
                const deleted = page.waitForResponse(r=>r.url().startsWith(prefix) && r.request().method()==='DELETE')
                await edited.locator(procedure ? 'button.el-button--danger' : 'button.btn-danger').click()
                await frame.locator('.el-message-box:visible .el-button--primary').click()
                assert.equal((await (await deleted).json()).success,true)
                await edited.waitFor({state:'detached'})
                await settle()
                assert.deepEqual(errors,[])
                if (path === '/suscription/grade_section') console.log('Escolar verificado',catalog)
                else if (card) console.log('Catálogo de configuración verificado',path,catalog)
                else console.log('Catálogo verificado',path)
            }
            await frame.locator('#logout-form').first().evaluate(form=>form.submit())
            await page.locator('#company:enabled').waitFor()
            assert.deepEqual(errors,[])
            console.log('OK catálogos',browser.version())
            return
        }
        if (process.env.SAB_POS_HISTORY) {
            await settle()
            const loaded = page.waitForResponse(r=>new URL(r.url()).pathname==='/pos/fast')
            await frame.locator('body').evaluate(el=>el.ownerDocument.defaultView.location.assign('/pos/fast'))
            assert.equal((await loaded).status(),200)
            await frame.locator('html.tenant-app-layout').waitFor()
            await settle()
            const auxiliary = await frame.locator('body').evaluate(async body=>{
                const win = body.ownerDocument.defaultView
                const today = new Intl.DateTimeFormat('sv-SE',{timeZone:'America/Caracas'}).format(new Date())
                const read = async path => {
                    const response = await win.fetch(path,{headers:{Accept:'application/json'}})
                    if (!response.ok || !response.headers.get('Cache-Control')?.includes('no-store')) throw Error(path)
                    return response.json()
                }
                const catalog = await read('/cash-reports/catalog')
                const rate = await read('/service/exchange/'+today)
                return [catalog.some(group=>group.reports.length>0),Number(rate.sale)>0,Number(rate.purchase)>0]
            })
            assert.deepEqual(auxiliary,[true,true,true])
            for (const kind of ['sales','purchases']) {
                const result = await frame.locator('body').evaluate(async (body,kind)=>{
                    const form = encodeURIComponent(JSON.stringify({item_id:1,all_user:true}))
                    const res = await body.ownerDocument.defaultView.fetch('/pos/history-'+kind+'/records?form='+form,{headers:{Accept:'application/json'}})
                    return [res.status,Array.isArray((await res.json()).data),res.headers.get('Cache-Control')?.includes('no-store')]
                },kind)
                assert.deepEqual(result,[200,true,true])
            }
            await frame.locator('#logout-form').first().evaluate(form=>form.submit())
            await page.locator('#company:enabled').waitFor()
            assert.deepEqual(errors,[])
            console.log('OK POS historiales',browser.version())
            return
        }
        if (process.env.SAB_QUOTATIONS) {
            const navigate = async path => {
                await settle()
                await frame.locator('body').evaluate((el,path)=>el.ownerDocument.defaultView.location.assign(path),path)
                await frame.locator('[dusk=customer_id] input').first().waitFor()
                await settle()
            }
            const save = async path => {
                const response = page.waitForResponse(r=>new URL(r.url()).pathname===path && r.request().method()==='POST')
                await frame.locator('button.submit:visible').first().click({timeout:6000})
                const result = await response
                assert.equal(result.status(),200)
                const json = await result.json()
                assert.ok(json.success)
                await settle()
                return json.data
            }
            await navigate('/quotations/create')
            await frame.locator('[dusk=customer_id] input').first().click()
            await frame.locator('.el-select-customers:visible .el-select-dropdown__item').filter({hasText:'MOCK-CLIENTE-VENEZUELA'}).first().click({timeout:6000})
            await frame.locator('button').filter({hasText:/Agregar Producto/}).first().click({timeout:6000})
            const modal = frame.locator('.el-dialog:visible').filter({hasText:/Agregar Producto o Servicio/}).first()
            await modal.locator('input[placeholder="Buscar"]:visible').first().click({timeout:6000})
            await frame.locator('.el-select-items:visible .el-select-dropdown__item').filter({hasText:'MOCK-PRODUCTO-VENEZUELA'}).first().click({timeout:6000})
            await settle()
            await modal.locator('button.add').first().click({timeout:6000})
            await settle()
            if (await modal.isVisible()) await modal.getByText('Cerrar',{exact:true}).first().click()
            const created = await save('/quotations')
            assert.ok(created.id && created.number_full)
            const loaded = page.waitForResponse(r=>new URL(r.url()).pathname==='/quotations/record/'+created.id,{timeout:60000})
            await navigate('/quotations/create/'+created.id)
            assert.equal((await loaded).status(),200)
            await settle()
            await frame.locator('.toggle-button-quotations').click({timeout:15000})
            await frame.locator('.form-group:has(label:has-text("Observación")) textarea:visible').first().fill('QA edición SAB',{timeout:6000})
            await frame.locator('.additional-information.show .close-container').click({timeout:10000})
            const updated = await save('/quotations/update')
            assert.equal(updated.id,created.id)
            const readQuotation = () => frame.locator('body').evaluate(async (body,id)=>{
                const res = await body.ownerDocument.defaultView.fetch('/quotations/record/'+id,{headers:{Accept:'application/json'}})
                const {quotation} = (await res.json()).data
                return [quotation.id,quotation.description,quotation.items.length,Number(quotation.total),
                    ['user','person','seller'].some(key=>key in quotation)]
            },created.id)
            assert.deepEqual(await readQuotation(),[created.id,'QA edición SAB',1,100,false])
            const directRecord = page.waitForResponse(r=>new URL(r.url()).pathname==='/quotations/record/'+created.id,{timeout:60000})
            await navigate('/quotations/edit/'+created.id)
            assert.equal((await directRecord).status(),200)
            const description = frame.locator('.form-group:has(label:has-text("Observación")) textarea').first()
            if (!await description.isVisible()) {
                await frame.locator('.el-collapse-item__header').filter({hasText:'Información Adicional'}).click({timeout:8000})
            }
            assert.equal(await description.inputValue({timeout:10000}),'QA edición SAB')
            await description.fill('QA edición directa SAB')
            const direct = await save('/quotations/update')
            assert.equal(direct.id,created.id)
            assert.deepEqual(await readQuotation(),[created.id,'QA edición directa SAB',1,100,false])
            console.log('OK Cotizaciones edición directa',created.id)
            assert.ok(!calls.some(([,path])=>path==='/cash/cash_document'))
            await frame.locator('#logout-form').first().evaluate(form=>form.submit())
            await page.locator('#company:enabled').waitFor()
            assert.deepEqual(errors,[])
            console.log('OK Cotizaciones alta y edición',browser.version())
            return
        }
        if (process.env.SAB_REPORTS) {
            await settle()
            for (const report of ['sales','purchases','fixed-asset-purchases','quotations','sale-notes']) {
                const path = '/reports/' + report
                const records = () => page.waitForResponse(r => new URL(r.url()).pathname === path + '/records')
                const initial = records()
                await frame.locator('body').evaluate((el,p) => el.ownerDocument.defaultView.location.assign(p), path)
                const first = await initial
                assert.equal(first.status(), 200)
                assert.ok((await first.json()).data.length, 'Sin registros ' + report)
                await settle()
                const search = frame.locator('button.submit').filter({hasText:'Buscar'}).first()
                if (!await search.isVisible()) await frame.locator('.btn-show-filter').first().click()
                await search.waitFor({timeout:5000})
                const refreshed = records()
                await search.click()
                assert.ok((await (await refreshed).json()).data.length)
                await settle()
                for (const format of (report === 'sales' ? ['pdf','pdf-simple','excel'] : ['pdf','excel'])) {
                    const received = page.waitForEvent('download', {timeout:30000})
                    received.catch(() => {})
                    const response = page.waitForResponse(r => new URL(r.url()).pathname === path + '/' + format + '/')
                    const label = format === 'excel' ? /Excel/i : format === 'pdf-simple' ? /PDF Simple/ : /Exportar PDF(?! Simple)/
                    await frame.locator('button.submit').filter({hasText:label}).first().click({timeout:6000})
                    if (report === 'sales' && format !== 'pdf-simple') {
                        await frame.locator('.dropdown-item:visible').filter({hasText:'Formato estándar'}).first().click()
                    }
                    const result = await response
                    assert.equal(result.status(), 200)
                    assert.match(result.headers()['cache-control'], /no-store/)
                    assert.match(result.headers()['content-disposition'], /^attachment/i)
                    const download = await received
                    const file = await download.path()
                    if (format !== 'excel') {
                        assert.match(download.suggestedFilename(), /[.]pdf$/)
                        assert.match(execFileSync('pdfinfo',[file],{encoding:'utf8',env:{...process.env,LC_ALL:'C'}}), /Pages:\s+[1-9]/)
                    } else {
                        assert.match(download.suggestedFilename(), /[.]xlsx$/)
                        assert.ok(execFileSync('unzip',['-Z1',file],{encoding:'utf8'}).includes('xl/worksheets/sheet1.xml'))
                    }
                    await download.delete()
                    console.log('Descarga verificada', path, format)
                }
            }
            await frame.locator('#logout-form').first().evaluate(form => form.submit())
            await page.locator('#company:enabled').waitFor()
            assert.deepEqual(errors, [])
            console.log('OK', browser.version())
            return
        }
        if (process.env.SAB_PEOPLE) {
            await settle()
            for (const type of ['customers','suppliers']) {
                const path = '/persons/' + type
                const previous = await page.locator('iframe[title=SAB]').elementHandle()
                await frame.locator('body').evaluate((el,p) => el.ownerDocument.defaultView.location.assign(p), path)
                await transitionDone(previous,path)
                await frame.locator('.page-header button').filter({hasText:'Nuevo'}).first().click()
                const modal = frame.locator('.el-dialog:visible').filter({hasText:/(Nuevo|Editar) (Cliente|Proveedor)/}).first()
                await modal.locator('[dusk=identity_document_type_id] input').click()
                await frame.locator('.el-select-identity_document_type:visible .el-select-dropdown__item')
                    .filter({hasText:/Venezolano|Cédula/}).first().click()
                const number = String(Date.now()).slice(-8)
                const name = 'QA4 ' + type + ' ' + number
                await modal.locator('.form-group:has(label:text-is("Número")) input').first().fill(number)
                const input = modal.locator('input[dusk=name], [dusk=name] input').first()
                const save = async title => {
                    await input.fill(title)
                    const saved = page.waitForResponse(r => r.url() === origin + '/persons' && r.request().method() === 'POST')
                    await modal.locator('button').filter({hasText:'Guardar'}).first().click()
                    const response = await saved
                    assert.equal(response.status(), 200)
                    const body = await response.json()
                    assert.equal(body.success, true)
                    await modal.waitFor({state:'hidden'})
                    await frame.locator('tbody tr').filter({hasText:title}).first().waitFor()
                    await settle()
                    return body.id
                }
                const id = await save(name)
                const row = frame.locator('tbody tr').filter({hasText:name}).first()
                await row.locator('.btn-dropdown-toggle').click()
                const loaded = page.waitForResponse(r => r.url() === origin + '/persons/record/' + id)
                await frame.locator('.actions-dropdown:visible .el-dropdown-menu__item').filter({hasText:'Editar'}).click()
                assert.equal((await loaded).status(), 200)
                await input.waitFor()
                await settle()
                assert.equal(await input.inputValue(), name)
                assert.equal(await save(name + ' B'), id)
                console.log('Persona verificada', path)
            }
            await frame.locator('#logout-form').first().evaluate(form => form.submit())
            await page.locator('#company:enabled').waitFor()
            assert.deepEqual(errors, [])
            console.log('OK', browser.version())
            return
        }
        if (process.env.SAB_SWEEP) {
            const paths = fs.readFileSync(process.env.SAB_SWEEP,'utf8').trim().split('\n').map(JSON.parse)
                .filter(([,code,view,privatePage]) => code === 200 && view && privatePage)
            await settle()
            assert.ok(paths.length, 'Sin vistas del tenant para comprobar')
            const failed = []
            const testDirectory = async url => {
                const destination = {'/list-settings':'/list-bank-accounts','/list-reports':'/reports/consistency-documents',
                    '/list-extras':'/list-extras'}[url]
                const extras = url === '/list-extras'
                const cards = () => frame.locator('.card-extras:visible').evaluateAll(elements=>elements.map(el=>[
                    el.querySelector('h3')?.textContent.trim(), (el.querySelector('.badge') || el.querySelector('small') || el.querySelector('a'))?.textContent.trim()
                ]))
                const before = extras ? await cards() : []
                if (extras) {
                    assert.ok(before.length >= 8 && before.every(([name,state])=>name && state),JSON.stringify(before))
                    assert.ok(before.some(([name,state])=>name==='Hoteles' && state==='Activo'))
                    assert.ok(before.some(([name,state])=>name==='Transporte' && state==='Próximamente'))
                }
                const links = await frame.locator('.card-report-links a:visible').evaluateAll(elements=>
                    elements.filter(el=>el.origin===el.ownerDocument.defaultView.location.origin || el.origin===el.ownerDocument.baseURI.split('/').slice(0,3).join('/'))
                        .map(el=>el.pathname))
                if (!extras) assert.ok(links.includes(destination))
                const anchor = frame.locator((extras ? '.page-header' : '.card-report-links')+' a[href$="'+destination+'"]:visible').first()
                const old = await page.locator('iframe[title=SAB]').elementHandle()
                const [response] = await Promise.all([
                    page.waitForResponse(r=>new URL(r.url()).pathname===destination,{timeout:25000}),
                    anchor.click({timeout:7000}),transitionDone(old,destination,22000)
                ])
                assert.equal(response.status(),200)
                assert.ok(['tenant','module'].includes(response.headers()['x-sab-view']))
                await frame.locator('html.tenant-app-layout').waitFor()
                await settle()
                if (extras) assert.deepEqual(await cards(),before)
                else if (url==='/list-settings') await frame.locator('.page-header button:visible').filter({hasText:'Nuevo'}).waitFor({timeout:6000})
                else await frame.locator('.el-table__body-wrapper').first().waitFor({timeout:6000})
                return {destination,links,cards:before.length}
            }
            const testSwitch = async url => {
                const [key, resource, write] = {
                    '/list-units': ['KG','unit_types','/unit_types/active'],
                    '/list-operation-types': ['0101','operation-types','/operation-types/active/0101/'],
                    '/list-transfer-reason-types': ['21','transfer-reason-types','/transfer-reason-types'],
                }[url]
                const selection = async () => {
                    if (key === 'KG') {
                        await frame.locator('.card-body .el-select input:visible').first().click({timeout:5000})
                        await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item').filter({hasText:/^Todos$/}).first().click({timeout:5000})
                        await settle()
                    }
                    const rows = frame.locator('.card-body table tbody tr')
                    const target = key === '0101' ? rows.filter({hasText:/Venta interna/i})
                        : rows.filter({has:frame.getByText(key,{exact:true})})
                    const control = target.locator('.el-switch')
                    await control.waitFor({timeout:6000})
                    return control
                }
                let control = await selection()
                const checked = () => control.evaluate(el=>el.classList.contains('is-checked'))
                const before = await checked()
                for (const active of [!before, before]) {
                    const endpoint = key === '0101' ? write+Number(active) : write
                    const [response] = await Promise.all([
                        page.waitForResponse(r=>r.request().method()==='POST' && new URL(r.url()).pathname===endpoint,{timeout:12000}),
                        control.click({timeout:5000})
                    ])
                    assert.equal(response.status(),200)
                    assert.equal((await response.json()).success,true)
                    await settle()
                    const old = await page.locator('iframe[title=SAB]').elementHandle()
                    const [loaded] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname==='/'+resource+'/records',{timeout:25000}),
                        frame.locator('body').evaluate((body,path)=>body.ownerDocument.defaultView.location.assign(path),url),
                        transitionDone(old,url,20000)
                    ])
                    assert.equal(loaded.status(),200)
                    await settle()
                    control = await selection()
                    assert.equal(await checked(),active)
                }
                return {key,before,restored:await checked()}
            }
            const machineName = 'QA-MAQ-'+Date.now()
            const testQuery = async url => {
                if (url==='/fixed-asset/items' && process.env.SAB_ASSET_CATALOG) {
                    const endpoint = '/fixed-asset/items'
                    const title = 'QA ACTIVO TEMPORAL'
                    const dialog = frame.locator('.el-dialog:visible').filter({hasText:'Precio Unitario'}).first()
                    const field = label=>dialog.locator('.form-group').filter({has:frame.locator('label').filter({hasText:label})}).locator('input:visible').first()
                    const save = async name=>{
                        await field(/^Nombre/).fill(name,{timeout:7000})
                        const [result] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===endpoint && r.request().method()==='POST',{timeout:15000}),
                            dialog.locator('button[type=submit]').click({timeout:7000})
                        ])
                        if (result.status()!==200) console.error('Catálogo de activos',result.status(),JSON.stringify(await result.json()).slice(0,225))
                        assert.equal(result.status(),200)
                        const json = await result.json()
                        assert.ok(json.success)
                        await settle()
                        await dialog.waitFor({state:'hidden',timeout:6000})
                        return json.id
                    }
                    await frame.locator('button:visible').filter({hasText:'Nuevo'}).first().click({timeout:6000})
                    await dialog.waitFor({timeout:6000})
                    await field(/Precio Unitario/).fill('52.15')
                    await field(/Descripción/).fill('Equipo de ensayo')
                    const id = await save(title)
                    const row = frame.locator('tbody tr:visible').filter({hasText:title}).first()
                    await row.locator('[title=Editar]').click({timeout:6500})
                    await settle()
                    assert.equal(await field(/^Nombre/).inputValue(),title)
                    assert.equal(await save(title+' EDITADO'),id)
                    const updated = frame.locator('tbody tr:visible').filter({hasText:title+' EDITADO'}).first()
                    await updated.locator('[title=Eliminar]').click({timeout:6500})
                    const [removed] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname===endpoint+'/'+id && r.request().method()==='DELETE',{timeout:15000}),
                        frame.locator('.el-message-box:visible .el-button--primary').click({timeout:6500})
                    ])
                    assert.equal(removed.status(),200)
                    assert.ok((await removed.json()).success)
                    await updated.waitFor({state:'detached',timeout:6500})
                    await settle()
                    return {action:'activo-catalogo',id,deleted:true}
                }
                if (url === '/pos/garage' && process.env.SAB_POS_INVOICE) {
                    const invoice = frame.locator('.fp-doc-tab:visible').filter({hasText:/Factura/i}).first()
                    if (await invoice.getAttribute('aria-pressed')!=='true') await invoice.click({timeout:6000})
                    await frame.locator('.fp-customer-select input:visible').first().click({timeout:6000})
                    await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item').filter({hasText:'MOCK-CLIENTE-VENEZUELA'}).first().click({timeout:6000})
                    await settle()
                    await frame.getByText('Todos',{exact:true}).first().click({timeout:6000})
                    await settle()
                    await frame.locator('.product-item .product:visible').filter({hasText:'MOCK-ITEM-VES-001'}).first().click({timeout:6000})
                    await settle()
                    const [saved] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname==='/documents' && r.request().method()==='POST',{timeout:35000}),
                        frame.locator('.garage-pay-btn:visible').first().click({timeout:6000})
                    ])
                    assert.equal(saved.status(),200)
                    const receipt = await saved.json()
                    assert.equal(receipt.success,true)
                    assert.equal(saved.request().postDataJSON().total,'100')
                    await settle()
                    const title = frame.locator('.pos-success__title:visible').first()
                    await title.waitFor({timeout:12000})
                    assert.equal((await title.innerText()).trim(),receipt.data.number_full)
                    assert.ok(calls.some(([m,u,c])=>m==='POST' && u==='/cash/cash_document' && c===200))
                    assert.deepEqual(rejectedInvoices,[403,403,403,403,403,403,409])
                    return {action:'venta-pos',total:100,confirmed:true,rejected:rejectedInvoices}
                }
                if (url === '/items/show-item-detail/2') {
                    const description = frame.locator('.invoice [dusk="description"] input, .invoice input[dusk="description"]').first()
                    const original = await description.inputValue()
                    for (const tab of ['Almacenes','Presentaciones','General']) {
                        const button = frame.getByRole('tab',{name:tab,exact:true}).first()
                        await button.click({timeout:6000})
                        await settle()
                        assert.equal(await button.getAttribute('aria-selected'),'true')
                        if (tab!=='General') await frame.locator('.el-tab-pane:visible').filter({hasText:tab==='Almacenes'?/Precios por almacén/:/Listado de precios/}).first().waitFor({timeout:5000})
                    }
                    assert.equal(await description.inputValue(),original)
                    return {action:'ficha-producto',tabs:3,unchanged:true}
                }
                if (url === '/item-editor-tag') {
                    const zoom = frame.locator('.dimensions-controls .zoom-level:visible').first()
                    const size = async () => (await frame.locator('#labelCanvas').boundingBox()).width
                    const initial = parseInt(await zoom.innerText())
                    const width = await size()
                    for (const title of ['Acercar','Alejar']) {
                        await frame.locator('.dimensions-controls button[title="'+title+'"]:visible').first().click({timeout:6000})
                        await settle()
                        assert.equal(parseInt(await zoom.innerText()),title==='Acercar'?initial+10:initial)
                        if (title==='Acercar') assert.ok(await size()>width)
                        else assert.equal(await size(),width)
                    }
                    return {action:'zoom-etiqueta',restored:true}
                }
                const returnToList = async (resource,record,amount) => {
                    const [response] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname===resource+'/records',{timeout:23000}),
                        frame.getByRole('button',{name:'Ir al listado',exact:true}).click({timeout:8000})
                    ])
                    assert.equal(response.status(),200)
                    const rows = (await response.json()).data
                    const saved = rows.find(row=>row.id===record.id)
                    assert.ok(saved)
                    assert.equal(String(saved.number),String(record.number))
                    assert.equal(Number(saved.total),amount)
                    await settle()
                    const row = frame.locator('tbody tr:visible').filter({hasText:String(record.number)})
                        .filter({hasText:new RegExp(String(amount).replace('.','[.,]'))}).first()
                    await row.waitFor({timeout:10000})
                    return true
                }
                if (url === '/expenses') {
                    const [response] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname==='/expenses/create',{timeout:15000}),
                        frame.locator('a[href="/expenses/create"]:visible').filter({hasText:'Nuevo'}).first().click({timeout:6000})
                    ])
                    assert.equal(response.status(),200)
                    await frame.getByText('Nuevo Gasto',{exact:true}).first().waitFor({timeout:18000})
                    await settle()
                    return {...await testQuery('/expenses/create'),fromList:true}
                }
                if (process.env.SAB_FROM_QUOTE && url==='/purchase-orders/generate/1') {
                    const source = Number(process.env.SAB_FROM_QUOTE)
                    assert.ok(Number.isInteger(source) && source>1)
                    const doc = '/purchase-orders/generate/'+source
                    const [opened] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname===doc,{timeout:20000}),
                        frame.locator('body').evaluate((body,path)=>body.ownerDocument.defaultView.location.assign(path),doc)
                    ])
                    assert.equal(opened.status(),200)
                    const row = frame.locator('tbody tr:visible').filter({hasText:'MOCK-PRODUCTO-VENEZUELA'}).first()
                    await row.waitFor({timeout:15000})
                    await settle()
                    const supplier = 'MOCK-EMPRESA-CLIENTE-VENEZUELA'
                    const chosen = frame.locator('.form-group:visible').filter({hasText:/Proveedor/}).locator('.el-select input:visible').first()
                    assert.ok((await chosen.inputValue()).includes(supplier))
                    const price = row.locator('input:visible').first()
                    await price.click({timeout:7000})
                    await price.press('Control+a')
                    await price.press('Backspace')
                    await price.pressSequentially('40',{delay:90})
                    await price.press('Tab')
                    await settle()
                    assert.equal(Number(await price.inputValue()),40)
                    assert.match(await row.locator('td').last().innerText(),/120(?:[.,]00)?$/)
                    const [response] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname==='/purchase-orders' && r.request().method()==='POST',{timeout:23000}),
                        frame.getByRole('button',{name:'Generar',exact:true}).click({timeout:6000})
                    ])
                    assert.equal(response.status(),200)
                    const id = (await response.json()).data.id
                    await frame.locator('.el-dialog__title').filter({hasText:/Orden de Compra registrada/}).first().waitFor({timeout:16000})
                    const data = await frame.locator('body').evaluate(async (body,id)=>{
                        const result = await body.ownerDocument.defaultView.fetch('/purchase-orders/record/'+id,{headers:{Accept:'application/json'}})
                        return (await result.json()).data
                    },id)
                    assert.equal(data.id,id)
                    assert.equal(data.purchase_quotation_id,source)
                    assert.equal(data.items.length,1)
                    assert.equal(Number(data.items[0].quantity),3)
                    assert.equal(Number(data.items[0].unit_price),40)
                    assert.equal(Number(data.total),120)
                    await settle()
                    return {action:'orden-desde-cotizacion',source,id,total:120,quantity:3}
                }
                if (['/expenses/create','/fixed-asset/purchases/create','/purchases/create','/purchases/edit/1',
                    '/purchase-orders/create','/purchase-orders/generate/1','/purchase-quotations/create','/purchase-settlements/create'].includes(url)) {
                    const input = url==='/purchase-quotations/create'
                        ? frame.locator('table tbody .el-select input:visible').first()
                        : frame.locator('.form-group:visible').filter({hasText:/Proveedor/}).locator('.el-select input:visible').first()
                    await input.click({timeout:6000})
                    const remote = !['/purchases/edit/1','/purchase-orders/generate/1','/purchase-settlements/create'].includes(url)
                    const supplier = 'MOCK-EMPRESA-CLIENTE-VENEZUELA'
                    const endpoint = '/reports/data-table/persons/suppliers'
                    for (const term of ['QA-inexistente','MOCK-EMPRESA']) {
                        const result = remote && page.waitForResponse(r=>new URL(r.url()).pathname===endpoint && new URL(r.url()).searchParams.get('input')===term,{timeout:15000})
                        await input.fill(term)
                        if (result) {
                            const response = await result
                            assert.equal(response.status(),200)
                            assert.equal((await response.json()).persons.length,term==='MOCK-EMPRESA'?1:0)
                        }
                        await settle()
                        const match = frame.locator('.el-select-dropdown:visible .el-select-dropdown__item:visible').filter({hasText:supplier})
                        if (term==='MOCK-EMPRESA') await match.first().click({timeout:6000})
                        else assert.equal(await match.count(),0)
                    }
                    await settle()
                    assert.ok((await input.inputValue()).includes(supplier))
                    if (['/purchases/create','/purchase-settlements/create','/fixed-asset/purchases/create'].includes(url) && process.env.SAB_PURCHASE_DRAFT) {
                        const asset = url==='/fixed-asset/purchases/create'
                        const path = asset ? '/fixed-asset/purchases/search-items' : '/purchases/search-items'
                        const term = asset ? 'ACTIVO QA ORIGINAL' : 'MOCK-ITEM-VES-001'
                        const description = asset ? term : 'MOCK-PRODUCTO-VENEZUELA'
                        await frame.getByRole('button',{name:/Agregar Producto/}).first().click({timeout:6500})
                        const modal = frame.locator('.el-dialog:visible').filter({hasText:'Cantidad'}).first()
                        const entry = modal.locator(asset ? 'input[placeholder="Buscar producto"]:visible' : 'form .el-select:visible input[placeholder="Buscar"]:visible').first()
                        await entry.click({timeout:7000})
                        const [found] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname.replace(/\/$/,'')===path
                                && new URL(r.url()).searchParams.get('input')===term,{timeout:14000}),
                            entry.fill(term)
                        ])
                        assert.equal(found.status(),200)
                        assert.equal((await found.json()).items.length,1)
                        await settle()
                        await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item:visible')
                            .filter({hasText:description}).first().click({timeout:7000})
                        await settle()
                        await modal.locator('button[type=submit]:visible').first().click({timeout:6500})
                        await settle()
                        if (await modal.isVisible()) {
                            await modal.getByText('Cerrar',{exact:true}).first().click({timeout:4500})
                            await modal.waitFor({state:'hidden',timeout:6000})
                        }
                        const row = frame.locator('tbody tr:visible').filter({hasText:description}).first()
                        await row.waitFor({timeout:6000})
                        assert.match(await row.innerText(),/50[.,]00/)
                        assert.ok(!calls.some(([m,u])=>m==='POST' && u===url.replace('/create','')))
                        if (url==='/purchase-settlements/create' && process.env.SAB_SETTLEMENT_BLOCK) {
                            const button = frame.locator('button[type=submit]:visible').filter({hasText:'Generar'}).first()
                            await button.waitFor({timeout:6500})
                            assert.ok(await button.isDisabled())
                            await frame.getByText(/La liquidación de compra no está disponible/).first().waitFor({timeout:6000})
                            return {action:'liquidacion-inactiva',selected:true,total:50,denied:2}
                        }
                        if (url==='/purchases/create' && process.env.SAB_PURCHASE_SAVE) {
                            const header = label=>frame.locator('.form-group:visible').filter({has:frame.locator('label').filter({hasText:label})}).locator('input:visible').first()
                            await header(/^Serie/).fill('QA66',{timeout:6000})
                            await header(/^Número/).fill(process.env.SAB_PURCHASE_NUMBER || '6601',{timeout:6000})
                            const pay = frame.locator('.el-checkbox:visible').filter({hasText:'agregar pagos a esta compra'}).first()
                            if (await pay.locator('input').isChecked()) await pay.click()
                            await settle()
                            const [response] = await Promise.all([
                                page.waitForResponse(r=>new URL(r.url()).pathname==='/purchases' && r.request().method()==='POST',{timeout:20000}),
                                frame.locator('button[type=submit]:visible').filter({hasText:'Generar'}).first().click({timeout:7000})
                            ])
                            const body = response.request().postDataJSON()
                            if (!response.ok()) console.log('Validación compra',response.status(),Object.keys((await response.json()).errors||{}))
                            assert.equal(response.status(),200)
                            const result = await response.json()
                            assert.equal(result.success,true)
                            const id = result.data.id
                            const read = async()=>frame.locator('body').evaluate(async (body,id)=>{
                                const response = await body.ownerDocument.defaultView.fetch('/purchases/record/'+id,{headers:{Accept:'application/json'}})
                                return (await response.json()).data.purchase
                            },id)
                            const expected = process.env.SAB_PURCHASE_NUMBER||'6601'
                            const check = async edited=>{
                                await frame.locator('.el-dialog:visible .el-dialog__title').filter({hasText:'QA66-'}).first().waitFor({timeout:10000})
                                await settle()
                                const purchase = await read()
                                assert.equal(purchase.id,id)
                                assert.equal(purchase.series,'QA66')
                                assert.equal(String(purchase.number),expected)
                                assert.equal(Number(purchase.total),50)
                                assert.equal(purchase.supplier_id,body.supplier_id)
                                assert.equal(purchase.items.length,1)
                                assert.equal(Number(purchase.items[0].quantity),1)
                                assert.equal(Number(purchase.items[0].unit_price),50)
                                assert.deepEqual(purchase.purchase_payments,[])
                                assert.deepEqual(purchase.fee,[])
                                assert.equal(purchase.user,undefined)
                                assert.equal(purchase.supplier,undefined)
                                if (edited) assert.equal(purchase.observation,'Prueba de compra '+expected)
                                return purchase.items[0].id
                            }
                            const first = await check(false)
                            const [pdf] = await Promise.all([
                                page.waitForEvent('download',{timeout:16000}),
                                frame.locator('.el-dialog:visible button:visible').filter({hasText:'Imprimir A4'}).first().click({timeout:5000})
                            ])
                            assert.equal(pdf.suggestedFilename(),'Compra.pdf')
                            assert.match(execFileSync('pdftotext',[await pdf.path(),'-'],{encoding:'utf8'}),/MOCK-PRODUCTO/)
                            await pdf.delete()
                            await settle()
                            const edit = '/purchases/edit/'+id
                            const [opened] = await Promise.all([
                                page.waitForResponse(r=>new URL(r.url()).pathname==='/purchases/record/'+id,{timeout:34000}),
                                frame.locator('body').evaluate((body,path)=>body.ownerDocument.defaultView.location.assign(path),edit)
                            ])
                            assert.equal(opened.status(),200)
                            await row.waitFor({timeout:26000})
                            await settle()
                            assert.equal(await header(/^Número/).inputValue(),expected)
                            await frame.locator('.form-group:visible').filter({hasText:/Observaci/}).locator('textarea:visible,input:visible').first().fill('Prueba de compra '+expected,{timeout:5500})
                            const [changed] = await Promise.all([
                                page.waitForResponse(r=>new URL(r.url()).pathname==='/purchases/update' && r.request().method()==='POST',{timeout:20000}),
                                frame.locator('button[type=submit]:visible').filter({hasText:'Guardar cambios'}).first().click({timeout:6500})
                            ])
                            if (!changed.ok()) {
                                const keys = ['series','supplier_id','date_of_issue','number','document_type_id','currency_type_id','establishment_id']
                                const sent = changed.request().postDataJSON()
                                console.log('Compra editada',changed.status(),keys.filter(k=>String(body[k])!==String(sent[k])),Object.keys((await changed.json()).errors||{}))
                            }
                            assert.equal(changed.status(),200)
                            assert.equal((await changed.json()).data.id,id)
                            assert.equal(await check(true),first)
                            return {action:'compra-guardada',id,total:50,edited:true,pdf:true}
                        }
                        if (asset && process.env.SAB_ASSET_SAVE) {
                            const header = label=>frame.locator('.form-group:visible').filter({has:frame.locator('label').filter({hasText:label})}).locator('input:visible').first()
                            await header(/^Serie/).fill('QA60',{timeout:5000})
                            const number = process.env.SAB_ASSET_NUMBER || '6001'
                            await header(/^Número/).fill(number,{timeout:5000})
                            const route = '/fixed-asset/purchases'
                            const [saved] = await Promise.all([
                                page.waitForResponse(r=>new URL(r.url()).pathname===route && r.request().method()==='POST',{timeout:16000}),
                                frame.locator('button[type=submit]:visible').filter({hasText:'Generar'}).first().click({timeout:5500})
                            ])
                            const payload = saved.request().postDataJSON()
                            assert.equal(payload.items.length,1)
                            assert.equal(saved.status(),200)
                            const result = await saved.json()
                            assert.equal(result.success,true)
                            const id = result.data.id
                            await frame.getByText('Compra registrada: '+result.data.number_full,{exact:true}).first().waitFor({timeout:7500})
                            const stored = await frame.locator('body').evaluate(async (el,path)=>{
                                const r = await el.ownerDocument.defaultView.fetch(path,{headers:{Accept:'application/json'}})
                                return (await r.json()).data
                            },route+'/record/'+id)
                            assert.equal(stored.id,id)
                            assert.equal(stored.items.length,1)
                            assert.equal(Number(stored.items[0].quantity),1)
                            assert.equal(Number(stored.items[0].unit_price),50)
                            assert.equal(Number(stored.total),50)
                            assert.equal(stored.number_full,'QA60-'+number)
                            return {action:'activo-guardado',id,total:50,selected:true}
                        }
                        return {action:'compra-borrador',remote,selected:true,total:50}
                    }
                    if (url==='/purchase-quotations/create' && process.env.SAB_BUY_QUOTE_TEST) {
                        await frame.getByText('+ Agregar Producto',{exact:true}).first().click({timeout:8000})
                        const modal = frame.locator('.el-dialog:visible').filter({hasText:'Cantidad'}).first()
                        const entry = modal.getByPlaceholder('Buscar',{exact:true}).first()
                        await entry.click({timeout:6000})
                        const [search] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname.replace(/\/$/,'')==='/purchase-quotations/search-items'
                                && new URL(r.url()).searchParams.get('input')==='MOCK-ITEM-VES-001',{timeout:15000}),
                            entry.fill('MOCK-ITEM-VES-001')
                        ])
                        assert.equal(search.status(),200)
                        const products = (await search.json()).items
                        assert.equal(products.length,1)
                        assert.match(products[0].full_description,/MOCK-ITEM-VES-001/)
                        await settle()
                        await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item:visible')
                            .filter({hasText:'MOCK-PRODUCTO-VENEZUELA'}).first().click({timeout:6500})
                        await entry.press('Escape')
                        await settle()
                        const quantity = modal.locator('.el-input-number input:visible').first()
                        await quantity.fill('3',{timeout:6000})
                        await quantity.blur()
                        await settle()
                        await modal.getByRole('button',{name:'Agregar',exact:true}).first().click({timeout:6500})
                        await settle()
                        await entry.press('Escape')
                        if (await modal.isVisible()) await modal.getByRole('button',{name:'Cerrar',exact:true}).first().click({timeout:6500})
                        await frame.locator('.total-rows').filter({hasText:/ítems: 1/}).first().waitFor({timeout:8000})
                        const [posted] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname==='/purchase-quotations' && r.request().method()==='POST',{timeout:25000}),
                            frame.getByRole('button',{name:'Generar',exact:true}).click({timeout:7000})
                        ])
                        assert.equal(posted.status(),200)
                        const result = await posted.json()
                        assert.equal(result.success,true)
                        const id = result.data.id
                        assert.ok(Number.isSafeInteger(id) && id>0)
                        await frame.locator('.el-dialog__title').filter({hasText:/Documento generado/}).first().waitFor({timeout:15000})
                        const order = await frame.locator('body').evaluate(async(body,id)=>{
                            const response = await body.ownerDocument.defaultView.fetch('/purchase-quotations/record/'+id,{headers:{Accept:'application/json'}})
                            return (await response.json()).data
                        },id)
                        assert.equal(order.id,id)
                        assert.match(order.identifier,/^COTC-/)
                        assert.equal(order.suppliers.length,1)
                        assert.ok(order.suppliers[0].supplier_id>0)
                        assert.equal(order.items.length,1)
                        assert.equal(order.items[0].item_id,products[0].id)
                        assert.equal(Number(order.items[0].quantity),3)
                        assert.ok(!['user','supplier','purchase_quotation','payments'].some(field=>field in order))
                        const [pdf] = await Promise.all([
                            page.waitForEvent('download',{timeout:25000}),
                            frame.getByRole('button',{name:'Imprimir A4',exact:true}).click({timeout:5000})
                        ])
                        assert.equal(pdf.suggestedFilename(),'Cotizacion-de-compra.pdf')
                        assert.match(execFileSync('pdftotext',[await pdf.path(),'-'],{encoding:'utf8'}),/MOCK-PRODUCTO/)
                        await settle()
                        return {action:'cotizacion-compra-guardada',remote,selected:true,id,number:order.identifier,quantity:3,pdf:true}
                    }
                    if (url==='/purchase-orders/create' && process.env.SAB_BUY_ORDER_TEST) {
                        await frame.getByText('+ Agregar Producto',{exact:true}).first().click({timeout:8000})
                        const modal = frame.locator('.el-dialog:visible').filter({hasText:'Precio Unitario'}).first()
                        const entry = modal.getByPlaceholder('Buscar',{exact:true}).first()
                        await entry.click({timeout:6000})
                        const [search] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname.replace(/\/$/,'')==='/purchase-orders/search-items'
                                && new URL(r.url()).searchParams.get('input')==='MOCK-ITEM-VES-001',{timeout:15000}),
                            entry.fill('MOCK-ITEM-VES-001')
                        ])
                        assert.equal(search.status(),200)
                        const products = (await search.json()).items
                        assert.equal(products.length,1)
                        assert.match(products[0].full_description,/MOCK-ITEM-VES-001/)
                        await settle()
                        await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item:visible')
                            .filter({hasText:'MOCK-PRODUCTO-VENEZUELA'}).first().click({timeout:6500})
                        await entry.press('Escape')
                        await settle()
                        const price = modal.locator('.form-group').filter({hasText:'Precio Unitario'}).locator('input:visible').first()
                        await price.click({timeout:6000})
                        await price.press('Control+a')
                        await price.press('Backspace')
                        await price.pressSequentially('55.25',{delay:80})
                        await price.blur()
                        assert.equal(Number((await price.inputValue()).replace(',','.')),55.25)
                        await modal.locator('label').filter({hasText:'Precio Unitario'}).first().click({timeout:4500})
                        await settle()
                        await modal.getByRole('button',{name:'Agregar',exact:true}).first().click({timeout:6500})
                        await settle()
                        await entry.press('Escape')
                        if (await modal.isVisible()) await modal.getByRole('button',{name:'Cerrar',exact:true}).first().click({timeout:6500})
                        await frame.locator('.total-rows').filter({hasText:/ítems: 1/}).first().waitFor({timeout:8000})
                        const [posted] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname==='/purchase-orders' && r.request().method()==='POST',{timeout:25000}),
                            frame.getByRole('button',{name:'Generar',exact:true}).click({timeout:7000})
                        ])
                        assert.equal(posted.status(),200)
                        const result = await posted.json()
                        assert.equal(result.success,true)
                        const id = result.data.id
                        assert.ok(Number.isSafeInteger(id) && id>0)
                        await frame.locator('.el-dialog__title').filter({hasText:/Orden de Compra registrada/}).first().waitFor({timeout:15000})
                        const order = await frame.locator('body').evaluate(async(body,id)=>{
                            const response = await body.ownerDocument.defaultView.fetch('/purchase-orders/record/'+id,{headers:{Accept:'application/json'}})
                            return (await response.json()).data
                        },id)
                        assert.equal(order.id,id)
                        assert.equal(order.number_full,result.data.number_full)
                        assert.equal(order.items.length,1)
                        assert.equal(order.items[0].item_id,products[0].id)
                        assert.equal(Number(order.items[0].quantity),1)
                        assert.equal(Number(order.items[0].unit_price),55.25)
                        assert.equal(Number(order.total),55.25)
                        assert.equal(Number(order.items[0].total),Number(order.total))
                        assert.ok(!['purchase_order','user','supplier'].some(field=>field in order))
                        const [pdf] = await Promise.all([
                            page.waitForEvent('download',{timeout:25000}),
                            frame.getByRole('button',{name:'Imprimir A4',exact:true}).click({timeout:5000})
                        ])
                        assert.equal(pdf.suggestedFilename(),'Orden-de-compra.pdf')
                        assert.match(execFileSync('pdftotext',[await pdf.path(),'-'],{encoding:'utf8'}),/MOCK-PRODUCTO/)
                        await settle()
                        return {action:'orden-compra-guardada',remote,selected:true,id,number:order.number_full,total:Number(order.total),pdf:true}
                    }
                    if (url==='/expenses/create' && process.env.SAB_EXPENSE_TEST) {
                        const number = 'QA-'+String(Date.now()).slice(-8)
                        await frame.locator('.form-group').filter({hasText:'Número'}).locator('input:visible').first().fill(number,{timeout:5000})
                        await frame.getByRole('button',{name:/Agregar detalle/}).first().click({timeout:6000})
                        const dialog = frame.locator('.el-dialog:visible').filter({hasText:/Agregar Detalle/i}).first()
                        const label = 'Gasto local de ensayo SAB'
                        await dialog.locator('textarea:visible').first().fill(label,{timeout:6000})
                        await dialog.locator('input:visible:not([readonly]):not([disabled])').first().fill('17.25',{timeout:6000})
                        await dialog.getByRole('button',{name:'Agregar',exact:true}).click({timeout:6000})
                        await frame.locator('tbody tr').filter({hasText:label}).first().waitFor({timeout:6000})
                        if (await dialog.isVisible()) await dialog.getByRole('button',{name:'Cerrar',exact:true}).first().click({timeout:5000})
                        await dialog.waitFor({state:'hidden',timeout:6000})
                        await frame.locator('td.series-table-actions button.btn-danger').first().click({timeout:6000})
                        await settle()
                        const [stored] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname==='/expenses' && r.request().method()==='POST',{timeout:22000}),
                            frame.getByRole('button',{name:'Generar',exact:true}).click({timeout:6000})
                        ])
                        assert.equal(stored.status(),200)
                        const saved = await stored.json()
                        assert.equal(saved.success,true)
                        const id = saved.data.id
                        assert.ok(Number.isInteger(id) && id>0)
                        await frame.locator('.el-dialog__title').filter({hasText:'Gasto registrado: '+number}).first().waitFor({timeout:14000})
                        const data = await frame.locator('body').evaluate(async(body,id)=>{
                            const res = await body.ownerDocument.defaultView.fetch('/expenses/record/'+id,{headers:{Accept:'application/json'}})
                            return (await res.json()).data
                        },id)
                        assert.equal(data.id,id)
                        assert.equal(data.number,number)
                        assert.equal(data.items.length,1)
                        assert.equal(data.items[0].description,label)
                        assert.equal(Number(data.total),17.25)
                        assert.ok(!['user','supplier','establishment','payments'].some(key=>key in data))
                        const [expensePdf] = await Promise.all([
                            page.waitForEvent('download',{timeout:22000}),
                            frame.getByRole('button',{name:'Imprimir A4',exact:true}).click({timeout:5000})
                        ])
                        assert.equal(expensePdf.suggestedFilename(),'Gasto.pdf')
                        assert.match(execFileSync('pdftotext',[await expensePdf.path(),'-'],{encoding:'utf8'}),/Gasto local de ensayo SAB/)
                        await settle()
                        if (process.env.SAB_EXPENSE_LIST) {
                            const [list] = await Promise.all([
                                page.waitForResponse(r=>new URL(r.url()).pathname==='/expenses/records',{timeout:22000}),
                                frame.getByRole('button',{name:'Ir al listado',exact:true}).click({timeout:6000})
                            ])
                            const row = (await list.json()).data.find(entry=>entry.id===id)
                            assert.equal(row.number,number)
                            assert.equal(Number(row.total),17.25)
                            await settle()
                            await frame.locator('[aria-label="Ver detalle: gasto '+number+'"]').first().click({timeout:10000})
                            const drawer = frame.locator('.el-drawer:visible').first()
                            await drawer.getByText(label,{exact:true}).first().waitFor({timeout:11000})
                            assert.match(await drawer.innerText(),/17[.,]25/)
                            await settle()
                            return {action:'gasto-listado',id,total:'17.25',pdf:true,detail:true}
                        }
                        return {action:'gasto-guardado',remote,selected:true,id,total:'17.25',pdf:true}
                    }
                    return {action:'proveedor',remote,selected:true}
                }
                if (url==='/live-app') {
                    const email = (await frame.locator('iframe[title=LiveApp]').count() ? frame.frameLocator('iframe[title=LiveApp]') : frame).locator(standalone[url]).first()
                    assert.equal(await email.inputValue(),'prueba@example.test')
                    await email.clear()
                    assert.equal(await email.inputValue(),'')
                    return {action:'correo-local'}
                }
                if (['/lista','/extra_info_items','/cuenta/payment_index','/cuenta/configuration',
                    '/guest-register/pending-payment','/inventories/configuration','/pos/payment'].includes(url)) {
                    const web = await ordinary.newPage()
                    try {
                        const response = await web.goto(origin+url,{waitUntil:'domcontentloaded'})
                        assert.equal(response.status(),200)
                        assert.equal(web.url(),origin+url)
                        if (url==='/lista') await web.locator('h1.title').waitFor()
                        else await web.waitForFunction(()=>document.querySelector('#main-wrapper')?.__vue__?._isMounted)
                        await settle()
                        const read = root => root.locator(url==='/lista'?'body':'#main-wrapper').evaluate(el=>{
                            const shown = node=>node.getClientRects().length && !node.closest('header,.header,.el-dialog__wrapper')
                            const walker = document.createTreeWalker(el,NodeFilter.SHOW_TEXT)
                            const text = []
                            while (walker.nextNode()) {
                                const node = walker.currentNode
                                if (shown(node.parentElement) && node.textContent.trim()) text.push(node.textContent.trim())
                            }
                            const controls = [...el.querySelectorAll('h1,h2,h3,h4,h5,button,a,input,.el-switch,th')].filter(shown).map(node=>{
                                const style = getComputedStyle(node)
                                return [node.tagName,node.getAttribute('href'),node.getAttribute('aria-checked'),style.fontSize,style.color]
                            })
                            return {text,controls}
                        })
                        const original = await read(web)
                        assert.ok(original.text.join('').length>12)
                        assert.deepEqual(await read(frame),original)
                        if (url==='/inventories/configuration') {
                            const switches = frame.locator('.card .el-switch:visible')
                            const review = switches.nth(2)
                            const initial = await review.evaluate(el=>el.classList.contains('is-checked'))
                            for (const expected of [!initial,initial]) {
                                const [saved] = await Promise.all([
                                    page.waitForResponse(r=>new URL(r.url()).pathname===url && r.request().method()==='POST',{timeout:15000}),
                                    review.locator('.el-switch__core').click({timeout:7000})
                                ])
                                assert.equal(saved.status(),200)
                                assert.equal((await saved.json()).success,true)
                                const [loaded] = await Promise.all([
                                    page.waitForResponse(r=>new URL(r.url()).pathname===url+'/record',{timeout:20000}),
                                    frame.locator('body').evaluate(el=>el.ownerDocument.defaultView.location.reload())
                                ])
                                assert.equal((await loaded.json()).data.inventory_review,expected)
                                await settle()
                                assert.equal(await review.evaluate(el=>el.classList.contains('is-checked')),expected)
                            }
                            assert.deepEqual(await read(frame),original)
                            return {action:'revision-inventario',restored:true,controls:original.controls.length}
                        }
                        return {action:'contenido-web',texts:original.text.length,controls:original.controls.length}
                    } finally {
                        await web.close()
                    }
                }
                if (process.env.SAB_DELIVERY_TEST && ['/dispatches/create','/dispatches/create_new/quotation/1','/order-forms/dispatch-create/1'].includes(url)) {
                    const select = label=>frame.locator('.form-group:visible').filter({has:frame.locator('label').filter({hasText:label})}).locator('.el-select input:visible').first()
                    const choose = async (input,pattern)=>{
                        await input.click({timeout:5000})
                        await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item:visible').filter({hasText:pattern}).first().click({timeout:5000})
                        await settle()
                    }
                    const input = select(/Cliente.*\*/)
                    if (url==='/dispatches/create') {
                        await input.fill('MOCK-CLIENTE',{timeout:5000})
                        await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item:visible').filter({hasText:'MOCK-CLIENTE'}).first().click({timeout:6000})
                        await settle()
                    }
                    const reason = select(/Motivo de traslado/)
                    await choose(reason,/almacenes, depósitos/i)
                    await choose(select(/Modo de traslado/),/público/i)
                    const weight = frame.locator('.form-group:visible').filter({hasText:'Peso total'}).locator('input:visible').first()
                    await weight.fill('2',{timeout:4000})
                    await weight.blur()
                    await settle()
                    if (url==='/dispatches/create') {
                        const product = frame.locator('form .el-input-group__prepend .el-select input:visible').first()
                        await product.fill('MOCK-PRODUCTO',{timeout:5000})
                        await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item:visible').filter({hasText:'MOCK-PRODUCTO'}).first().click({timeout:8000})
                        await settle()
                        await frame.getByRole('button',{name:'Agregar',exact:true}).first().click({timeout:5500})
                        await settle()
                    }
                    const [sent] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname==='/dispatches' && r.request().method()==='POST',{timeout:12500}),
                        frame.getByRole('button',{name:'Generar',exact:true}).first().click({timeout:5000})
                    ])
                    const payload = sent.request().postDataJSON()
                    if (!sent.ok()) console.log('Entrega rechazada',sent.status(),Object.keys((await sent.json()).errors||{}))
                    assert.equal(sent.status(),200)
                    const result = await sent.json()
                    assert.equal(result.success,true)
                    const id = result.data.id
                    const source = url.includes('quotation')?'reference_quotation_id':url.includes('order-forms')?'reference_order_form_id':null
                    if (source) assert.equal(Number(payload[source]),1)
                    assert.equal(payload.items.length,1)
                    assert.equal(Number(payload.items[0].item_id),2)
                    const response = await frame.locator('body').evaluate(async (node,id)=>{
                        const r = await node.ownerDocument.defaultView.fetch('/dispatches/record/'+id,{headers:{Accept:'application/json'}})
                        return (await r.json()).data
                    },id)
                    assert.equal(response.id,id)
                    assert.match(response.number,/^TT01-[0-9]{8,}$/)
                    assert.equal(response.discount_stock,false)
                    assert.equal(response.transfer_reason_type_id,'22')
                    await settle()
                    return {action:'entrega-local',id,number:response.number,source}
                }
                if (['/dispatches/create','/dispatches/create_new/quotation/1','/contingencies/create'].includes(url) && !(url==='/contingencies/create' && process.env.SAB_FORM_INVOICE)) {
                    const contingency = url==='/contingencies/create'
                    const skip = frame.locator('.minitour-btn.ghost:visible')
                    if (await skip.count()) await skip.first().click()
                    const input = !contingency ? frame.locator('.form-group').filter({hasText:/Cliente.*\*/}).locator('.el-select input:visible').first() : frame.getByPlaceholder('Escriba el nombre o número de documento del cliente').first()
                    if (url.includes('/quotation/')) {
                        assert.match(await input.inputValue(),/MOCK-CLIENTE/)
                        assert.ok(calls.some(([method,path,status])=>method==='GET' && path==='/dispatches/get_delivery_addresses/2' && status===200))
                    }
                    await input.click({timeout:5000})
                    const endpoint = contingency ? '/documents/search/customers' : '/store/get_customers'
                    for (const value of ['QA-inexistente','MOCK-CLIENTE']) {
                        const [response] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===endpoint && (contingency
                                ? new URL(r.url()).searchParams.get('input') : r.request().postDataJSON().input)===value,{timeout:9000}),
                            input.fill(value)
                        ])
                        assert.equal(response.status(),200)
                        const rows = (await response.json()).customers
                        assert.equal(rows.length,value==='MOCK-CLIENTE'?1:0)
                        await settle()
                    }
                    await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item:visible')
                        .filter({hasText:'MOCK-CLIENTE-VENEZUELA'}).first().click({timeout:5000})
                    await settle()
                    assert.match(await input.inputValue(),/MOCK-CLIENTE/)
                    return {action:'busqueda-cliente',endpoint,selected:true}
                }
                if (url==='/documents/note/1') {
                    const rows = frame.locator('.card tbody tr')
                    const before = await rows.count()
                    await frame.getByText('Agregar partida original',{exact:true}).click({timeout:5000})
                    assert.equal(await rows.count(),before+1)
                    assert.ok(await rows.last().locator('.el-select input').first().inputValue())
                    if (process.env.SAB_FISCAL_NOTE_TEST) {
                        const debit = !!process.env.SAB_DEBIT_TEST
                        const opts = frame.locator('.el-select-dropdown:visible .el-select-dropdown__item:visible')
                        if (debit) {
                            await frame.locator('.card-body .row > div').filter({hasText:'Tipo de nota'}).first().locator('.el-select input:visible').first().click({timeout:5300})
                            await opts.filter({hasText:/Nota de débito/i}).first().click({timeout:6000})
                            await settle()
                        }
                        const reason = frame.locator('.card-body .row > div').filter({hasText:/Motivo de nota de/}).first().locator('.el-select input:visible').first()
                        await reason.click({timeout:5300})
                        await opts.filter({hasText:debit ? /aumento|incremento/i : /descuento/i}).first().click({timeout:6000})
                        await settle()
                        if (!await rows.count()) await frame.getByText('Agregar partida original',{exact:true}).click({timeout:5000})
                        await frame.locator('.col-md-6').filter({hasText:'Descripción del ajuste'}).locator('input:visible').first().fill('Ajuste administrativo QA',{timeout:5000})
                        const amount = rows.last().locator('input[type=number]:visible').last()
                        await amount.fill('1.25',{timeout:5500})
                        await amount.press('Tab')
                        await settle()
                        const [record,result] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname==='/documents/note/record/1',{timeout:28000}),
                            page.waitForResponse(r=>new URL(r.url()).pathname==='/documents' && r.request().method()==='POST',{timeout:28000}),
                            frame.locator('button[type=submit]:visible').first().click({timeout:6300})
                        ])
                        assert.equal(verifiedAdjustment,debit ? '08' : '07')
                        if (!result.ok()) console.log('Nota QA',Object.keys((await result.json()).errors||{}))
                        assert.equal(result.status(),200)
                        const issued = await result.json()
                        assert.ok(Number.isInteger(issued.data.id) && issued.data.id>1)
                        await settle()
                        assert.equal(record.status(),200)
                        const notes = (await record.json()).note_context.notes.filter(note=>note.id===issued.data.id)
                        assert.equal(notes.length,1)
                        assert.equal(Number(notes[0].total),1.25)
                        return {action:'nota-local',id:issued.data.id,debit,total:'1.25'}
                    }
                    await rows.last().getByText('Quitar',{exact:true}).click({timeout:5000})
                    assert.equal(await rows.count(),before)
                    return {action:'partida-original'}
                }
                if (url==='/company_accounts/create') {
                    const fields = frame.locator('.card input:visible')
                    const values = ()=>fields.evaluateAll(inputs=>inputs.map(input=>input.value))
                    const before = await values()
                    assert.equal(before.length,8)
                    assert.notEqual(before[0],'008765')
                    for (const value of ['008765',before[0]]) {
                        await fields.first().fill(value)
                        const [saved] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname==='/company_accounts' && r.request().method()==='POST',{timeout:12000}),
                            frame.getByRole('button',{name:'Guardar',exact:true}).click({timeout:6000})
                        ])
                        assert.equal(saved.status(),200)
                        assert.equal((await saved.json()).success,true)
                        const [record] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname==='/company_accounts/record',{timeout:18000}),
                            frame.locator('body').evaluate(el=>el.ownerDocument.defaultView.location.reload())
                        ])
                        assert.equal((await record.json()).data.total_pen,value)
                        await settle()
                        assert.deepEqual(await values(),[value,...before.slice(1)])
                    }
                    return {action:'cuentas-restauradas',fields:before.length}
                }
                if (url==='/login-page') {
                    const facebook = frame.locator('.form-group').filter({hasText:'Facebook'}).locator('input:visible').first()
                    const original = await facebook.inputValue({timeout:6000})
                    const reload = async ()=>{
                        const [view] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===url,{timeout:20000}),
                            frame.locator('body').evaluate(el=>el.ownerDocument.defaultView.location.reload())
                        ])
                        assert.equal(view.status(),200)
                        const html = await view.text()
                        assert.doesNotMatch(html,/api_token|smtp_password|api_service_token/)
                        await facebook.waitFor({timeout:15000})
                        await settle()
                    }
                    for (const value of ['https://example.test/qa',original]) {
                        await facebook.fill(value)
                        const [saved] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===url+'/update',{timeout:15000}),
                            frame.getByRole('button',{name:'GUARDAR',exact:true}).click({timeout:6000})
                        ])
                        assert.equal(saved.status(),200)
                        assert.equal((await saved.json()).success,true)
                        await reload()
                        assert.equal(await facebook.inputValue(),value)
                    }
                    const raster = await page.evaluate(()=>{
                        const canvas = document.createElement('canvas')
                        canvas.width = canvas.height = 4
                        canvas.getContext('2d').fillRect(0,0,4,4)
                        return ['png','webp'].map(ext=>canvas.toDataURL('image/'+ext).split(',')[1])
                    })
                    const svg = '<svg xmlns="http://www.w3.org/2000/svg" width="4" height="4"><rect width="4" height="4" fill="blue"/></svg>'
                    const files = [['png','image/png',Buffer.from(raster[0],'base64')],
                        ['svg','image/svg+xml',Buffer.from(svg)],['webp','image/webp',Buffer.from(raster[1],'base64')]]
                    for (const [ext,mimeType,buffer] of files) {
                        const [upload] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===url+'/upload-bg-image',{timeout:15000}),
                            frame.locator('.card input[type=file]').setInputFiles({name:'qa.'+ext,mimeType,buffer})
                        ])
                        assert.equal(upload.status(),200,ext+' '+upload.status())
                        assert.equal((await upload.json()).success,true)
                        await reload()
                        const image = frame.locator('img[alt="Vista previa"]')
                        const source = new URL(await image.getAttribute('src'),origin)
                        assert.equal(source.origin,origin)
                        assert.match(source.pathname,/^\/storage\/uploads\/login\/[a-zA-Z0-9]{40}\.(png|svg|webp)$/)
                        assert.ok(source.pathname.endsWith('.'+ext))
                        assert.deepEqual(await image.evaluate(async el=>{await el.decode();return [el.naturalWidth,el.naturalHeight]}),[4,4])
                    }
                    return {action:'login-guardado',restoredLink:true,formats:files.map(file=>file[0])}
                }
                if (url==='/bank_loan/create' && process.env.SAB_LOAN_TEST) {
                    const account = frame.locator('.form-group').filter({hasText:/^\s*Cuenta\s*/}).locator('.el-select:visible').first()
                    await account.click({timeout:7500})
                    await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item:visible')
                        .filter({hasText:'Cuenta de ensayo PWA'}).first().click({timeout:6500})
                    const number = String(Date.now()).slice(-9).replace(/^0/,'1')
                    await frame.locator('.form-group').filter({hasText:/Número/}).locator('input:visible').first().fill(number,{timeout:7500})
                    await frame.getByRole('button',{name:/Agregar detalle/}).first().click({timeout:6500})
                    const modal = frame.locator('.el-dialog:visible').filter({hasText:'Agregar Detalle'}).first()
                    await modal.locator('textarea:visible').first().fill('Crédito de ensayo SAB',{timeout:6500})
                    const amounts = modal.locator('.el-input-number input:visible')
                    for (const [index,amount] of [[0,'0.01'],[1,'100']]) {
                        await amounts.nth(index).fill(amount,{timeout:6000})
                        await amounts.nth(index).press('Tab')
                    }
                    await modal.getByRole('button',{name:'Agregar',exact:true}).click({timeout:5000})
                    if (await modal.isVisible()) await modal.getByText('Cerrar',{exact:true}).click({timeout:5000})
                    await settle()
                    const addFee = frame.getByText('Agregar cuota',{exact:true}).first()
                    await addFee.click({timeout:6000})
                    await addFee.click({timeout:6000})
                    await settle()
                    const displayed = frame.locator('table tbody tr').filter({has:frame.locator('.el-date-editor')})
                    const schedule = await displayed.locator('td:nth-child(3) input').evaluateAll(nodes=>nodes.map(el=>el.value))
                    assert.deepEqual(schedule,['33.34','33.34','33.33'])
                    const [created] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname==='/bank_loan' && r.request().method()==='POST',{timeout:25000}),
                        frame.getByRole('button',{name:'Generar',exact:true}).click({timeout:6000})
                    ])
                    assert.equal(created.status(),200)
                    const id = (await created.json()).data.id
                    assert.ok(Number.isInteger(id) && id>0)
                    await frame.locator('.el-dialog__title').filter({hasText:number}).first().waitFor({timeout:10000})
                    const record = await frame.locator('body').evaluate(async(body,id)=>{
                        const r = await body.ownerDocument.defaultView.fetch('/bank_loan/record/'+id,{headers:{Accept:'application/json'}})
                        return (await r.json()).data
                    },id)
                    assert.equal(String(record.number),number)
                    assert.equal(Number(record.total),100.01)
                    assert.equal(Number(record.total_interest),0.01)
                    assert.equal(Number(record.total_ingress),100)
                    assert.equal(record.items.length,1)
                    assert.equal(record.items[0].description,'Crédito de ensayo SAB')
                    assert.equal(record.fee.length,3)
                    assert.deepEqual(record.fee.map(row=>Number(row.amount).toFixed(2)),schedule)
                    assert.equal(record.fee.reduce((sum,fee)=>sum+Math.round(Number(fee.amount)*100),0),10001)
                    assert.ok(!['bank','bank_account','user','payments','external_id'].some(key=>key in record))
                    await settle()
                    const listed = await returnToList('/bank_loan',record,100.01)
                    return {action:'prestamo-guardado',id,total:'100.01',fees:schedule,listed}
                }
                if (['/bank_loan/create','/order-forms/dispatch-create/1'].includes(url)) {
                    const input = url==='/order-forms/dispatch-create/1' ? frame.locator('.card textarea:visible').first()
                        : frame.locator('.card input[type=text]:visible:not([readonly]):not([disabled])').first()
                    const original = await input.inputValue({timeout:5000})
                    const value = '897654'
                    await input.fill(value)
                    await input.blur()
                    assert.equal(await input.inputValue(),value)
                    await input.fill(original)
                    assert.equal(await input.inputValue(),original)
                    return {action:'edicion-reversible'}
                }
                if (url==='/ecommerce/configuration') {
                    const tabs = frame.locator('.el-tabs__item:visible')
                    const count = await tabs.count()
                    assert.ok(count>=5)
                    for (let index=1;index<=count;index++) {
                        const tab = tabs.nth(index%count)
                        await tab.click({timeout:5000})
                        assert.equal(await tab.getAttribute('aria-selected'),'true')
                        await settle()
                    }
                    return {action:'pestanas-tienda',count}
                }
                if (url==='/claims') {
                    await frame.getByText('Mostrar filtros',{exact:true}).click({timeout:6000})
                    const input = frame.getByPlaceholder('Código',{exact:true})
                    for (const code of ['QA-INEXISTENTE','']) {
                        const [response] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname==='/claims/records'
                                && (new URL(r.url()).searchParams.get('code')||'')===code,{timeout:8000}),
                            input.fill(code)
                        ])
                        assert.equal(response.status(),200)
                        const data = (await response.json()).data
                        assert.ok(Array.isArray(data))
                        if (code) assert.equal(data.length,0)
                    }
                    const dialog = frame.locator('.el-dialog:visible').first()
                    const click = async (button,endpoint,method)=>{
                        const [response] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===endpoint && r.request().method()===method,{timeout:18000}),
                            button.click({timeout:6500})
                        ])
                        assert.equal(response.status(),200)
                        const result = await response.json()
                        assert.equal(result.success,true)
                        await settle()
                        return result.data
                    }
                    const remove = async (button,endpoint)=>{
                        await button.click({timeout:6000})
                        await click(frame.locator('.el-message-box:visible').getByRole('button',{name:'Eliminar'}),endpoint,'DELETE')
                    }
                    await frame.locator('button[title="Canales de atención"]').click({timeout:6000})
                    await settle()
                    const name = 'Canal QA '+Date.now()
                    await dialog.getByPlaceholder('Nombre del canal').fill(name,{timeout:7000})
                    await dialog.getByPlaceholder('Descripción del canal').fill('Atención local')
                    const channel = await click(dialog.getByRole('button',{name:'Agregar'}),'/claimChannels/store','POST')
                    const row = dialog.locator('tr').filter({hasText:name})
                    assert.match(await row.innerText({timeout:6000}),/Atención local/)
                    await remove(row.locator('button'),'/claimChannels/destroy/'+channel.id)
                    assert.equal(await row.count(),0)
                    await dialog.getByRole('button',{name:'Cerrar',exact:true}).click({timeout:6000})
                    await dialog.waitFor({state:'hidden',timeout:6000})
                    await frame.getByText('Gestionar estados',{exact:true}).click({timeout:6000})
                    await settle()
                    const label = 'Estado QA '+Date.now()
                    await dialog.getByPlaceholder('Nombre del nuevo estado...').fill(label,{timeout:6000})
                    const state = await click(dialog.getByRole('button',{name:'Nuevo estado'}),'/statusClaim/store','POST')
                    const panel = dialog.locator('.sc-drag-wrapper').filter({hasText:label})
                    await panel.locator('.el-collapse-item__header').click({timeout:6500})
                    await panel.locator('input.el-input__inner:visible').first().fill(label+' editado',{timeout:6000})
                    await click(panel.getByRole('button',{name:'Listo'}),'/statusClaim/update/'+state.id,'PUT')
                    assert.match(await panel.innerText({timeout:6000}),/editado/)
                    await panel.locator('.el-collapse-item__header').click({timeout:6500})
                    await remove(panel.getByRole('button',{name:'Eliminar'}),'/statusClaim/destroy/'+state.id)
                    assert.equal(await panel.count(),0)
                    await dialog.locator('.el-dialog__headerbtn').click({timeout:6000})
                    await settle()
                    const widget = '/claims/widget-settings'
                    const openWidget = async ()=>{
                        const [response] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===widget && r.request().method()==='GET',{timeout:15000}),
                            frame.locator('button[title="Código de integración (embed)"]').click({timeout:7000})
                        ])
                        assert.equal(response.status(),200)
                        const value = (await response.json()).show_company
                        await settle()
                        assert.equal(await dialog.locator('.el-switch:visible').first().evaluate(el=>el.classList.contains('is-checked')),value)
                        return value
                    }
                    const original = await openWidget()
                    for (const value of [!original,original]) {
                        const [response] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===widget && r.request().method()==='PUT',{timeout:15000}),
                            dialog.locator('.el-switch:visible .el-switch__core').first().click({timeout:7000})
                        ])
                        assert.equal(response.status(),200)
                        assert.equal(response.request().postDataJSON().show_company,value)
                        await dialog.locator('.el-dialog__headerbtn').click({timeout:6000})
                        await dialog.waitFor({state:'hidden',timeout:6000})
                        assert.equal(await openWidget(),value)
                    }
                    await dialog.locator('.el-dialog__headerbtn').click({timeout:6000})
                    return {action:'reclamos-catalogos',channel:channel.id,state:state.id,restored:true}
                }
                if (url==='/order-forms/create') {
                    const input = frame.locator('.form-group').filter({hasText:'Cliente'}).locator('.el-select input:visible').first()
                    await input.click({timeout:5000})
                    await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item')
                        .filter({hasText:'MOCK-CLIENTE-VENEZUELA'}).first().click({timeout:5000})
                    await settle()
                    assert.match(await input.inputValue(),/MOCK-CLIENTE/)
                    return {action:'cliente-pedido'}
                }
                if (url==='/finances/income/create') {
                    const field = frame.locator('.form-group').filter({hasText:'Cliente'}).locator('input:visible').first()
                    const original = await field.inputValue({timeout:5000})
                    await field.fill('QA Cliente')
                    await frame.getByText('+ Agregar detalle',{exact:true}).click({timeout:5000})
                    const dialog = frame.locator('.el-dialog:visible').first()
                    await dialog.waitFor({timeout:5000})
                    assert.ok((await dialog.innerText()).trim())
                    if (process.env.SAB_INCOME_TEST) {
                        const line = 'Ingreso local QA PWA'
                        await dialog.locator('textarea:visible').first().fill(line,{timeout:6000})
                        await dialog.locator('input:visible:not([readonly]):not([disabled])').first().fill('23.15',{timeout:6000})
                        await dialog.getByRole('button',{name:'Agregar',exact:true}).click({timeout:6000})
                        await frame.locator('tbody tr').filter({hasText:line}).first().waitFor({timeout:6000})
                        if (await dialog.isVisible()) await dialog.locator('.el-dialog__headerbtn').click({timeout:6000})
                        await dialog.waitFor({state:'hidden',timeout:6000})
                        await settle()
                        const [stored] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname==='/finances/income' && r.request().method()==='POST',{timeout:20000}),
                            frame.getByRole('button',{name:'Generar',exact:true}).click({timeout:7000})
                        ])
                        assert.equal(stored.status(),200)
                        const result = await stored.json()
                        assert.equal(result.success,true)
                        const id = result.data.id
                        assert.ok(Number.isSafeInteger(id) && id>0)
                        await frame.locator('.el-dialog__title').filter({hasText:/Ingreso registrado/}).first().waitFor({timeout:15000})
                        const data = await frame.locator('body').evaluate(async(body,id)=>{
                            const detail=await body.ownerDocument.defaultView.fetch('/finances/income/record/'+id,{headers:{Accept:'application/json'}})
                            return (await detail.json()).data
                        },id)
                        assert.equal(data.id,id)
                        assert.equal(data.customer,'QA Cliente')
                        assert.equal(Number(data.total),23.15)
                        assert.equal(data.items.length,1)
                        assert.equal(data.items[0].description,line)
                        assert.equal(data.payments.length,1)
                        assert.equal(data.payments[0].cash,true)
                        assert.equal(Number(data.payments[0].payment),23.15)
                        const [incomePdf] = await Promise.all([
                            page.waitForEvent('download',{timeout:20000}),
                            frame.getByRole('button',{name:'Imprimir A4',exact:true}).click({timeout:6000})
                        ])
                        assert.equal(incomePdf.suggestedFilename(),'Ingreso.pdf')
                        assert.match(execFileSync('pdftotext',[await incomePdf.path(),'-'],{encoding:'utf8'}),/Ingreso local QA PWA/)
                        await settle()
                        const listed = await returnToList('/finances/income',data,23.15)
                        return {action:'ingreso-guardado',id,total:'23.15',pdf:true,cash:true,listed}
                    }
                    await dialog.locator('.el-dialog__headerbtn').click({timeout:5000})
                    assert.equal(await field.inputValue(),'QA Cliente')
                    await field.fill(original)
                    return {action:'detalle-ingreso'}
                }
                if (url==='/charge_discounts') {
                    const web = await ordinary.newPage()
                    try {
                        const response = await web.goto(origin+url,{waitUntil:'domcontentloaded'})
                        assert.equal(response.status(),200)
                        assert.equal(web.url(),origin+url)
                        const table = root => root.locator('.card table').first().evaluate(el=>
                            [...el.rows].map(row=>[...row.cells].map(cell=>cell.innerText.trim())))
                        const data = await table(web)
                        assert.equal(data[0].length,5)
                        assert.ok(data.length>1)
                        assert.deepEqual(await table(frame),data)
                        return {action:'catalogo-fiscal',rows:data.length-1}
                    } finally {
                        await web.close()
                    }
                }
                if (url==='/bussiness_turns') {
                    const tabs = frame.locator('.card .el-tabs__item:visible')
                    const count = await tabs.count()
                    assert.ok(count>1)
                    for (const i of [1,0]) {
                        await tabs.nth(i).click({timeout:6000})
                        assert.equal(await tabs.nth(i).getAttribute('aria-selected'),'true')
                        await frame.locator('.card .el-tab-pane:visible .el-switch').first().waitFor({timeout:6000})
                    }
                    if (process.env.SAB_TEMPLATE_TEST) {
                        const initial = await frame.locator('.el-tab-pane:visible .el-switch').first().evaluate(el=>el.classList.contains('is-checked'))
                        let selected
                        for (const value of [!initial,initial]) {
                            const [write,read] = await Promise.all([
                                page.waitForResponse(r=>new URL(r.url()).pathname===url && r.request().method()==='POST',{timeout:17000}),
                                page.waitForResponse(r=>new URL(r.url()).pathname===url+'/records',{timeout:17000}),
                                frame.locator('.el-tab-pane:visible .el-switch__core').first().click({timeout:7000})
                            ])
                            assert.equal(write.status(),200)
                            assert.ok((await write.json()).success)
                            selected = write.request().postDataJSON().id
                            assert.ok([1,3].includes(selected))
                            assert.equal((await read.json()).find(option=>option.id===selected).active,value)
                            await settle()
                        }
                        return {action:'giro-restaurado',id:selected,restored:true}
                    }
                    return {action:'giros',changed:false}
                }
                if (url==='/mi_tienda_pe') {
                    const input = frame.locator('.el-tab-pane:visible .el-select input:visible').first()
                    const existing = await input.inputValue()
                    let branch
                    if (existing && process.env.SAB_SHOP_TEST) {
                        const [refresh] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===url+'/getdata',{timeout:20000}),
                            frame.locator('body').evaluate(el=>el.ownerDocument.defaultView.location.reload())
                        ])
                        branch = (await refresh.json()).configurationMiTienda.establishment_id
                        await settle()
                    } else {
                        await input.click({timeout:6000})
                        const choice = frame.locator('.el-select-dropdown:visible .el-select-dropdown__item').first()
                        const [series] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===url && r.request().method()==='POST',{timeout:16000}),
                            choice.click({timeout:6000})
                        ])
                        assert.equal(series.status(),200)
                        const data = (await series.json()).data
                        branch = series.request().postDataJSON().establishment_id
                        assert.ok(data.series_document_ft.length && data.series_document_ft.every(row=>Number(row.establishment_id)===Number(branch)))
                        await settle()
                        assert.ok(await input.inputValue())
                    }
                    if (process.env.SAB_SHOP_TEST) {
                        const currency = frame.locator('.el-tab-pane:visible .form-group').filter({hasText:'Moneda por defecto'}).locator('.el-select input:visible').first()
                        await currency.click({timeout:5500})
                        const choices = frame.locator('.el-select-dropdown:visible .el-select-dropdown__item:visible')
                        await choices.first().click({timeout:6000})
                        await settle()
                        const [saved] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===url+'/save',{timeout:15000}),
                            frame.locator('.el-tab-pane:visible button').filter({hasText:'Guardar'}).first().click({timeout:6500})
                        ])
                        if (!saved.ok()) console.log('Guardado de tienda',saved.status(),Object.keys((await saved.json()).errors||{}))
                        assert.equal(saved.status(),200)
                        const result = (await saved.json()).configurationMiTienda
                        assert.equal(result.establishment_id,branch)
                        assert.ok(result.id && result.currency_type_id && !result.autogenerate)
                        const [reloaded] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===url+'/getdata',{timeout:25000}),
                            frame.locator('body').evaluate(el=>el.ownerDocument.defaultView.location.reload())
                        ])
                        assert.equal(reloaded.status(),200)
                        const reread = (await reloaded.json()).configurationMiTienda
                        await settle()
                        assert.equal(reread.id,result.id)
                        assert.equal(reread.establishment_id,branch)
                        assert.equal(reread.currency_type_id,result.currency_type_id)
                        assert.equal(reread.autogenerate,false)
                        return {action:'tienda-guardada',saved:true,branch,currency:reread.currency_type_id}
                    }
                    assert.ok(!calls.some(([m,u])=>m==='POST' && u===url+'/save'))
                    return {action:'tienda-sucursal',saved:false}
                }
                if (['/advanced','/whatsapp-bot/configuration'].includes(url)) {
                    const tabs = url==='/advanced'?['PDF','POS','Visual']:['Bot conversacional','Envío de comprobantes']
                    for (const title of tabs) {
                        const tab = frame.getByRole('tab',{name:title,exact:true}).first()
                        await tab.click({timeout:6000})
                        await settle()
                        assert.equal(await tab.getAttribute('aria-selected'),'true')
                    }
                    if (process.env.SAB_PREFERENCES_TEST) {
                        const endpoint = url==='/advanced' ? '/configurations/price-display-decimals' : '/whatsapp-bot/commands'
                        const save = async perform=>{
                            const [response] = await Promise.all([
                                page.waitForResponse(r=>new URL(r.url()).pathname===endpoint && r.request().method()==='POST',{timeout:15000}),
                                perform()
                            ])
                            assert.equal(response.status(),200)
                            assert.match(response.headers()['cache-control'],/no-store/)
                            await settle()
                            return response.json()
                        }
                        if (url==='/advanced') {
                            const spinner = frame.locator('.col-md-6:visible').filter({has:frame.locator('label').filter({hasText:/decimales para los precios/i})}).locator('.el-input-number:visible').first()
                            const read = async()=>Number(await spinner.locator('input').inputValue({timeout:6500}))
                            const previous = await read()
                            assert.ok(previous>=2 && previous<=10)
                            const next = previous===10 ? previous-1 : previous+1
                            for (const number of [next,previous]) {
                                const direction = number>await read()?'increase':'decrease'
                                const data = await save(()=>spinner.locator('.el-input-number__'+direction).click({timeout:6000}))
                                assert.equal(data.price_display_decimals,number)
                                assert.equal(await read(),number)
                                const expected = await frame.locator('body').evaluate(async body=>{
                                    const r = await body.ownerDocument.defaultView.fetch('/configurations/record',{headers:{Accept:'application/json'}})
                                    const json = (await r.json()).data
                                    return json.price_display_decimals ?? json.visual?.price_display_decimals
                                })
                                assert.equal(Number(expected),number)
                            }
                            return {action:'decimales-restaurados',tabs,previous,next}
                        }
                        const tab = frame.getByRole('tab',{name:'Comandos del bot',exact:true}).first()
                        await tab.click({timeout:6500})
                        await settle()
                        const edit = frame.getByPlaceholder('/bot',{exact:true}).first()
                        const initial = await edit.inputValue({timeout:5500})
                        assert.ok(initial && initial!=='/pruebasab')
                        const panel = frame.locator('.el-tab-pane:visible').filter({has:edit}).first()
                        for (const value of ['/pruebasab',initial]) {
                            await edit.fill(value)
                            const response = await save(()=>panel.locator('button:visible').filter({hasText:/Guardar/}).first().click({timeout:6500}))
                            assert.equal(response.success,true)
                            const [reread] = await Promise.all([
                                page.waitForResponse(r=>new URL(r.url()).pathname===url && r.status()===200,{timeout:19000}),
                                frame.locator('body').evaluate(el=>el.ownerDocument.defaultView.location.reload())
                            ])
                            assert.doesNotMatch(await reread.text(),/evolution_webhook_token|evolution_instance_token|smtp_password|qr_api_key_ws/)
                            await settle()
                            await tab.click({timeout:13000})
                            assert.equal(await edit.inputValue({timeout:7000}),value)
                        }
                        return {action:'comandos-restaurados',tabs}
                    }
                    return {action:'ajustes-pestanas',tabs}
                }
                if (['/app/configuration','/tasks','/series-configurations'].includes(url)) {
                    await frame.locator('.page-header button:visible').first().click({timeout:6000})
                    const modal = frame.locator('.el-dialog:visible').first()
                    const select = modal.locator('.el-select input:visible').first()
                    await select.click({timeout:6000})
                    const choices = frame.locator('.el-select-dropdown:visible .el-select-dropdown__item:visible')
                    await choices.first().waitFor({timeout:6000})
                    const count = await choices.count()
                    if (url==='/tasks' && process.env.SAB_TASK_TEST) {
                        const chosen = choices.filter({hasText:'Guardar data respecto a datos del servidor'}).first()
                        await chosen.click({timeout:6000})
                        const time = modal.locator('.el-date-editor input:visible').first()
                        await time.click({timeout:5000})
                        await time.fill('23:51')
                        await time.press('Enter')
                        await settle()
                        assert.equal(await time.inputValue(),'23:51')
                        const [response,refresh] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===url && r.request().method()==='POST',{timeout:15000}),
                            page.waitForResponse(r=>new URL(r.url()).pathname===url+'/tables',{timeout:16000}),
                            modal.locator('button[type=submit]').click({timeout:5500})
                        ])
                        assert.equal(response.status(),200)
                        assert.equal((await response.json()).success,true)
                        const form = response.request().postDataJSON()
                        assert.equal(form.execution_time,'23:51:00')
                        const created = (await refresh.json()).find(record=>record.class===form.class)
                        assert.ok(created?.id && created.execution_time==='23:51:00')
                        await settle()
                        assert.equal(await frame.locator('.el-table__body-wrapper tbody tr:visible').filter({hasText:'StatusServerCommand'}).filter({hasText:'23:51:00'}).count(),1)
                        const [removed] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===url+'/'+created.id && r.request().method()==='DELETE',{timeout:15000}),
                            frame.locator('button:visible').filter({hasText:/Eliminar/}).first().click({timeout:6000})
                        ])
                        assert.equal(removed.status(),200)
                        assert.equal((await removed.json()).success,true)
                        const [records] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===url+'/tables',{timeout:20000}),
                            frame.locator('body').evaluate(el=>el.ownerDocument.defaultView.location.reload())
                        ])
                        assert.ok(!(await records.json()).some(row=>row.id===created.id))
                        await settle()
                        return {action:'tarea-retirada',id:created.id,count}
                    }
                    if (url==='/series-configurations' && process.env.SAB_SERIES_TEST) {
                        const pop = frame.locator('.el-select-dropdown:visible .el-select-dropdown__item:visible')
                        const selects = modal.locator('.el-select input:visible')
                        const table = frame.locator('tbody tr').filter({hasText:'7102'}).first()
                        await choices.filter({hasText:/^FACTURA$/i}).first().click({timeout:6000})
                        await settle()
                        await selects.nth(1).click({timeout:6000})
                        await pop.filter({hasText:'FQ71'}).first().click({timeout:6000})
                        await modal.locator('input:visible').last().fill('7102',{timeout:5000})
                        const [save,seriesData] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===url && r.request().method()==='POST',{timeout:14000}),
                            page.waitForResponse(r=>new URL(r.url()).pathname===url+'/records',{timeout:16000}),
                            modal.getByRole('button',{name:'Guardar'}).click({timeout:6000})
                        ])
                        assert.equal(save.status(),200)
                        assert.equal((await save.json()).success,true)
                        const payload = save.request().postDataJSON()
                        const results = await seriesData.json()
                        const entry = results.find(r=>r.series_id===payload.series_id)
                        assert.ok(entry && Number(entry.number)===7102 && entry.btn_delete===true && entry.series===payload.series)
                        await settle()
                        await table.locator('.btn-danger').click({timeout:6000})
                        const [removed] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===url+'/'+entry.id && r.request().method()==='DELETE',{timeout:12000}),
                            frame.locator('.el-message-box:visible button').filter({hasText:'Eliminar'}).first().click({timeout:6500})
                        ])
                        assert.equal(removed.status(),200)
                        assert.ok((await removed.json()).success)
                        await settle()
                        assert.equal(await table.count(),0)
                        return {action:'serie-restaurada',id:entry.id,number:7102}
                    }
                    if (url==='/app/configuration' && process.env.SAB_THEME_TEST) {
                        const endpoint = '/app/configurations'
                        const read = () => frame.locator('body').evaluate(async (body,path)=>{
                            const response = await body.ownerDocument.defaultView.fetch(path,{headers:{Accept:'application/json'}})
                            return (await response.json()).data
                        },endpoint)
                        const original = await read()
                        const themes = {blue:'Predeterminado',dark:'Oscuro',red:'Rojizo'}
                        assert.ok(Object.hasOwn(themes,original.theme_color))
                        const target = original.theme_color==='dark' ? 'red' : 'dark'
                        for (const theme of [target,original.theme_color]) {
                            if (theme!==target) await select.click({timeout:6000})
                            const [result] = await Promise.all([
                                page.waitForResponse(r=>new URL(r.url()).pathname===endpoint && r.request().method()==='POST',{timeout:12000}),
                                choices.filter({hasText:themes[theme]}).click({timeout:6500})
                            ])
                            assert.equal(result.status(),200)
                            assert.ok((await result.json()).success)
                            assert.deepEqual(await read(),{...original,theme_color:theme})
                            await settle()
                        }
                        await modal.locator('.el-dialog__headerbtn').click({timeout:6000})
                        await modal.waitFor({state:'hidden',timeout:6000})
                        return {action:'tema-restaurado',count,target,original:original.theme_color}
                    }
                    if (url==='/app/configuration') {
                        await select.press('Escape')
                        await modal.locator('.el-dialog__headerbtn').click({timeout:6000})
                    } else {
                        await choices.first().click({timeout:6000})
                        await settle()
                        assert.ok(await select.inputValue())
                        await modal.getByText('Cancelar',{exact:true}).click({timeout:6000})
                    }
                    await modal.waitFor({state:'hidden',timeout:6000})
                    return {action:'ajuste-cancelado',count}
                }
                if (url==='/offline-configurations') {
                    const toggle = frame.locator('.card .el-switch:visible').first()
                    const checked = () => toggle.evaluate(el=>el.classList.contains('is-checked'))
                    await toggle.waitFor({timeout:6000})
                    const initial = await checked()
                    const read = async()=>frame.locator('body').evaluate(async node=>{
                        const response = await node.ownerDocument.defaultView.fetch('/offline-configurations/record',{headers:{Accept:'application/json'}})
                        return (await response.json()).data
                    })
                    for (const expected of [!initial,initial]) {
                        await toggle.locator('.el-switch__core').click({timeout:6000})
                        await settle()
                        assert.equal(await checked(),expected)
                        if (process.env.SAB_OFFLINE_TEST) {
                            const [saved] = await Promise.all([
                                page.waitForResponse(r=>new URL(r.url()).pathname===url && r.request().method()==='POST',{timeout:16000}),
                                frame.locator('.card button[type=submit]').click({timeout:6000})
                            ])
                            assert.equal(saved.status(),200)
                            assert.ok((await saved.json()).success)
                            const data = await read()
                            assert.deepEqual(Object.keys(data).sort(),['id','is_client'])
                            assert.equal(data.is_client,expected)
                            await settle()
                        }
                    }
                    if (process.env.SAB_OFFLINE_TEST) return {action:'offline-guardado',restored:true}
                    assert.ok(!calls.some(([m,u])=>m==='POST' && u===url))
                    return {action:'offline-restaurado'}
                }
                if (['/devolutions/create','/transfers/create'].includes(url)) {
                    const transfer = url==='/transfers/create'
                    const endpoint = url.replace('/create','/search-items')
                    const option = frame.locator('.el-select-dropdown:visible .el-select-dropdown__item:visible')
                    let warehouse
                    if (transfer) {
                        await frame.locator('.card .el-select input:visible').first().click({timeout:5000})
                        const [initial] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname.startsWith('/transfers/items/'),{timeout:7000}),
                            option.first().click({timeout:5000})
                        ])
                        assert.equal(initial.status(),200)
                        warehouse = new URL(initial.url()).pathname.split('/').pop()
                    } else {
                        await frame.getByText('+ Agregar Producto',{exact:true}).first().click({timeout:5000})
                    }
                    const input = transfer ? frame.getByPlaceholder('Escribe para buscar').first()
                        : frame.locator('.el-dialog:visible').getByPlaceholder('Buscar').first()
                    await input.click({timeout:5000})
                    let item
                    for (const value of ['QA-inexistente','MOCK']) {
                        const [response] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===endpoint && (transfer
                                ? r.request().postDataJSON().params.input : new URL(r.url()).searchParams.get('input'))===value,{timeout:8000}),
                            input.fill(value)
                        ])
                        assert.equal(response.status(),200)
                        const rows = (await response.json()).items
                        if (value==='MOCK') {
                            item = rows.find(row=>row.internal_id==='MOCK-ITEM-VES-001')
                            assert.ok(item)
                        } else assert.equal(rows.length,0)
                        await settle()
                    }
                    const product = option.filter({hasText:'MOCK-PRODUCTO-VENEZUELA'}).first()
                    if (transfer) {
                        const stock = '/transfers/stock/'+item.id+'/'+warehouse
                        const [response] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===stock,{timeout:8000}),
                            product.click({timeout:5000})
                        ])
                        assert.equal(response.status(),200)
                        assert.match(String((await response.json()).stock),/^-?[0-9]+([.][0-9]+)?$/)
                        return {action:'consulta-stock',stock}
                    }
                    await product.click({timeout:5000})
                    await frame.locator('.el-dialog:visible').getByText('Cerrar',{exact:true}).first().click({timeout:5000})
                    return {action:'seleccion-producto',selected:true}
                }
                if (['/establishments','/users'].includes(url)) {
                    if (url==='/users') {
                        assert.ok(usersChecked)
                        assert.equal(await frame.locator('.btn-view-token, .btn-copy-token').count(),0)
                    }
                    await frame.locator('.page-header button:visible').filter({hasText:'Nuevo'}).first().click({timeout:6000})
                    const modal = frame.locator('.el-dialog:visible').first()
                    const field = modal.locator('input:visible').first()
                    await field.fill('Ensayo SAB',{timeout:6000})
                    assert.equal(await field.inputValue(),'Ensayo SAB')
                    const tab = modal.getByRole('tab',{name:url==='/users'?'Permisos':'Dirección secundaria',exact:true})
                    await tab.click({timeout:6000})
                    assert.equal(await tab.getAttribute('aria-selected'),'true')
                    await modal.getByText('Cancelar',{exact:true}).first().click({timeout:6000})
                    await modal.waitFor({state:'hidden',timeout:6000})
                    return {action:'ficha-admin',saved:false}
                }
                if (url==='/companies/create') {
                    const field = frame.locator('.form-group:visible').filter({has:frame.locator('label').filter({hasText:/^Nombre comercial/i})}).locator('input').first()
                    const initial = await field.inputValue({timeout:6000})
                    await field.fill('Empresa QA')
                    assert.equal(await field.inputValue(),'Empresa QA')
                    if (process.env.SAB_COMPANY_TEST) {
                        const form = field.locator('xpath=ancestor::form[1]')
                        const save = form.getByRole('button',{name:'Guardar',exact:true})
                        const read = () => frame.locator('body').evaluate(async body=>{
                            const result = await body.ownerDocument.defaultView.fetch('/companies/record',{headers:{Accept:'application/json'}})
                            return (await result.json()).data
                        })
                        const before = await read()
                        assert.ok(initial && before.trade_name===initial && initial!=='Empresa QA')
                        for (const name of ['Empresa QA',initial]) {
                            await field.fill(name)
                            const [response] = await Promise.all([
                                page.waitForResponse(r=>new URL(r.url()).pathname==='/companies' && r.request().method()==='POST',{timeout:15000}),
                                save.click({timeout:7000})
                            ])
                            assert.equal(response.status(),200)
                            assert.equal((await response.json()).success,true)
                            assert.deepEqual(await read(),{...before,trade_name:name})
                            await settle()
                        }
                        return {action:'empresa-restaurada',restored:true}
                    }
                    await field.fill(initial)
                    assert.equal(await field.inputValue(),initial)
                    return {action:'nombre-comercial',restored:true}
                }
                if (url==='/configurations/webhooks') {
                    await frame.getByText('Nuevo',{exact:true}).first().click({timeout:6000})
                    const modal = frame.locator('.el-dialog:visible').first()
                    await modal.getByPlaceholder('Ej: Mi ERP, n8n producción...').fill('Enlace QA',{timeout:6000})
                    const link = modal.getByPlaceholder('https://midominio.com/webhooks/facturacion')
                    await link.fill('https://example.invalid/ensayo')
                    assert.equal(await link.inputValue(),'https://example.invalid/ensayo')
                    if (process.env.SAB_WEBHOOK_TEST) {
                        const root = '/configurations/webhooks/'
                        const row = frame.locator('tbody tr').filter({hasText:'Enlace QA'}).first()
                        await modal.locator('.events-group .el-checkbox:visible').first().click({timeout:5500})
                        const save = async name=>{
                            const [response] = await Promise.all([
                                page.waitForResponse(r=>new URL(r.url()).pathname===root+'store',{timeout:16000}),
                                modal.locator('button[type=submit]').click({timeout:5000})
                            ])
                            assert.equal(response.status(),200)
                            const record = await response.json()
                            assert.equal(record.data.is_active,false)
                            assert.equal(record.data.name,name)
                            assert.equal(record.data.url,'https://example.invalid/ensayo')
                            assert.equal(record.data.events.length,1)
                            await settle()
                            return record
                        }
                        const created = await save('Enlace QA')
                        assert.match(created.secret,/^whsec_[A-Za-z0-9]{40}$/)
                        const id = created.data.id
                        assert.ok(Number.isSafeInteger(id) && id>0)
                        await frame.getByRole('button',{name:'Entendido',exact:true}).click({timeout:6000})
                        await row.getByText('Inactivo',{exact:true}).waitFor({timeout:6000})
                        await row.locator('[title="Editar"]').click({timeout:6000})
                        await modal.getByPlaceholder('Ej: Mi ERP, n8n producción...').fill('Enlace QA editado',{timeout:6000})
                        const edited = await save('Enlace QA editado')
                        assert.equal(edited.data.id,id)
                        assert.equal(edited.secret,null)
                        await row.getByText('Enlace QA editado',{exact:true}).waitFor({timeout:6500})
                        await row.locator('[title="Eliminar"]').click({timeout:6000})
                        const [deleted] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===root+'destroy/'+id && r.request().method()==='DELETE',{timeout:15000}),
                            frame.getByRole('button',{name:'Sí, eliminar',exact:true}).click({timeout:6000})
                        ])
                        assert.equal(deleted.status(),200)
                        await settle()
                        assert.equal(await row.count(),0)
                        return {action:'webhook-inactivo',id}
                    }
                    await modal.getByText('Cancelar',{exact:true}).click({timeout:6000})
                    await modal.waitFor({state:'hidden',timeout:6000})
                    return {action:'webhook-cancelado'}
                }
                if (process.env.SAB_ADMIN_TEST==='1' && ['/configurations/product-variables','/configurations/custom-fields'].includes(url)) {
                    const variable = url.endsWith('variables')
                    const endpoint = variable ? '/product-variables' : url+'/store'
                    const name = 'QA-'+Date.now()
                    await frame.getByText(variable?'Nueva variable':'Nuevo',{exact:true}).first().click({timeout:6000})
                    const modal = frame.locator('.el-dialog:visible').first()
                    await modal.getByPlaceholder(variable?'Ej: Talla, Color, Material':'Ej: Color, Talla, Modelo...').fill(name,{timeout:6000})
                    if (variable) {
                        await modal.getByPlaceholder('Ej: S, M, L',{exact:false}).fill('S, M',{timeout:6000})
                        await modal.getByText('+ Agregar',{exact:true}).click({timeout:6000})
                    }
                    const [saved] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname===endpoint && r.request().method()==='POST',{timeout:16000}),
                        modal.locator('button[type=submit]').first().click({timeout:6000})
                    ])
                    assert.equal(saved.status(),200)
                    const result = await saved.json()
                    assert.ok(result.success && result.data.id)
                    await frame.getByText(name,{exact:true}).first().waitFor({timeout:10000})
                    await settle()
                    return {action:'alta-configuracion',variable,listed:true}
                }
                if (url==='/configurations/pdf_guide_templates') {
                    const [formats] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname==='/configurations/getFormats',{timeout:18000}),
                        frame.getByText('Actualizar listado',{exact:true}).first().click({timeout:6000})
                    ])
                    assert.equal(formats.status(),200)
                    assert.ok((await formats.json()).formats.every(row=>!row.urls?.guide))
                    await frame.getByText('No hay plantillas con vista previa de orden de entrega.',{exact:true}).waitFor({timeout:8000})
                    await settle()
                    return {action:'guias-sin-imagen',refreshed:true}
                }
                if (url.startsWith('/configurations/pdf_')) {
                    const preview = frame.locator('.card a img.image:visible, .image-direccion img:visible').first()
                    const select = frame.locator('.card .el-select input:visible').first()
                    if (!await preview.count() && await select.count()) {
                        await select.click({timeout:6000})
                        await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item').first().click({timeout:6000})
                        await settle()
                    }
                    await preview.click({timeout:6000})
                    const dialog = frame.locator('.el-dialog:visible').first()
                    const img = dialog.locator('img:visible').first()
                    await img.waitFor({timeout:6500})
                    await img.evaluate(node=>node.decode())
                    assert.ok(await img.evaluate(node=>node.naturalWidth>0))
                    await dialog.getByText('Cerrar',{exact:true}).click({timeout:6000})
                    await dialog.waitFor({state:'hidden',timeout:6000})
                    if (process.env.SAB_TEMPLATE_TEST && !url.includes('preprinted')) {
                        const endpoint = url.endsWith('/ticket')?'/configurations/templates/ticket/update':'/configurations/changeFormat'
                        const radio = frame.locator('.el-radio:visible')
                        const active = frame.locator('.el-radio.is-checked:visible input[type=radio]').first()
                        const original = await active.inputValue({timeout:6500})
                        const choices = await radio.locator('input[type=radio]').evaluateAll(list=>list.map(input=>input.value))
                        const choice = choices.find(name=>name && name!==original)
                        assert.ok(choice && choice!==original)
                        for (const name of [choice,original]) {
                            const [saved] = await Promise.all([
                                page.waitForResponse(r=>new URL(r.url()).pathname===endpoint && r.request().method()==='POST',{timeout:18000}),
                                frame.locator('.el-radio:visible').filter({has:frame.locator('input[type=radio][value="'+name+'"]')}).first().click({timeout:7000})
                            ])
                            assert.equal(saved.status(),200)
                            assert.equal((await saved.json()).success,true)
                            assert.equal(saved.request().postDataJSON().formats,name)
                            await frame.locator('.el-radio.is-checked input[value="'+name+'"]').first().waitFor({state:'attached',timeout:17000})
                            await settle()
                            assert.equal(await active.inputValue(),name)
                        }
                        return {action:'plantilla-restaurada',decoded:true,original,target:choice}
                    }
                    if (process.env.SAB_TEMPLATE_TEST && url.includes('preprinted')) {
                        const create = '/configurations/preprinted/generateDispatch'
                        const [generated,file] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===create,{timeout:22000}),
                            page.waitForEvent('download',{timeout:32000}),
                            frame.locator('button:visible').filter({hasText:'Imprimir'}).first().click({timeout:6000})
                        ])
                        assert.equal(generated.status(),200)
                        const label = (await generated.text()).trim()
                        assert.match(label,/^[a-zA-Z0-9_-]{1,75}$/)
                        assert.equal(file.suggestedFilename(),'Orden-de-entrega-ejemplo.pdf')
                        const content = execFileSync('pdftotext',[await file.path(),'-'],{encoding:'utf8'})
                        assert.match(content,/Punto de Partida/i)
                        assert.match(content,/Punto de [Ll][Ll]egada/i)
                        assert.match(content,/PESO TOTAL/i)
                        await file.delete()
                        await settle()
                        return {action:'preimpreso-pdf',decoded:true,label}
                    }
                    return {action:'plantilla-vista',decoded:true}
                }
                if (url==='/inventory-review') {
                    const button = frame.locator('button.submit:visible').filter({hasText:'Buscar'}).first()
                    const counts = []
                    for (const variants of [false,true,false]) {
                        if (counts.length) await frame.getByText('Filtrar por variantes',{exact:true}).first().click({timeout:6000})
                        const [answer] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===url+'/records',{timeout:15000}),
                            button.click({timeout:6000})
                        ])
                        assert.equal(answer.status(),200)
                        const params = new URL(answer.url()).searchParams
                        assert.equal(params.get('filter_by_variants'),String(variants))
                        const rows = (await answer.json()).data
                        assert.ok(Array.isArray(rows))
                        counts.push(rows.length)
                        await settle()
                    }
                    assert.ok(counts[0]>0)
                    assert.equal(counts[0],counts[2])
                    return {action:'revision-variantes',counts}
                }
                if (url==='/item-lots') {
                    await frame.getByText('Mostrar filtros',{exact:true}).first().click({timeout:6000})
                    const field = frame.locator('input[placeholder=Buscar]:visible').first()
                    for (const value of ['QA-LOTE','']) {
                        const [answer] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===url+'/records',{timeout:15000}),
                            field.fill(value,{timeout:6000})
                        ])
                        assert.equal(answer.status(),200)
                        assert.equal(new URL(answer.url()).searchParams.get('value')||'',value)
                        assert.ok(Array.isArray((await answer.json()).data))
                    }
                    return {action:'buscar-lote',restored:true}
                }
                if (url==='/accounting_ledger') {
                    const field = frame.locator('.card .el-select input').first()
                    assert.ok(ledgerMonths.length)
                    await field.click({timeout:6000})
                    const options = frame.locator('.el-select-dropdown:visible .el-select-dropdown__item')
                    await options.first().waitFor({timeout:6000})
                    assert.deepEqual((await options.allInnerTexts()).map(s=>s.trim()),ledgerMonths)
                    await options.first().click({timeout:6000})
                    await settle()
                    assert.equal(await field.inputValue(),ledgerMonths[0])
                    assert.match(ledgerMonths[0],/^\d{4}-\d{2}$/)
                    return {action:'mes-libro',matched:true}
                }
                if (url==='/full-suscription/payment-reminders' && process.env.SAB_REMINDER_TEST==='1') {
                    const field = frame.getByPlaceholder('Ej: 3')
                    await field.fill('3',{timeout:6000})
                    const [saved] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname===url+'/save-configuration',{timeout:15000}),
                        frame.locator('.invoice button:visible').filter({hasText:'Guardar'}).first().click({timeout:6000})
                    ])
                    assert.equal(saved.status(),200)
                    assert.equal((await saved.json()).success,true)
                    const [loaded] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname===url+'/configuration',{timeout:20000}),
                        frame.locator('body').evaluate(body=>body.ownerDocument.defaultView.location.reload())
                    ])
                    assert.equal(Number((await loaded.json()).before_day_creation_suscription_order),3)
                    await settle()
                    assert.equal(await field.inputValue(),'3')
                    return {action:'anticipacion',days:3}
                }
                if (url==='/full-suscription/receipts') {
                    await frame.getByText('Mostrar columnas',{exact:true}).first().hover({timeout:6000})
                    const choice = frame.locator('.el-dropdown-menu:visible .el-checkbox').first()
                    await choice.waitFor({timeout:6000})
                    const checked = () => choice.evaluate(el=>el.classList.contains('is-checked'))
                    const original = await checked()
                    for (const expected of [!original,original]) {
                        await choice.click({timeout:6000})
                        await settle()
                        assert.equal(await checked(),expected)
                    }
                    return {action:'columnas-recibos',restored:true}
                }
                if (url==='/full_suscription/plans/1') {
                    const checkout = frame.locator('.pricing-checkout')
                    await checkout.getByPlaceholder('tu@correo.com').fill('ensayo@example.test',{timeout:6000})
                    await checkout.locator('.el-select input').click({timeout:6000})
                    await frame.locator('.el-select-dropdown:visible').getByText('RIF',{exact:true}).click({timeout:6000})
                    await checkout.getByPlaceholder('12345678').fill('12345678')
                    await checkout.getByPlaceholder('999 999 999').fill('04120000000')
                    assert.equal(await checkout.locator('.el-select input').inputValue(),'RIF')
                    assert.equal(await checkout.getByPlaceholder('tu@correo.com').inputValue(),'ensayo@example.test')
                    assert.ok(!calls.some(([m,u])=>m==='POST' && u.includes('create-suscription')))
                    return {action:'datos-plan',sent:false}
                }
                if (['/full_suscription/client','/full_suscription/client/childrens'].includes(url)) {
                    await frame.locator('.page-header button').filter({hasText:'Nuevo'}).first().click({timeout:6000})
                    const dialog = frame.locator('.el-dialog:visible').filter({hasText:'Nuevo Cliente'}).first()
                    const field = dialog.locator('input[dusk=name]:visible, [dusk=name] input:visible').first()
                    await field.fill('Cliente QA',{timeout:6500})
                    assert.equal(await field.inputValue(),'Cliente QA')
                    await dialog.getByText('Cancelar',{exact:true}).first().click({timeout:6000})
                    await dialog.waitFor({state:'hidden',timeout:6000})
                    return {action:'cliente-suscripcion',saved:false}
                }
                if (['/full_suscription/plans','/full_suscription/payments','/full-suscription/pending-payments'].includes(url)) {
                    const local = url.endsWith('pending-payments')
                    const toggle = frame.getByText('Mostrar filtros',{exact:true}).first()
                    if (await toggle.isVisible()) await toggle.click()
                    const input = frame.getByPlaceholder(local?'Buscar cliente...':url.endsWith('plans')?'Buscar plan...':'Cliente o documento...').first()
                    if (local) {
                        await input.fill('Cliente QA',{timeout:6000})
                        await frame.getByPlaceholder('Buscar plan...').first().fill('Plan QA')
                        await frame.getByText('Limpiar',{exact:true}).first().click({timeout:6000})
                        assert.equal(await input.inputValue(),'')
                        assert.equal(await frame.getByPlaceholder('Buscar plan...').first().inputValue(),'')
                        return {action:'limpiar-pendientes'}
                    }
                    for (const term of ['QA-INEXISTENTE','']) {
                        const [result] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===url+'/records' && (r.request().postDataJSON().q||'')===term,{timeout:14000}),
                            input.fill(term,{timeout:6000})
                        ])
                        assert.equal(result.status(),200)
                        assert.ok(Array.isArray((await result.json()).data))
                    }
                    return {action:'filtro-suscripcion',restored:true}
                }
                if (url==='/restaurant/configuration') {
                    for (const title of ['Usuarios','Notas rápidas','Ambientes']) {
                        const tab = frame.getByRole('tab',{name:title,exact:true}).first()
                        await tab.click({timeout:6000})
                        await settle()
                        assert.equal(await tab.getAttribute('aria-selected'),'true')
                    }
                    return {action:'restaurante-panel',tabs:3}
                }
                if (url==='/restaurant/promotions') {
                    await frame.getByText('Nuevo',{exact:true}).first().click({timeout:6000})
                    const dialog = frame.locator('.el-dialog:visible').filter({hasText:'Nuevo Banner'}).first()
                    const name = dialog.locator('input:visible').first()
                    await name.fill('Promoción QA',{timeout:6000})
                    assert.equal(await name.inputValue(),'Promoción QA')
                    await dialog.getByText('Cancelar',{exact:true}).click({timeout:6000})
                    await dialog.waitFor({state:'hidden',timeout:6000})
                    return {action:'banner-cancelado'}
                }
                if (process.env.SAB_RESTAURANT_TEST==='1' && ['/restaurant/supplies','/restaurant/modifier-groups'].includes(url)) {
                    const supply = url.endsWith('supplies')
                    const name = 'QA-'+Date.now()
                    await frame.getByText('Nuevo',{exact:true}).first().click({timeout:6000})
                    const dialog = frame.locator('.el-dialog:visible').first()
                    await dialog.getByPlaceholder(supply?'Nombre del insumo':'Ej: Cremas').fill(name,{timeout:6000})
                    if (supply) {
                        await dialog.locator('.el-select input').first().click({timeout:6000})
                        await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item').first().click({timeout:6000})
                        await dialog.getByPlaceholder('0.00').first().fill('12',{timeout:6000})
                    } else {
                        await dialog.getByText('Manual',{exact:true}).click({timeout:6000})
                        await dialog.getByPlaceholder('Nombre...').fill('Opción QA',{timeout:6000})
                        await dialog.getByText('Añadir',{exact:true}).click({timeout:6000})
                        await dialog.getByText('Opción QA',{exact:true}).first().waitFor({timeout:6000})
                    }
                    const [saved] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname===url && r.request().method()==='POST',{timeout:16000}),
                        dialog.getByText(supply?'Guardar':'Crear Modificador',{exact:true}).click({timeout:6000})
                    ])
                    assert.equal(saved.status(),supply?200:201)
                    const record = (await saved.json()).data
                    assert.equal(record.name,name)
                    if (supply) assert.equal(Number(record.cost),12)
                    else assert.equal(record.items[0].name,'Opción QA')
                    await frame.getByText(name,{exact:true}).first().waitFor({timeout:10000})
                    return {action:'alta-restaurante',supply,listed:true}
                }
                if (process.env.SAB_MACHINE_TEST && ['/machine-production/create','/machine-type-production/create'].includes(url)) {
                    const type = url.includes('machine-type')
                    const list = url.replace('/create','')
                    const form = frame.locator('form:visible').filter({has:frame.locator('button[type=submit]')}).first()
                    if (!type) {
                        await form.locator('.el-select input').first().click({timeout:5000})
                        await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item').filter({hasText:machineName}).first().click({timeout:5000})
                    }
                    const inputs = form.locator('.form-group:visible').filter({hasNot:frame.locator('.el-select')}).locator('input:visible')
                    const fields = type ? [machineName,'Tipo de ensayo'] : [machineName,'Marca QA','Modelo QA','100']
                    for (const [i,value] of fields.entries()) await inputs.nth(i).fill(value,{timeout:5000})
                    if (type) await form.locator('.el-switch__core').click({timeout:5000})
                    const [saved,records] = await Promise.all([
                        page.waitForResponse(r=>r.request().method()==='POST' && new URL(r.url()).pathname===(type?url:list),{timeout:20000}),
                        page.waitForResponse(r=>new URL(r.url()).pathname===list+'/records',{timeout:25000}),
                        form.locator('button[type=submit]').click({timeout:5000})
                    ])
                    assert.equal(saved.status(),200)
                    const result = await saved.json()
                    assert.equal(result.success,true)
                    assert.equal(result.data.name,machineName)
                    assert.ok((await records.json()).data.some(row=>row.name===machineName))
                    await frame.getByText(machineName,{exact:true}).first().waitFor({timeout:6000})
                    return {action:'alta-maquina',type,listed:true}
                }
                if (url === '/mill-production/create') {
                    if (process.env.SAB_MILL_TEST) {
                        await frame.locator('.form-group:visible').filter({hasText:/Número de Ficha/i}).first().locator('input:visible').first().fill('Molienda QA '+(process.env.SAB_MILL_NUMBER||'7601'),{timeout:5500})
                    }
                    await frame.getByText('+ Seleccionar Insumo',{exact:true}).first().click({timeout:6000})
                    const dialog = frame.locator('.el-dialog:visible').filter({hasText:'Cantidad a moler'}).first()
                    const amounts = dialog.locator('.el-input-number input')
                    for (const [i,value] of ['12','10'].entries()) {
                        await amounts.nth(i).fill(value,{timeout:6000})
                        await amounts.nth(i).press('Tab')
                        assert.equal(Number(await amounts.nth(i).inputValue()),Number(value))
                    }
                    if (process.env.SAB_MILL_TEST) {
                        const select = dialog.locator('.el-select:visible input:visible').first()
                        await frame.locator('.page-header:visible').first().hover({timeout:2400,force:true})
                        await select.click({timeout:6000,force:true})
                        await select.fill('MOCK-PRODUCTO',{timeout:5000})
                        await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item:visible').filter({hasText:/MOCK-PRODUCTO/}).first().click({timeout:7500})
                        await settle()
                        await dialog.getByRole('button',{name:'Agregar',exact:true}).first().click({timeout:5400})
                        await settle()
                        if (await dialog.isVisible()) await dialog.getByText('Cerrar',{exact:true}).click({timeout:6000})
                        await dialog.waitFor({state:'hidden',timeout:6500})
                        const [saved] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname==='/mill-production' && r.request().method()==='POST',{timeout:14000}),
                            frame.getByRole('button',{name:'Generar',exact:true}).first().click({timeout:6000})
                        ])
                        const doc = saved.request().postDataJSON()
                        assert.equal(doc.items.length,1)
                        assert.equal(Number(doc.items[0].height_to_mill),12)
                        assert.equal(Number(doc.items[0].total_height),10)
                        assert.equal(Number(doc.items[0].quantity),10)
                        assert.equal(doc.items[0].item_id,2)
                        assert.equal(saved.status(),200)
                        assert.equal((await saved.json()).success,true)
                        await settle()
                        return {action:'molino-guardado',input:12,output:10}
                    }
                    await dialog.getByText('Cerrar',{exact:true}).click({timeout:6000})
                    await dialog.waitFor({state:'hidden',timeout:6000})
                    await settle()
                    return {action:'molino-insumo',input:12,output:10}
                }
                if (['/production','/mill-production'].includes(url)) {
                    const toggle = frame.locator('.btn-show-filter:visible').first()
                    if (/Mostrar/.test(await toggle.innerText())) await toggle.click()
                    await frame.locator('.card .el-select input:visible').first().click({timeout:6000})
                    await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item').filter({hasText:'Por fecha'}).first().click({timeout:6000})
                    const [response] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname===url+'/records',{timeout:12000}),
                        frame.getByText('Buscar',{exact:true}).first().click({timeout:6000})
                    ])
                    assert.equal(response.status(),200)
                    assert.equal(JSON.parse(new URL(response.url()).searchParams.get('form')).period,'date')
                    assert.ok(Array.isArray((await response.json()).data))
                    return {action:'produccion-fecha',period:'date'}
                }
                if (url === '/packaging') {
                    await frame.locator('.page-header button').filter({hasText:'Nuevo'}).click({timeout:6000})
                    await frame.locator('.card .el-select input:visible').first().waitFor({timeout:15000})
                    await settle()
                    assert.ok(calls.some(([m,u,c])=>u==='/packaging/create' && c===200))
                    return {action:'abrir-embalaje'}
                }
                if (['/production/create','/packaging/create'].includes(url)) {
                    const endpoint = url.replace('/create','/search_items')
                    const input = frame.locator('.card .el-select input:visible').first()
                    const counts = []
                    for (const term of ['QA-INEXISTENTE','MOCK']) {
                        const [response] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===endpoint && Object.values(r.request().postDataJSON()).includes(term),{timeout:12000}),
                            input.fill(term,{timeout:6000})
                        ])
                        assert.equal(response.status(),200)
                        const items = (await response.json()).items
                        assert.ok(Array.isArray(items))
                        counts.push(items.length)
                    }
                    assert.equal(counts[0],0)
                    if (url==='/packaging/create' || process.env.SAB_MACHINE_TEST === '1') assert.ok(counts[1]>0)
                    return {action:'buscar-produccion',counts}
                }
                if (url === '/list-settings' && process.env.SAB_VISUAL_TEST) {
                    await frame.locator('a.style-switcher-open:visible').filter({hasText:/tema/i}).first().click({timeout:7000})
                    const panel = frame.locator('#styleSwitcher')
                    const save = async selector => {
                        const [response] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname==='/configurations/visual_settings',{timeout:15000}),
                            panel.locator(selector).first().click({timeout:7000})
                        ])
                        assert.equal(response.status(),200)
                        assert.equal((await response.json()).success,true)
                        return response.request().postDataJSON()
                    }
                    await panel.locator('.theme-select-trigger').first().click({timeout:7000})
                    const theme = await save('button[title="Marino"]')
                    assert.equal(theme.sidebar_theme,'navy')
                    const control = '.sidebar-compact-selector-container .el-switch'
                    const compact = !await panel.locator(control).evaluate(el=>el.classList.contains('is-checked'))
                    const [record, preference] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname==='/configurations/record',{timeout:25000}),
                        save(control+' .el-switch__core')
                    ])
                    assert.deepEqual(preference,{preference:{compact_sidebar:compact}})
                    const settings = (await record.json()).data
                    assert.equal(settings.compact_sidebar,compact)
                    assert.equal(settings.visual.sidebar_theme,'navy')
                    await settle()
                    return {action:'preferencias-visuales',compact,theme:'navy'}
                }
                if (url === '/search') {
                    const form = frame.locator('#main-wrapper .card-body form').first()
                    const inputs = form.locator('input')
                    await inputs.nth(2).fill('FF01')
                    await inputs.nth(3).fill('100')
                    await inputs.nth(4).fill('12345678')
                    for (const total of ['231','232']) {
                        await inputs.nth(5).fill(total)
                        const [answer] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname==='/search' && r.request().method()==='POST',{timeout:15000}),
                            form.locator('button[type=submit]').click()
                        ])
                        assert.equal(answer.status(),200)
                        const json = await answer.json()
                        assert.equal(json.success,total==='232')
                        if (json.success) assert.equal(json.data.total,232)
                    }
                    await frame.getByText('FF01-00000100',{exact:true}).first().waitFor({timeout:6000})
                    return {action:'buscar-factura',total:232}
                }
                if (url === '/dashboard') {
                    const toggle = frame.locator('.dashboard .btn-dashboard-filter[aria-pressed]').first()
                    assert.equal(await toggle.getAttribute('aria-pressed'),'true')
                    const paths = ['global-data','sales-week','data','debtors','payment-methods','cash-flow']
                    const results = await Promise.all([...paths.map(path=>page.waitForResponse(r=>new URL(r.url()).pathname==='/dashboard/'+path,{timeout:35000})),toggle.click()])
                    for (const [i,response] of results.slice(0,-1).entries()) {
                        assert.equal(response.status(),200,paths[i])
                        const data = await response.json()
                        assert.ok(data && typeof data==='object')
                        if (!i) {
                            assert.ok('monthly_sales' in data)
                            assert.ok(!('document_total_global' in data))
                        }
                    }
                    await settle()
                    assert.equal(await toggle.getAttribute('aria-pressed'),'false')
                    await toggle.click()
                    await settle()
                    assert.equal(await toggle.getAttribute('aria-pressed'),'true')
                    return {action:'panel-clasico',restored:true}
                }
                if (['/sale-opportunities/create','/contracts/create','/order-notes/create','/order-notes/edit/1','/quotations/edit/1'].includes(url)) {
                    const input = url==='/sale-opportunities/create'
                        ? frame.getByPlaceholder('Escriba el nombre o número de documento del cliente').first()
                        : frame.locator('[dusk=customer_id] input:visible').first()
                    await input.click({timeout:6000})
                    const endpoint = '/'+url.split('/')[1]+'/search/customers'
                    for (const value of ['QA-inexistente','MOCK-CLIENTE']) {
                        const [response] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===endpoint && new URL(r.url()).searchParams.get('input')===value,{timeout:12000}),
                            input.fill(value)
                        ])
                        assert.equal(response.status(),200)
                        const rows = (await response.json()).customers
                        assert.equal(rows.length,value==='MOCK-CLIENTE'?1:0)
                        await settle()
                    }
                    await frame.locator('.el-select-customers:visible .el-select-dropdown__item').filter({hasText:'MOCK-CLIENTE-VENEZUELA'}).first().click({timeout:6000})
                    await settle()
                    assert.match(await input.inputValue(),/MOCK-CLIENTE/)
                    if (['/sale-opportunities/create','/order-notes/create','/contracts/create'].includes(url)) {
                        const itemSearch = endpoint.replace('/search/customers','/search-items')
                        await frame.getByText('+ Agregar Producto',{exact:true}).first().click({timeout:6000})
                        const dialog = frame.locator('.el-dialog:visible').first()
                        const search = dialog.getByPlaceholder('Buscar',{exact:true}).first()
                        await search.click({timeout:6000})
                        const [products] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname.replace(/\/$/,'')===itemSearch
                                && new URL(r.url()).searchParams.get('input')==='MOCK-ITEM-VES-001',{timeout:10000}),
                            search.fill('MOCK-ITEM-VES-001')
                        ])
                        assert.equal(products.status(),200)
                        const matches = (await products.json()).items
                        assert.equal(matches.length,1)
                        if (url==='/order-notes/create') assert.match(matches[0].full_description,/MOCK-ITEM-VES-001/)
                        else assert.equal(matches[0].internal_id,'MOCK-ITEM-VES-001')
                        assert.equal(matches[0].purchase_unit_price,null)
                        await settle()
                        await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item:visible')
                            .filter({hasText:'MOCK-PRODUCTO-VENEZUELA'}).first().click({timeout:6000})
                        const total = dialog.locator('.form-group').filter({hasText:'Total venta producto'}).locator('input:visible')
                        await total.fill('116',{timeout:6000})
                        await total.press('Tab')
                        await dialog.locator('button[type=submit]').click({timeout:6000})
                        await search.press('Escape')
                        await dialog.getByText('Cerrar',{exact:true}).click({timeout:6000})
                        await frame.locator('.total-rows').filter({hasText:/ítems: 1/}).waitFor({timeout:6000})
                        if (url==='/contracts/create') {
                            const remove = frame.locator('.commercial-payment-table button.btn-danger:visible')
                            if (await remove.count()) await remove.first().click()
                            const [saved] = await Promise.all([
                                page.waitForResponse(r=>new URL(r.url()).pathname==='/contracts' && r.request().method()==='POST',{timeout:25000}),
                                frame.getByRole('button',{name:'Generar',exact:true}).click({timeout:6500})
                            ])
                            assert.equal(saved.status(),200)
                            const result = await saved.json()
                            assert.equal(result.success,true)
                            const id = result.data.id
                            assert.ok(Number.isInteger(id) && id>0)
                            await frame.locator('.el-dialog__title').filter({hasText:/Contrato registrado/}).first().waitFor({timeout:15000})
                            const data = await frame.locator('body').evaluate(async (body,id)=>{
                                const response = await body.ownerDocument.defaultView.fetch('/contracts/record/'+id,{headers:{Accept:'application/json'}})
                                return (await response.json()).data
                            },id)
                            assert.equal(data.id,id)
                            assert.equal(Number(data.total),116)
                            assert.equal(data.number_full,result.data.number_full)
                            assert.ok(!['user','customer','contract','payments'].some(key=>key in data))
                            await settle()
                            for (const label of ['Imprimir A4','Descargar A4']) {
                                const [download] = await Promise.all([
                                    page.waitForEvent('download',{timeout:25000}),
                                    frame.getByRole('button',{name:label,exact:true}).click({timeout:6000})
                                ])
                                assert.equal(download.suggestedFilename(),'Contrato.pdf')
                                assert.match(execFileSync('pdfinfo',[await download.path()],{encoding:'utf8',env:{...process.env,LC_ALL:'C'}}),/Pages:\s+[1-9]/)
                                assert.match(execFileSync('pdftotext',[await download.path(),'-'],{encoding:'utf8'}),/MOCK-PRODUCTO/)
                            }
                            await settle()
                            return {action:'contrato-guardado',id,total:116,number:data.number_full,pdf:true,download:true}
                        }
                        if (url==='/order-notes/create') {
                            const line = frame.locator('tbody tr').filter({hasText:'MOCK-PRODUCTO-VENEZUELA'}).first()
                            await line.waitFor({timeout:6000})
                            assert.match(await line.innerText(),/Bs[.]\s*116(?:[.,]00)?\s*$/)
                            const withAdvance = process.env.SAB_ORDER_ADVANCE==='1'
                            if (!withAdvance) await frame.locator('table.commercial-payment-table button.btn-danger').first().click({timeout:6000})
                            const readOrder = page.waitForResponse(r=>/^\/order-notes\/record2\/[1-9]\d*$/.test(new URL(r.url()).pathname),{timeout:40000})
                            const [saved] = await Promise.all([
                                page.waitForResponse(r=>new URL(r.url()).pathname==='/order-notes' && r.request().method()==='POST',{timeout:30000}),
                                frame.getByRole('button',{name:'Generar',exact:true}).click({timeout:6000})
                            ])
                            assert.equal(saved.status(),200)
                            const result = await saved.json()
                            assert.equal(result.success,true)
                            const id = result.data.id
                            assert.ok(Number.isInteger(id) && id>0)
                            const detail = await readOrder
                            assert.equal(new URL(detail.url()).pathname,'/order-notes/record2/'+id)
                            assert.equal(detail.status(),200)
                            const order = (await detail.json()).data.order_note
                            assert.equal(order.id,id)
                            assert.equal(Number(order.total),116)
                            assert.equal(order.items.length,1)
                            assert.equal(order.items[0].item_id,matches[0].id)
                            if (withAdvance) {
                                assert.equal(order.prepayments.length,1)
                                assert.equal(Number(order.prepayments[0].payment),116)
                                assert.equal(order.prepayments[0].payment_destination_id,'cash')
                                assert.equal(order.prepayments[0].payment_method_snapshot.collection_kind,'cash')
                            } else assert.deepEqual(order.prepayments,[])
                            assert.ok(!['user','customer','establishment','api_token'].some(key=>key in order))
                            await frame.locator('.el-dialog__title').filter({hasText:/Pedido registrado/}).first().waitFor({timeout:10000})
                            await settle()
                            const editPath = '/order-notes/edit/'+id
                            const getOrder = '/order-notes/record/'+id
                            const [existing] = await Promise.all([
                                page.waitForResponse(r=>new URL(r.url()).pathname===getOrder,{timeout:35000}),
                                frame.locator('body').evaluate((body,path)=>body.ownerDocument.defaultView.location.assign(path),editPath)
                            ])
                            assert.equal(existing.status(),200)
                            const original = (await existing.json()).data.order_note
                            assert.equal(original.id,id)
                            assert.equal(original.items.length,1)
                            assert.ok(!Object.hasOwn(original,'user'))
                            await settle()
                            if (!withAdvance) {
                                const row = frame.locator('tbody tr').filter({hasText:'MOCK-PRODUCTO-VENEZUELA'}).first()
                                const [catalog] = await Promise.all([
                                    page.waitForResponse(r=>new URL(r.url()).pathname==='/order-notes/table/items',{timeout:15000}),
                                    row.locator('button.btn-info').click({timeout:8000})
                                ])
                                assert.equal(catalog.status(),200)
                                await settle()
                                const editDialog = frame.locator('.el-dialog:visible').filter({hasText:'Cantidad'}).first()
                                const quantity = editDialog.locator('.form-group').filter({hasText:'Cantidad'}).locator('.el-input-number input:visible').first()
                                await quantity.fill('2',{timeout:7000})
                                await quantity.press('Tab')
                                await editDialog.getByRole('button',{name:'Actualizar',exact:true}).click({timeout:7000})
                                await settle()
                                await frame.locator('.el-dialog:visible').filter({hasText:'Cantidad'}).first().waitFor({state:'hidden',timeout:8000})
                                assert.match(await row.innerText(),/Bs[.]\s*200(?:[.,]00)?\s*$/)
                            }
                            const memo = 'Edición PWA pedido '+id
                            await frame.locator('.form-group:has(label:has-text("Observación")) textarea:visible').first().fill(memo,{timeout:10000})
                            const [modified] = await Promise.all([
                                page.waitForResponse(r=>new URL(r.url()).pathname==='/order-notes/update',{timeout:25000}),
                                frame.getByRole('button',{name:'Guardar cambios',exact:true}).click({timeout:6000})
                            ])
                            assert.equal(modified.status(),200)
                            await frame.locator('.el-dialog__title').filter({hasText:/Pedido editado/}).first().waitFor({timeout:10000})
                            assert.equal((await modified.json()).data.id,id)
                            const reread = await frame.locator('body').evaluate(async (body,path)=>{
                                const response = await body.ownerDocument.defaultView.fetch(path,{headers:{Accept:'application/json'}})
                                return (await response.json()).data.order_note
                            },getOrder)
                            assert.equal(reread.observation,memo)
                            assert.equal(reread.items.length,1)
                            assert.equal(reread.items[0].id,original.items[0].id)
                            assert.equal(Number(original.items[0].quantity),1.16)
                            assert.equal(Number(reread.items[0].quantity),withAdvance ? Number(original.items[0].quantity) : 2)
                            assert.equal(Number(reread.total),withAdvance ? 116 : 200)
                            assert.deepEqual(reread.prepayments,original.prepayments)
                            await settle()
                            return {action:'pedido-guardado',endpoint,itemSearch,total:116,id,advance:withAdvance,edited:true,updatedTotal:Number(reread.total)}
                        }
                        const [saved] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname==='/sale-opportunities' && r.request().method()==='POST',{timeout:25000}),
                            frame.getByRole('button',{name:'Generar',exact:true}).click({timeout:6000})
                        ])
                        assert.equal(saved.status(),200)
                        const result = await saved.json()
                        assert.equal(result.success,true)
                        const id = result.data.id
                        assert.ok(Number.isInteger(id) && id>0)
                        await dialog.locator('.el-dialog__title').filter({hasText:/O[.] Venta registrada:/}).waitFor({timeout:15000})
                        const number = (await dialog.locator('.el-dialog__title').innerText()).split(':').pop().trim()
                        assert.match(number,/^CASO/)
                        assert.ok(calls.some(([m,p,status])=>m==='GET' && p==='/sale-opportunities/record/'+id && status===200))
                        const [pdf] = await Promise.all([
                            page.waitForEvent('download',{timeout:25000}),
                            dialog.getByText('Imprimir A4',{exact:true}).click({timeout:6000})
                        ])
                        assert.equal(pdf.suggestedFilename(),'Oportunidad.pdf')
                        assert.match(execFileSync('pdfinfo',[await pdf.path()],{encoding:'utf8',env:{...process.env,LC_ALL:'C'}}),/Pages:\s+[1-9]/)
                        assert.match(execFileSync('pdftotext',[await pdf.path(),'-'],{encoding:'utf8'}),/MOCK-PRODUCTO/)
                        const [listing] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname==='/sale-opportunities/records',{timeout:20000}),
                            dialog.getByText('Ir al listado',{exact:true}).click({timeout:6000})
                        ])
                        const row = (await listing.json()).data.find(r=>r.id===id)
                        assert.equal(row.number_full,number)
                        assert.match(row.customer_name,/MOCK-CLIENTE/)
                        assert.equal(row.total,'116.00')
                        await settle()
                        const savedRow = frame.locator('tbody tr').filter({hasText:number}).first()
                        await savedRow.locator('.btn-dropdown').click({timeout:7500})
                        await frame.locator('.el-dropdown-menu:visible').getByText('Editar',{exact:true}).click({timeout:6000})
                        const note = frame.locator('.form-group').filter({hasText:/Observaci/}).locator('textarea:visible').first()
                        await frame.locator('tr.table-titles-default').filter({hasText:'MOCK-PRODUCTO'}).first().waitFor({timeout:18000})
                        await settle()
                        const marker = 'Prueba de edición '+number
                        await note.fill(marker,{timeout:5500})
                        const [edited,detail] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname==='/sale-opportunities' && r.request().method()==='POST',{timeout:20000}),
                            page.waitForResponse(r=>new URL(r.url()).pathname==='/sale-opportunities/record/'+id,{timeout:25000}),
                            frame.getByRole('button',{name:'Generar',exact:true}).click({timeout:6000})
                        ])
                        assert.equal(edited.status(),200)
                        assert.equal((await edited.json()).data.id,id)
                        const updated = (await detail.json()).data
                        assert.equal(updated.number_full,number)
                        assert.equal(updated.external_id,row.external_id)
                        assert.equal(updated.sale_opportunity.observation,marker)
                        assert.equal(updated.sale_opportunity.items.length,1)
                        assert.equal(Number(updated.sale_opportunity.total),116)
                        await settle()
                        return {action:'oportunidad',id,number,total:row.total,pdf:true,edited:true}
                    }
                    return {action:'busqueda-cliente',endpoint,selected:true}
                }
                if (['/documents/create','/documents/create_tensu','/sale-notes/create','/contingencies/create'].includes(url)) {
                    const skip = frame.locator('.minitour-btn.ghost:visible')
                    if (await skip.count()) await skip.first().click()
                    const customer = frame.locator('[dusk=customer_id] input:visible').first()
                    await customer.click({timeout:6000})
                    const pick = async name => {
                        await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item').filter({hasText:name}).first().click({timeout:7000})
                        await settle()
                    }
                    const search = url==='/contingencies/create' ? '/documents/search/customers' : '/'+url.split('/')[1]+'/search/customers'
                    const [result] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname===search,{timeout:12000}),
                        customer.fill('MOCK-CLIENTE')
                    ])
                    assert.equal(result.status(),200)
                    assert.equal((await result.json()).customers.length,1)
                    await pick('MOCK-CLIENTE-VENEZUELA')
                    assert.match(await customer.inputValue(),/MOCK-CLIENTE/)
                    if (url==='/sale-notes/create' && (process.env.SAB_NOTE_DRAFT || process.env.SAB_NOTE_SAVE)) {
                        await frame.getByRole('button',{name:/Agregar Producto/}).first().click({timeout:6000})
                        await settle()
                        const modal = frame.locator('.el-dialog:visible').filter({hasText:/Agregar Producto o Servicio/i}).first()
                        await modal.locator('input[placeholder="Buscar"]:visible').first().click({timeout:6000})
                        await pick('MOCK-PRODUCTO-VENEZUELA')
                        await modal.locator('button.add').first().click({timeout:6000})
                        await settle()
                        if (await modal.isVisible()) await modal.getByText('Cerrar',{exact:true}).first().click({timeout:5000})
                        await settle()
                        const line = frame.locator('tbody tr:visible').filter({hasText:'MOCK-PRODUCTO-VENEZUELA'}).first()
                        await line.waitFor({timeout:7000})
                        assert.match(await line.innerText(),/100[.,]00/)
                        assert.ok(!calls.some(([m,u])=>m==='POST' && u==='/sale-notes'))
                    }
                    if (['/documents/create','/contingencies/create'].includes(url) && process.env.SAB_FORM_INVOICE) {
                        await frame.locator('.add-row-table:visible').first().click({timeout:6000})
                        await settle()
                        const modal = frame.locator('.el-dialog:visible').filter({hasText:/Agregar Producto o Servicio/i}).first()
                        await modal.locator('input[placeholder="Buscar"]:visible').first().click({timeout:6000})
                        await pick('MOCK-PRODUCTO-VENEZUELA')
                        await modal.locator('button.add').first().click({timeout:6000})
                        await settle()
                        if (await modal.isVisible()) await modal.getByText('Cerrar',{exact:true}).first().click({timeout:5000})
                        await settle()
                        const [saved] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname==='/documents' && r.request().method()==='POST',{timeout:35000}),
                            frame.locator('button[type=submit]:visible').filter({hasText:'Generar'}).first().click({timeout:6000})
                        ])
                        assert.equal(saved.status(),200)
                        const receipt = await saved.json()
                        assert.equal(receipt.success,true)
                        assert.equal(Number(saved.request().postDataJSON().total),100)
                        await frame.getByText('Comprobante Generado: '+receipt.data.number_full).first().waitFor({timeout:12000})
                        await settle()
                        assert.ok(calls.some(([m,u,c])=>m==='POST' && u==='/cash/cash_document' && c===200))
                        assert.deepEqual(rejectedInvoices,[403,403,403,403,403,403,409])
                        if (url==='/contingencies/create') {
                            assert.match(receipt.data.number_full,/0071-/)
                            return {action:'venta-contingencia',total:100,confirmed:true,rejected:rejectedInvoices}
                        }
                        return {action:'venta-formulario',total:100,confirmed:true,rejected:rejectedInvoices}
                    }
                    if (url.endsWith('tensu')) return {action:'cliente',selected:true}
                    await frame.getByPlaceholder('Seleccionar consignado').first().click({timeout:6000})
                    await pick('Consignado QA')
                    const address = frame.locator('.form-group:visible').filter({has:frame.locator('label.text-info').filter({hasText:/^Dirección$/})}).locator('.el-select input:visible').first()
                    await address.click({timeout:6000})
                    await pick('Dirección QA 27')
                    assert.equal(await address.inputValue(),'Dirección QA 27')
                    if (url==='/sale-notes/create' && (process.env.SAB_NOTE_DRAFT || process.env.SAB_NOTE_SAVE)) {
                        const row = frame.locator('tbody tr:visible').filter({hasText:'MOCK-PRODUCTO-VENEZUELA'}).first()
                        assert.match(await row.innerText(),/100[.,]00/)
                        if (process.env.SAB_NOTE_SAVE) {
                            const [saved,record,link,pdf] = await Promise.all([
                                page.waitForResponse(r=>new URL(r.url()).pathname==='/sale-notes' && r.request().method()==='POST',{timeout:27000}),
                                page.waitForResponse(r=>new URL(r.url()).pathname.startsWith('/sale-notes/record/') && !new URL(r.url()).search,{timeout:28000}),
                                page.waitForResponse(r=>new URL(r.url()).pathname==='/cash/cash_document' && r.request().postDataJSON().sale_note_id,{timeout:27000}),
                                page.waitForResponse(r=>new URL(r.url()).pathname.startsWith('/sale-notes/record/') && new URL(r.url()).searchParams.get('preview')==='a4',{timeout:31000}),
                                frame.locator('button[type=submit]:visible').filter({hasText:'Generar'}).first().click({timeout:6600})
                            ])
                            for (const response of [saved,record,link,pdf]) {
                                assert.equal(response.status(),200)
                                assert.match(response.headers()['cache-control'],/no-store/)
                            }
                            const receipt = await saved.json()
                            assert.equal(receipt.success,true)
                            const id = receipt.data.id
                            const stored = (await record.json()).data
                            assert.equal(id,stored.id)
                            assert.equal(Number(stored.total),100)
                            assert.equal(receipt.data.number_full,stored.number_full)
                            assert.equal(link.request().postDataJSON().sale_note_id,id)
                            assert.equal((await link.json()).success,true)
                            const bytes = await pdf.body()
                            assert.equal(bytes.subarray(0,5).toString(),'%PDF-')
                            assert.match(execFileSync('pdftotext',['-','-'],{input:bytes,encoding:'utf8'}),/MOCK-PRODUCTO/)
                            assert.equal((await record.json()).data.pwa_preview,true)
                            assert.equal(stored.print_a4,'/sale-notes/record/'+id+'?preview=a4')
                            assert.ok(!Object.hasOwn(stored,'customer') && !Object.hasOwn(stored,'external_id'))

                            await frame.locator('.el-dialog:visible iframe:visible').first().waitFor({timeout:9000})
                            await settle()
                            assert.equal((await frame.locator('.el-dialog:visible iframe:visible').first().getAttribute('src')).slice(0,5),'blob:')
                            return {action:'nota-guardada',selected:true,total:100,id,cash:true,pdf:true}
                        }
                        return {action:'nota-borrador',selected:true,total:100}
                    }
                    return {action:'consignado',selected:true}
                }
                if (['/pos', '/pos?fullscreen=1', '/pos/fast', '/pos/garage'].includes(url)) {
                    const input = frame.locator('input[placeholder="Buscar productos"]:visible').first()
                    if (!await input.isVisible()) {
                        const all = frame.getByText('Todos',{exact:true}).first()
                        if (url === '/pos/fast') {
                            const header = await frame.locator('.fast > .page-header').boundingBox()
                            assert.ok((await all.boundingBox()).y >= header.y + header.height)
                        }
                        await all.click({timeout:6000})
                        await settle()
                    }
                    for (const term of ['QA-inexistente','MOCK-ITEM-VES-001','']) {
                        const endpoint = term ? '/pos/search_items_cat' : '/pos/items'
                        const [response] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===endpoint,{timeout:10000}),
                            input.fill(term,{timeout:6000})
                        ])
                        assert.equal(response.status(),200)
                        const rows = (await response.json()).data
                        if (term==='QA-inexistente') assert.equal(rows.length,0)
                        else if (term) assert.ok(rows.some(row=>row.internal_id===term))
                        else assert.ok(rows.length>0)
                        await settle()
                    }
                    return {action:'catalogo-pos',found:true,restored:true}
                }
                if (url === '/hotels/reception' || url === '/hotels/rooms') {
                    const reception = url.endsWith('/reception')
                    if (!reception) await frame.locator('.btn-show-filter:visible').click({timeout:5000})
                    const endpoint = reception ? url+'/search' : url
                    const method = reception ? 'POST' : 'GET'
                    const input = frame.getByPlaceholder(reception ? 'Buscar habitación' : 'Filtrar por nombre').first()
                    for (const name of ['QA-inexistente','101','']) {
                        const [response] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===endpoint && r.request().method()===method,{timeout:16000}),
                            (async()=>{
                                await input.fill(name,{timeout:6000})
                                if (!reception) await input.press('Enter')
                            })()
                        ])
                        assert.equal(response.status(),200)
                        const {rooms} = await response.json()
                        const found = (reception ? rooms : rooms.data).map(room=>room.name)
                        assert.deepEqual(found.sort(),name==='QA-inexistente'?[]:name?['Prueba 101']:['Prueba 101','Prueba 102'])
                        await settle()
                        assert.equal((await frame.locator('body').innerText()).includes('Prueba 101'),found.length>0)
                    }
                    return {action:'habitaciones',endpoint,method,rows:2}
                }
                if (url === '/hotels/reception/1/rent') {
                    await frame.getByText('Volver a recepción',{exact:true}).first().click({timeout:5000})
                    await frame.getByText('Prueba 102',{exact:true}).first().waitFor({timeout:12000})
                    await frame.locator('button.btn-success:visible').filter({hasText:/Disponible/i}).first().click({timeout:6000})
                    await settle()
                    const customer = frame.locator('input[placeholder*="documento del cliente"]:visible').first()
                    await customer.click({timeout:5000})
                    const option = frame.locator('.el-select-dropdown:visible .el-select-dropdown__item:not(.new-option)').first()
                    const label = (await option.innerText({timeout:5000})).trim()
                    await option.click()
                    await settle()
                    assert.equal(await customer.inputValue(),label)
                    await frame.locator('button').filter({hasText:'Huéspedes'}).first().click({timeout:5000})
                    const guests = frame.locator('.el-dialog:visible').filter({hasText:'Personas en la habitación'})
                    const name = await guests.locator('tbody tr input').nth(1).inputValue({timeout:5000})
                    assert.ok(name && label.includes(name))
                    await guests.locator('button').filter({hasText:'Guardar'}).click()
                    await guests.waitFor({state:'hidden'})
                    const choose = async (field,option) => {
                        await frame.locator('.form-group:visible').filter({has:frame.locator('label').filter({hasText:field})}).locator('.el-select input').first().click({timeout:6000})
                        await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item').filter({hasText:option}).first().click({timeout:5000})
                        await settle()
                    }
                    await choose(/^Tarifa$/,'Tarifa QA')
                    await choose(/Estado de pago/,'Falta pagar')
                    const endpoint = '/hotels/reception/2/rent/store'
                    const [response] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname===endpoint,{timeout:15000}),
                        frame.getByText('Guardar y registrar Check-in',{exact:true}).click({timeout:6000})
                    ])
                    const payload = response.request().postDataJSON()
                    assert.equal(payload.payment_status,'DEBT')
                    assert.equal(Number(payload.total_to_pay),116)
                    assert.equal(response.status(),200)
                    assert.equal((await response.json()).success,true)
                    await frame.getByPlaceholder('Buscar habitación').waitFor({timeout:12000})
                    await frame.getByText('Prueba 102',{exact:false}).first().waitFor({timeout:10000})
                    await settle()
                    assert.equal(await frame.locator('button.btn-success:visible').filter({hasText:/Disponible/i}).count(),0)
                    return {action:'huesped',selected:true,endpoint,payment:'DEBT',total:116}
                }
                if (url === '/hotels/reception/1/rent/checkout') {
                    const total = frame.locator('input[type=number][readonly]:visible').first()
                    const arrears = frame.locator('tr').filter({has:total}).locator('input[type=number]:not([readonly])').first()
                    const initial = Number(await total.inputValue({timeout:5000}))
                    assert.ok(initial>0)
                    for (const fee of ['2.25','0']) {
                        await arrears.fill(fee,{timeout:5000})
                        await settle()
                        assert.equal(Number(await total.inputValue()),initial+Number(fee))
                    }
                    if (process.env.SAB_HOTEL_CLOSE_TEST) {
                        const endpoint = url+'/operation'
                        const [saved,cash] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===endpoint,{timeout:27000}),
                            page.waitForResponse(r=>new URL(r.url()).pathname==='/cash/cash_document',{timeout:33000}),
                            frame.getByRole('button',{name:/Guardar y Generar Comprobante/}).first().click({timeout:6600})
                        ])
                        assert.equal(saved.status(),200)
                        const request = saved.request().postDataJSON()
                        const result = await saved.json()
                        assert.ok(result.success && result.found)
                        assert.equal(result.currentRent.status,'FINALIZADO')
                        assert.equal(result.currentRent.payment_status,'PAID')
                        assert.equal(result.currentRent.customer.name.includes('MOCK-CLIENTE'),true)
                        assert.ok(result.currentRent.room.name)
                        assert.equal(result.currentRent.calculation_snapshot,undefined)
                        assert.equal(result.data.document_type_id,'80')
                        assert.equal(cash.status(),200)
                        assert.equal(cash.request().postDataJSON().sale_note_id,result.data.id)
                        assert.equal(Number(request.document.total),initial)
                        assert.equal(Number(request.document.payments[0].payment),initial)
                        const status = await frame.locator('body').evaluate(async (el,path)=>{
                            const res = await el.ownerDocument.defaultView.fetch(path,{headers:{Accept:'application/json'}})
                            return res.json()
                        },endpoint+'/'+request.operation_key)
                        assert.equal(status.found,true)
                        assert.equal(status.data.id,result.data.id)
                        assert.equal(status.currentRent.status,'FINALIZADO')
                        await settle()
                        return {action:'hotel-cerrado',initial,restored:true,paid:true,id:result.data.id}
                    }
                    return {action:'recargo',initial,restored:true}
                }
                if (url === '/hotels/reception/1/rent/products') {
                    await frame.getByText('Agregar Producto',{exact:true}).first().click({timeout:6000})
                    const dialog = frame.locator('.el-dialog:visible').first()
                    await dialog.waitFor({timeout:6000})
                    assert.ok(await dialog.locator('input:visible').count())
                    if (process.env.SAB_HOTEL_ITEM_TEST) {
                        const search = dialog.locator('input[placeholder="Buscar"]:visible').first()
                        const [found] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname==='/documents/search-items/' && new URL(r.url()).searchParams.get('input')==='MOCK-PRODUCTO',{timeout:13000}),
                            search.fill('MOCK-PRODUCTO',{timeout:6000})
                        ])
                        assert.equal(found.status(),200)
                        assert.ok((await found.json()).items.some(item=>item.id===2))
                        await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item:visible').filter({hasText:'MOCK-PRODUCTO'}).first().click({timeout:8000})
                        await settle()
                        await dialog.locator('button.add:visible').first().click({timeout:6000})
                        await settle()
                        if (await dialog.isVisible()) await dialog.getByText('Cerrar',{exact:true}).first().click({timeout:5000})
                        const product = frame.locator('tbody tr').filter({hasText:'MOCK-PRODUCTO'}).last()
                        await product.locator('input[placeholder="Proceso de pago"]:visible').click({timeout:6500})
                        await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item:visible').last().click({timeout:6000})
                        await settle()
                        const [saved] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===url+'/store',{timeout:14000}),
                            frame.locator('button:visible').filter({hasText:/^\s*Guardar\s*$/}).first().click({timeout:6000})
                        ])
                        assert.equal(saved.status(),200)
                        assert.equal((await saved.json()).success,true)
                        const form = saved.request().postDataJSON()
                        assert.equal(form.products.length,1)
                        assert.equal(form.products[0].payment_status,'DEBT')
                        assert.equal(Number(form.total),100)
                        await settle()
                        await frame.locator('body').evaluate((el,path)=>el.ownerDocument.defaultView.location.assign(path),url)
                        const rows = frame.locator('tbody tr:visible').filter({hasText:'MOCK-PRODUCTO'})
                        await rows.first().waitFor({timeout:15500})
                        assert.equal(await rows.count(),1)
                        assert.match(await rows.first().innerText(),/100[.,]00/)
                        assert.equal(await rows.first().locator('.el-select input').first().inputValue(),'Cargar a habitación')
                        await settle()
                        return {action:'hotel-consumo',total:100,debt:true,restored:true}
                    }
                    await dialog.locator('button.el-dialog__headerbtn:visible').first().click({timeout:6000})
                    await dialog.waitFor({state:'hidden',timeout:6000})
                    return {action:'productos',closed:true}
                }
                if (url === '/documentary-procedure/files_simplify/create') {
                    const field = frame.locator('.form-group').filter({hasText:'Tipo de tramite'}).locator('.el-select input').first()
                    await field.click({timeout:6000})
                    await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item').filter({hasText:'Proceso QA'}).click({timeout:5000})
                    await settle()
                    assert.match(await field.inputValue(),/Proceso QA/)
                    const choose = async input => {
                        await input.click({timeout:5000})
                        await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item:not(.is-disabled)').first().click({timeout:5000})
                        await frame.locator('.el-select-dropdown:visible').first().waitFor({state:'hidden',timeout:5000})
                    }
                    await choose(frame.locator('input[placeholder*="documento del cliente"]:visible').first())
                    const invoice = 'ALTA-'+Date.now()
                    await frame.locator('.form-group').filter({hasText:'Código de expediente'}).locator('input').first().fill(invoice)
                    await frame.getByText('Agregar Etapa',{exact:true}).click({timeout:5000})
                    const modal = frame.locator('.el-dialog:visible').filter({hasText:'Número de seguimiento'})
                    await modal.locator('input[placeholder="Número de seguimiento"]').fill(invoice,{timeout:6000})
                    for (const name of ['Etapa','Estado de etapa','Responsable']) {
                        await choose(modal.locator('input[placeholder="'+name+'"]'))
                    }
                    await settle()
                    await modal.locator('button[type=submit]').click({timeout:5000})
                    await modal.waitFor({state:'hidden',timeout:5000})
                    const endpoint = '/documentary-procedure/files_simplify/store'
                    const [response] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname===endpoint,{timeout:15000}),
                        frame.locator('button.btn-submit-default:visible').filter({hasText:'Guardar'}).click({timeout:5000})
                    ])
                    assert.equal(response.status(),200)
                    assert.equal((await response.json()).success,true)
                    await frame.locator('button.btn-show-filter').waitFor({timeout:15000})
                    await frame.locator('tbody tr').filter({hasText:invoice}).first().waitFor({timeout:10000})
                    return {action:'guardar',process:'Proceso QA',endpoint,method:'POST',listed:true}
                }
                if (url === '/documentary-procedure/stadistic') {
                    const [response] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname===url && r.request().method()==='POST',{timeout:15000}),
                        frame.locator('button:visible').filter({hasText:'Buscar'}).first().click({timeout:6000})
                    ])
                    assert.equal(response.status(),200)
                    const data = await response.json()
                    assert.deepEqual(data.items,[])
                    assert.equal(data.total,1)
                    assert.equal(Object.values(data.statistic)[0].process,1)
                    await frame.getByText('En Proceso: 1',{exact:true}).first().waitFor({timeout:5000})
                    return {endpoint:url,method:'POST',action:'estadistica',rows:data.total}
                }
                if (['/documentary-procedure/files','/documentary-procedure/files_simplify'].includes(url)) {
                    const endpoint = '/documentary-procedure/file/reload'
                    const simplified = url.endsWith('_simplify')
                    if (simplified) await frame.locator('button.btn-show-filter').click({timeout:6000})
                    const input = frame.locator('input[placeholder*="expediente"]:visible').first()
                    const row = frame.locator('tbody tr').filter({hasText:'EXP-QA-LOCAL'}).first()
                    await row.waitFor({timeout:6000})
                    for (const invoice of ['OTRA','EXP-QA','']) {
                        assert.ok(!(await frame.locator('body').innerText()).includes('EXP-QA-OTRA'))
                        await input.fill(invoice,{timeout:5000})
                        const [response] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===endpoint,{timeout:15000}),
                            frame.locator('button:visible').filter({hasText:'Buscar'}).first().click({timeout:5000})
                        ])
                        assert.equal(response.status(),200)
                        assert.equal(response.request().postDataJSON().invoice,invoice)
                        const {data} = await response.json()
                        assert.deepEqual(data.map(item=>item.invoice),invoice==='OTRA' ? [] : ['EXP-QA-LOCAL'])
                        await row.waitFor({state:invoice==='OTRA'?'detached':'visible',timeout:5000})
                    }
                    return {endpoint,method:'POST',action:'expedientes',rows:1}
                }
                if (['/documentary-procedure/offices','/documentary-procedure/processes'].includes(url)) {
                    const input = frame.locator('input[placeholder="Filtrar por nombre"]:visible')
                    let rows = 0
                    const positive = url.endsWith('/offices') ? 'Caja' : 'Proceso QA'
                    for (const term of ['QA-no-coincide-'+Date.now(),positive,'']) {
                        await input.fill(term,{timeout:6000})
                        const [response] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===url && r.request().resourceType()==='xhr',{timeout:15000}),
                            input.press('Enter')
                        ])
                        assert.equal(response.status(),200)
                        assert.equal(new URL(response.url()).searchParams.get('name') || '',term)
                        const {data} = await response.json()
                        assert.ok(Array.isArray(data))
                        await settle()
                        if (term === positive) assert.deepEqual(data.map(row=>row.name),[positive])
                        else if (term) assert.equal(data.length,0)
                        else {
                            assert.ok(data.some(row=>row.name===positive))
                            rows = data.length
                        }
                        for (const row of data) assert.ok(await frame.locator('tbody tr').filter({hasText:row.name}).count())
                    }
                    return {action:'filtrar',endpoint:url,method:'GET',rows,positive}
                }
                if (url === '/account' || url === '/account/format') {
                    const endpoint = url + '/download'
                    const month = await frame.locator('.el-date-editor input:visible').first().inputValue({timeout:6000})
                    assert.match(month,/^\d{2}\/\d{4}$/)
                    const formats = url === '/account'
                        ? {concar:'CONCAR',concar_simple:'CONCAR SIMPLE',siscont:'SISCONT',siscont_excel:'SISCONT EXCEL',
                            foxcont:'FOXCONT',contasis:'CONTASIS',adsoft:'ADSOFT',sumerius:'SUMERIUS',ejb_excel:'EJB EXCEL'}
                        : {sale:'Venta',purchase:'Compra','garage-gll':'Venta (Grifo)'}
                    const verified = []
                    for (const [type,label] of Object.entries(formats)) {
                        await frame.locator('.el-select:visible input').first().click({timeout:5000})
                        await frame.locator('.el-select-dropdown:visible').getByText(label,{exact:true}).click({timeout:5000})
                        const [file,response] = await Promise.all([
                            page.waitForEvent('download',{timeout:20000}),
                            page.waitForResponse(r=>new URL(r.url()).pathname===endpoint,{timeout:20000}),
                            frame.locator('button:visible').filter({hasText:'Generar'}).first().click({timeout:5000})
                        ])
                        assert.equal(response.status(),200)
                        const params = new URL(response.url()).searchParams
                        assert.equal(params.get('month'),month.split('/').reverse().join('-'))
                        assert.equal(params.get('type'),type)
                        const path = await file.path()
                        if (type === 'siscont') {
                            assert.ok(file.suggestedFilename().endsWith('.txt'))
                            assert.ok(fs.statSync(path).size > 0)
                        } else {
                            assert.ok(file.suggestedFilename().endsWith('.xlsx'))
                            const xml = execFileSync('unzip',['-p',path,'xl/worksheets/sheet1.xml','xl/sharedStrings.xml'],{encoding:'utf8'})
                            assert.ok(xml.includes('<worksheet'))
                            if (type === 'sale' || type === 'concar') assert.ok(xml.includes('FF01') && xml.includes('232'))
                        }
                        await file.delete()
                        verified.push(type)
                        console.log('ACCOUNT',type,'OK')
                    }
                    return {endpoint,method:'GET',action:'exportar',verified}
                }
                if (url === '/account/summary-report') {
                    const endpoint = url + '/records'
                    const dates = frame.locator('.el-date-editor input:visible')
                    const year = new Intl.DateTimeFormat('en',{year:'numeric',timeZone:'America/Caracas'}).format(new Date())
                    for (const [index,value] of ['01/01/'+year,'31/12/'+year].entries()) {
                        await dates.nth(index).fill(value,{timeout:5000})
                        await dates.nth(index).press('Enter')
                    }
                    const [response] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname===endpoint,{timeout:18000}),
                        frame.locator('button.submit:visible').filter({hasText:'Buscar'}).click({timeout:5000})
                    ])
                    assert.equal(response.status(),200)
                    assert.deepEqual(Object.fromEntries(new URL(response.url()).searchParams),
                        {date_start:year+'-01-01',date_end:year+'-12-31'})
                    const body = await response.json()
                    await settle()
                    let rows = 0
                    for (const key of ['accepted_documents','voided_documents']) {
                        assert.ok(Array.isArray(body[key]))
                        assert.ok(Number.isFinite(body['totals_'+key].general_total))
                        for (const row of body[key]) {
                            const result = frame.locator('tbody tr:visible').filter({hasText:row.series}).filter({hasText:row.total})
                            assert.ok(await result.count())
                        }
                        rows += body[key].length
                    }
                    assert.equal(body.totals_accepted_documents.general_total,232)
                    const [file] = await Promise.all([
                        page.waitForEvent('download',{timeout:20000}),
                        frame.locator('button.submit:visible').filter({hasText:'Excel'}).click({timeout:5000})
                    ])
                    assert.equal(file.suggestedFilename(),'Reporte_Resumido_Ventas.xlsx')
                    const path = await file.path()
                    const xml = execFileSync('unzip',['-p',path,'xl/worksheets/sheet1.xml','xl/sharedStrings.xml'],{encoding:'utf8'})
                    assert.ok(xml.includes(body.accepted_documents[0].series))
                    assert.ok(xml.includes('232'))
                    await file.delete()
                    return {endpoint,method:'GET',action:'buscar',rows,excel:true}
                }
                if (url === '/dashboard/sales-by-product') {
                    const endpoint = '/dashboard/data_aditional'
                    const control = frame.locator('label.el-checkbox:visible').filter({hasText:'Ordenar por movimientos'})
                    const table = frame.locator('.table-responsive:visible table').filter({hasText:'Movimientos'}).locator('tbody tr')
                    const before = await table.allInnerTexts()
                    for (const enabled of [true,false]) {
                        const [response] = await Promise.all([
                            page.waitForResponse(r=>r.request().method()==='POST' && new URL(r.url()).pathname===endpoint,{timeout:18000}),
                            control.click({timeout:6000})
                        ])
                        assert.equal(response.status(),200)
                        assert.equal(response.request().postDataJSON().enabled_move_item,enabled)
                        const {data: {items_by_sales: {data}}} = await response.json()
                        await settle()
                        assert.equal(await table.count(),data.length)
                        assert.equal(await control.locator('input').isChecked(),enabled)
                        for (const [i,row] of data.entries()) {
                            const cells = await table.nth(i).locator('td').allInnerTexts()
                            assert.equal(cells[2],row.description)
                            assert.equal(cells[3],String(row.move_quantity))
                            assert.equal(cells[4],String(row.total))
                            if (enabled && i) assert.ok(Number(data[i-1].move_quantity)>=Number(row.move_quantity))
                        }
                    }
                    assert.deepEqual(await table.allInnerTexts(),before)
                    return {endpoint,method:'POST',action:'movimientos',rows:before.length}
                }
                if (url === '/reports/inventory') {
                    const endpoint = '/inventory/report/records'
                    let warehouse
                    const choose = async (placeholder, option, filter) => {
                        await frame.locator('input[placeholder="'+placeholder+'"]:visible').first().click({timeout:6000})
                        const entry = frame.locator('.el-select-dropdown:visible .el-select-dropdown__item').filter({hasText:option}).first()
                        await entry.waitFor({timeout:5000})
                        const text = (await entry.innerText()).trim()
                        const [response] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===endpoint,{timeout:18000}),
                            entry.click({timeout:5000})
                        ])
                        assert.equal(response.status(),200)
                        const params = new URL(response.url()).searchParams
                        assert.equal(params.get('filter'),filter)
                        if (!warehouse) warehouse = {name:text,id:params.get('warehouse_id')}
                        assert.match(warehouse.id,/^[1-9]\d*$/)
                        assert.equal(params.get('warehouse_id'),warehouse.id)
                        const {data,meta} = await response.json()
                        assert.ok(Array.isArray(data) && meta.total >= data.length)
                        assert.ok(data.every(row=>row.warehouse_name===warehouse.name && (filter!=='06' || Number(row.stock)>0)))
                        await settle()
                        assert.equal(await frame.locator('.card-body table tbody tr:visible').count(),data.length)
                        return data.length
                    }
                    const rows = await choose('Seleccionar almacén',/^(?!Todos$).+/, '01')
                    const positive = await choose('Seleccionar filtro',/^Stock > 0$/, '06')
                    assert.equal(await choose('Seleccionar filtro',/^Todos$/, '01'),rows)
                    return {endpoint,method:'GET',rows,positive,action:'inventario'}
                }
                if (url === '/reports/download-tray') {
                    const endpoint = url + '/records'
                    const checkTray = async () => {
                        const table = frame.locator('.table-responsive tbody tr')
                        assert.equal(await table.count(),1)
                        assert.match(await table.first().innerText(),/IN_PROCESS/)
                        assert.equal(await frame.locator('.el-pagination .btn-next:disabled, .el-pagination .btn-prev:disabled').count(),2)
                    }
                    await checkTray()
                    const old = await page.locator('iframe[title=SAB]').elementHandle()
                    const [loaded] = await Promise.all([
                        page.waitForResponse(r=>new URL(r.url()).pathname===endpoint,{timeout:25000}),
                        frame.locator('body').evaluate((body,path)=>body.ownerDocument.defaultView.location.assign(path),url),
                        transitionDone(old,url,20000)
                    ])
                    assert.equal(loaded.status(),200)
                    const {data,meta} = await loaded.json()
                    assert.equal(meta.total,1)
                    assert.deepEqual(data.map(d=>d.module),['Bandeja QA propia'])
                    await settle()
                    await checkTray()
                    return {endpoint,method:loaded.request().method(),rows:data.length,action:'bandeja'}
                }
                const resource = {'/reports/purchases/general_items':'/reports/general-items','/reports/purchases/items':'/reports/items','/reports/guides/general-items':'/reports/guides'}
                const consistency = url === '/reports/consistency-documents'
                const endpoint = (resource[url] || url) + (consistency ? '/lists' : '/records')
                const search = frame.locator('button:visible').filter({hasText:/^\s*(Buscar|Consultar)\s*$/i}).first()
                const toggle = frame.locator('button.btn-show-filter:visible').first()
                if (!await search.count() && await toggle.count()) await toggle.click({timeout:8000})
                if (url === '/reports/kardex') {
                    await search.click({timeout:5000})
                    await frame.getByText('El producto es obligatorio',{exact:true}).first().waitFor({timeout:5000})
                    await frame.locator('input[placeholder="Ingresar nombre del producto"]:visible').first().click({timeout:5000})
                    await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item').filter({hasText:/MOCK-PRODUCTO/}).first().click({timeout:5000})
                    await settle()
                }
                const customer = /^\/reports\/(customers|order-notes-general|order-notes-consolidated)$/.test(url)
                if (customer || ['/reports/items','/reports/purchases/items','/reports/extra-general-items/items'].includes(url)) {
                    const placeholder = customer ? 'Nombre o número de documento' : 'Código interno o nombre'
                    const field = frame.locator('input[placeholder="'+placeholder+'"]:visible').first()
                    await field.click({timeout:5000})
                    if (!customer) await field.fill('MOCK-PRODUCTO')
                    await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item').filter({
                        hasText: customer ? /MOCK-CLIENTE/ : /MOCK-PRODUCTO/
                    }).first().click({timeout:5000})
                    await settle()
                }
                const unpaid = url==='/finances/unpaid'
                let action
                if (unpaid) {
                    await frame.getByRole('button',{name:/Mostrar columnas/}).first().hover({timeout:5000})
                    await frame.locator('.el-dropdown-menu:visible label').filter({hasText:/Estado/}).first().click({timeout:5000})
                    await frame.locator('button.btn-show-filter:visible').first().hover()
                    await frame.locator('.el-dropdown-menu:visible').first().waitFor({state:'hidden',timeout:5000})
                    const choice = frame.locator('input[placeholder="Seleccionar estado"]:visible').first()
                    await choice.click({timeout:5000})
                    action = frame.locator('.el-select-dropdown:visible .el-select-dropdown__item').filter({hasText:'Vigente'}).first()
                } else {
                    action = search
                }
                await action.waitFor({timeout:5000})
                const [response] = await Promise.all([
                    page.waitForResponse(r=>new URL(r.url()).pathname===endpoint,{timeout:18000}),
                    action.click({timeout:5000})
                ])
                assert.equal(response.status(),200)
                assert.match(response.headers()['cache-control'],/no-store/)
                if (url === '/reports/purchases/general_items') assert.equal(new URL(response.url()).searchParams.get('type'),'purchase')
                if (unpaid) assert.equal(new URL(response.url()).searchParams.get('estado'),'vigente')
                const result = await response.json()
                if (consistency) {
                    assert.equal(response.request().method(),'POST')
                    assert.ok(Array.isArray(result))
                    await settle()
                    const rendered = frame.locator('.el-table__body-wrapper tbody tr')
                    assert.equal(await rendered.count(),result.length)
                    if (result.length) assert.equal((await rendered.first().locator('td').first().innerText()).trim(),String(result[0].serie.number))
                    return {endpoint,method:'POST',rows:result.length,action:'buscar'}
                }
                if (url === '/reports/massive-downloads') {
                    const form = JSON.parse(new URL(response.url()).searchParams.get('form'))
                    assert.ok(form.document_types.includes('01'))
                    assert.ok(Number.isSafeInteger(result.total) && result.total >= 0)
                    await frame.getByText('Se encontraron '+result.total+' documento(s)',{exact:true}).waitFor({timeout:5000})
                    return {endpoint,method:response.request().method(),rows:result.total,action:'contar'}
                }
                const rows = result.data ?? result.records
                assert.ok(Array.isArray(rows),'Formato inesperado '+Object.keys(result).join(','))
                await settle()
                const lengths = await frame.locator('#main-wrapper').evaluate(el=>{
                    const counts = []
                    const visit = vm => {
                        if (Array.isArray(vm.records)) counts.push(vm.records.length)
                        for (const child of vm.$children) visit(child)
                    }
                    visit(el.__vue__)
                    return counts
                })
                assert.ok(lengths.includes(rows.length),'La vista no recibió las filas '+rows.length+' ('+lengths+')')
                return {endpoint,method:response.request().method(),rows:rows.length,action:unpaid ? 'vigente':'buscar'}
            }
            const numberFilter = async url => {
                const toggle = frame.locator('.btn-show-filter:visible').first()
                const notes = url === '/sale-notes'
                const input = frame.locator(notes ? 'input[placeholder="Número"]:visible'
                    : '.form-group:has(label:text-is("Número")) input[placeholder="Ingresar"]:visible').first()
                const submit = notes ? frame.locator('button:visible:has(i.fa-search)').first()
                    : frame.locator('button.submit:visible').filter({hasText:/^\s*Buscar\s*$/}).first()
                const endpoint = url+'/records'
                const state = () => toggle.evaluate(el=>{
                    for (let node=el;node;node=node.parentElement) {
                        const vm=node.__vue__
                        if (Array.isArray(vm?.records)) return {rows:vm.records.length,rendered:node.querySelectorAll('table tbody tr').length}
                    }
                })
                const before = await state()
                assert.ok(before)
                for (const number of ['987654321','']) {
                    if (!await input.count()) await toggle.click({timeout:5000})
                    await input.fill(number,{timeout:5000})
                    const [response] = await Promise.all([
                        page.waitForResponse(r=>{
                            const target = new URL(r.url())
                            return target.pathname===endpoint && (target.searchParams.get('number')||'')===number
                        },{timeout:18000}),
                        submit.click({timeout:5000})
                    ])
                    assert.equal(response.status(),200)
                    assert.match(response.headers()['cache-control'],/no-store/)
                    const result = await response.json()
                    await settle()
                    const after = await state()
                    assert.equal(after.rows,number ? 0 : before.rows)
                    assert.equal(result.data.length,after.rows)
                    if (!number) assert.equal(after.rendered,before.rendered)
                }
                if (url === '/documents') {
                    const [response] = await Promise.all([
                        page.waitForResponse(r=>/^\/documents\/record\/\d+$/.test(new URL(r.url()).pathname),{timeout:15000}),
                        frame.locator('[aria-label^="Ver detalle del comprobante"]:visible').first().click({timeout:6000})
                    ])
                    assert.equal(response.status(),200)
                    assert.match(response.headers()['cache-control'],/no-store/)
                    const data = await response.json()
                    const record = data.data ?? data
                    assert.ok(record.items.length)
                    await settle()
                    const drawer = frame.locator('.document-detail-drawer:visible')
                    await drawer.getByText('Detalle del comprobante',{exact:true}).waitFor({timeout:5000})
                    assert.ok((await drawer.innerText()).includes(record.items[0].description || record.items[0].item.description))
                    const received = page.waitForEvent('download',{timeout:30000})
                    await drawer.getByRole('button',{name:'PDF',exact:true}).click({timeout:6000})
                    const download = await received
                    assert.match(download.suggestedFilename(), /[.]pdf$/i)
                    assert.match(execFileSync('pdfinfo',[await download.path()],{encoding:'utf8',env:{...process.env,LC_ALL:'C'}}),/Pages:\s+[1-9]/)
                    await drawer.locator('[aria-label="Cerrar panel"]').click()
                    await drawer.waitFor({state:'hidden',timeout:5000})
                    return {endpoint,column:'number',rows:before.rows,detail:'/documents/record/'+record.id,pdf:true}
                }
                return {endpoint,column:'number',rows:before.rows}
            }
            const testFilter = async url => {
                if (['/documents','/dispatches','/sale-notes'].includes(url)) return numberFilter(url)
                const button = frame.locator('.filter-container .btn-show-filter:visible').first()
                if (!await button.count()) return 'sin botón común'
                const container = button.locator('xpath=ancestor::div[contains(@class,"filter-container")][1]')
                const table = container.locator('../..')
                const input = container.locator('input[placeholder="Buscar"]:visible:not([readonly]), input[placeholder="Nombre del cliente"]:visible').first()
                if (!await input.count()) await button.click({timeout:12000})
                if (!await input.count()) return 'sin campo común'
                const state = () => table.evaluate(el=>{
                    const vm = el.__vue__
                    return {resource:vm?.resource,column:vm?.search?.column,rows:vm?.records?.length,
                        rendered:el.querySelectorAll('table.table > tbody > tr').length}
                })
                if (['/suscription/plans','/suscription/payments'].includes(url)) {
                    await container.locator('.el-select').first().click()
                    await frame.locator('.el-select-dropdown:visible .el-select-dropdown__item').filter({hasText:/^Nombre$/}).first().click({timeout:8000})
                    await settle()
                }
                const before = await state()
                if (!before.resource || !before.column || !Number.isInteger(before.rows)) return 'otra tabla'
                const date = await input.evaluate(el=>!!el.closest('.el-date-editor'))
                const post = calls.some(([m,p,c])=>m==='POST' && p==='/suscription/'+before.resource+'/records' && c===200)
                const method = post ? 'POST' : 'GET'
                const endpoint = (post ? '/suscription/' : '/')+before.resource+'/records'
                if (!calls.some(([m,p,c])=>m===method && p===endpoint && c===200)) return 'sin consulta inicial'
                const needle = date ? '2001-01-03' : /number|^id$|_id$|quantity|amount|total/.test(before.column) ? '987654321' : 'SABQA987654321'
                const search = async value => {
                    await input.fill(value,{timeout:4000})
                    if (date) await input.press('Tab')
                    if (url==='/suscription/payment_receipt') await container.locator('button:has(.fa-search)').click({timeout:5000})
                }
                const positive = process.env.SAB_PURCHASE_DRAFT && url==='/fixed-asset/items' ? 'ACTIVO QA ORIGINAL' : null
                for (const value of positive ? [needle,positive,''] : [needle,'']) {
                    const [response] = await Promise.all([
                        page.waitForResponse(r=>{
                            const target = new URL(r.url())
                            if (target.pathname!==endpoint || r.request().method()!==method) return false
                            const params = post ? r.request().postDataJSON() : Object.fromEntries(target.searchParams)
                            return (params.value||'')===value && params.column===before.column
                        },{timeout:12000}),
                        search(value)
                    ])
                    assert.equal(response.status(),200)
                    assert.match(response.headers()['cache-control'],/no-store/)
                    const result = await response.json()
                    await settle()
                    const after = await state()
                    assert.equal(after.rows,value===needle ? 0 : value ? 1 : before.rows)
                    assert.equal(result.data.length,after.rows)
                    if (value===positive) {
                        assert.equal(result.data[0].name,positive)
                        assert.equal(after.rendered,1)
                    } else if (value) assert.ok(after.rendered<=1)
                    else assert.equal(after.rendered,before.rendered)
                    assert.equal(await input.inputValue(),value)
                }
                return {endpoint,column:before.column,rows:before.rows,method,...(positive ? {positive:true} : {})}
            }
            for (const [url,,,,layout] of paths) {
                assert.match(url, /^\/[a-zA-Z0-9_/?=.-]+$/)
                assert.ok(!url.startsWith('//'))
                errors.length = calls.length = 0
                let visible = '', filter, query, toggle, directory
                try {
                    const previous = await page.locator('iframe[title=SAB]').elementHandle()
                    await frame.locator('body').evaluate((body,path) => body.ownerDocument.defaultView.location.assign(path), url)
                    await transitionDone(previous,url)
                    const current = await page.locator('iframe[title=SAB]').elementHandle()
                    const shellUsed = await current.evaluate((next,previous)=>next===previous,previous)
                    console.log('PWA_NAV',JSON.stringify({url,mode:shellUsed?'local':'original'}))
                    if (layout && standalone[url]) assert.ok(shellUsed, 'La ruta debe mantener el marco de SAB')
                    if (layout && !standalone[url]) {
                        await frame.locator('html.tenant-app-layout').waitFor()
                        await frame.locator('#sidebar-left').waitFor()
                    } else {
                        assert.ok(standalone[url], 'Falta selector para la pantalla')
                        if (url === '/lista' && process.env.SAB_CAPTURE) {
                            await frame.locator('h1.title').waitFor({state:'attached'})
                            await settle()
                            console.log('Carta', await frame.locator('h1.title').evaluate(e => [e.innerText, getComputedStyle(e).display, e.getBoundingClientRect().toJSON()]))
                            await page.screenshot({path:path.join(process.env.SAB_CAPTURE,'carta.png')})
                        }
                        const view = url === '/live-app' && shellUsed ? frame.frameLocator('iframe[title=LiveApp]') : frame
                        await view.locator(standalone[url]).first().waitFor()
                    }
                    if (url === '/live-app') {
                        const input = (shellUsed ? frame.frameLocator('iframe[title=LiveApp]') : frame).locator(standalone[url]).first()
                        await input.fill('prueba@example.test')
                        assert.equal(await input.inputValue(), 'prueba@example.test')
                    }
                    if (!['/live-app', '/lista'].includes(url)) await frame.locator('html').evaluate(node => new Promise((resolve,reject) => {
                        const deadline = Date.now() + 30000
                        const check = () => {
                            const root = node.ownerDocument.querySelector('#main-wrapper')
                            if (root?.__vue__?._isMounted) resolve()
                            else if (Date.now() >= deadline) reject(Error('Vue no montado'))
                            else setTimeout(check,100)
                        }
                        check()
                    }))
                    lastActivity = Date.now()
                    await settle()
                    assert.ok(calls.some(([method,path,status]) => method === 'GET' && path === url.split('?')[0] && status === 200))
                    if (url.startsWith('/items/show-item-detail/')) {
                        assert.ok(await frame.locator('.invoice [dusk="description"] input, .invoice input[dusk="description"]').first().inputValue())
                    }
                    const visibleRoot = url === '/live-app' && shellUsed ? frame.frameLocator('iframe[title=LiveApp]') : frame
                    visible = await visibleRoot.locator(['/live-app','/lista'].includes(url) ? 'body' : '#main-wrapper').evaluate(root => {
                        const clone = root.cloneNode(true)
                        clone.querySelectorAll('header,script,style,.header,.el-dialog__wrapper').forEach(el => el.remove())
                        return clone.textContent.replace(/\s+/g,' ').trim()
                    })
                    if (!visible.trim()) errors.push('Contenido vacío')
                    if (process.env.SAB_DIRECTORY_TEST && !errors.length) directory = await testDirectory(url)
                    if (process.env.SAB_SWITCH_TEST && !errors.length) toggle = await testSwitch(url)
                    if (process.env.SAB_FILTERS && !errors.length) filter = await testFilter(url)
                    if (process.env.SAB_QUERY_TEST && !errors.length) query = await testQuery(url)
                } catch (e) {
                    if (process.env.SAB_QUERY_TEST || process.env.SAB_SWITCH_TEST || process.env.SAB_DIRECTORY_TEST) console.error(e.message.slice(0,850))
                    errors.push(e.message.split('\n')[0])
                }
                if (errors.length) failed.push(url)
                console.log('SWEEP', JSON.stringify({url,visible:visible.trim().slice(0,100),errors,calls,filter,query,toggle,directory}))
            }
            if (!await frame.locator('#logout-form').count()) {
                await frame.locator('body').evaluate(body => body.ownerDocument.defaultView.location.assign('/dashboard'))
                await frame.locator('#sidebar-left').waitFor()
            }
            await frame.locator('#logout-form').first().evaluate(form => form.submit())
            await page.locator('#company:enabled').waitFor()
            assert.deepEqual(failed, [], 'Vistas con incidencias en Chrome')
            return
        }
        const storage = () => page.evaluate(() => ({local: {...localStorage}, session: {...sessionStorage}}))
        const empty = {local: {}, session: {}}
        let baselineStorage = empty
        if (!process.env.SAB_BRANDS_ONLY) {
            const web = await ordinary.newPage()
            const compare = async (name, selector) => {
                const target = origin + '/' + name
                const result = await web.goto(target, {waitUntil:'domcontentloaded'})
                assert.equal(result.status(),200)
                assert.equal(web.url(),target)
                await Promise.all([frame.locator(selector).first().waitFor(), web.locator(selector).first().waitFor()])
                const state = root => root.locator('html').evaluate(async html => {
                    await html.ownerDocument.fonts.ready
                    const links = [...html.querySelectorAll('.nav-main-mobile a[href]')].map(a=>a.getAttribute('href'))
                    const style = [...html.querySelectorAll('link[rel=stylesheet]')].map(a=>a.href)
                    return {links,style}
                })
                if (name === 'items') {
                    await Promise.all([frame, web].map(root => root.locator('.items .el-loading-mask:visible').first().waitFor({state:'hidden',timeout:30000})))
                }
                lastActivity = Date.now()
                await settle()
                const baseline = await state(web)
                assert.ok(baseline.links.length > 10 && baseline.style.length > 0)
                assert.deepEqual(await state(frame),baseline)
                if (process.env.SAB_CAPTURE) {
                    const capture = (tab, prefix) => tab.screenshot({animations:'disabled', path:path.join(process.env.SAB_CAPTURE,prefix+'-'+name+'.png')})
                    await Promise.all([capture(page,'original'),capture(web,'web')])
                }
                console.log('Mismo menú y estilos',name,baseline.links.length,baseline.style.length)
            }
            await compare('dashboard','.wg-grid')
            assert.deepEqual(await storage(), empty)
            const product = '/ecommerce/item/2/mock-producto-venezuela'
            const [popup, initial] = await Promise.all([
                context.waitForEvent('page'),
                context.waitForEvent('request', req => req.url() === origin + product),
                frame.locator('body').evaluate((el, path) => { el.ownerDocument.defaultView.open(path, '_blank') }, product),
            ])
            const portalHeaders = await initial.allHeaders()
            assert.equal(portalHeaders['x-sab-grant'], undefined)
            assert.equal(portalHeaders['x-sab-pwa'], undefined)
            await popup.locator('.product-single-container .product-title').waitFor()
            assert.equal(await popup.evaluate(() => window.opener === null), true)
            await settle()
            await popup.close()
            baselineStorage = await storage()
            console.log('Claves del portal público', Object.keys(baselineStorage.local))
            assert.deepEqual(baselineStorage.session, {})
            for (const [key, value] of Object.entries(baselineStorage.local)) {
                assert.equal(key, 'products_cart')
                assert.deepEqual(JSON.parse(value), [])
            }
            console.log('Ficha pública abierta en ventana separada sin autorización de empleado')
            await frame.locator('a[href="https://piloto.benahia.com/items"], a[href="/items"]').first().evaluate(a => a.click())
            await compare('items','.items tbody tr td')
            await web.goto('about:blank')
            await frame.locator('button.dropdown-toggle').filter({hasText:'Exportar'}).first().click()
            await frame.locator('.dropdown-item:visible').filter({hasText:/^Productos$/}).first().click()
            const file = page.waitForEvent('download')
            await frame.locator('.el-dialog:visible').filter({hasText:'Exportar Productos'}).locator('button[type=submit]').click()
            const workbook = await file
            assert.equal(workbook.suggestedFilename(), 'Reporte_Items.xlsx')
            const workbookPath = await workbook.path()
            assert.equal(fs.readFileSync(workbookPath).subarray(0,2).toString(), 'PK')
            assert.ok(execFileSync('unzip',['-Z1',workbookPath],{encoding:'utf8'}).includes('xl/workbook.xml'))
            await workbook.delete()
            console.log('Exportación XLSX de Productos verificada')
            await settle()
        }
        await ordinary.close()
        await frame.locator('a[href="https://piloto.benahia.com/brands"], a[href="/brands"]').first().evaluate(a => a.click())
        await frame.locator('.page-header .breadcrumbs').filter({hasText:'Marcas'}).waitFor()
        await settle()
        await frame.locator('.page-header button').filter({hasText:'Nuevo'}).first().click()
        const dialog = frame.locator('.el-dialog:visible').filter({hasText:/marca/i})
        const saveBrand = async name => {
            await dialog.locator('input').first().fill(name)
            const saved = page.waitForResponse(r => r.url() === origin+'/sab-ui/marcas/guardar')
            await dialog.locator('button[type=submit]').click()
            const response = await saved
            assert.equal(response.status(),200)
            assert.equal((await response.json()).success,true)
            await dialog.waitFor({state:'hidden'})
            const row = frame.locator('tbody tr').filter({hasText:name})
            await row.waitFor()
            return row
        }
        const brand = 'SAB QA ' + Date.now()
        const created = await saveBrand(brand)
        await created.locator('[title="Editar"]').click()
        await dialog.locator('input').first().evaluate(input => new Promise((resolve,reject) => {
            const limit = Date.now()+15000
            const ready = () => input.value ? resolve() : Date.now() >= limit ? reject(Error('Marca no cargada')) : setTimeout(ready,100)
            ready()
        }))
        assert.equal(await dialog.locator('input').first().inputValue(),brand)
        const edited = await saveBrand('EDITADA '+brand)
        await edited.locator('[title="Eliminar"]').click()
        await frame.locator('.el-message-box:visible .el-button--primary').click()
        await edited.waitFor({state:'detached'})
        await settle()
        assert.equal(calls.filter(([m,p,c]) => m === 'POST' && p === '/sab-ui/marcas/guardar' && c === 200).length,2)
        assert.ok(calls.some(([m,p,c]) => m === 'DELETE' && p.startsWith('/sab-ui/marcas/') && c === 200))
        console.log('Marca creada, editada y eliminada en la interfaz original')
        if (process.env.SAB_HOTELS) {
            for (const [area, catalog] of [['floors','pisos'], ['categories','categorias'], ['rates','tarifas']]) {
                const path = '/hotels/' + area
                const prefix = '/sab-ui/hotel-' + catalog + '/'
                const previous = await page.locator('iframe[title=SAB]').elementHandle()
                await frame.locator('body').evaluate((el,p) => el.ownerDocument.defaultView.location.assign(p),path)
                await transitionDone(previous,path)
                await frame.locator('.page-header button').filter({hasText:'Nuevo'}).first().click()
                const popup = frame.locator('.el-dialog:visible:has(#description)')
                const name = 'QA4 ' + Date.now()
                const save = async (method, title) => {
                    await popup.locator('#description').fill(title)
                    const result = page.waitForResponse(r => r.url().startsWith(origin + prefix) && r.request().method() === method)
                    await popup.locator('button').filter({hasText:'Guardar'}).click()
                    const response = await result
                    assert.equal(response.status(), 200)
                    const data = await response.json()
                    assert.equal(data.data.description, title)
                    await popup.waitFor({state:'hidden'})
                    const row = frame.locator('tbody tr').filter({hasText:title}).first()
                    await row.waitFor()
                    return row
                }
                const added = await save('POST', name)
                const procedure = ['tramites-acciones','tramites-documentos'].includes(catalog)
                if (procedure) {
                    const filter = frame.locator('input[placeholder="Filtrar por nombre"]:visible')
                    for (const term of [name+'-missing',name,'']) {
                        await filter.fill(term)
                        const [response] = await Promise.all([
                            page.waitForResponse(r=>new URL(r.url()).pathname===path && r.request().resourceType()==='xhr',{timeout:12000}),
                            filter.press('Enter')
                        ])
                        assert.equal(response.status(),200)
                        const {data} = await response.json()
                        assert.ok(Array.isArray(data))
                        assert.equal(data.some(row=>row.name===name),!term || term===name)
                        await added.waitFor({state:term && term!==name ? 'detached' : 'visible',timeout:5000})
                    }
                }
                await added.locator(procedure ? 'button.el-button--success' : 'button.btn-info').click()
                const editedRow = await save('PUT', name + ' B')
                const deleted = page.waitForResponse(r => r.url().startsWith(origin + prefix) && r.request().method() === 'DELETE')
                await editedRow.locator('button.btn-danger').click()
                await frame.locator('.el-message-box:visible .el-button--primary').click()
                assert.equal((await (await deleted).json()).success, true)
                await editedRow.waitFor({state:'detached'})
                await settle()
                console.log('Hotel verificado', path)
            }
        }
        const out = page.waitForResponse(r => r.url() === origin+'/sab-ui/logout')
        await frame.locator('#logout-form').first().evaluate(form => form.submit())
        assert.equal((await out).status(),204)
        await page.locator('#company:enabled').waitFor()
        assert.equal(await page.locator('iframe').count(),0)
        await signIn()
        await frame.locator('#sidebar-left').waitFor()
        await frame.locator('.wg-grid').waitFor()
        await settle()
        disconnected = true
        await context.setOffline(true)
        await page.locator('#company').waitFor()
        assert.equal(await page.locator('iframe').count(),0)
        assert.deepEqual(await storage(), baselineStorage)
        const cached = await page.evaluate(async () => {
            const names = (await caches.keys()).filter(key => key.startsWith('sab-pwa-ui-'))
            if (names.length !== 1) throw Error('Cantidad de cachés inesperada')
            return (await (await caches.open(names[0])).keys()).map(r => new URL(r.url).pathname)
        })
        const privatePaths = cached.filter(path => !path.startsWith('/build/'))
        assert.deepEqual(privatePaths.sort(), Object.keys(assets).sort())
        for (const path of cached.filter(path => path.startsWith('/build/'))) {
            assert.match(path, /^\/build\/assets\/[a-zA-Z0-9_.-]+-[a-f0-9]{8,}\.(js|css|woff2?|ttf)$/)
        }
        assert.ok((await page.reload()).fromServiceWorker())
        await page.locator('#company').waitFor()
        assert.equal(await page.locator('iframe').count(), 0)
        assert.deepEqual(errors, [])
        console.log('OK', browser.version())
    } finally {
        await browser.close()
    }
}
run().catch(error => { console.error(error); process.exitCode=1 })
