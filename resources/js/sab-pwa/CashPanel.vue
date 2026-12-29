<template>
    <section aria-label="Turnos">
        <p v-if="busy" role="status">Consultando…</p>
        <template v-else>
            <button v-if="options.canOpen && !opening" @click="start">Abrir mi caja</button>
            <form v-if="opening" class="editor" autocomplete="off" @submit.prevent="open">
                <strong>Efectivo inicial</strong>
                <label v-for="code in ['VES', 'USD']" :key="code">Saldo inicial {{ code }}
                    <input v-model.trim="balances[code]" inputmode="decimal" required maxlength="31"
                        pattern="[0-9]{1,18}([.,][0-9]{1,12})?" :disabled="saving">
                </label>
                <div>
                    <button :disabled="saving">Confirmar apertura</button>
                    <button class="light" type="button" :disabled="saving" @click="opening = false">Cancelar</button>
                </div>
            </form>
            <p v-if="error" role="alert">{{ error }}</p>
            <p v-if="!rows.length">No se encontraron resultados.</p>
            <table v-else>
                <thead><tr><th>Responsable</th><th>Apertura</th><th>Cierre</th><th>Arqueo</th><th>Saldo VES</th><th>Saldo USD</th><th>Acción</th></tr></thead>
                <tbody><tr v-for="turn in rows" :key="turn.id">
                    <td>{{ turn.name }}</td><td>{{ turn.opened }}</td><td>{{ turn.closed }}</td>
                    <td>{{ turn.state }}</td><td>{{ turn.ves }}</td><td>{{ turn.usd }}</td>
                    <td><button v-if="turn.open" :disabled="opening" @click="$refs.count.open(turn.id)">Arqueo</button></td>
                </tr></tbody>
            </table>
        </template>
        <reconciliation ref="count" resource="caja" @closed="$emit('refresh')" />
    </section>
</template>

<script>
import Vue from './element.js'
import CashReconciliation from '../components/CashReconciliation.vue'

export default {
    components: {
        Reconciliation: {
            extends: CashReconciliation,
            beforeCreate() {
                this.$eventHub = new Vue()
                const send = this.$parent.send
                const request = (url, body, method) => {
                    if (!/^\/caja\/close\/\d+(?:\/preview)?$/.test(url)) throw Error('Turno inválido')
                    return send(url.slice(1), body, method).then(data => ({ data }))
                }
                this.$http = {
                    get: url => request(url, null, 'GET'),
                    post: (url, body) => request(url, body, 'POST'),
                }
            },
        },
    },
    props: ['rows', 'options', 'busy', 'send'],
    data: () => ({ opening: false, saving: false, error: '', balances: {} }),
    beforeDestroy() { this.$message.closeAll() },
    methods: {
        start() {
            this.balances = { VES: '', USD: '' }
            this.error = ''
            this.opening = true
        },
        async open() {
            if (this.saving) return
            this.saving = true
            this.error = ''
            try {
                const { VES, USD } = this.balances
                const opening_balances = { VES: VES.replace(',', '.'), USD: USD.replace(',', '.') }
                const result = await this.send('caja/abrir', { opening_balances }, 'POST')
                if (!result.success) throw Error()
                this.opening = false
                this.$emit('refresh')
            } catch (e) {
                this.error = Object.values(e.fields || {}).flat()[0] || e.notice || 'No se pudo confirmar la apertura.'
            } finally {
                this.saving = false
            }
        },
    },
}
</script>
