// Node 22. Compare two Vite output directories using Chrome on loopback.
// Measures availability of the compiled Vue definition, excluding business APIs.
import { createServer } from 'node:http'
import { readFileSync, mkdtempSync, rmSync } from 'node:fs'
import { spawn } from 'node:child_process'
import { tmpdir } from 'node:os'
import { join, basename } from 'node:path'
import { gzipSync } from 'node:zlib'
import { once } from 'node:events'
import assert from 'node:assert/strict'

// Set SAB_DASHBOARD_FIXTURE to a synthetic dashboard JSON to time rendered charts.
const fixture =
    process.env.SAB_DASHBOARD_FIXTURE && JSON.parse(readFileSync(process.env.SAB_DASHBOARD_FIXTURE))
const dirs = process.argv.slice(2)
assert.equal(dirs.length, 2, 'Usage: node scripts/benchmark_tenant_load.mjs BEFORE AFTER')
const config = fixture
    ? {
          dashboard_clients: true,
          dashboard_general: true,
          dashboard_goal_enabled: true,
          dashboard_products: false,
          dashboard_sales: true,
          visual: { show_welcome_panel: false },
          company: { name: 'Empresa temporal', number: 'J000000000' },
          establishment: { id: fixture.establishment_id, description: 'Sucursal temporal' },
      }
    : { user: { type: 'admin' }, company: { name: 'Test' }, establishment: { id: 1 } }
const responses = fixture
    ? {
          '/dashboard/filter': {
              establishment_id: fixture.establishment_id,
              establishments: [{ id: fixture.establishment_id, name: 'Sucursal temporal' }],
          },
          '/dashboard/widgets/catalog': fixture.catalog,
          '/dashboard/widgets/layout': { layout: [] },
          '/companies/record': { data: config.company },
          '/keep-alive': { ok: true },
          ...fixture.api,
      }
    : {}
const pages = fixture
    ? ['tenant-dashboard-index']
    : [
          'tenant-dashboard-index',
          'tenant-items-index',
          'tenant-documents-invoice-generate',
          'tenant-pos-index',
          'tenant-report-sales-consolidated-index',
      ]
const tags = [
    ...readFileSync('resources/js/tenant-components.js', 'utf8').matchAll(/^Vue.component\('([^']+)'/gm),
].map((m) => m[1])
assert.equal(new Set(tags).size, tags.length)
const jquery = readFileSync('public/porto-light/vendor/jquery/jquery.js')
const builds = dirs.map((dir) => {
    const manifest = JSON.parse(readFileSync(join(dir, 'manifest.json')))
    const css = new Set(),
        visited = new Set()
    function visit(key) {
        if (visited.has(key)) return
        visited.add(key)
        const chunk = manifest[key]
        chunk.imports?.forEach(visit)
        chunk.css?.forEach((file) => css.add(file))
    }
    visit('resources/js/app.js')
    return { dir, css: [...css], entry: manifest['resources/js/app.js'].file, cache: new Map() }
})

async function measure(names, dashboard) {
    if (dashboard) {
        const root = () => document.getElementById('main-wrapper').__vue__?.$children[0]
        for (let i = 0; i < 1000; i++) {
            if (
                root()?.filtersReady &&
                root().widgetStore.state.ready &&
                document.querySelectorAll('svg.apexcharts-svg').length >= 3
            )
                break
            if (i === 999) throw Error('dashboard not ready ' + JSON.stringify(window.errors))
            await new Promise((resolve) => setTimeout(resolve, 10))
        }
        if (window.errors.length) throw Error(window.errors.join(' '))
    } else {
        const Vue = document.getElementById('main-wrapper').__vue__.constructor
        for (const name of names) {
            const component = Vue.options.components[name]
            const loaded = component.options || (await component())
            const options = loaded.default || loaded
            if (!options.render && !options.template && !options.options?.render) throw Error(name)
        }
    }
    const ms = performance.now()
    const js = performance.getEntriesByType('resource').filter((e) => e.name.endsWith('.js'))
    const sum = (key) => js.reduce((n, e) => n + e[key], 0)
    return {
        ms,
        requests: js.length,
        network: js.filter((e) => e.transferSize).length,
        bytes: sum('decodedBodySize'),
        gzip: sum('encodedBodySize'),
        transfer: sum('transferSize'),
    }
}

let build, names, finish, fail
const server = createServer((req, res) => {
    const path = new URL(req.url, 'http://localhost').pathname
    if (path === '/result' && req.method === 'POST') {
        let data = ''
        req.on('data', (part) => {
            data += part
        })
        req.on('end', () => {
            res.writeHead(204).end()
            const result = JSON.parse(data)
            if (result.error) fail(Error(result.error))
            else finish(result)
        })
        return
    }
    if (fixture && path === '/dashboard/widgets/data' && req.method === 'POST') {
        let payload = ''
        req.on('data', (d) => (payload += d))
        req.on('end', () =>
            res.end(
                JSON.stringify({
                    data: Object.fromEntries(
                        JSON.parse(payload).widgets.map((w) => [w.key, fixture.datasets[w.source]])
                    ),
                })
            )
        )
        return
    }
    if (Object.hasOwn(responses, path)) return res.end(JSON.stringify(responses[path]))
    if (path === '/') {
        res.setHeader('Cache-Control', 'no-store')
        res.end(`<!doctype html><meta name="csrf-token" content="test">
            ${build.css.map((f) => '<link rel="stylesheet" href="/build/' + f + '">').join('')}
            <div id="main-wrapper">${
                fixture
                    ? `<tenant-dashboard-index type-user="admin" company-environment="demo" :configuration='${JSON.stringify(
                          config
                      )}'></tenant-dashboard-index>`
                    : ''
            }</div><script src="/jquery.js"></script>
            <script>performance.setResourceTimingBufferSize(3000)
            window.errors=[]
            window.onerror=e=>errors.push(String(e))
            window.onunhandledrejection=e=>errors.push(String(e.reason))
            const config=${JSON.stringify(config).replaceAll('<', '\\u003c')}
            localStorage.setItem('config',JSON.stringify(config))
            if (${!!fixture}) {
                localStorage.setItem('company',JSON.stringify(config.company))
                localStorage.setItem('establishment',JSON.stringify(config.establishment))
                localStorage.setItem('dashboard_use_widgets','1')
            }
            localStorage.setItem('userType','admin')
            localStorage.setItem('customers','[]')</script>
            <script type="module" src="/build/${build.entry}"></script>
            <script type="module">const send = data => fetch('/result',{method:'POST',body:JSON.stringify(data)});
            (${measure.toString()})(${JSON.stringify(
            names
        )},${!!fixture}).then(send,e=>send({error:String(e)}))</script>`)
        return
    }
    if (path !== '/jquery.js' && !/^\/build\/assets\/[\w.-]+\.(css|js)$/.test(path))
        return res.writeHead(404).end()
    if (!build.cache.has(path)) {
        const raw = path === '/jquery.js' ? jquery : readFileSync(join(build.dir, 'assets', basename(path)))
        build.cache.set(path, gzipSync(raw))
    }
    res.writeHead(200, {
        'Content-Type': path.endsWith('.js') ? 'text/javascript' : 'text/css',
        'Cache-Control': 'public, max-age=3600',
        'Content-Encoding': 'gzip',
    })
    res.end(build.cache.get(path))
})
server.listen(0, '127.0.0.1')
await once(server, 'listening')
const url = 'http://127.0.0.1:' + server.address().port
const profile = mkdtempSync(join(tmpdir(), 'sab-bench-'))
const chrome = spawn(
    process.env.CHROME || 'google-chrome',
    [
        '--headless',
        '--disable-gpu',
        '--no-first-run',
        '--disable-background-networking',
        '--user-data-dir=' + profile,
        '--remote-debugging-pipe',
        'about:blank',
    ],
    { stdio: ['ignore', 'ignore', 'ignore', 'pipe', 'pipe'] }
)
let id = 0,
    buffer = ''
const pending = new Map()
chrome.stdio[4].on('data', (data) => {
    const lines = (buffer + data).split('\0')
    buffer = lines.pop()
    for (const line of lines) {
        const msg = JSON.parse(line)
        pending.get(msg.id)?.(msg)
        pending.delete(msg.id)
    }
})
function call(method, params = {}, sessionId) {
    return new Promise((resolve, reject) => {
        const timer = setTimeout(() => reject(Error(method)), 30000)
        pending.set(++id, (msg) => {
            clearTimeout(timer)
            if (msg.error) reject(Error(msg.error.message))
            else resolve(msg.result)
        })
        chrome.stdio[3].write(JSON.stringify({ id, method, params, sessionId }) + '\0')
    })
}
async function run(group, round) {
    names = group
    const { browserContextId } = await call('Target.createBrowserContext')
    const { targetId } = await call('Target.createTarget', { url: 'about:blank', browserContextId })
    const { sessionId } = await call('Target.attachToTarget', { targetId, flatten: true })
    try {
        for (const cache of ['cold', 'warm']) {
            const result = new Promise((resolve, reject) => {
                finish = resolve
                fail = reject
            })
            const timer = setTimeout(() => fail(Error('Timeout ' + group[0])), 180000)
            try {
                await call('Page.navigate', { url }, sessionId)
                const metrics = await result
                console.log(
                    JSON.stringify({
                        dir: build.dir,
                        page: group.length === 1 ? group[0] : 'all',
                        round,
                        cache,
                        ...metrics,
                    })
                )
            } finally {
                clearTimeout(timer)
            }
            if (group.length > 1) break
        }
    } finally {
        await call('Target.disposeBrowserContext', { browserContextId })
    }
}
try {
    for (build of builds) await run(fixture ? pages : tags, 0)
    for (let round = 1; round <= 5; round++) {
        for (const page of pages) {
            const order = round % 2 ? builds : [...builds].reverse()
            for (build of order) await run([page], round)
        }
    }
} finally {
    server.close()
    if (chrome.exitCode === null && !chrome.signalCode) {
        const exited = once(chrome, 'exit')
        await call('Browser.close').catch(() => chrome.kill())
        await exited
    }
    rmSync(profile, { recursive: true, force: true, maxRetries: 8 })
}
