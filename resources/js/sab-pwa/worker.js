const prefix = 'sab-pwa-ui-'
const version = prefix + '__VERSION__'
const assets = __ASSETS__
const modules = __MODULES__
const home = '/sab-pwa/index.html'

self.addEventListener('install', event => {
    event.waitUntil((async () => {
        const cache = await caches.open(version)
        try {
            for (const [path, integrity] of Object.entries(assets)) {
                const response = await fetch(path, {
                    credentials: 'omit', cache: 'no-store', redirect: 'error', integrity,
                })
                if (response.status !== 200 || response.type !== 'basic') throw Error('Recurso no disponible')
                await cache.put(path, response)
            }
        } catch (error) {
            await caches.delete(version)
            throw error
        }
    })())
})

async function removeStaleShells() {
    const keys = await caches.keys()
    if (self.registration?.waiting || self.registration?.installing) return
    for (const key of keys) {
        if (key.startsWith(prefix) && key !== version) await caches.delete(key)
    }
}

self.addEventListener('activate', event => {
    event.waitUntil((async () => {
        await removeStaleShells()
        await self.clients.claim()
    })())
})

self.addEventListener('fetch', event => {
    const request = event.request
    const url = new URL(request.url)
    if (request.method !== 'GET' || url.origin !== self.location.origin || url.search) return
    const path = url.pathname === '/sab-pwa/' ? home : url.pathname
    // Only content-addressed public Vite files. Never cache a view, a tenant response or an API.
    if (Object.hasOwn(modules, path)) {
        event.respondWith(caches.open(version).then(async cache => {
            const entry = await cache.match(path)
            if (entry) return entry
            const fresh = await fetch(path, {
                credentials: 'omit', cache: 'default', redirect: 'error', integrity: modules[path],
            })
            if (fresh.status === 200 && fresh.type === 'basic' && !/private|no-store/i.test(fresh.headers.get('Cache-Control') || '')) {
                await cache.put(path, fresh.clone()).catch(() => {})
            }
            return fresh
        }).catch(() => fetch(request)))
        return
    }
    if (!Object.hasOwn(assets, path)) return
    // A previous worker can finish opening its cache while the new one takes control.
    // Reconcile only on a fresh shell navigation, never during an installation.
    if (path === home && request.mode === 'navigate') event.waitUntil(removeStaleShells())
    event.respondWith(caches.open(version).then(async cache => (await cache.match(path)) || fetch(request)))
})
