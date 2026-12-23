<template>
    <el-dialog :title="titleDialog"   :visible="showDialog"  @open="create"  :close-on-click-modal="false" :close-on-press-escape="false" :show-close="false">

        <!-- ######## INICIO CABECERA DE PAGOS POS ######## -->
        <div slot="title" class="d-flex justify-content-between align-items-baseline flex-wrap gap-2">
            <span class="el-dialog__title">{{ titleDialog }}</span>
            <span class="ms-auto">Tasa VES por USD <strong>{{ dialogExchangeRate }}</strong></span>
        </div>
        <!-- ######## FIN CABECERA DE PAGOS POS ######## -->

        <div class="form-body">
            <div class="row" >
                <div class="col-lg-12">

                    <!-- ######## INICIO AVISOS DE EVALUACION DEL COBRO ######## -->
                    <div v-if="igtfQuoteError" class="text-danger mb-2" role="alert">{{ igtfQuoteError }}</div>
                    <small v-else-if="igtfQuoteLoading" class="d-block text-muted mb-2" role="status">Evaluando el cobro…</small>
                    <!-- ######## FIN AVISOS DE EVALUACION DEL COBRO ######## -->
                    <!-- ######## INICIO SALDO DE PAGOS DEL POS ######## -->
                    <div class="table-responsive">
                    <table class="table pos-dialog-payment-table" aria-label="Pagos del POS">
                    <thead>
                        <tr width="100%">
                            <th v-if="draftPayments.length>0">Método de pago</th>
                            <template v-if="enabled_payments">
                                 <th v-if="draftPayments.length>0">Destino</th>
                                <th v-if="draftPayments.length>0">Referencia</th>
                                <th v-if="draftPayments.length>0">Total entregado</th>
                                <th scope="col"><span class="visually-hidden">Acciones</span></th>
                            </template>

                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(row, index) in draftPayments" :key="dialogRowKey(row)">
                            <td>
                                <div class="form-group mb-2 mr-2">
                                    <span v-if="isRecordedReceipt(row)">{{ (row.payment_method_snapshot || {}).description || (row.payment_method_type || {}).description || row.payment_method_type_id }}</span>
                                    <el-select v-else :value="row.payment_method_type_id" @input="changePaymentMethodType(index, $event)">
                                        <el-option v-for="option in receiptMethods" :key="option.id" :value="option.id" :label="option.description"></el-option>
                                    </el-select>
                                    <small v-if="!row.payment_method_type_id" class="text-muted">No hay efectivo activo para la moneda del documento; seleccione un método.</small>

                                </div>
                            </td>
                            <template v-if="enabled_payments">
                                <td>
                                    <div class="form-group mb-2 mr-2">
                                        <span v-if="isRecordedReceipt(row)">{{ row.payment_destination_description || 'Destino registrado' }}</span>
                                        <el-select v-else v-model="row.payment_destination_id" filterable :disabled="classifiedPaymentDestinationDisabled(payment_destinations, row)">
                                            <el-option v-for="option in classifiedPaymentDestinations(payment_destinations, row)" :key="option.id" :value="option.id" :label="option.description"></el-option>
                                        </el-select>
                                    </div>
                                </td>
                                <td>
                                    <div class="form-group mb-2 mr-2"  >
                                        <el-input v-model="row.reference" :disabled="isRecordedReceipt(row)"
                                                  @focus="valueInputSelect"
                                                  @click.native="valueInputSelect"></el-input>
                                    </div>
                                </td>
                                <td>
                                    <div class="form-group mb-2 mr-2" >
                                        <template v-if="isRecordedReceipt(row)">
                                            <span>{{ row.tendered_original_amount ?? row.original_amount ?? row.payment }} {{ row.currency_type_id || currencyTypeId }}</span>
                                            <small v-if="row.exchange_rate" class="d-block">Tasa {{ row.exchange_rate }}</small>
                                        </template>
                                        <el-tooltip v-else :disabled="!row.currency_type_id || row.currency_type_id === currencyTypeId || !row.payment"
                                            :content="'Importe aplicado: ' + fiscalAppliedPayment(row) + ' ' + currencyTypeId"
                                            placement="top">
                                            <div>
                                                <el-input v-if="useLocalCalculations && documentTypeId !== '80'" :value="row.tendered_amount === '0.00' && !row._tendered_edited ? '' : row.tendered_amount"
                                                    @input="markDialogReceiptEdited(row); $set(row, '_tendered_edited', true); $set(row, 'tendered_amount', $event)">
                                                    <template slot="append">{{ row.currency_type_id || currencyTypeId }}</template>
                                                </el-input>
                                                <el-input v-else-if="!row.currency_type_id || row.currency_type_id === currencyTypeId" v-model="row.payment"
                                                    @input="markDialogReceiptEdited(row)" @focus="valueInputSelect">
                                                    <template slot="append">{{ row.currency_type_id || currencyTypeId }}</template>
                                                </el-input>
                                                <receipt-currency-fields hide-rate-input hide-applied-amount v-if="documentTypeId === '80' && !isRecordedReceipt(row)" :row="row" :methods="payment_method_types" :document-currency="currencyTypeId" :document-rate="exchangeRateSale" @received-edited="markDialogReceiptEdited(row)" @receipt-edited="markDialogReceiptEdited(row)" />
                                            </div>
                                        </el-tooltip>
                                        <igtf-settings-status v-if="fiscalPaymentsApplicable && !useLocalCalculations" />
                                        <igtf-payment-fields hide-rate-input hide-classification :total-tendered="true" :igtf-rate="igtfSettings.rate" :local-calculation="useLocalCalculations" :local-context="localCalculationContext" :payment-methods="payment_method_types" v-if="fiscalPaymentsApplicable && !isRecordedReceipt(row)" :igtf-enabled="igtfEnabled" :settings-version="igtfSettings.revision"
    :payment="row" :document-currency="currencyTypeId || 'VES'" :document-rate="exchangeRateSale" :customer-id="customerId" @receipt-edited="markDialogReceiptEdited(row)" />

                                    </div>
                                </td>
                                <td class="series-table-actions text-center">
                                    <button v-if="!isRecordedReceipt(row)" type="button" class="btn waves-effect waves-light btn-xs btn-danger" @click.prevent="clickCancel(index)">
                                        <i class="fa fa-trash"></i>
                                    </button>
                                </td>
                            </template>

                        </tr>
                    </tbody>
                    <tfoot v-if="enabled_payments">
                        <tr>
                            <td><button type="button" class="btn btn-link p-0 text-nowrap" @click="clickAddPayment()">+ Agregar pago</button></td>
                            <td colspan="2"></td>
                            <td class="text-end" aria-live="polite">
                                <div class="d-flex justify-content-end flex-wrap gap-2">
                                    <span>Pagado <strong>{{ dialogPaymentProgress.paid }}</strong></span>
                                    <span class="text-danger">Falta <strong>{{ dialogPaymentProgress.missing }}</strong></span>
                                </div>
                            </td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
                    </div>
                    <!-- ######## FIN SALDO DE PAGOS DEL POS ######## -->


                </div>

            </div>
        </div>

        <span slot="footer" class="dialog-footer pos-payments-footer">
            <el-button @click.prevent="close()">Cerrar</el-button>
            <el-button type="primary" @click.prevent="accept()">Aceptar</el-button>
        </span>
    </el-dialog>
</template>

<style scoped>
/* ######## INICIO TABLA DE PAGOS POS ######## */
.pos-dialog-payment-table {
    min-width: 620px;
}

.pos-dialog-payment-table th:nth-child(4) {
    min-width: 185px;
}

@media (max-width: 767px) {
    .el-dialog__wrapper >>> .el-dialog {
        width: calc(100% - 24px) !important;
    }
}
/* ######## FIN TABLA DE PAGOS POS ######## */
.pos-payments-footer {
    display: flex;
    justify-content: flex-end;
    gap: 12px;
    width: 100%;
}
</style>

<script>
import fiscalPaymentSettings from "@mixins/fiscal-payment-settings"
import posDialogPayments from "@mixins/pos-dialog-payments"
import {paymentDialogBaseline, preserveDialogTender} from "@helpers/pos-dialog-payment"
import {suggestRemainingPayment} from "@helpers/document-creation"
import {defaultCashForCurrency, isRecordedReceipt} from "@helpers/payment-classification"
import IgtfPaymentFields from "./../../documents/partials/igtf_fields.vue"
import ReceiptCurrencyFields from '@components/ReceiptCurrencyFields.vue'

    export default {
    localCalculations: true,
        mixins: [fiscalPaymentSettings, posDialogPayments],
        components: { IgtfPaymentFields, ReceiptCurrencyFields },
        props: ['showDialog', 'payments', 'total', 'currencyTypeId', 'exchangeRateSale', 'customerId', 'paymentConditionId', 'documentTypeId', 'parentOwnsPayments', 'paymentState', 'paymentTotal', 'canSuggestPayment'],
        data() {
            return {
                titleDialog: 'Pagos',
                loading: false,
                errors: {},
                form: {},
                company: {},
                configuration: {},
                activeName: 'first',
                payment_method_types:[],
                payment_destinations: [],
                enabled_payments: true,
                draftPayments: [],
                paymentsSnapshot: [],
                paymentDraftOrigin: null,
                paymentDraftBaseline: null,
            }
        },
        computed: {
            receiptMethods() {
                return this.payment_method_types.filter(method => ['cash', 'account'].includes(method.collection_kind) && [true, 1, '1'].includes(method.is_active))
            },
        },
        beforeDestroy() { this._paymentDisposed = true },
        async created() {
            const originalForm = this.parentOwnsPayments && typeof this.paymentState === 'function' ? this.paymentState() : null

            await this.$http.get(`/pos/payment_tables`)
                .then(response => {
                    if (this._paymentDisposed) return
                    this.payment_method_types = response.data.payment_method_types
                    this.payment_destinations = response.data.payment_destinations
                    if (!this.parentOwnsPayments) this.getFormPosLocalStorage()
                    else {
                        const currentForm = typeof this.paymentState === 'function' ? this.paymentState() : null
                        if (currentForm && currentForm === originalForm && typeof this.canSuggestPayment === 'function' && this.canSuggestPayment() && currentForm.payment_condition_id !== '02' && (currentForm.payments == null || (Array.isArray(currentForm.payments) && currentForm.payments.length === 0)) && typeof this.paymentTotal === 'function') {
                            this.$emit('add', [this.buildPaymentRow(this.paymentTotal(), currentForm.currency_type_id)])
                        }
                    }
                })

            if (!this._paymentDisposed) this.events()
        },
        methods: {
            clonePayments(list) {
                return JSON.parse(JSON.stringify(Array.isArray(list) ? list : []))
            },
            getFormPosLocalStorage(){

                let form_pos = localStorage.getItem('form_pos');
                form_pos = JSON.parse(form_pos)
                if (form_pos) {
                    if (form_pos.payment_condition_id === '02') return;

                    if(form_pos.payments.length == 0){

                        this.clickAddPayment(this.total)

                    }else{
                        this.$eventHub.$emit('localSPayments', (form_pos.payments))
                        this.$emit('add', form_pos.payments);

                    }
                }

            },
            create(){
                this.enabled_payments = true
                this.paymentDraftOrigin = this.parentOwnsPayments && typeof this.paymentState === 'function' ? this.paymentState() : null
                this.paymentDraftBaseline = this.parentOwnsPayments ? this.currentPaymentBaseline() : null
                if (this.parentOwnsPayments && !this.paymentDraftBaseline) {
                    this.$emit('update:showDialog', false)
                    return
                }
                const source = this.parentOwnsPayments ? this.paymentDraftOrigin.payments : this.payments
                this.paymentsSnapshot = this.clonePayments(source)
                // ######## INICIO CONSERVAR TOTAL ENTREGADO AL ABRIR PAGOS ########
                const draft = this.clonePayments(source)
                preserveDialogTender(draft, this.documentTypeId)
                this.draftPayments = draft
                // ######## FIN CONSERVAR TOTAL ENTREGADO AL ABRIR PAGOS ########

                const condition = this.parentOwnsPayments ? this.paymentDraftOrigin.payment_condition_id : this.paymentConditionId
                if (this.draftPayments.length === 0 && condition !== '02') {
                    this.pushDraftPayment(this.parentOwnsPayments ? this.paymentTotal() : this.total,
                        this.parentOwnsPayments ? this.paymentDraftOrigin.currency_type_id : this.currencyTypeId)
                }
            },
            currentPaymentBaseline() {
                const form = typeof this.paymentState === 'function' ? this.paymentState() : null
                return paymentDialogBaseline(form, this.paymentTotal)
            },
            isCurrentPaymentDraft() {
                return !this.parentOwnsPayments || (typeof this.paymentState === 'function' && this.paymentDraftOrigin && this.paymentDraftOrigin === this.paymentState() && this.paymentDraftBaseline !== null && this.paymentDraftBaseline === this.currentPaymentBaseline())
            },
            valueInputSelect(event) {
                const target = event && event.target
                if (!target) return
                const input = (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA')
                    ? target
                    : (target.querySelector && target.querySelector('input'))
                if (!input || typeof input.select !== 'function') return
                this.$nextTick(() => input.select())
            },
            buildPaymentRow(total = 0, currency = this.currencyTypeId) {
                const method = defaultCashForCurrency(this.payment_method_types, currency)
                return {
                    id: null,
                    document_id: null,
                    sale_note_id: null,
                    date_of_payment:  moment().format('YYYY-MM-DD'),
                    payment_method_type_id: method?.id || null,
                    payment_destination_id: method?.collection_kind === 'cash' && this.payment_destinations.some(destination => destination.id === 'cash') ? 'cash' : null,
                    reference: null,
                    payment: total,
                }
            },
            pushDraftPayment(total = 0, currency = this.currencyTypeId) {
                const suggest = this.useLocalCalculations && !['02', '03'].includes(this.paymentConditionId)
                const row = this.buildPaymentRow(suggest ? 0 : total, currency)
                this.draftPayments.push(row)
                if (suggest) this.markDialogSuggestion(row)
                else this.calculatePayments(this.draftPayments)
            },
            clickAddPayment(total = 0) {
                // Modal abierto: solo edita el borrador (se confirma con Aceptar).
                if (this.showDialog) {
                    if (this.parentOwnsPayments && !this.isCurrentPaymentDraft()) return
                    this.pushDraftPayment(total, this.parentOwnsPayments ? this.paymentDraftOrigin.currency_type_id : this.currencyTypeId)
                    return
                }

                // Inicialización (p. ej. localStorage) antes de abrir el modal.
                this.payments.push(this.buildPaymentRow(total))
                this.calculatePayments(this.payments)
                this.$emit('add', this.payments)
            },
            calculatePayments(list = null) {
                const form = this.parentOwnsPayments ? this.paymentDraftOrigin : null
                if (this.parentOwnsPayments && !this.isCurrentPaymentDraft()) return
                if ((form ? form.payment_condition_id : this.paymentConditionId) === '02') return;
                const payments = list || (this.showDialog ? this.draftPayments : this.payments);
                suggestRemainingPayment({total: form ? this.paymentTotal() : (this.total || '0'), currency_type_id: form ? form.currency_type_id : this.currencyTypeId}, payments);
            },
            accept() {
                if (!this.isCurrentPaymentDraft()) {
                    this.$message.warning('La venta cambió. Abra de nuevo los pagos para revisarlos.')
                    this.$emit('update:showDialog', false)
                    return
                }
                const payments = this.clonePayments(this.draftPayments)
                if (!this.parentOwnsPayments) this.payments.splice(0, this.payments.length, ...payments)
                this.$emit('add', payments)
                this.$emit('setPaymentMethod', null)
                this.$emit('update:showDialog', false)
            },
            close() {
                if (!this.isCurrentPaymentDraft()) {
                    this.$emit('update:showDialog', false)
                    return
                }
                // Descartar cambios del modal: no emitir add.
                const snapshot = this.clonePayments(this.paymentsSnapshot)
                if (!this.parentOwnsPayments) this.payments.splice(0, this.payments.length, ...snapshot)
                this.draftPayments = snapshot
                this.$emit('update:showDialog', false)
            },
            clickCancel(index) {
                if (isRecordedReceipt(this.draftPayments[index])) return
                this.draftPayments.splice(index, 1);
                if (!this.useLocalCalculations) this.calculatePayments(this.draftPayments);
            },
            async events() {
                // se elimina porque genera error, registro de pagos duplicados
                // await this.$eventHub.$on("cancelSale", () => {
                //     console.info('multiplepayment');
                //     this.getFormPosLocalStorage()
                // });
            },
        }
    }
</script>
