// Run only inside xvfb-run. Temporary profile, localhost TLS and public package only.
const { chromium } = require('playwright-core')
const fs = require('node:fs')
const path = require('node:path')
const os = require('node:os')
const https = require('node:https')
const { execFileSync } = require('node:child_process')
const { X509Certificate, createHash } = require('node:crypto')
const assert = require('node:assert/strict')
const host = 'piloto.benahia.com'
const manifestId = 'https://' + host + '/sab-pwa/'
const root = fs.realpathSync(process.env.SAB_TEST_PWA_BUILD)
const home = fs.mkdtempSync(path.join(os.tmpdir(),'sab-install-'))
const profile = path.join(home,'profile')
const mime = {html:'text/html',js:'application/javascript',css:'text/css',png:'image/png',webmanifest:'application/manifest+json'}
async function check() {
    assert.ok(process.env.XAUTHORITY?.includes('xvfb-run.'), 'Usar xvfb-run -a')
    const keyFile = path.join(home,'key.pem')
    const crtFile = path.join(home,'cert.pem')
    execFileSync('openssl',['req','-x509','-newkey','rsa:2048','-nodes','-days','1','-subj','/CN='+host,
        '-addext','subjectAltName=DNS:'+host,'-keyout',keyFile,'-out',crtFile],{stdio:'ignore'})
    const cert = fs.readFileSync(crtFile)
    const spki = new X509Certificate(cert).publicKey.export({type:'spki',format:'der'})
    const pin = createHash('sha256').update(spki).digest('base64')
    let previousVersion = true
    const server = https.createServer({cert,key:fs.readFileSync(keyFile)},(req,res) => {
        if (req.headers.host !== host || req.method !== 'GET') return res.writeHead(403).end()
        if (req.url === '/sab-ui/contexto') {
            return res.writeHead(200,{'Content-Type':'application/json','Cache-Control':'no-store'})
                .end(JSON.stringify({company:'piloto',csrf:'fixture'}))
        }
        const name = req.url === '/sab-pwa/' ? 'index.html' : req.url.slice('/sab-pwa/'.length)
        const type = mime[path.extname(name).slice(1)]
        if (!req.url.startsWith('/sab-pwa/') || !/^(assets\/)?[\w.-]+$/.test(name) || !type ||
            !fs.existsSync(path.join(root,name)) || !fs.realpathSync(path.join(root,name)).startsWith(root+'/')) {
            return res.writeHead(404).end()
        }
        if (name === 'sw.js' && previousVersion) {
            const worker = fs.readFileSync(path.join(root,name),'utf8').replace("const version = prefix +", "const version = prefix + 'ensayo-' +")
            return res.writeHead(200,{'Content-Type':type,'Cache-Control':'no-store'}).end(worker)
        }
        res.writeHead(200,{'Content-Type':type}).end(fs.readFileSync(path.join(root,name)))
    })
    await new Promise(resolve => server.listen(0,'127.0.0.1',resolve))
    let context
    try {
        const args = ['--disable-background-networking','--no-proxy-server','--disable-sync',
            '--host-resolver-rules=MAP '+host+' 127.0.0.1:'+server.address().port+', MAP * ~NOTFOUND',
            '--ignore-certificate-errors-spki-list='+pin]
        const env = {...process.env,HOME:home,XDG_CONFIG_HOME:home+'/config',XDG_DATA_HOME:home+'/data',
            XDG_CACHE_HOME:home+'/cache',DBUS_SESSION_BUS_ADDRESS:'disabled:'}
        context = await chromium.launchPersistentContext(profile,{headless:false,viewport:null,executablePath:'/usr/bin/google-chrome',args,env})
        context.setDefaultTimeout(20000)
        let page = context.pages()[0]
        await page.goto(manifestId)
        await page.waitForFunction(() => !!navigator.serviceWorker.controller)
        await page.getByText('Instalar SAB',{exact:true}).waitFor()
        // A worker update must not replace the running cashier's document.
        await page.evaluate(()=>caches.open('pos-qa').then(()=>true))
        previousVersion = false
        await page.evaluate(async()=>{await (await navigator.serviceWorker.ready).update()})
        await page.waitForFunction(async()=>!!(await navigator.serviceWorker.getRegistration())?.waiting)
        const next = await context.newPage()
        await page.close()
        page = next
        await page.goto(manifestId)
        await page.waitForFunction(async()=>{
            const r=await navigator.serviceWorker.ready
            return navigator.serviceWorker.controller?.state==='activated' && !r.waiting
        })
        await page.reload()
        await page.waitForFunction(async()=>{
            const names=await caches.keys()
            return names.includes('pos-qa') && names.filter(name=>name.startsWith('sab-pwa-ui-')).length===1
                && !names.some(key=>key.startsWith('sab-pwa-ui-ensayo-'))
        })
        await page.getByText('Instalar SAB',{exact:true}).waitFor()
        console.log('Cambio de versión verificado y caché de POS intacta')
        const cdp = await context.browser().newBrowserCDPSession()
        await cdp.send('PWA.install',{manifestId,installUrlOrBundleUrl:manifestId})
        console.log('Instalación en perfil temporal',await cdp.send('PWA.getOsAppState',{manifestId}))
        await cdp.send('PWA.changeAppUserSettings',{manifestId,displayMode:'standalone'})
        await context.setOffline(true)
        const target = context.waitForEvent('page')
        await cdp.send('PWA.launch',{manifestId})
        const app = await target
        await app.locator('#company').waitFor()
        await app.waitForFunction(() => matchMedia('(display-mode: standalone)').matches)
        assert.equal(await app.locator('iframe').count(),0)
        assert.ok((await app.reload()).fromServiceWorker())
        console.log('Ventana instalada y reapertura offline en modo standalone')
        await cdp.send('PWA.uninstall',{manifestId})
    } finally {
        await context?.close()
        server.close()
    }
}
check().catch(e => {console.error(e);process.exitCode=1}).finally(() => fs.rmSync(home,{recursive:true,force:true}))
