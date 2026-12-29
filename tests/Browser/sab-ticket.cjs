// Ubuntu integration check. Uses only synthetic PDFs and the existing public PWA build.
// No printer job is submitted. Run from the root of Pro9.
const { chromium } = require('playwright-core')
const assert = require('node:assert/strict')
const { execFileSync } = require('node:child_process')
const { readFileSync } = require('node:fs')
const { createServer } = require('node:http')
const { once } = require('node:events')
const path = require('node:path')

async function check() {
    const samples = new Map([['/qa/prueba.pdf', execFileSync('php', ['tests/Browser/sab-ticket.php'])]])
    for (const width of [58, 80]) {
        const name = 'calculos-exactos-ticket-' + width + 'mm.pdf'
        const pdf = readFileSync(path.join(process.argv[2], name))
        assert.match(execFileSync('pdftotext', ['-', '-'], { input: pdf }).toString(), /503,00/)
        samples.set('/qa/' + name, pdf)
    }
    const mime = { '.html': 'text/html', '.png': 'image/png', '.js': 'text/javascript',
        '.css': 'text/css', '.webmanifest': 'application/manifest+json' }
    const server = createServer((req, res) => {
        const url = req.url
        if (samples.has(url)) {
            res.writeHead(200, { 'Content-Type': 'application/pdf', 'Cache-Control': 'private, no-store',
                'Content-Disposition': 'attachment; filename="' + path.basename(url) + '"' })
            return res.end(samples.get(url))
        }
        const file = url === '/sab-pwa/' ? '/sab-pwa/index.html' : url
        if (/^\/sab-pwa\/(?:index\.html|sw\.js|manifest\.webmanifest|icon-(?:192|512)\.png|assets\/[\w-]+\.(?:css|js))$/.test(file)) {
            res.setHeader('Content-Type', mime[path.extname(file)])
            return res.end(readFileSync('public' + file))
        }
        res.writeHead(404).end()
    })
    server.listen(0, '127.0.0.1')
    await once(server, 'listening')
    let browser
    try {
        browser = await chromium.launch({ executablePath: '/usr/bin/google-chrome',
            args: ['--disable-background-networking', '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1'] })
        const context = await browser.newContext({ acceptDownloads: true })
        const page = await context.newPage()
        await page.goto('http://127.0.0.1:' + server.address().port + '/sab-pwa/')
        await page.locator('#company').waitFor()
        await page.evaluate(() => navigator.serviceWorker.ready.then(() => true))
        await page.waitForFunction(() => !!navigator.serviceWorker.controller)
        // Test-only links. The pilot catalog itself has no print or download buttons.
        for (const [url, original] of samples) {
            await page.evaluate(href => {
                const link = document.createElement('a')
                link.href = href
                link.textContent = href
                document.body.append(link)
            }, url)
            const [download] = await Promise.all([
                page.waitForEvent('download'), page.getByText(url, { exact: true }).click(),
            ])
            assert.equal(download.suggestedFilename(), path.basename(url))
            assert.deepEqual(readFileSync(await download.path()), original)
            await download.delete()
            console.log(path.basename(url), original.length, 'bytes identical')
        }
        await context.setOffline(true)
        await page.reload()
        await page.locator('#company').waitFor()
        const cached = await page.evaluate(async () => {
            const entries = []
            for (const name of await caches.keys()) {
                for (const req of await (await caches.open(name)).keys()) entries.push(new URL(req.url).pathname)
            }
            return entries
        })
        assert.ok(cached.includes('/sab-pwa/index.html'))
        assert.ok(cached.every(key => key.startsWith('/sab-pwa/') && !key.endsWith('.pdf')))
        console.log(browser.version(), 'offline shell OK', cached.length, 'public resources, no PDF')
    } finally {
        await browser?.close()
        server.close()
    }
}
check().catch(error => { console.error(error); process.exitCode = 1 })
