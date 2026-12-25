// ######## INICIO TASAS COMERCIALES ########
import {normalizeExchangeRate} from '../helpers/exchange-rate-math'

export async function resolveSalesRate(vm, date, reserve) {
    const fetch = async () => (await vm.$http.post('/sales-rates/resolve', {date, reserve})).data
    let result = await fetch()
    if (result.needs_temporary) {
        if (!result.can_set_temporary) throw new Error('Solicite a un usuario autorizado una tasa temporal de ventas.')
        const name = result.mode === 'bcv_eur' ? 'Euro BCV' : 'Dólar BCV'
        const {value} = await vm.$prompt('No hay historial de ' + name + '. Ingrese una tasa en Bs. para todas las cajas hasta recuperar el servicio.',
            'Tasa temporal de ventas', {confirmButtonText: 'Aplicar', cancelButtonText: 'Cancelar',
                inputValidator: input => {
                    try { normalizeExchangeRate(input); return true }
                    catch (_) { return 'Indique una tasa positiva con hasta ocho decimales.' }
                }})
        try {
            await vm.$http.post('/sales-rates/temporary', {mode: result.mode, version: result.version, value})
        } catch (e) {
            if (e.response?.status !== 409) throw e
        }
        result = await fetch()
    }
    if (!result.rate) throw new Error('No hay tasa de ventas disponible. Vuelva a intentarlo.')
    if (result.warning) {
        const label = result.source === 'temporary' ? 'Tasa temporal' : 'Última tasa disponible'
        const name = result.mode === 'bcv_eur' ? 'Euro BCV' : 'Dólar BCV'
        vm.$message.warning(label + ' · ' + name + ' · Bs. ' + result.rate + ' · ' + result.date)
    }
    return result
}

export const salesRate = {
    provide() { return {prepareSalesRate: () => this.prepareSalesRate()} },
    computed: {
        salesRateLabel() {
            const source = this.form?.exchange_rate_source || ''
            if (source.startsWith('bcv_eur')) return 'Euro BCV'
            if (source === 'manual') return 'Tasa manual'
            if (source === 'temporary') return 'Tasa temporal'
            return source.startsWith('bcv_usd') ? 'Dólar BCV' : 'Tasa de venta'
        }
    },
    methods: {
        async searchExchangeRateByDate(date) {
            const form = this.form
            if (form.id && form.exchange_rate_sale) return form.exchange_rate_sale
            if (form.items?.length && form.sales_rate_claim_id && form._salesRateDate === date) return form.exchange_rate_sale
            if (form.items?.length && !form.quotation_id && !form.sale_note_id) {
                if (!await this.prepareSalesRate()) throw new Error('Tasa pendiente')
                return form.exchange_rate_sale
            }
            try {
                const result = await resolveSalesRate(this, date, false)
                if (this.form !== form || form.date_of_issue !== date) return this.form.exchange_rate_sale
                if (!form.items?.length) this.$set(form, 'exchange_rate_source', result.source)
                return form.sales_rate_claim_id && form.items?.length ? form.exchange_rate_sale : result.rate
            } catch (e) {
                this.salesRateError(e)
                if (this.posRatePending !== undefined) throw e
                return null
            }
        },
        salesRateError(e) {
            if (e === 'cancel' || e === 'close') return
            this.$message.error(e.response?.data?.errors?.exchange_rate_sale?.[0] || e.response?.data?.message || e.message || 'No se pudo consultar la tasa.')
        },
        async ensureSalesRateForSubmit() {
            const form = this.form
            if (!form.items?.length || form.id || this.isUpdateDocument || form.quotation_id || form.sale_note_id ||
                form.order_note_id || form.sale_notes_relateds?.length || form.technical_service_id || form.dispatch_id || form.dispatches_relateds?.length) return true
            if (form.sales_rate_claim_id && form._salesRateDate === form.date_of_issue) return true
            const previous = form.exchange_rate_sale
            if (!await this.prepareSalesRate()) return false
            if (String(previous) === String(form.exchange_rate_sale)) return true
            this.changeCurrencyType()
            this.$message.warning('La tasa se actualizó. Revise el total antes de guardar.')
            return false
        },
        async prepareSalesRate() {
            const form = this.form
            const date = form.date_of_issue
            if (form.id && form.exchange_rate_sale) return true
            if (form.items?.length && form.sales_rate_claim_id && form._salesRateDate === date) return true
            if (this._salesPending?.form === form && this._salesPending.date === date && Object.is(this._salesPending.generation, this.posCartGeneration)) return this._salesPending.promise
            const pending = {form, date, generation: this.posCartGeneration}
            this._salesPending = pending
            pending.promise = resolveSalesRate(this, date, true).then(async result => {
                if (this._isDestroyed || this.form !== form || form.date_of_issue !== date || this._salesPending !== pending ||
                    !Object.is(pending.generation, this.posCartGeneration)) return false
                if (this.posRatePending && !form.items?.length) {
                    // The reservation supersedes the initial POS preview.
                    this._posRateRequest = (this._posRateRequest || 0) + 1
                    this.posRatePending = false
                    this.exchangeRateError = ''
                }
                form.exchange_rate_sale = result.rate
                this.$set(form, 'sales_rate_claim_id', result.claim)
                this.$set(form, '_salesRateDate', date)
                this.$set(form, 'exchange_rate_source', result.source)
                this.$set(form, 'exchange_rate_date', result.date)
                await this.$nextTick()
                return true
            }).catch(e => { this.salesRateError(e); return false })
                .finally(() => { if (this._salesPending === pending) this._salesPending = null })
            return pending.promise
        }
    }
}
// ######## FIN TASAS COMERCIALES ########
