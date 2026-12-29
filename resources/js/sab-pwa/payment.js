import Vue from './element.js'
import PaymentMethods from '../../../modules/Sale/Resources/assets/js/views/payment_method_types/index.vue'

// Only the two Sale components inherit this screen's transport and event bus.
const local = component => ({
    extends: component,
    beforeCreate() {
        this.$http = this.$parent.$http
        this.$eventHub = this.$parent.$eventHub
    },
})
const methods = local(PaymentMethods)
methods.components = { PaymentMethodTypesForm: local(PaymentMethods.components.PaymentMethodTypesForm) }

export default {
    props: ['send'],
    created() {
        this.$eventHub = new Vue()
        const call = (method, url, data) => {
            // Sale passes raw codes for GET/DELETE and encoded codes for PUT.
            // A two-character code can itself be a URL delimiter or a dot segment.
            const base = '/payment-method-types'
            if (![base, base + '/tables', base + '/records', base + '/active'].includes(url)) {
                const prefix = method === 'GET' ? base + '/record/' : base + '/'
                if (!url.startsWith(prefix)) throw Error('Ruta no disponible')
                const raw = url.slice(prefix.length)
                const code = method === 'PUT' ? decodeURIComponent(raw) : raw
                const bytes = new TextEncoder().encode(code)
                url = prefix + Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('')
            }
            return this.send(url.slice(1), data, method).then(data => ({ data }))
        }
        this.$http = {
            get: url => call('GET', url),
            post: (url, data) => call('POST', url, data),
            put: (url, data) => call('PUT', url, data),
            delete: url => call('DELETE', url, {}),
        }
    },
    beforeDestroy() {
        this.$eventHub.$off()
        this.$msgbox.close()
        this.$message.closeAll()
    },
    render(h) {
        return h(methods, { props: { typeUser: 'admin' }, class: 'payment-methods' })
    },
}
