<template>
    <el-dialog :visible.sync="visible" :title="'Cierre de caja · ' + turn" width="min(540px, 94vw)"
               append-to-body :close-on-click-modal="false" :show-close="!busy" :close-on-press-escape="!busy">
        <div v-if="busy && !expected" role="status">Consultando saldo de efectivo…</div>
        <div v-if="error" class="alert alert-warning" role="alert">{{ error }}</div>
        <template v-if="expected">
            <p>Cuente solo el efectivo. Si no hay billetes o monedas, escriba 0.</p>
            <div v-for="row in amounts" :key="row.currency" class="cash-count">
                <div>
                    <strong>{{ row.currency === 'VES' ? 'Bolívares' : 'Dólares' }}</strong>
                    <div>Esperado · {{ expected[row.currency] }}</div>
                </div>
                <label>Contado ({{ row.currency }})
                    <input v-model="counted[row.currency]" class="form-control" inputmode="decimal"
                           :disabled="busy" maxlength="31" autocomplete="off" placeholder="0,00">
                </label>
                <div aria-live="polite" :class="row.sign ? 'text-danger' : 'text-success'">
                    <template v-if="row.difference !== null">
                        {{ row.sign < 0 ? 'Faltante' : row.sign > 0 ? 'Sobrante' : 'Cuadrada' }} · {{ row.difference }}
                    </template>
                    <span v-else-if="counted[row.currency]" class="text-danger">Importe inválido</span>
                </div>
            </div>
            <label v-if="needsReason" class="w-100 mt-3">Justificación de las diferencias (obligatoria)
                <textarea v-model="reason" class="form-control" rows="3" maxlength="500" :disabled="busy"></textarea>
            </label>
        </template>
        <div slot="footer">
            <el-button :disabled="busy" @click="visible = false">Cancelar</el-button>
            <el-button type="primary" :loading="busy" :disabled="!valid" @click="confirm">Cerrar caja</el-button>
        </div>
    </el-dialog>
</template>
<script>
import { exactAmount } from '../helpers/exchange-rate-math'

export default {
    props: { resource: { type: String, required: true } },
    data: () => ({
        turn: null, visible: false, busy: false, expected: null,
        counted: { VES: '', USD: '' }, reason: '', error: ''
    }),
    computed: {
        endpoint() { return '/' + this.resource + '/close/' + this.turn },
        amounts() {
            if (!this.expected) return []
            return ['VES', 'USD'].map(currency => {
                const value = this.counted[currency].trim().replace(',', '.')
                if (!/^\d{1,18}(\.\d{1,12})?$/.test(value)) return { currency, difference: null }
                const difference = exactAmount(value).minus(this.expected[currency])
                return { currency, value, difference: difference.decimal(), sign: difference.compare(0) }
            })
        },
        needsReason() { return this.amounts.some(row => !!row.sign) },
        valid() {
            return !this.busy && this.amounts.length === 2 && this.amounts.every(row => row.difference !== null)
                && (!this.needsReason || !!this.reason.trim())
        }
    },
    methods: {
        open(id) {
            if (this.busy) return
            this.turn = id
            this.counted = { VES: '', USD: '' }
            this.reason = this.error = ''
            this.visible = true
            return this.preview()
        },
        async preview() {
            this.busy = true
            this.expected = null
            try {
                const { data } = await this.$http.get(this.endpoint + '/preview')
                if (String(data.cash_id) !== String(this.turn)) throw new Error()
                this.expected = data.expected
            } catch (e) {
                this.error = e.response?.data?.message || 'No se pudo consultar la caja. Cancele y vuelva a intentarlo.'
            } finally {
                this.busy = false
            }
        },
        async confirm() {
            if (!this.valid) return
            const counted = Object.fromEntries(this.amounts.map(row => [row.currency, row.value]))
            this.busy = true
            this.error = ''
            try {
                const { data } = await this.$http.post(this.endpoint, {
                    counted, expected: this.expected, reason: this.needsReason ? this.reason.trim() : null
                })
                if (!data.success) {
                    this.error = data.message || 'No se pudo cerrar la caja.'
                    return
                }
                this.visible = false
                if (data.already_closed) this.$message.warning(data.message)
                else this.$message.success(data.message)
                this.$emit('closed')
                this.$eventHub.$emit('closeCash', this.turn)
                this.$eventHub.$emit('reloadData')
            } catch (e) {
                const response = e.response
                this.error = Object.values(response?.data?.errors || {}).flat()[0]
                    || response?.data?.message || 'No se pudo confirmar el cierre.'
                if (response?.status === 409) await this.preview()
            } finally {
                this.busy = false
            }
        }
    }
}
</script>
<style scoped>
.cash-count { display:grid; grid-template-columns:1fr 1fr; gap:6px 16px; align-items:center;
    border-top:1px solid #a0a6ae66; padding:12px 0; overflow-wrap:anywhere }
.cash-count label { margin:0; min-width:0 }
.cash-count > :last-child { grid-column:1/-1 }
@media(max-width:400px) { .cash-count {grid-template-columns:1fr} }
</style>
