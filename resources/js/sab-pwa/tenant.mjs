// The frame has its own document, styles and Vue instance. Only the launcher
// survives navigation. Never put the window grant in URLs or browser storage.
function volatileStorage() {
    const values = new Map()
    return {
        get length() { return values.size },
        key(i) { return [...values.keys()][i] ?? null },
        getItem(key) { return values.get(String(key)) ?? null },
        setItem(key, value) { values.set(String(key), String(value)) },
        removeItem(key) { values.delete(String(key)) },
        clear() { values.clear() },
    }
}

// The web forms use the original record schema. Route compatible writes through
// the tenant's guarded endpoints so that an in-use catalog cannot cascade-delete.
const catalogs = new Map(Object.entries({
    brands: 'marcas', categories: 'categorias', 'web-platforms': 'plataformas',
    'person-types': 'tipos-cliente', banks: 'bancos', drivers: 'conductores',
    dispatchers: 'transportistas', transports: 'vehiculos',
    'expense-types': 'gastos-tipos', 'expense-reasons': 'gastos-motivos',
    'expense-method-types': 'gastos-metodos', 'income-types': 'ingresos-tipos',
    'income-reasons': 'ingresos-motivos', 'suscription/grades': 'grados',
    'suscription/sections': 'secciones', 'hotels/categories': 'hotel-categorias',
    'hotels/floors': 'hotel-pisos', 'hotels/rates': 'hotel-tarifas',
}))

export function catalogPath(method, path) {
    if (method === 'POST' && path === '/currency_types') return '/sab-ui/monedas/guardar'
    if (method === 'POST' && ['/payment-method-types', '/payment-method-types/active'].includes(path)) {
        return '/sab-ui' + path
    }
    const payment = path.match(/^\/payment-method-types\/(record\/)?([^/]+)$/)
    if (payment && (payment[1] ? method === 'GET' : ['PUT', 'DELETE'].includes(method))) {
        const id = decodeURIComponent(payment[2])
        if ([...id].length > 2 || /[\x00-\x1f\x7f]/.test(id)) throw Error('Código de cobro no válido')
        const code = Array.from(new TextEncoder().encode(id), byte => byte.toString(16).padStart(2, '0')).join('')
        return '/sab-ui/payment-method-types/' + (payment[1] || '') + code
    }
    const procedure = path.match(/^\/documentary-procedure\/(requirements|status|actions|documents)\/(store|update|([1-9]\d*)\/(update|delete))$/)
    if (procedure) {
        const requirements = procedure[1] === 'requirements'
        const base = '/sab-ui/tramites-' + {requirements:'requisitos',status:'estados',actions:'acciones',documents:'documentos'}[procedure[1]]
        if (method === 'POST' && procedure[2] === 'store') return base + '/crear'
        if (method === 'PUT' && requirements && procedure[2] === 'update') return base + '/editar'
        if (method === 'PUT' && !requirements && procedure[4] === 'update') return base + '/' + procedure[3]
        if (method === 'DELETE' && procedure[1] !== 'status' && procedure[4] === 'delete') return base + '/' + procedure[3]
    }
    if (method === 'POST' && path === '/documentary-procedure/requirements') {
        return '/sab-ui/tramites-requisitos/filtrar'
    }
    const hotel = path.match(/^\/(hotels\/(?:floors|categories|rates))\/(?:store|([1-9]\d*)\/update)$/)
    if (hotel && method === (hotel[2] ? 'PUT' : 'POST')) {
        return '/sab-ui/' + catalogs.get(hotel[1]) + (hotel[2] ? '/' + hotel[2] : '/crear')
    }
    if (method === 'DELETE') {
        const match = path.match(/^\/(.+)\/([1-9]\d*)(\/delete)?$/)
        if (match && catalogs.has(match[1]) && match[1].startsWith('hotels/') === Boolean(match[3])) {
            return '/sab-ui/' + catalogs.get(match[1]) + '/' + match[2]
        }
    }
    const name = path.slice(1)
    if (method === 'POST' && path.startsWith('/') && catalogs.has(name) &&
        !name.startsWith('hotels/')) {
        return '/sab-ui/' + catalogs.get(name) + '/guardar'
    }
    return path
}

// The customer portal has its own authentication guard. A separate window
// keeps storefront scripts and checkout flows outside the employee session.
export function portalPath(path) {
    return /^\/(?:ecommerce(?:\/(?:item\/\d+(?:\/[^/]+)?|items|detail_cart|pay_cart|thanks\/[\w-]+|seguimiento|account|document_list|order_list|quotation_list|nosotros|politica-de-privacidad|terminos-y-condiciones))?|pedidos|restaurant\/(?:cart|item\/\d+(?:\/[^/]+)?)|libro-de-reclamaciones|full-suscription\/pending-payments\/order\/[\w-]+|pagos\/[\w-]+\/[\w-]+\/[\d.]+)\/?$/.test(path)
}

export function reportDownload(path, type) {
    if (/^\/configurations\/preprinted\/[A-Za-z0-9_-]{1,75}$/.test(path)) {
        return 'Orden-de-entrega-ejemplo.pdf'
    }
    if (/^\/finances\/income\/print\/[\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12}\/a4$/i.test(path)) {
        return 'Ingreso.pdf'
    }
    if (/^\/purchases\/print\/[\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12}\/a4$/i.test(path)) {
        return 'Compra.pdf'
    }
    if (/^\/purchase-quotations\/print\/[\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12}\/a4$/i.test(path)) {
        return 'Cotizacion-de-compra.pdf'
    }
    if (/^\/purchase-orders\/print\/[\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12}\/a4$/i.test(path)) {
        return 'Orden-de-compra.pdf'
    }
    if (/^\/expenses\/print\/[\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12}\/a4$/i.test(path)) {
        return 'Gasto.pdf'
    }
    if (/^\/contracts\/(?:print|download)\/[\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12}\/a4$/i.test(path)) {
        return 'Contrato.pdf'
    }
    if (/^\/sale-opportunities\/(?:print|download)\/[\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12}(?:\/a4)?$/i.test(path)) {
        return 'Oportunidad.pdf'
    }
    if (/^\/downloads\/document\/pdf\/[\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12}(?:\/a[45])?$/i.test(path)) {
        return 'Factura.pdf'
    }
    if (path === '/accounting_ledger/excel' || path === '/accounting_ledger/excel/') return 'Libro_Mayor.xlsx'
    if (path === '/account/download') {
        if (type === 'siscont') return 'Reporte_Siscont_Ventas.txt'
        if (['concar','concar_simple','siscont_excel','foxcont','contasis','adsoft','sumerius','ejb_excel'].includes(type)) {
            return 'Reporte_' + type[0].toUpperCase() + type.slice(1) + '_Ventas.xlsx'
        }
    }
    if (path === '/account/format/download') {
        const labels = new Map([['sale','Ventas'],['purchase','Compras'],['garage-gll','Ventas_Grifo']])
        if (labels.has(type)) return 'Reporte_Formato_' + labels.get(type) + '.xlsx'
    }
    if (path === '/account/summary-report/format/download') return 'Reporte_Resumido_Ventas.xlsx'
    if (/^\/items\/export\/?$/.test(path)) return 'Reporte_Items.xlsx'
    if (/^\/reports\/sales\/pdf-simple\/?$/.test(path)) return 'Reporte_Ventas_Simple.pdf'
    const match = path.match(/^\/reports\/(sales|purchases|fixed-asset-purchases|quotations|sale-notes)\/(pdf|excel)\/?$/)
    if (!match) return null
    const names = { sales: 'Ventas', purchases: 'Compras', 'fixed-asset-purchases': 'Compras_Activos_Fijos',
        quotations: 'Cotizaciones', 'sale-notes': 'Notas_Venta' }
    return 'Reporte_' + names[match[1]] + (match[2] === 'pdf' ? '.pdf' : '.xlsx')
}

export function tenant(container, grant, logout, fail, notify = () => {}, access = null) {
    let frame, pending, closed = false
    const memory = { localStorage: volatileStorage(), sessionStorage: volatileStorage() }
    const headers = { 'X-SAB-PWA': '1' }
    if (grant) headers['X-SAB-Grant'] = grant
    const sameTenant = url => url.origin === location.origin && !url.username && !url.password
    const externalApp = url => /^\/(benahiapos|vendeya|mozo|contabilidad)(\/|$)/i.test(url.pathname)
    const downloads = new Set()
    const close = () => {
        for (const file of downloads) URL.revokeObjectURL(file)
        downloads.clear()
        closed = true
        pending?.abort()
        frame?.remove()
        frame = null
        container.querySelector?.('.sab-return')?.remove()
        Object.values(memory).forEach(store => store.clear())
    }
    // Keep the previous module painted, but prevent edits while navigation is pending.
    const loading = value => {
        if (frame) frame.inert = value
        const previous = frame?.contentWindow.sabModule?.back?.()
        if (previous && !container.querySelector?.('.sab-return')) {
            const button = document.createElement('button')
            button.type = 'button'
            button.className = 'sab-return'
            button.textContent = '← Volver a SAB'
            button.onclick = () => open(frame.contentWindow.sabModule.back())
            container.append(button)
        }
        const back = container.querySelector?.('.sab-return')
        if (back) {
            if (!previous) back.remove()
            else back.disabled = value
        }
        if (container.setAttribute) container.setAttribute('aria-busy', String(value))
    }
    const open = async (href, reload = false) => {
        if (closed) return
        notify('')
        const url = new URL(href, location.origin)
        if (!sameTenant(url) || externalApp(url)) return
        if (access && url.pathname !== '/sab-ui/acceso') {
            if (url.pathname === '/password/reset') window.open(url.href, '_blank', 'noopener')
            return
        }
        if (['/pos_full', '/pos/pos_full'].includes(url.pathname)) {
            url.pathname = '/pos'
            url.search = '?fullscreen=1'
        }
        if (url.pathname === '/logout') return logout()
        pending?.abort()
        const task = pending = new AbortController()
        let candidate, deadline
        const cancel = () => {
            clearTimeout(deadline)
            candidate?.remove()
            if (task === pending && !closed) loading(false)
        }
        task.signal.addEventListener('abort', cancel, {once:true})
        const finish = () => {
            if (task.signal.aborted) return
            task.signal.removeEventListener('abort', cancel)
            clearTimeout(deadline)
            loading(false)
        }
        loading(true)
        deadline = setTimeout(() => {
            task.abort()
            if (frame) notify('La pantalla tardó demasiado en cargar. Inténtalo de nuevo.')
            else fail(504)
        }, 60000)
        try {
            const filename = reportDownload(url.pathname, url.searchParams.get('type'))
            const outlet = !reload && frame?.contentWindow.sabModule
            const navigation = { ...headers, Accept: 'text/html' }
            if (grant && !filename) navigation['X-SAB-Module'] = outlet?.layout || 'shell'
            const response = await fetch(url, { headers: navigation,
                credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: task.signal })
            if (response.ok && filename
                && /^attachment\b/i.test(response.headers.get('Content-Disposition') || '')
                && response.headers.get('Cache-Control')?.includes('no-store')) {
                const blob = await response.blob()
                if (closed || task.signal.aborted) return
                const signature = await blob.slice(0, 5).text()
                if (closed || task.signal.aborted) return
                const valid = filename.endsWith('.txt')
                    ? !/^\s*</.test(signature) && !/html|xml|json/i.test(blob.type)
                    : signature.startsWith(filename.endsWith('.pdf') ? '%PDF-' : 'PK')
                if (!valid) {
                    finish()
                    return notify('El archivo recibido no corresponde al formato solicitado.')
                }
                const file = URL.createObjectURL(blob)
                downloads.add(file)
                const link = document.createElement('a')
                link.href = file
                link.download = filename
                finish()
                link.click()
                setTimeout(() => {
                    if (downloads.delete(file)) URL.revokeObjectURL(file)
                }, 30000)
                return
            }
            if (outlet && response.ok && response.headers.get('X-SAB-View') === 'module'
                && response.headers.get('Content-Type')?.startsWith('application/json')
                && response.headers.get('Cache-Control')?.includes('no-store')) {
                const screen = await response.json()
                if (task.signal.aborted) return
                if (await outlet.show(screen, url.href, task.signal)) {
                    finish()
                    return
                }
                // An older shell or an incompatible component needs the original full view.
                if (!task.signal.aborted) return open(href, true)
                return
            }
            if (!response.ok || response.headers.get('X-SAB-View') !== 'tenant'
                || !response.headers.get('Content-Type')?.startsWith('text/html')) {
                throw Object.assign(Error(), { status: response.status })
            }
            const html = await response.text()
            if (task.signal.aborted) return
            const next = candidate = document.createElement('iframe')
            next.inert = true
            next.className = 'preparing'
            next.src = '/sab-pwa/frame.html'
            // Let the bootstrap document finish its load event first. Writing
            // inside it suppresses the next window.load in Chromium (Porto).
            next.addEventListener('load', () => setTimeout(() => {
                if (task.signal.aborted) return
                try {
                    const win = next.contentWindow
                    const doc = win.document
                    doc.open()
                    win.history.replaceState(null, '', url.href)
                    for (const [name, value] of Object.entries(memory)) Object.defineProperty(win, name, {value})
                    const xhr = win.XMLHttpRequest.prototype
                    const original = xhr.open
                    xhr.open = function(method, target, ...args) {
                        const dest = new URL(target, win.location.href)
                        if (!sameTenant(dest) || externalApp(dest)) throw Error('Origen no disponible')
                        if (method.toUpperCase() === 'GET' && dest.pathname === '/payment-gateway/enabled-checkout') {
                            dest.pathname = '/sab-ui/pasarelas'
                        }
                        if (!dest.search) dest.pathname = catalogPath(method.toUpperCase(), dest.pathname)
                        original.call(this, method, dest.href, ...args)
                        if (dest.pathname.startsWith('/json/')) return
                        for (const [name, value] of Object.entries(headers)) this.setRequestHeader(name, value)
                        this.addEventListener('load', () => {
                            if ([401, 419].includes(this.status) && !closed && next.isConnected && next.contentWindow === win) fail(this.status)
                        }, { once: true })
                    }
                    const nativeFetch = win.fetch.bind(win)
                    win.fetch = (resource, init) => {
                        const request = new win.Request(resource, init)
                        const dest = new URL(request.url)
                        if (!sameTenant(dest) || externalApp(dest)) return Promise.reject(Error('Origen no disponible'))
                        if (dest.pathname.startsWith('/json/')) return nativeFetch(request)
                        for (const [name, value] of Object.entries(headers)) request.headers.set(name, value)
                        return nativeFetch(request, { redirect: 'error', cache: 'no-store' }).then(response => {
                            if ([401, 419].includes(response.status) && !closed && next.isConnected && next.contentWindow === win) fail(response.status)
                            return response
                        })
                    }
                    const external = dest => {
                        if (dest.protocol === 'https:') window.open(dest.href, '_blank', 'noopener')
                    }
                    const follow = dest => {
                        if (!sameTenant(dest) || externalApp(dest) || portalPath(dest.pathname)) return external(dest)
                        open(dest.href)
                    }
                    // New tabs do not inherit the installed window's in-memory grant.
                    win.open = href => {
                        if (!href || href === 'about:blank') {
                            notify('No se pudo abrir una ventana de impresión independiente.')
                            return null
                        }
                        follow(new URL(href, win.location.href))
                        return null
                    }
                    doc.addEventListener('click', event => {
                        const anchor = event.target.closest?.('a[href]')
                        if (!anchor || event.defaultPrevented) return
                        if (anchor.hasAttribute('download')) {
                            event.preventDefault()
                            notify('Descarga no disponible en esta ventana.')
                        } else if (anchor.target && anchor.target !== '_self' || event.ctrlKey || event.metaKey || event.shiftKey) {
                            event.preventDefault()
                            follow(new URL(anchor.href, win.location.href))
                        }
                    }, true)
                    win.navigation.addEventListener('navigate', event => {
                        // The local outlet updates the current URL with replaceState.
                        if (event.hashChange || !event.cancelable || (event.destination.sameDocument && event.navigationType === 'replace')) return
                        event.preventDefault()
                        const dest = new URL(event.destination.url)
                        if (sameTenant(dest) && dest.pathname === '/logout') return logout()
                        if (event.navigationType === 'reload' && sameTenant(dest)) return open(dest.href, true)
                        if (event.formData || event.downloadRequest !== null) {
                            return notify('Esta operación requiere una conexión autenticada compatible.')
                        }
                        follow(dest)
                    })
                    if (access) {
                        doc.addEventListener('submit', event => {
                            event.preventDefault()
                            const form = event.target
                            if (!form.matches('.tenant-login form')) return
                            const email = form.elements.email.value.trim()
                            const password = form.elements.password.value
                            form.elements.password.value = ''
                            access.login(email, password)
                        }, true)
                        doc.addEventListener('DOMContentLoaded', () => {
                            const remember = doc.querySelector('#RememberMe')
                            if (!remember) return
                            remember.checked = access.remember
                            remember.parentElement.title = 'Recordar solo la empresa en este equipo'
                            remember.addEventListener('change', () => access.setRemember(remember.checked))
                        }, {once:true})
                    }
                    // Use the outer window's paint cycle even when the new document is hidden.
                    win.addEventListener('load', () => requestAnimationFrame(() => requestAnimationFrame(() => {
                        if (task.signal.aborted || !next.isConnected) return
                        frame?.remove()
                        frame = next
                        frame.title = 'SAB'
                        frame.classList.remove('preparing')
                        finish()
                    })), {once:true})
                    doc.write(html)
                    doc.close()
                } catch (error) {
                    if (!task.signal.aborted) {
                        task.abort()
                        fail(error.status)
                    }
                }
            }, 0), { once: true })
            container.append(next)
        } catch (error) {
            if (task.signal.aborted) return
            task.abort()
            if (frame && [403, 404].includes(error.status)) {
                notify('No se pudo abrir la opción. Comprueba los permisos y su disponibilidad en SAB.')
                return
            }
            fail(error.status)
        }
    }
    return { open, close }
}
