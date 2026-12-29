import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import vm from 'node:vm'
import { catalogPath, portalPath, reportDownload } from '../../resources/js/sab-pwa/tenant.mjs'
import { company, currentCompany } from '../../resources/js/sab-pwa/company.mjs'

test('La empresa es una sola etiqueta y el origen pertenece al tenant', () => {
    assert.equal(company(' Empresa-1 '), 'empresa-1')
    assert.equal(currentCompany('uno.benahia.com'), 'uno')
    assert.equal(currentCompany('uno.localhost'), 'uno')
    assert.equal(currentCompany('a.sab19.localhost'), 'a')
    assert.equal(currentCompany('b.sab19.localhost'), 'b')
    assert.equal(currentCompany('sab19.localhost'), '')
    assert.equal(currentCompany('a.sab19.localhost.example'), '')
    for (const bad of ['', 'admin', 'www', '-uno', 'uno-', 'a'.repeat(64), 'a.b', 'a/b', 'a@b', 'a:80', 'https://a']) {
        assert.equal(company(bad), '')
    }
    for (const host of ['benahia.com', 'uno.benahia.com.example', 'a.b.benahia.com', 'localhost', 'admin.localhost', 'uno.localhost.example', 'a.b.localhost']) {
        assert.equal(currentCompany(host), '')
    }
})

function worker(fail = false) {
    const events = {}
    const removed = []
    const stored = new Map()
    const cache = { put: async (key, response) => stored.set(key, response), match: key => stored.get(key) }
    const self = {
        location: { origin: 'https://uno.benahia.com' },
        clients: { claim: async () => {} },
        addEventListener: (name, handler) => { events[name] = handler },
    }
    const assets = { '/sab-pwa/index.html': 'html-integrity', '/sab-pwa/assets/app.js': 'js-integrity' }
    const modules = { '/build/assets/modulo-abcdef01.js': 'js-integrity' }
    const source = readFileSync('resources/js/sab-pwa/worker.js', 'utf8')
        .replace('__VERSION__', 'new').replace('__ASSETS__', JSON.stringify(assets)).replace('__MODULES__', JSON.stringify(modules))
    vm.runInNewContext(source, {
        self, URL,
        caches: {
            open: async () => cache,
            delete: async key => removed.push(key),
            keys: async () => ['sab-pwa-ui-old', 'sab-pwa-ui-new', 'pos', 'mozo', 'workbox-precache'],
        },
        fetch: async (path, options) => {
            assert.equal(options.credentials, 'omit')
            assert.equal(options.redirect, 'error')
            assert.equal(options.integrity, assets[path] || modules[path])
            if (modules[path]) return { status:200, type:'basic', headers:new Headers(), clone:()=>({path}) }
            return { status: fail && path.endsWith('.js') ? 500 : 200, type: 'basic', path }
        },
    })
    function fire(name, url = '', method = 'GET') {
        let work
        const capture = promise => { work = promise }
        events[name]({ request: { url: new URL(url, self.location.origin).href, method }, waitUntil: capture, respondWith: capture })
        return work
    }
    return { fire, removed, stored }
}

test('Solo sirve la interfaz autorizada y conserva cachés de otros clientes', async () => {
    const { fire, removed, stored } = worker()
    await fire('install')
    await fire('activate')
    assert.deepEqual(removed, ['sab-pwa-ui-old'])
    assert.equal(stored.size, 2)
    const script = '/build/assets/modulo-abcdef01.js'
    await fire('fetch', script)
    assert.ok(stored.has(script))
    assert.equal((await fire('fetch', script)).path, script)
    assert.equal(fire('fetch', '/build/assets/privado-12345678.js'), undefined)
    assert.equal(fire('fetch', script + '?empresa=1'), undefined)
    assert.equal((await fire('fetch', '/sab-pwa/')).path, '/sab-pwa/index.html')
    for (const path of ['/sab-ui/productos', '/sab-ui/contexto', '/sab-ui/login', '/api/login', '/items',
        '/benahiapos/', '/mozo/', '/vendeya/', '/sab-pwa/?private', 'https://otra.benahia.com/sab-pwa/']) {
        assert.equal(fire('fetch', path), undefined)
    }
    assert.equal(fire('fetch', '/sab-pwa/', 'POST'), undefined)
})

test('Una actualización incompleta descarta solo su caché', async () => {
    const { fire, removed } = worker(true)
    await assert.rejects(fire('install'))
    assert.deepEqual(removed, ['sab-pwa-ui-new'])
})

test('La ventana se limita a rutas del tenant y rechaza HTML sin identificar', async () => {
    const source = readFileSync('resources/js/sab-pwa/tenant.mjs', 'utf8')
    const calls = [], failed = []
    const tenant = vm.runInNewContext(source.replaceAll('export function ', 'function ') + '\ntenant', {
        URL, AbortController, setTimeout, clearTimeout, location: {origin:'https://uno.benahia.com'},
        fetch: async (url, options) => {
            calls.push(url.href)
            assert.equal(options.redirect, 'error')
            assert.equal(options.cache, 'no-store')
            assert.equal(options.headers['X-SAB-Grant'], 'temporal')
            return { ok: true, status: 200, headers: new Headers({'Content-Type':'text/html'}) }
        },
    })
    const session = tenant({}, 'temporal', () => assert.fail(), code => failed.push(code))
    for (const url of ['https://otra.benahia.com/items', '/benahiapos/', '/vendeya/', '/mozo/', '/contabilidad/']) {
        await session.open(url)
    }
    assert.deepEqual(calls, [])
    await session.open('/items')
    assert.deepEqual(calls, ['https://uno.benahia.com/items'])
    assert.deepEqual(failed, [200])
    session.close()
})

test('Las operaciones de catálogo usan solo las rutas protegidas correspondientes', () => {
    assert.equal(catalogPath('POST', '/categories'), '/sab-ui/categorias/guardar')
    assert.equal(catalogPath('POST', '/categories/upload'), '/categories/upload')
    for (const [path,slug] of [['actions','acciones'],['documents','documentos']]) {
        const base = '/documentary-procedure/' + path
        assert.equal(catalogPath('POST',base+'/store'),'/sab-ui/tramites-'+slug+'/crear')
        assert.equal(catalogPath('PUT',base+'/7/update'),'/sab-ui/tramites-'+slug+'/7')
        assert.equal(catalogPath('DELETE',base+'/7/delete'),'/sab-ui/tramites-'+slug+'/7')
    }
    assert.equal(catalogPath('POST', '/documentary-procedure/requirements/store'), '/sab-ui/tramites-requisitos/crear')
    assert.equal(catalogPath('PUT', '/documentary-procedure/requirements/update'), '/sab-ui/tramites-requisitos/editar')
    assert.equal(catalogPath('DELETE', '/documentary-procedure/requirements/42/delete'), '/sab-ui/tramites-requisitos/42')
    assert.equal(catalogPath('PUT', '/documentary-procedure/status/4/update'), '/sab-ui/tramites-estados/4')
    for (const path of ['/documentary-procedure/status/0/update','/documentary-procedure/requirements/3/update']) {
        assert.equal(catalogPath('PUT',path),path)
    }
    assert.equal(catalogPath('POST', '/brands'), '/sab-ui/marcas/guardar')
    assert.equal(catalogPath('DELETE', '/brands/123'), '/sab-ui/marcas/123')
    assert.equal(catalogPath('DELETE', '/hotels/categories/4/delete'), '/sab-ui/hotel-categorias/4')
    for (const path of ['/brands/0', '/hotels/categories/4', '/brands/3/delete', '/users/1', '/brands/record/1', '/orders/3']) {
        assert.equal(catalogPath('DELETE', path), path)
    }
    assert.equal(catalogPath('GET', '/brands'), '/brands')
})

test('Los códigos de cobro viajan en la ruta admin protegida, incluso los separadores', () => {
    assert.equal(catalogPath('POST','/payment-method-types/active'), '/sab-ui/payment-method-types/active')
    assert.equal(catalogPath('PUT','/payment-method-types/A%2F'), '/sab-ui/payment-method-types/412f')
    assert.equal(catalogPath('GET','/payment-method-types/record/01'), '/sab-ui/payment-method-types/record/3031')
    assert.throws(() => catalogPath('DELETE','/payment-method-types/abc'))
    assert.equal(catalogPath('POST','/currency_types'), '/sab-ui/monedas/guardar')
})

test('El portal público no recibe la sesión de trabajo y sus rutas de gestión permanecen en SAB', () => {
    for (const path of ['/ecommerce','/ecommerce/account','/ecommerce/item/2/ejemplo','/restaurant/cart','/pedidos']) {
        assert.equal(portalPath(path),true)
    }
    for (const path of ['/ecommerce/configuration','/ecommerce/item-sets','/restaurant/cash','/orders','/users']) {
        assert.equal(portalPath(path),false)
    }
})

test('El hotel conserva el método y el identificador de la vista original', () => {
    for (const [web, catalog] of [['floors','pisos'], ['categories','categorias'], ['rates','tarifas']]) {
        const root = '/hotels/' + web
        assert.equal(catalogPath('POST', root + '/store'), '/sab-ui/hotel-' + catalog + '/crear')
        assert.equal(catalogPath('PUT', root + '/2/update'), '/sab-ui/hotel-' + catalog + '/2')
        assert.equal(catalogPath('POST', root + '/2/update'), root + '/2/update')
        assert.equal(catalogPath('PUT', root + '/0/update'), root + '/0/update')
    }
})

test('Las descargas conservan el formato y solo aceptan informes autorizados', () => {
    assert.equal(reportDownload('/account/summary-report/format/download'), 'Reporte_Resumido_Ventas.xlsx')
    assert.equal(reportDownload('/accounting_ledger/excel/'), 'Libro_Mayor.xlsx')
    assert.equal(reportDownload('/accounting_ledger/excel'), 'Libro_Mayor.xlsx')
    assert.equal(reportDownload('/accounting_ledger/excel/1'), null)
    assert.equal(reportDownload('/account/summary-report/format/download/1'), null)
    assert.equal(reportDownload('/account/download','concar'), 'Reporte_Concar_Ventas.xlsx')
    assert.equal(reportDownload('/account/download','siscont'), 'Reporte_Siscont_Ventas.txt')
    assert.equal(reportDownload('/account/format/download','sale'), 'Reporte_Formato_Ventas.xlsx')
    assert.equal(reportDownload('/account/format/download','purchase'), 'Reporte_Formato_Compras.xlsx')
    assert.equal(reportDownload('/account/format/download','concar'), null)
    assert.equal(reportDownload('/account/download','../other'), null)
    const invoice = '/downloads/document/pdf/0dcd3c65-2e04-4bac-a637-725aeb37716d'
    const opportunity = '/sale-opportunities/print/12345678-1234-1234-1234-123456789abc'
    const contract = opportunity.replace('sale-opportunities', 'contracts')
    const expense = contract.replace('contracts', 'expenses')
    const purchaseOrder = expense.replace('expenses','purchase-orders')
    const purchaseQuote = purchaseOrder.replace('purchase-orders','purchase-quotations')
    assert.equal(reportDownload(purchaseQuote+'/a4'), 'Cotizacion-de-compra.pdf')
    assert.equal(reportDownload(purchaseQuote+'/ticket'),null)
    assert.equal(reportDownload(purchaseOrder+'/a4'),'Orden-de-compra.pdf')
    assert.equal(reportDownload(purchaseOrder+'/ticket'),null)
    const income = expense.replace('expenses', 'finances/income')
    assert.equal(reportDownload(income+'/a4'), 'Ingreso.pdf')
    assert.equal(reportDownload(income+'/ticket'), null)
    assert.equal(reportDownload(expense+'/a4'), 'Gasto.pdf')
    assert.equal(reportDownload(expense.replace('/print/', '/download/')+'/a4'), null)
    assert.equal(reportDownload(expense+'/a5'), null)
    assert.equal(reportDownload(contract+'/a4'), 'Contrato.pdf')
    assert.equal(reportDownload(contract.replace('/print/', '/download/')+'/a4'), 'Contrato.pdf')
    assert.equal(reportDownload(contract), null)
    assert.equal(reportDownload(contract+'/ticket'), null)
    assert.equal(reportDownload('/configurations/preprinted/static'), 'Orden-de-entrega-ejemplo.pdf')
    assert.equal(reportDownload('/configurations/preprinted/..'), null)
    assert.equal(reportDownload('/configurations/preprinted/static/otro'), null)
    assert.equal(reportDownload('/contracts/print/1/a4'), null)
    assert.equal(reportDownload(opportunity+'/a4'), 'Oportunidad.pdf')
    assert.equal(reportDownload(opportunity.replace('/print/', '/download/')), 'Oportunidad.pdf')
    assert.equal(reportDownload(opportunity+'/ticket'), null)
    assert.equal(reportDownload('/sale-opportunities/print/1/a4'), null)
    assert.equal(reportDownload(invoice), 'Factura.pdf')
    assert.equal(reportDownload(invoice+'/a5'), 'Factura.pdf')
    assert.equal(reportDownload(invoice+'/ticket'), null)
    assert.equal(reportDownload(invoice.replace('document','purchase')), null)
    assert.equal(reportDownload('/downloads/document/pdf/1'), null)
    assert.equal(reportDownload('/items/export/'), 'Reporte_Items.xlsx')
    assert.equal(reportDownload('/reports/sales/pdf-simple/'), 'Reporte_Ventas_Simple.pdf')
    assert.equal(reportDownload('/reports/purchases/pdf-simple'), null)
    for (const report of ['sales','purchases','fixed-asset-purchases','quotations','sale-notes']) {
        assert.ok(reportDownload('/reports/' + report + '/pdf/').endsWith('.pdf'))
        assert.ok(reportDownload('/reports/' + report + '/excel').endsWith('.xlsx'))
    }
    for (const path of ['/reports/unknown/pdf', '/reports/purchases/excel/1', '/reports/purchases/records',
        '/reports/purchases/pdf.exe', '/items/export/other', '/mozo/reports/purchases/pdf']) {
        assert.equal(reportDownload(path), null)
    }
})
