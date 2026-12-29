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
const auth = JSON.parse(docker('exec', container, 'cat', fixture[1] + '/browser-cookies.json'))
const origin = 'http://qa-forma-libre.localhost',
    base = 'http://' + networks[0].IPAddress + ':8997'
const rows = JSON.parse(
    execFileSync(
        'python3',
        [
            '-c',
            `
import csv,json
print(json.dumps([[n,r["vista"],r["ruta_ensayo"],r["perfil"]] for n,r in enumerate(csv.DictReader(open('docs/sab_pwa_verificacion_pantallas.csv')),2) if r["ruta_ensayo"] and r["perfil"] in ['client','web','guest','seller']]))
`,
        ],
        { encoding: 'utf8' }
    )
).filter((x) => new RegExp(process.argv[2] || '.').test(x[1]))
if (!rows.length) throw Error('No hay vistas para ese filtro')
const dir = fs.realpathSync('public')
const build = fs.realpathSync(process.env.SAB_TEST_WEB_BUILD || 'public/build')
async function run(browser) {
    while (rows.length) {
        const [id, v, url, role] = rows.shift()
        if (!/^\/(?!\/)/.test(url) || new URL(url, origin).origin !== origin)
            throw Error('Ruta de prueba no local')
        let c = await browser.newContext({ serviceWorkers: 'block', viewport: { width: 1360, height: 900 } })
        let p = await c.newPage(),
            errors = [],
            req = [],
            blocked = new Set(),
            actions = [],
            status = 0,
            visible = '',
            before = ''
        p.on('pageerror', (e) => errors.push((e.stack || e.message).slice(0, 280)))
        p.on('response', (r) => {
            if (['fetch', 'xhr'].includes(r.request().resourceType()))
                req.push([r.status(), new URL(r.url()).pathname])
        })
        await c.route('**/*', async (route) => {
            try {
                const r = route.request(),
                    u = new URL(r.url())
                if (u.origin !== origin) {
                    blocked.add(u.host)
                    return await route.abort()
                }
                // Optional parity check with the unmodified distribution files emitted
                // by sab-storefront-element-ui in vite.config.js, without building.
                if (process.env.SAB_TEST_ELEMENT_SOURCE === '1' &&
                    /^\/build\/vendor\/element-ui\/(index\.js|umd\/locale\/es\.js|theme-chalk\/(index\.css|fonts\/element-icons\.(woff|ttf)))$/.test(u.pathname)) {
                    const asset = u.pathname.slice('/build/vendor/element-ui/'.length)
                    return await route.fulfill({path: path.resolve('node_modules/element-ui/lib', asset)})
                }
                if (['image', 'media'].includes(r.resourceType())) return await route.abort()
                if (
                    /^\/(porto-ecommerce|porto-restaurant|build|porto-light|js|css|fonts|json|vendor|liveapp|mozo|benahiapos|assets|ecommerce|restaurant|theme|themes|template|assets_ecommerce)\//.test(
                        u.pathname
                    ) &&
                    /\.(js|css|woff2?|ttf|json|mjs|svg)$/i.test(u.pathname)
                ) {
                    const root = u.pathname.startsWith('/build/') ? build : dir
                    const f = path.join(root, root === build ? u.pathname.slice(7) : u.pathname)
                    if (fs.existsSync(f) && fs.realpathSync(f).startsWith(root + '/'))
                        return await route.fulfill({ path: f })
                }
                if (
                    r.method() !== 'GET' &&
                    !(
                        r.method() === 'POST' &&
                        /\/(records|tables|filter|record|CommonData|get_igv|get_customers|search_items|item_lots|getdata|record\/0|calculateDays|data_aditional|validate_columns|calculation-context|extra_info\/items|generate-document\/customers|sales-rates\/resolve|fiscal-profiles\/evaluate|documents\/payment-quote|purchase_order|get-items|getDocumentType|lists|tasks\/commands|search|data|totals|list|report)$/.test(
                            u.pathname
                        )
                    )
                ) {
                    blocked.add(r.method() + ' ' + u.pathname)
                    return await route.abort()
                }
                if (/\.(png|jpg|gif|ico|woff2?|ttf|css|js|map)$/i.test(u.pathname)) return await route.abort()
                let headers = {
                    ...r.headers(),
                    host: 'qa-forma-libre.localhost',
                    cookie: 'sab_exact_http_session=' + auth[role],
                }
                let res = await route.fetch({
                    url: base + u.pathname + u.search,
                    headers,
                    timeout: 50000,
                    maxRedirects: 0,
                })
                await route.fulfill({ response: res })
            } catch {
                await route.abort().catch(() => {})
            }
        })
        try {
            let res = await p.goto(origin + url, { waitUntil: 'domcontentloaded', timeout: 50000 })
            status = res.status()
            if (status === 200) {
                await p.waitForLoadState('networkidle', { timeout: 11500 }).catch(() => {})
                const state = () =>
                    p.evaluate(() => {
                        let root =
                            document.querySelector('.content-body,main,.main-content,#app') || document.body
                        return root.innerText.trim().replace(/\s+/g, ' ').slice(0, 180)
                    })
                before = await state()
                if (v === 'tenant.auth.passwords.reset' || v === 'tenant.pos.payment') {
                    const input = p.locator(v === 'tenant.pos.payment'
                        ? '.content-body input[aria-label="Text input with segmented dropdown button"]'
                        : '#password').first()
                    await input.fill('123.45', { timeout: 2400 })
                    if (await input.inputValue() === '123.45') actions.push('entrada sin envío')
                }
                if (v === 'documentaryprocedure::files_simplify') {
                    await p.locator('.btn-show-filter').first().click({ timeout: 2400 })
                    await p.waitForTimeout(350)
                }
                if (['account::summary_report.index', 'report::tips.index', 'documentaryprocedure::files_simplify'].includes(v)) {
                    const calendar = p.locator('.content-body .el-date-editor:visible input').first()
                    if (await calendar.isVisible()) {
                        await calendar.click({timeout: 1800})
                        if (await p.locator('.el-picker-panel:visible').count()) actions.push('calendario')
                        await p.keyboard.press('Escape')
                    }
                }
                const staticContent = {
                    'tenant.guest-register.not-verified-email.index': 'Usuario no verificado',
                    'restaurant::lista': 'La Carta',
                    'report::tips.index': 'Propinas',
                }[v]
                if (staticContent && !(await p.getByText(staticContent, { exact: true }).count()))
                    errors.push('Falta contenido: ' + staticContent)
                if (v === 'dashboard::seller' && before.includes('Solicite al administrador'))
                    actions.push('acceso restringido')
                if (
                    v === 'tenant.guest-register.pending-payment.index' &&
                    (await p.locator('a[href^="http://qa-central.localhost/pago/"]').count())
                )
                    actions.push('enlace central')
                if (
                    v.startsWith('tenant.charge_discounts.') &&
                    (await p.locator('tbody td').filter({ hasText: 'Descuento' }).count())
                )
                    actions.push('catálogo')
                if (
                    v === 'tenant.account.configuration' &&
                    !(await p.getByText('Selecciona un plan').count())
                )
                    errors.push('Falta el selector de planes')
                if (['/ecommerce/order_list', '/ecommerce/quotation_list'].includes(url)) {
                    const row = p.locator('tr.product-row:visible').first()
                    await row.click({ timeout: 3800 })
                    await p
                        .locator('#orderDetailModal.show, #quotationDetailModal.show')
                        .first()
                        .waitFor({ state: 'visible', timeout: 4200 })
                    actions.push('detalle')
                }
                if (
                    v.startsWith('tenant.auth.') ||
                    v === 'mobileapp::mobile_app.index' ||
                    v === 'production::machine.index_type' ||
                    v === 'production::machine.form_type'
                ) {
                    const input = p
                        .locator('input[type=email]:visible,input[type=text]:visible:not([readonly])')
                        .first()
                    if (await input.isVisible()) {
                        await input.fill('prueba@example.test', { timeout: 2000 })
                        if ((await input.inputValue()) === 'prueba@example.test')
                            actions.push('entrada sin envío')
                    }
                }
                if (['/list-settings', '/list-extras', '/list-reports', '/extra_info_items'].includes(url)) {
                    const links = await p
                        .locator(
                            '.content-body a[href^="/"], .content-body a[href^="http://qa-forma-libre.localhost/"]'
                        )
                        .count()
                    if (links) actions.push('enlaces internos')
                }
                if (
                    url.endsWith('#discount-coupons') &&
                    (await p.locator('#tab-discount-coupons.is-active').count())
                )
                    actions.push('cupones')
                let dialog = p
                    .locator('button:visible')
                    .filter({
                        hasText:
                            v === 'tenant.series.form' ? /^\s*Series\s*$/i : /^\s*(Nuevo|Nueva|Agregar)\s*$/i,
                    })
                    .first()
                if ((await dialog.isVisible()) && (await dialog.isEnabled())) {
                    await dialog.click({ timeout: 2300 }).catch(() => {})
                    await p.waitForTimeout(950)
                    if (
                        await p
                            .locator('.el-dialog:visible,.modal.show:visible,[role=dialog]:visible')
                            .count()
                    )
                        actions.push(v === 'tenant.series.form' ? 'series' : 'diálogo')
                }
                let field = p
                    .locator(
                        'input[placeholder*=Buscar i]:visible:not([readonly]):not(:disabled),input[type=search]:visible:not([readonly]):not(:disabled)'
                    )
                    .first()
                if (await field.isVisible()) {
                    await field.fill('MOCK', { timeout: 1700 }).catch(() => {})
                    if ((await field.inputValue({ timeout: 1700 }).catch(() => '')) === 'MOCK')
                        actions.push('filtro')
                }
                let tab = p
                    .locator(
                        '.el-tabs__item:visible:not(.is-active):not(.is-disabled),main [role=tab]:visible:not(.active)'
                    )
                    .first()
                if (await tab.count()) {
                    await tab.click({ timeout: 1800 }).catch(() => {})
                    if (
                        await tab
                            .evaluate(
                                (e) =>
                                    e.classList.contains('is-active') ||
                                    e.getAttribute('aria-selected') === 'true'
                            )
                            .catch(() => false)
                    )
                        actions.push('pestaña')
                }
                let input = p
                    .locator(
                        '.content-body .el-select:visible input:not(:disabled),main .el-select:visible input:not(:disabled)'
                    )
                    .first()
                if (await input.count()) {
                    await input.click({ timeout: 1700 }).catch(() => {})
                    await p.waitForTimeout(160)
                    if (await p.locator('.el-select-dropdown:visible').count()) actions.push('selector')
                    await p.keyboard.press('Escape')
                }
                let search = p.getByRole('button', { name: /^(buscar|filtrar|consultar)$/i }).first()
                if ((await search.isVisible()) && (await search.isEnabled())) {
                    let n = req.length
                    await search.click({ timeout: 1800 }).catch(() => {})
                    await p.waitForTimeout(850)
                    if (req.slice(n).some((x) => x[0] === 200)) actions.push('consulta')
                }
                await p.waitForLoadState('networkidle', { timeout: 4000 }).catch(() => {})
                await p.waitForTimeout(340)
                visible = await state()
                const expected = {
                    'hotel::rooms.checkout': '/documents/payment-quote',
                    'tenant.account.configuration': '/cuenta/plan_change/tables',
                }[v]
                if (expected) {
                    const calls = req.filter(([, url]) => url === expected)
                    if (!calls.length || calls.some(([status]) => status !== 200))
                        errors.push('Consulta incompleta o fallida ' + expected)
                }
            }
        } catch (e) {
            errors.push(e.message.slice(0, 100))
        }
        if (errors.length || blocked.size || !visible || status !== 200 || req.some(([code]) => code >= 400))
            process.exitCode = 1
        console.log(
            JSON.stringify({
                id,
                v,
                url,
                status,
                content: !!visible,
                req,
                errors: errors.map((msg) => msg.split('\n')[0].slice(0, 120)),
                actions,
                blocked: [...blocked].slice(0, 12),
            })
        )
        await c.close()
    }
}
;(async () => {
    let b = await chromium.launch({
        executablePath: '/usr/bin/google-chrome',
        args: [
            '--disable-background-networking',
            '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost',
            '--disable-extensions',
        ],
    })
    await Promise.all(Array.from({ length: +process.argv[3] || 3 }, () => run(b)))
    await b.close()
})()
