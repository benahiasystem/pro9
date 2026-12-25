<!-- ######## INICIO TASAS COMERCIALES ######## -->
<template>
    <div class="col-md-6 pb-3">
        <section class="card-body h-100 sales-rate" v-loading="busy">
            <div class="header-card">
                <h5 class="rate-title">Tasa de cambio</h5>
                <p>Selecciona la tasa de cambio que utilizará la empresa en ventas.</p>
            </div>
            <div class="adv-conf-container">
                <div class="rate-content">
                    <div role="radiogroup" aria-label="Tasa de cambio de ventas">
                        <div v-for="option in options" :key="option.id" class="rate-option"
                             :class="{selected: mode === option.id}">
                            <label class="rate-choice">
                                <input type="radio" name="sales-rate-mode" v-model="mode" :value="option.id" :disabled="busy">
                                <span>{{ option.label }}</span>
                                <span v-if="option.id === 'bcv_usd'" class="rate-badge">Predeterminada</span>
                            </label>
                            <div v-if="option.id === 'manual' && mode === 'manual'" class="rate-manual">
                                <label for="sales-manual-rate">Valor en bolívares</label>
                                <el-input id="sales-manual-rate" v-model.trim="value" inputmode="decimal"
                                          maxlength="20" :disabled="busy" @keyup.enter.native="save">
                                    <template slot="prepend">Bs.</template>
                                </el-input>
                            </div>
                        </div>
                    </div>
                    <p v-if="error" role="alert" class="text-danger">{{ error }}</p>
                    <div class="rate-footer">
                        <small class="rate-status" aria-live="polite">
                            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                 stroke-width="2" stroke-linecap="round" aria-hidden="true">
                                <circle cx="12" cy="12" r="10"/><path d="M12 6v6l5 2"/>
                            </svg>
                            <span v-if="mode">
                                <span v-if="!changed && saved.updated_at">
                                    Última actualización <time :datetime="saved.updated_at">{{ updatedAt }}</time>
                                </span>
                                <span v-else-if="changed">Vista previa · Sin guardar</span>
                                <span class="rate-reference">{{ selectedLabel }} · {{ previewText }}</span>
                            </span>
                        </small>
                        <el-button type="primary" :disabled="busy || saved.version == null" @click="save">Guardar cambios</el-button>
                    </div>
                </div>
            </div>
        </section>
    </div>
</template>
<script>
import {normalizeExchangeRate} from '../../../../helpers/exchange-rate-math'
const url = '/configurations/sales-rate'
export default {
    data: () => ({saved: {}, previews: {}, mode: '', value: '', busy: false, error: '',
        options: [
            {id: 'bcv_usd', label: 'Dólar BCV'},
            {id: 'bcv_eur', label: 'Euro BCV'},
            {id: 'manual', label: 'Tasa de cambio manual'}
        ]}),
    computed: {
        selectedLabel() {
            return this.options.find(option => option.id === this.mode)?.label
        },
        manualRate() {
            try { return normalizeExchangeRate(this.value) }
            catch (_) { return null }
        },
        changed() {
            return this.mode !== this.saved.mode || (this.mode === 'manual' && this.manualRate !== this.saved.rate)
        },
        previewText() {
            if (this.mode === 'manual') {
                if (!this.value) return 'Ingresa el valor en bolívares'
                return this.manualRate ? 'Bs. ' + this.format(this.manualRate) : 'Valor inválido'
            }
            const preview = this.previews[this.mode]
            if (!preview || preview.pending) return 'Consultando…'
            if (!preview.rate) return 'Tasa no disponible'
            const amount = 'Bs. ' + this.format(preview.rate)
            if (preview.origin === 'temporary') return amount + ' (temporal)'
            return preview.warning ? amount + ' (última disponible)' : amount
        },
        updatedAt() {
            const [day, time] = this.saved.updated_at.split('T')
            const hour = Number(time.slice(0, 2))
            return day.split('-').reverse().join('/') + ' · ' + (hour % 12 || 12) + time.slice(2, 5)
                + (hour < 12 ? ' a. m.' : ' p. m.')
        }
    },
    watch: {
        mode(mode) {
            this.error = ''
            this.preview(mode)
        }
    },
    mounted() { this.load() },
    methods: {
        format(value) { return String(value).replace(/(\.\d\d\d*?)0+$/, '$1').replace('.', ',') },
        async preview(mode) {
            if (!mode || mode === 'manual') return
            const previews = this.previews
            if (mode === this.saved.mode && this.saved.rate) {
                this.$set(previews, mode, this.saved)
                return
            }
            if (previews[mode]?.rate || previews[mode]?.pending) return
            this.$set(previews, mode, {pending:true})
            try {
                const {data} = await this.$http.get(url, {params:{preview:mode}})
                this.$set(previews, mode, data)
            } catch (_) {
                this.$set(previews, mode, {rate:null})
            }
        },
        async load() {
            this.busy = true
            try {
                this.saved = (await this.$http.get(url)).data
                this.previews = {}
                this.mode = this.saved.mode
                this.preview(this.mode)
                this.value = this.saved.manual ? this.format(this.saved.manual) : ''
            } catch (_) { this.error = 'No se pudo cargar la configuración de ventas.' }
            finally { this.busy = false }
        },
        async save() {
            if (this.busy || this.saved.version == null) return
            this.busy = true
            this.error = ''
            try {
                const value = this.mode === 'manual' ? normalizeExchangeRate(this.value.replace(',', '.')) : null
                this.saved = (await this.$http.put(url, {mode: this.mode, value, version: this.saved.version})).data
                this.preview(this.mode)
                this.$message.success('Tasa de ventas guardada para las nuevas operaciones.')
            } catch (e) {
                if (e.response?.status === 409) await this.load()
                this.error = e.response?.data?.message || 'Indica una tasa positiva de hasta ocho decimales.'
            } finally { this.busy = false }
        }
    }
}
</script>
<style scoped>
.sales-rate {
    --rate-blue: var(--primary-color, #124de1);
    --rate-ink: #152044;
    --rate-muted: #495570;
    --rate-rule: #d6deea;
    --rate-fill: #eaf3ff;
    --rate-tag: #dfedff;
    --rate-tag-text: #1247c1;
    container-type: inline-size;
    padding: 18px;
}
html.dark .sales-rate {
    --rate-ink: #f1f5ff;
    --rate-muted: #c5d1e8;
    --rate-rule: #40506c;
    --rate-fill: #20365c;
    --rate-tag: #274679;
    --rate-tag-text: #d5e6ff;
    --rate-blue: #84b2ff;
}
.advanced-settings .sales-rate.card-body .header-card { border: 0; margin-bottom: 8px; }
.advanced-settings .sales-rate .header-card .rate-title {
    display: flex;
    align-items: center;
    gap: 11px;
    color: var(--rate-blue);
    font-size: 17px !important;
    font-weight: 700;
    text-transform: uppercase;
    margin: 0 0 7px;
}
.rate-title::before { content: ''; width: 10px; height: 10px; border-radius: 50%; background: currentColor; }
.sales-rate .header-card p { margin: 0; color: var(--rate-ink); font-size: 15px; line-height: 1.5; }
.rate-content { width: 100%; color: var(--rate-ink); }
.rate-option { border-bottom: 1px solid var(--rate-rule); }
.rate-option.selected {
    background: var(--rate-fill);
    border: 0;
    border-radius: 8px;
    margin: 9px -6px 0;
    padding: 0 6px;
}
.sales-rate .rate-choice {
    display: flex;
    align-items: center;
    gap: 13px;
    padding: 10px 5px;
    min-height: 43px;
    margin: 0;
    cursor: pointer;
    font-size: 15px;
    line-height: 1.35;
    font-weight: 500;
    color: var(--rate-ink);
}
.rate-choice input[type="radio"] {
    appearance: none;
    width: 19px;
    height: 19px;
    margin: 0;
    flex: none;
    border: 2px solid #919bad;
    border-radius: 50%;
    cursor: pointer;
}
.rate-choice input:checked { border-color: var(--rate-blue); background: radial-gradient(circle, var(--rate-blue) 49%, transparent 53%); }
.rate-choice input:focus-visible { outline: 2px solid var(--rate-blue); outline-offset: 3px; }
.selected .rate-choice { font-weight: 700; }
.rate-badge {
    background: var(--rate-tag);
    color: var(--rate-tag-text);
    border-radius: 6px;
    padding: 3px 8px;
    font-size: 13px;
    font-weight: 500;
}
.rate-manual {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    align-items: center;
    gap: 24px;
    padding: 1px 16px 16px 37px;
}
.sales-rate .rate-manual label { color: var(--rate-ink); font-size: 15px; margin: 0; }
.rate-manual .el-input {
    min-width: 0;
    border-radius: 6px;
    border: 1px solid #a0aec1;
    overflow: hidden;
}
.rate-manual .el-input:focus-within { border-color: var(--rate-blue); box-shadow: 0 0 0 2px var(--rate-tag); }
/* El tema global redondea y colorea cada parte de los grupos de Element UI. */
.sales-rate .rate-manual ::v-deep .el-input__inner,
.sales-rate .rate-manual ::v-deep .el-input-group__prepend {
    border: 0 !important;
    border-radius: 0 !important;
    height: 34px !important;
    line-height: 34px !important;
    color: var(--rate-ink) !important;
    background: var(--rate-field, white) !important;
    box-shadow: none !important;
    font-size: 15px;
}
.sales-rate .rate-manual ::v-deep .el-input-group__prepend {
    border-right: 1px solid #bdc7d6 !important;
    background: var(--rate-prefix, #f5f7fa) !important;
    padding: 0 13px;
}
html.dark .sales-rate { --rate-field: #131f36; --rate-prefix: #253452; }
.rate-footer { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 14px; margin-top: 21px; }
.rate-status { display: flex; align-items: flex-start; gap: 8px; color: var(--rate-muted); font-size: 13px; line-height: 1.5; }
.rate-status svg { flex: none; margin-top: 1px; }
.rate-reference { display: block; }
.sales-rate .rate-footer .el-button { font-size: 15px !important; font-weight: 600; min-height: 38px; padding: 9px 17px; }
.sales-rate [role="alert"] { margin: 12px 0 0; }
@container (max-width: 470px) {
    .rate-manual { grid-template-columns: minmax(0, 1fr); gap: 6px; padding-right: 6px; }
    .rate-footer .el-button { width: 100%; }
    .rate-choice { flex-wrap: wrap; }
}
</style>
<!-- ######## FIN TASAS COMERCIALES ######## -->
