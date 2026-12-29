// Use the original Blade styles only for the lifetime of their standalone layout.
import web from '../../views/tenant/layouts/partials/page-web.blade.php?raw'
import detail from '../../views/tenant/layouts/partials/page-detail.blade.php?raw'
import editor from '../../views/tenant/layouts/partials/page-editor.blade.php?raw'
import menu from '../../views/tenant/layouts/partials/page-menu.blade.php?raw'

const menuStyles = [
    '/porto-ecommerce/assets/css/bootstrap.min.css',
    '/porto-ecommerce/assets/css/style.min.css',
    '/porto-ecommerce/assets/css/custom.css',
    '/porto-ecommerce/assets/css/rating.css',
    '/porto-ecommerce/assets/font-awesome/css/fontawesome-all.min.css',
    '/porto-light/css/styles_orders.css',
]

// The tenant frame adds its grant to API fetches. Read only these fixed public resources
// through the outer PWA, with no credentials, redirects or session headers.
async function staticText(path) {
    const response = await window.parent.fetch(path, { credentials: 'omit', redirect: 'error' })
    if (!response.ok || response.headers.get('Content-Type')?.includes('text/html')) throw Error('Recurso público no disponible')
    return response.text()
}

async function localSheet(path) {
    const source = await staticText(path)
    const base = new URL(path, location.origin)
    return source.replace(/@import\s+url\([^)]+\)\s*;/gi, '')
        .replace(/url\((['"]?)([^)'"]+)\1\)/gi, (match, quote, value) => {
            if (value.startsWith('data:') || value.startsWith('#')) return match
            const dest = new URL(value, base)
            return dest.origin === location.origin ? 'url("' + dest.href + '")' : 'none'
        })
}

export async function prepareLayout(variant) {
    if (variant === 'menu') {
        const sheets = await Promise.all(menuStyles.map(localSheet))
        return { styles: [menu, ...sheets].join('\n') }
    }
    if (variant === 'editor') {
        const [canvas, pdf, barcode] = await Promise.all([import('html2canvas'), import('jspdf'), import('jsbarcode')])
        window.html2canvas = canvas.default
        window.jspdf = pdf
        window.JsBarcode = barcode.default
    }
    if (variant === 'mobile') {
        // Keep the legacy application's separate Vue runtime and storage outside the SAB window.
        const origin = location.origin
        const [script, css] = await Promise.all([staticText('/liveapp/assets/cd174bd79d34f661ab10.main.js'), localSheet('/liveapp/assets/styles.css')])
        const html = `<!doctype html><meta charset="utf-8">
            <meta http-equiv="Content-Security-Policy" content="default-src 'none'; script-src ${origin} 'unsafe-inline' 'unsafe-eval'; style-src ${origin} 'unsafe-inline'; connect-src ${origin}; img-src ${origin} data:; font-src ${origin} data:; form-action 'none'; base-uri 'none'">
            <style>${css.replace(/<\/style/gi, '<\\/style')}</style>
            <div id="app"></div>
            <script>
                for (const key of ['localStorage','sessionStorage']) {
                    const store = Object.create(null)
                    Object.defineProperties(store, {
                        getItem: {value: name => store[name] ?? null},
                        setItem: {value: (name, value) => { store[name] = String(value) }},
                        removeItem: {value: name => { delete store[name] }},
                        clear: {value: () => Object.keys(store).forEach(name => delete store[name])}
                    })
                    Object.defineProperty(window, key, { value: store })
                }
                // Framework7 tests for API presence, but a sandboxed frame cannot register a worker.
                delete Navigator.prototype.serviceWorker
                // The original Vue 2 application assumes HTTPS and includes a demo host.
                // Its login stays a separate login, limited to the current local company.
                const tenant = new URL('${origin}')
                localStorage.api_url = tenant.host
                const bindCompany = () => {
                    let el = document.querySelector('#demo-form')
                    while (el && typeof el.__vue__?.setStorageApiUrl !== 'function') el = el.parentElement
                    const form = el?.__vue__
                    if (!form || form.sabCompany) return
                    form.sabCompany = true
                    form.internet_protocol = tenant.protocol + '//'
                    form.url = tenant.host
                    form.email = ''
                    form.password = ''
                    form.$nextTick(() => {
                        for (const input of el.querySelectorAll('input')) {
                            if (input.value === tenant.host) input.readOnly = true
                        }
                    })
                }
                new MutationObserver(bindCompany).observe(document.body, { childList: true, subtree: true })
            </script>
            <script>${script.replace(/<\/script/gi, '<\\/script')}</script>`
        return { html, styles: '' }
    }
    return { styles: { web, detail, editor }[variant] }
}
