<template>
    <div>
        <div ref="source"></div>
        <button v-if="failed" type="button" class="btn btn-link" @click="load">
            No se pudo cargar el editor. Reintentar
        </button>
        <span v-else-if="!ready" role="status">Cargando editor…</span>
    </div>
</template>

<script>
export default {
    props: { value: String, config: Object },
    data: () => ({ ready: false, failed: false }),
    mounted() {
        this.load()
    },
    beforeDestroy() {
        this.disposed = true
        if (this.editor) this.editor.destroy()
    },
    watch: {
        value(text) {
            if (this.editor && this.editor.getData() !== (text || '')) {
                this.editor.setData(text || '')
            }
        },
    },
    methods: {
        async load() {
            this.failed = false
            try {
                const [{ default: ClassicEditor }] = await Promise.all([
                    import('@ckeditor/ckeditor5-build-classic'),
                    import('ckeditor5/ckeditor5.css'),
                ])
                if (this.disposed) return
                const editor = await ClassicEditor.create(this.$refs.source, this.config)
                if (this.disposed) {
                    await editor.destroy()
                    return
                }
                // El valor puede cambiar mientras se carga el módulo o se crea el editor.
                editor.setData(this.value || '')
                editor.model.document.on('change:data', () => {
                    const html = editor.getData()
                    if (html !== (this.value || '')) this.$emit('input', html)
                })
                this.editor = editor
                this.ready = true
            } catch {
                this.failed = true
            }
        },
    },
}
</script>
