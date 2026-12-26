// Element UI emite "open" al cambiar visible de false a true. Montamos
// una sola vez y esperamos los catálogos antes de activar esa transición.
export default function deferredDialog(load) {
    return {
        inheritAttrs: false,
        props: { showDialog: Boolean },
        data: () => ({ formComponent: null, ready: false, loading: false }),
        beforeDestroy() {
            if (this.notice) this.notice.close()
        },
        watch: {
            loading(active) {
                if (active) {
                    this.notice = this.$message({
                        message: 'Cargando formulario…',
                        iconClass: 'el-icon-loading',
                        duration: 0,
                    })
                } else if (this.notice) {
                    this.notice.close()
                    this.notice = null
                }
            },
            showDialog: {
                immediate: true,
                async handler(visible) {
                    if (!visible || this.formComponent || this.loading) return
                    this.loading = true
                    try {
                        this.formComponent = (await load()).default
                    } catch {
                        this.loadFailed()
                    }
                },
            },
        },
        errorCaptured(error, vm, info) {
            if (this.loading && vm.$parent === this && info.startsWith('created hook')) {
                this.loadFailed()
                return false
            }
        },
        methods: {
            loadFailed() {
                this.loading = false
                this.formComponent = null
                this.$emit('update:showDialog', false)
                this.$message.error('No se pudo cargar el formulario. Vuelve a intentarlo.')
            },
            catalogsReady() {
                this.loading = false
                this.ready = true
            },
        },
        render(h) {
            if (!this.formComponent) return h()
            return h(this.formComponent, {
                props: { ...this.$attrs, showDialog: this.ready && this.showDialog },
                on: { ...this.$listeners, 'catalogs-ready': this.catalogsReady },
            })
        },
    }
}
