import { createModuleStore } from '../store'

// Only mounted inside the authenticated SAB frame. The web keeps its original Blade root.
function updateMenu(url) {
    const nav = document.querySelector('#menu')
    if (!nav) return
    for (const item of nav.querySelectorAll('li.nav-active')) item.classList.remove('nav-active')
    for (const link of nav.querySelectorAll('a[href]')) {
        if (link.origin !== location.origin || link.pathname !== url.pathname || link.hash) continue
        let item = link.closest('li')
        item?.classList.add('nav-active')
        while ((item = item?.parentElement?.closest('li.nav-parent'))) {
            item.classList.add('nav-active', 'nav-expanded')
            item.querySelector(':scope > ul')?.style.removeProperty('display')
        }
    }
}

// Existing forms share a bus with the header. Limit subscriptions to their owning component,
// including the older components that were previously discarded with the entire document.
export function bindModuleEvents(Vue) {
    const hub = Vue.prototype.$eventHub
    const listeners = new WeakMap()
    Vue.mixin({
        beforeCreate() {
            const parent = this.$parent
            if (!parent || (parent.$options.name !== 'SabPwaOutlet' && !listeners.has(parent))) return
            if (parent.$options.name === 'SabPwaOutlet' && parent.screen) {
                // A normal web navigation creates a clean store for every module.
                this.$store = parent.moduleStore
            }
            const owned = new Set()
            listeners.set(this, owned)
            const proxy = this.$eventHub = Object.create(hub)
            proxy.$on = (names, handler) => {
                if (this._isBeingDestroyed || this._isDestroyed) return proxy
                for (const name of [].concat(names)) {
                    const callback = (...args) => handler.apply(hub, args)
                    owned.add({ name, handler, callback })
                    hub.$on(name, callback)
                }
                return proxy
            }
            proxy.$off = (names, handler) => {
                for (const entry of owned) {
                    if (names && ![].concat(names).includes(entry.name)) continue
                    if (handler && entry.handler !== handler) continue
                    hub.$off(entry.name, entry.callback)
                    owned.delete(entry)
                }
                return proxy
            }
            proxy.$emit = hub.$emit.bind(hub)
        },
        destroyed() {
            if (listeners.has(this)) this.$eventHub.$off()
        },
    })
}

export default {
    name: 'SabPwaOutlet',
    props: ['layout', 'welcome'],
    data: () => ({ screen: null }),
    mounted() {
        // The original dashboard's permission-specific welcome actions stay in this window only.
        if (this.welcome) this.welcomeCard = this.$slots.default.find(node => node.elm?.classList?.contains('welcome-component'))
        this.stylesByTag = JSON.parse(document.querySelector('#sab-module-styles')?.textContent || '{}')
        this.startTags = this.$slots.default.map(node => node.asyncMeta?.tag || node.componentOptions?.tag || node.tag)
        window.sabModule = {
            layout: this.layout, show: this.show,
            back: () => this.screen && this.screen.variant !== 'main' ? this.returnTo : null,
        }
    },
    beforeDestroy() {
        this.restoreLayout?.()
        this.clearExtras()
        delete window.sabModule
    },
    methods: {
        // Keep the exact cascade order of the original header, active module and shared widgets.
        // Vite remembers imports, so retain detached public links for subsequent visits.
        updateStyles(tags) {
            const paths = names => [...new Set(names.flatMap(name => this.stylesByTag[name] || []))]
            const links = [...document.querySelectorAll('link[rel=stylesheet]:not([data-sab-global])')]
            if (!this.styleAnchor) {
                this.styleAnchor = document.createComment('SAB')
                const previous = paths(this.startTags)
                const first = links.find(link => previous.includes(new URL(link.href).pathname))
                if (first) first.before(this.styleAnchor)
                else document.head.append(this.styleAnchor)
                this.moduleLinks = new Map()
            }
            const mine = new Set(paths([...this.startTags, ...tags]))
            for (const link of links) {
                const path = new URL(link.href).pathname
                if (mine.has(path) && !this.moduleLinks.has(path)) this.moduleLinks.set(path, link)
            }
            const visible = paths(tags)
            for (const [path, link] of this.moduleLinks) {
                if (!visible.includes(path)) link.remove()
            }
            for (const path of visible) {
                const link = this.moduleLinks.get(path)
                if (link) this.styleAnchor.before(link)
            }
            this.startTags = tags
        },
        clearExtras() {
            for (const extra of this.extras || []) extra.remove()
            this.extras = []
            this.detachHook?.()
            this.detachHook = null
        },
        applyLayout(variant) {
            this.restoreLayout?.()
            this.restoreLayout = null
            if (variant === 'main') return
            const root = document.querySelector('#main-wrapper')
            const hidden = []
            const hide = el => {
                if (!el) return
                hidden.push([el, el.style.display, el.style.getPropertyPriority('display')])
                el.style.setProperty('display', 'none', 'important')
            }
            const original = root.className
            for (const child of root.children) {
                if (child !== this.$el) hide(child)
            }
            hide(document.querySelector('#sidebar-left'))
            const bodyClass = document.body.className
            const htmlClass = document.documentElement.className
            const placeholder = document.createComment('SAB layout')
            if (variant === 'pos') {
                root.className = 'content-body-r'
                document.documentElement.className = 'fixed sidebar-light no-mobile-device custom-scroll'
            } else {
                // Preserve the original Vue root, event handlers and menu while matching the standalone Blade DOM.
                root.before(placeholder)
                hide(root.closest('section.body'))
                document.body.prepend(root)
                root.className = variant === 'editor' ? 'pt-0' : ''
                // Porto normally applies "loaded" on window.load. Module navigation keeps the same document.
                document.body.className = variant === 'menu' ? 'loaded' : ['detail', 'web'].includes(variant) ? 'body-web' : ''
                document.documentElement.className = ['menu', 'mobile'].includes(variant) ? '' : 'sidebar-light sidebar-left-big-icons'
            }
            this.restoreLayout = () => {
                placeholder.replaceWith(root)
                document.body.className = bodyClass
                document.documentElement.className = htmlClass
                root.className = original
                for (const [el, display, priority] of hidden) el.style.setProperty('display', display, priority)
            }
        },
        async show(payload, href, signal) {
            if (payload.layout !== this.layout || (payload.welcome && (!this.welcomeCard || this.welcome !== payload.welcome))) {
                return false
            }
            const components = this.$options._base.options.components
            const loaded = Object.create(null)
            const prepare = async node => {
                if (typeof node === 'string') return
                if (node.tag.includes('-')) {
                    const factory = components[node.tag]
                    if (!factory) throw Error('Vista fuera del registro de SAB')
                    // Resolve Vue's original lazy imports and their styles before replacing the view.
                    const module = factory.cid != null ? factory : await factory()
                    loaded[node.tag] = module.default || module
                }
                await Promise.all(node.children.map(prepare))
            }
            const extras = []
            const variant = payload.variant || 'main'
            try {
                const preloadStyle = async value => {
                    const link = document.createElement('link')
                    link.rel = 'stylesheet'
                    link.href = value
                    link.media = 'not all'
                    extras.push(link)
                    await new Promise((resolve, reject) => {
                        link.onload = resolve
                        link.onerror = reject
                        signal.addEventListener('abort', () => { link.remove(); reject() }, { once: true })
                        document.head.append(link)
                    })
                }
                for (const [name, value] of Object.entries(payload.styles || {})) {
                    if (name === 'pos') {
                        await preloadStyle(value)
                    } else {
                        const style = document.createElement('style')
                        style.textContent = value
                        extras.push(style)
                    }
                }
                const tasks = payload.nodes.map(prepare)
                if (variant !== 'main' && variant !== 'pos') {
                    tasks.push(import('./standalone').then(async ({ prepareLayout }) => {
                        const css = await prepareLayout(variant)
                        if (variant === 'mobile') this.mobileShell = css.html
                        const style = document.createElement('style')
                        style.textContent = css.styles
                        extras.push(style)
                    }))
                }
                await Promise.all(tasks)
            } catch {
                extras.forEach(element => element.remove())
                return false
            }
            if (signal.aborted) {
                extras.forEach(element => element.remove())
                return false
            }
            const dest = new URL(href, location.href)
            if (dest.origin !== location.origin) return false
            const editor = this.screen?.variant === 'editor' && this.$children[0]
            if (editor && (editor.isDirty || (editor.infoFields?.length && editor.selectTemplate === null))
                && !window.confirm('Hay cambios sin guardar en la etiqueta. ¿Salir del editor?')) {
                extras.forEach(element => element.remove())
                return true
            }
            if (!this.screen || this.screen.variant === 'main') this.returnTo = location.href
            this.clearExtras()
            this.updateStyles(Object.keys(loaded))
            const togglePos = dest.pathname === '/pos' && location.pathname === '/pos'
                && this.screen?.nodes[0]?.tag === 'tenant-pos-index' && payload.nodes[0]?.tag === 'tenant-pos-index'
                && (this.screen.variant === 'pos') !== (payload.variant === 'pos')
            if (!togglePos) this.moduleStore = createModuleStore()
            this.applyLayout(variant)
            this.extras = extras
            for (const extra of extras) {
                extra.media = 'all'
                if (!extra.isConnected) document.head.append(extra)
            }
            history.replaceState(null, '', href)
            updateMenu(dest)
            document.documentElement.classList.toggle('page-home', dest.pathname === '/home')
            document.documentElement.classList.toggle('newinvoice', payload.invoice)
            document.documentElement.classList.toggle('sidebar-left-collapsed', payload.collapsed)
            this.screen = {
                // Fullscreen only changes the layout. Keep the original cart and its store mounted.
                menu: payload.menu, nodes: togglePos ? this.screen.nodes : payload.nodes, welcome: payload.welcome, loaded, variant,
                key: togglePos ? this.screen.key : (this.screen?.key || 0) + 1,
            }
            await this.$nextTick()
            if (variant === 'menu') {
                const top = this.$el.querySelector('#scroll-top')
                const onScroll = () => top.classList.toggle('fixed', window.scrollY >= 400)
                window.addEventListener('scroll', onScroll, { passive: true })
                this.detachHook = () => window.removeEventListener('scroll', onScroll)
            } else if (payload.hook === 'scroll') {
                const sync = e => {
                    const tables = '.tableScrollTop,.tableWide-wrapper'
                    if (!e.target.matches?.(tables)) return
                    for (const table of this.$el.querySelectorAll(tables)) table.scrollLeft = e.target.scrollLeft
                }
                this.$el.addEventListener('scroll', sync, true)
                this.detachHook = () => this.$el.removeEventListener('scroll', sync, true)
            } else if (payload.hook === 'card') {
                const button = this.$el.querySelector('#card-click')
                button?.addEventListener('click', () => this.$el.querySelector('#card-section')?.classList.remove('card-collapsed'), { once: true })
            }
            window.scrollTo(0, 0)
            await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))
            return true
        },
    },
    render(h) {
        const screen = this.screen
        const renderNode = node => {
            if (typeof node === 'string') return node
            const attrs = {}
            for (const [key, value] of Object.entries(node.attrs)) {
                if (key.startsWith(':')) attrs[key.slice(1)] = JSON.parse(value)
                else attrs[key] = value
            }
            const data = { attrs }
            if (attrs.target === '_blank') attrs.rel = 'noopener'
            if (attrs.class) {
                data.staticClass = attrs.class
                delete attrs.class
            }
            if (attrs.slot) {
                data.slot = attrs.slot
                delete attrs.slot
            }
            const children = node.children.map(renderNode)
            if (screen.variant === 'menu' && node.tag === 'a' && attrs.href === '#') {
                children.push(h('span', { staticClass: 'mmenu-btn' }))
                data.on = { click(event) {
                    event.preventDefault()
                    const list = event.currentTarget.nextElementSibling
                    if (!list) return
                    list.style.display = list.parentElement.classList.toggle('open') ? 'block' : 'none'
                } }
            }
            return h(screen.loaded[node.tag] || node.tag, data, children)
        }
        const children = screen ? screen.nodes.map(renderNode) : this.$slots.default
        if (screen?.welcome) children.unshift(this.welcomeCard)
        if (screen?.variant === 'web' || screen?.variant === 'detail') {
            const column = screen.variant === 'web' ? 'col-md-6' : 'col-md-12'
            return h('div', { key: screen.key, staticClass: 'row' }, [h('div', { staticClass: column }, children)])
        }
        if (screen?.variant === 'menu') {
            const close = () => document.body.classList.remove('mmenu-active')
            return h('div', { key: screen.key, style: { display: 'contents' } }, [
                h('div', { staticClass: 'page-wrapper' }, [
                    h('main', { staticClass: 'main', style: { margin: '40px 0' } }, children),
                    h('footer', { staticClass: 'footer' }),
                ]),
                h('div', { staticClass: 'mobile-menu-overlay', on: { click: close } }),
                h('div', { staticClass: 'mobile-menu-container', on: {
                    click: e => { if (e.target.closest('.mobile-menu-close')) close() },
                } }, screen.menu.map(renderNode)),
                h('a', { attrs: { id: 'scroll-top', href: '#top', title: 'Top', role: 'button' },
                    on: { click(e) { e.preventDefault(); window.scrollTo({ top: 0, behavior: 'smooth' }) } },
                }, [h('i', { staticClass: 'icon-angle-up' })]),
            ])
        }
        if (screen?.variant === 'mobile') {
            return h('iframe', { key: screen.key, attrs: { title: 'LiveApp', sandbox: 'allow-scripts', srcdoc: this.mobileShell },
                style: { display: 'block', width: '100%', height: '100vh', border: 'none' } })
        }
        return h('div', { key: screen?.key || 0, style: { display: 'contents' } }, children)
    },
}
