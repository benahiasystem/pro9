<template>
<div class="row col-lg-12 m-0 p-0">
    <div v-if="form.document_type_id === '01'" class="col-12"><label>Condición de pago</label><el-select :value="form.payment_condition_id || '01'" @change="changeFiscalPaymentCondition"><el-option value="01" label="Contado"/><el-option value="02" label="Crédito"/></el-select></div>
    <Keypress :key-code="113"
              key-event="keyup"
              @success="handleFn113"/>

    <div class="col-12">
        <div class="row">
            <div class="col-6">
                <!-- ########## INICIO CAMBIO SOLO FACTURAS Y NOTAS DE VENTA -->
                <el-radio-group v-model="form.document_type_id" size="small" @change="filterSeries">
                    <el-radio-button label="01">FACTURA</el-radio-button>
                    <el-radio-button label="80">N. VENTA</el-radio-button>
                </el-radio-group>
                <!-- ######### FIN CAMBIO SOLO FACTURAS Y NOTAS DE VENTA -->
            </div>
            <div v-if="hasNamedSeries" class="col-2 px-0">
                <el-select v-model="form.series_id" class="c-width" style="height: 30px;">
                    <el-option v-for="option in series"
                               :key="option.id"
                               :label="option.number || '\u00a0'"
                               :value="option.id">
                    </el-option>
                </el-select>
            </div>
            <div class="col-3" v-if="enableGlobalDiscount">
                <el-switch v-model="enabled_discount"
                                    active-text="Descuento"
                                    class="control-label font-weight-semibold m-0 text-center m-b-0"
                                    @change="changeEnabledDiscount"></el-switch>
            </div>
        </div>
        <div v-if="!['02','03'].includes(form.payment_condition_id)" class="row d-flex align-items-end">
            <div class="col-4">
                <div class="form-group">
                    <label class="control-label">Ingrese monto</label>
                    <el-input ref="enter_amount"
                                v-model="enter_amount"
                                :disabled="singleAmountLocked"
                                @focus="$event.target.select()"
                                @input="enterAmount()"
                                @keyup.enter.native="keyupEnterAmount()">
                        <template slot="prepend" style="px-1">{{ singleTenderedSymbol || currencyTypeActive.symbol }}</template>
                    </el-input>
                    <small v-if="singleAmountLocked">Modifique los importes en Agregar pagos.</small>
                    <small v-if="singleAmountInvalid" class="text-danger">Indique un monto válido.</small>
                </div>
            </div>
            <div class="col-3">
                <div :class="{'has-danger': difference < 0}"
                        class="form-group">
                    <label class="control-label"
                            v-text="settlementDifferenceLabel"></label>
                    <!-- <el-input v-model="difference" :disabled="true">
                        <template slot="prepend">{{currencyTypeActive.symbol}}</template>
                    </el-input> -->
                    <h4 class="control-label font-weight-semibold m-0 text-center m-b-0">
                        {{ settlementDifferenceDisplay }}</h4>
                </div>
            </div>
            <div class="col-5">
                <button class="btn btn-sm btn-block btn-primary" @click="clickAddPayment()">
                    Agregar Pagos
                </button>
            </div>
        </div>
        <div class="row">
            <template v-for="(pay,index) in form.payments" v-if="!['02','03'].includes(form.payment_condition_id)">
                <div :key="pay.id"
                        class="col-lg-1">
                    <label>{{ index + 1 }}.-</label>
                </div>
                <div :key="pay.id"
                        class="col-lg-6">
                    <label>{{ getDescriptionPaymentMethodType(pay.payment_method_type_id) }}</label>
                </div>
                <div :key="pay.id"
                        class="col-lg-5">
                    <label><strong>{{ currencyTypeActive.symbol }}
                                    {{ pay.payment }}</strong> </label>
                </div>
            </template>
        </div>
        <div class="row" v-if="enabled_discount">
            <div class="col-12">
                <div class="form-group">
                    <label class="control-label">Monto descuento</label>
                    <el-input v-model="discount_amount"
                                :disabled="!enabled_discount"
                                @focus="$event.target.select()"
                                @input="inputDiscountAmount()">
                        <template slot="prepend">{{ currencyTypeActive.symbol }}</template>
                    </el-input>
                </div>
            </div>
        </div>
        <div class="row">
            <div class="col-12">
                <div v-if="businessTurns.active" class="row col-md-12 col-lg-12">
                    <div class="col-md-6 col-lg-6"></div>
                    <div class="col-md-6 col-lg-6">
                        <div class="form-group">
                            <label class="control-label">N° Placa</label>
                            <el-input v-model="form.plate_number" type="textarea" @focus="$event.target.select()"></el-input>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div>
            <div>

                <template>
                    <div class="row m-0 p-0 bg-white h-25 d-flex align-items-center">
                        <div class="col-sm-6 py-1">
                            <p class="font-weight-semibold mb-0">SUBTOTAL</p>
                        </div>
                        <div class="col-sm-6 py-1 text-right">
                            <p class="font-weight-semibold mb-0">
                                {{ currencyTypeActive.symbol }} {{ displayUnitPrice(checkoutValue(form, 'total_taxed').fraction()) }}
                            </p>
                        </div>
                    </div>
                    <div class="row m-0 p-0 bg-white h-25 d-flex align-items-center">
                        <div class="col-sm-6 py-1">
                            <p class="font-weight-semibold mb-0">IVA</p>
                            <!-- ########### FIN CAMBIO IVA VENEZUELA -->
                        </div>
                        <div class="col-sm-6 py-1 text-right">
                            <p class="font-weight-semibold mb-0">
                                {{ currencyTypeActive.symbol }} {{ displayUnitPrice(checkoutValue(form, 'total_igv').fraction()) }}
                            </p>
                        </div>
                    </div>
                </template>
                <div class="row m-0 p-0 h-25 d-flex align-items-center">
                    <div class="col-sm-6 py-2">
                        <p class="font-weight-semibold mb-0">{{ fiscalPaymentsApplicable ? 'TOTAL A PAGAR' : 'TOTAL' }}</p>
                    </div>
                    <div class="col-sm-6 py-2 text-right">
                        <h4 class="font-weight-semibold mb-0">{{ currencyTypeActive.symbol }} {{ (localTotalPayable === null ? '—' : money(localTotalPayable)) }}</h4>
                    </div>
                </div>
                <div class="row m-0 p-0 h-25 d-flex align-items-center bg-white">
                    <div class="col-lg-6">
                        <button :disabled="stockBlocked || currencyBlocked || singleAmountInvalid || (settlementPaymentBlocked && form.payment_condition_id !== '02')"
                                class="btn btn-block btn-primary"
                                @click="clickPayment">PAGAR
                        </button>
                    </div>
                    <div class="col-lg-6">
                        <button class="btn btn-block btn-danger" :disabled="locked_submit"
                                @click="clickCancel">CANCELAR
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <options-form
        :recordId="documentNewId"
        :resource="resource_options"
        :showDialog.sync="showDialogOptions"
        :statusDocument="statusDocument"
    ></options-form>

        <calculation-review :context="localCalculationContext" v-if="useLocalCalculations" :summary="localCalculationReview && localCalculationReview.summary" :loading="igtfQuoteLoading" :error="igtfQuoteError" :retryable="!localCalculationContext" @retry="refreshLocalContext(true)" />
                <div v-if="fiscalPaymentsApplicable && !['02','03'].includes(form.payment_condition_id)" class="col-12">
            <igtf-settings-status v-if="!useLocalCalculations" />
                    <igtf-quote-summary v-if="fiscalPaymentsApplicable" :quote="igtfQuote" :loading="igtfQuoteLoading" :error="igtfQuoteError" :currency="fiscalQuoteCurrency" />
            <igtf-payment-fields :total-tendered="true" :igtf-rate="igtfSettings.rate" :local-calculation="useLocalCalculations" :local-context="localCalculationContext" :payment-methods="payment_method_types" v-for="(row, fiscalIndex) in form.payments" v-if="!isRecordedReceipt(row)" :key="'fiscal-' + fiscalIndex"
                :payment="row" :igtf-enabled="igtfEnabled" :settings-version="igtfSettings.revision" :document-currency="form.currency_type_id"
                :document-rate="form.exchange_rate_sale" :customer-id="form.customer_id" />
        </div>
                    <receipt-currency-fields v-for="(row, currencyIndex) in form.payments" v-if="form.document_type_id === '80' && !['02','03'].includes(form.payment_condition_id) && !isRecordedReceipt(row)" :key="'currency-' + currencyIndex" :row="row" :methods="payment_method_types" :document-currency="form.currency_type_id" :document-rate="form.exchange_rate_sale" />
        <multiple-payment-form
        :payments="payments"
        :parent-owns-payments="true"
        :payment-state="getCurrentPaymentForm"
        :payment-total="getCurrentPaymentTotal"
        :can-suggest-payment="canSuggestInitialPayment"
        :currency-type-id="form.currency_type_id" :exchange-rate-sale="form.exchange_rate_sale" :customer-id="form.customer_id" :payment-condition-id="form.payment_condition_id" :document-type-id="form.document_type_id"
        :showDialog.sync="showDialogMultiplePayment"
        :total="collectionTarget"
        @add="addRow"
    ></multiple-payment-form>

    <!-- <sale-notes-options :showDialog.sync="showDialogSaleNote"
                      :recordId="saleNotesNewId"
                      :showClose="true"></sale-notes-options>  -->
</div>
</template>
<style>
.c-width {
    margin-right: 0 !important;
    padding: 0 !important;
    width: 80px !important;
}

.card {
    margin-bottom: 2px;
}

.card-body {
    padding: 10px;
}

.h-40 {
    height: 40% !important;
}

.h-60 {
    height: 60% !important;
}

.el-input-group__prepend {
    padding-right: 10px;
    padding-left: 10px;
}

.el-radio-button--small .el-radio-button__inner {
    padding: 9px 6px;
    font-size: 10px;
}
</style>

<script>
import fiscalPaymentSettings from "@mixins/fiscal-payment-settings"
// ######## INICIO MONEDA DEL MEDIO DE COBRO ########
import paymentSettlementSummary from "@mixins/payment-settlement-summary"
// ######## FIN MONEDA DEL MEDIO DE COBRO ########
import {withoutDraftRetentions} from "@helpers/document-creation"
import {exactAmount,exactSum} from '../../../../helpers/exchange-rate-math'
import {sameInvoiceRecordId} from '../../../../helpers/invoice-lots'
import {posInvoiceQuantityError} from '../../../../helpers/pos-invoice-line'

import {applyInvoiceCheckoutDiscount, checkoutTotals} from '../../../../helpers/exact-commercial'

import documentCreationMixin from "@mixins/document-creation"
import IgtfPaymentFields from "../../documents/partials/igtf_fields.vue"
import ReceiptCurrencyFields from "@components/ReceiptCurrencyFields.vue"
import {defaultCashForCurrency, checkoutValidationMessage} from '@helpers/payment-classification'
import Keypress from 'vue-keypress'

import SaleNotesOptions from '../../sale_notes/partials/options.vue'
import OptionsForm from './options.vue'
import MultiplePaymentForm from './multiple_payment.vue'
import { benahiaPrinter } from '@mixins/benahiaPrinter'

export default {
    localCalculations: true,
    components: {IgtfPaymentFields,ReceiptCurrencyFields,OptionsForm, SaleNotesOptions, MultiplePaymentForm, Keypress},
    mixins: [paymentSettlementSummary, fiscalPaymentSettings, documentCreationMixin,benahiaPrinter],

    props: [
        'stockBlocked','currencyBlocked','currencyBlockedCheck','paymentState','form', 'customer', 'configuration', 'config', 'currencyTypeActive', 'exchangeRateSale', 'is_payment', 'companyEnvironment', 'businessTurns', 'isPrint', 'rowsItems'],
    data() {
        return {
            enabled_discount: false,
            discount_amount: 0,
            loading_submit: false,
            showDialogOptions: false,
            showDialogMultiplePayment: false,
            showDialogSaleNote: false,
            documentNewId: null,
            printTicketUrl: null,
            saleNotesNewId: null,
            resource_options: null,
            resource: 'pos',
            resource_documents: 'documents',
            resource_payments: 'document_payments',
            amount: 0,
            enter_amount: 0,
            difference: 0,
            button_payment: false,
            input_item: '',
            form_payment: {},
            series: [],
            all_series: [],
            cancel: false,
            form_cash_document: {},
            statusDocument: {},
            payment_method_types: [],
            payment_destinations: [],
            payments: JSON.parse(JSON.stringify(this.form?.payments || [])),
            locked_submit: false,
            fiscalQuoteInline: true
        }
    },
    beforeDestroy() { this._paymentDisposed = true },
    async created() {

        await this.initLStoPayment()
        if (!this.getCurrentPaymentForm()) return
        await this.getTables()
        if (!this.getCurrentPaymentForm()) return
        if (this.form.payments == null) this.$set(this.form,'payments',[])
        else if (!Array.isArray(this.form.payments)) return this.$message.error('El borrador contiene cobros inválidos.')
        this.initFormPayment()
        this.inputAmount()
        await this.setInitialAmount()
        if (!this.getCurrentPaymentForm()) return

        await this.getFormPosLocalStorage()
        // console.log(this.form.payments, this.payments)
        // La conexión directa con BenahiaPrinter ya no es necesaria desde el frontend.
        // La impresión se centraliza vía PrintOrder → Redis → BenahiaPrinter agent.
        // if (!this.isBenahiaPrinterActive && this.isPrint) {
        //     this.startBenahiaPrinterConnection();
        // }
    },
    mounted() {
        // console.log(this.currencyTypeActive)
    },
    computed: {
        hasNamedSeries() {
            return this.series.some(option => (option.number || '').trim() !== '')
        },
        enableGlobalDiscount() {
            return !!(this.configuration && this.configuration.enable_global_discount);
        },
    },
    watch: {
        form() {
            // A completed or cancelled sale replaces the parent form. Reapply the
            // available series after Vue passes the new form to this panel.
            this.payments = JSON.parse(JSON.stringify(this.form.payments || []))
            if (this.all_series.length) this.filterSeries(false)
        },
        'form.document_type_id'() {
            // The parent can change the document type when a customer changes.
            if (this.all_series.length) this.filterSeries(false)
        },
    },
    methods: {
        getCurrentPaymentForm() {
            const current = typeof this.paymentState === 'function' ? this.paymentState() : this.form
            return current === this.form && !this._paymentDisposed ? current : null
        },
        getCurrentPaymentTotal() { return this.collectionTarget ?? this.form.total_payable ?? this.form.total },
        canSuggestInitialPayment() { return !!this.getCurrentPaymentForm() && !this.showDialogMultiplePayment },
        money(value) { try { return exactAmount(value).final(2); } catch (_) { return String(value); } },
        changeFiscalPaymentCondition(value) {
            this.$set(this.form, 'payment_condition_id', value)
            if (value === '02' && !this.useLocalCalculations) {
                this.form.payments = []; this.payments = [];
                this.amount = 0; this.enter_amount = 0;
            }
            this.inputAmount()
        },
        handleFn113() {
            const code = this.form.document_type_id
            // ########## INICIO CAMBIO SOLO FACTURAS Y NOTAS DE VENTA
            this.form.document_type_id = code == '01' ? '80' : '01'
            // ######### FIN CAMBIO SOLO FACTURAS Y NOTAS DE VENTA

            this.filterSeries()
        },
        keyupEnterAmount() {

            if (this.settlementPaymentBlocked) {
                return this.$message.warning("El monto a pagar es menor al total")
            }

            if (this.locked_submit) return;

            this.clickPayment()

        },
        async setInitialAmount() {
            const rows = this.form.payments || []
            this.enter_amount = rows.length ? this.enteredReceiptAmount(rows) : (this.collectionTarget ?? this.form.total)
            if (rows.length) this.amount = this.enter_amount
            // this.form.payments = this.payments
            // this.$eventHub.$emit('eventSetFormPosLocalStorage', this.form)
            await this.$refs.enter_amount.$el.getElementsByTagName('input')[0].focus()
            await this.$refs.enter_amount.$el.getElementsByTagName('input')[0].select()
            // console.log(this.$refs.enter_amount.$el.getElementsByTagName('input')[0])
        },
        changeEnabledDiscount() {

            if (!this.enabled_discount) {

                this.discount_amount = 0
                if (this.form.document_type_id !== '01') this.deleteDiscountGlobal()
                this.reCalculateTotal()

            }

        },
        inputDiscountAmount() {
            if (this.form.document_type_id === '01') return applyInvoiceCheckoutDiscount(this)

            if (this.enabled_discount) {

                if (this.discount_amount && !isNaN(this.discount_amount) && parseFloat(this.discount_amount) > 0) {

                    if (this.discount_amount >= this.form.total)
                        return this.$message.error("El monto de descuento debe ser menor al total de venta")

                    this.deleteDiscountGlobal()
                    this.reCalculateTotal()

                } else {

                    // this.discount_amount = 0
                    this.deleteDiscountGlobal()
                    this.reCalculateTotal()

                }

                // console.log(this.discount_amount)
            }
        },
        isExonerated() {

            let not_exonerated = this.form.items.find((item) => {
                return item.affectation_igv_type_id != '20'
            })

            return (not_exonerated) ? false : true
        },
        async discountGlobal() {
            checkoutTotals(this);

        },
        reCalculateTotal() {
            checkoutTotals(this);

        },
        deleteDiscountGlobal() {

            let discount = _.find(this.form.discounts, {'discount_type_id': '03'})
            let index = this.form.discounts.indexOf(discount)
            // let is_exonerated = this.isExonerated()

            if (index > -1) {
                this.form.discounts.splice(index, 1)
                this.form.total_discount = 0
                // this.setDiscountByItem(0, is_exonerated)
            }

        },
        back() {
            this.$emit('update:is_payment', false)
        },
        async initLStoPayment() {

            this.amount = await this.getLocalStoragePayment('amount', 0)
            this.enter_amount = await this.getLocalStoragePayment('enter_amount', 0)
            this.difference = await this.getLocalStoragePayment('difference', 0)
        },
        getFormPosLocalStorage() {
            this.payments = JSON.parse(JSON.stringify(this.form.payments || []))
            if ((this.form.payments || []).length || this.form.payment_condition_id === '02') {
                this.amount = this.localInvoiceSettlement
                    ? this.appliedReceiptTotal(this.form.payments || [])
                    : exactSum((this.form.payments || []).map(row=>row.payment || '0')).decimal()
                this.enter_amount = this.useLocalCalculations ? this.enteredReceiptAmount(this.form.payments || []) : this.amount
                this.inputAmount()
            }
        },
        clickAddPayment() {
            this.payments = JSON.parse(JSON.stringify(this.form.payments || []))
            this.showDialogMultiplePayment = true
        },

        getDescriptionPaymentMethodType(id) {
            let payment_method_type = _.find(this.payment_method_types, {'id': id})
            return (payment_method_type) ? payment_method_type.description : ''

        },

        addRow(payments) {
            this.form.payments=payments;
            this.payments=payments;
            this.setAmount(exactSum(payments.map(row=>row.payment || '0')).decimal());
        },
        setAmount(amount) {
            this.amount=exactAmount(amount || '0').decimal();
            this.enter_amount=this.amount;
            this.inputAmount();
        },
        setAmountCash(amount) {
            const row=_.last(this.payments);
            if (!row) return;
            row.payment=exactAmount(row.payment || '0').plus(amount).decimal();
            this.form.payments=this.payments;
            this.setAmount(exactSum(this.payments.map(row=>row.payment || '0')).decimal());
        },
        // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
        async enterAmount() {
            const rows = this.form.payments || []
            if (rows.length > 1 || this.singleAmountLocked || this.singleAmountInvalid) return
            const text = String(this.enter_amount ?? '').trim()
            if (text && !/^\d+(?:\.\d*)?$/.test(text)) return
            const entered = exactAmount(!text ? '0' : (text.endsWith('.') ? text.slice(0, -1) : text)).decimal()
            if (rows.length === 0 && exactAmount(entered).compare(0) > 0) {
                const method = defaultCashForCurrency(this.payment_method_types, this.form.currency_type_id)
                const destination = this.payment_destinations.find(item => item.id === 'cash')
                if (!method || !destination) {
                    this.$message.warning('Seleccione un método y destino en Agregar pagos.')
                    return
                }
                rows.push({id: null, document_id: null, sale_note_id: null,
                    date_of_payment: moment().format('YYYY-MM-DD'), payment_method_type_id: method.id,
                    payment_destination_id: destination.id, reference: null, payment: '0'})
                this.form.payments = rows
            }
            if (rows.length === 0) {
                this.amount = entered
                this.inputAmount()
                return
            }
            if (this.useLocalCalculations && this.form.document_type_id === '01') {
                this.$set(rows[0], 'tendered_amount', entered)
                this.$set(rows[0], '_tendered_edited', true)
            }
            rows[0].payment = entered
            this.payments = rows
            this.amount = entered
            this.inputAmount()
        },
        // ######## FIN MONEDA DEL MEDIO DE COBRO ########
        getLocalStoragePayment(key, re_default = null) {

            let ls_obj = localStorage.getItem(key);
            ls_obj = JSON.parse(ls_obj)

            if (ls_obj) {
                return ls_obj
            }

            return re_default
        },
        setLocalStoragePayment(key, obj) {
            localStorage.setItem(key, JSON.stringify(obj));
        },
        inputAmount() {

            this.difference = exactAmount(this.amount || '0').minus(this.collectionTarget ?? this.form.total_payable ?? this.form.total).decimal()

            if (isNaN(this.difference)) {
                this.button_payment = this.form.payment_condition_id !== '02'
                this.difference = "-"
            } else if (this.difference >= 0) {
                this.button_payment = false
                this.difference = exactAmount(this.amount || '0').minus(this.collectionTarget ?? this.form.total_payable ?? this.form.total).decimal()
            } else {
                this.button_payment = this.form.payment_condition_id !== '02'
            }
            if (this.difference !== '-') this.difference = exactAmount(this.difference).decimal()
            // this.form_payment.payment = this.amount

            this.$eventHub.$emit('eventSetFormPosLocalStorage', this.form)
            this.lStoPayment()

        },
        lStoPayment() {

            this.setLocalStoragePayment('enter_amount', this.enter_amount)
            this.setLocalStoragePayment('amount', this.amount)
            // console.log(this.amount)
            this.setLocalStoragePayment('difference', this.difference)

        },
        initFormPayment() {

            this.difference = exactAmount('0').minus(this.collectionTarget ?? this.form.total_payable ?? this.form.total).decimal()

            this.form_payment = {
                id: null,
                date_of_payment: moment().format('YYYY-MM-DD'),
                payment_method_type_id: defaultCashForCurrency(this.payment_method_types, this.form.currency_type_id)?.id || null,
                reference: null,
                document_id: null,
                sale_note_id: null,
                payment: this.collectionTarget,
            }

            this.form_cash_document = {
                document_id: null,
                sale_note_id: null
            }

        },

        filterSeries(warn = true) {
            this.series = _.filter(this.all_series, {'document_type_id': this.form.document_type_id});
            const selected = this.series.find(series => sameInvoiceRecordId(series.id, this.form.series_id))
            this.form.series_id = selected ? selected.id : (this.series.length > 0 ? this.series[0].id : null)

            if (!this.form.series_id && warn !== false) {
                return this.$message.warning('El sucursal no tiene series disponibles para el comprobante');
            }
        },
        async clickCancel() {
            const cancelledDraft = this.form
            if (this._paymentDisposed || this.locked_submit || (typeof this.paymentState === 'function' && this.paymentState() !== cancelledDraft)) return
            this.loading_submit = true
            await this.sleep(800);
            this.loading_submit = false
            if (this._paymentDisposed || this.locked_submit || this.form !== cancelledDraft || (typeof this.paymentState === 'function' && this.paymentState() !== cancelledDraft)) return
            this.cleanLocalStoragePayment()
            this.$eventHub.$emit('cancelSale', cancelledDraft)
            //console.info('cli cancel fas_payment')

        },
        cleanLocalStoragePayment() {

            this.setLocalStoragePayment('amount', null)
            this.setLocalStoragePayment('enter_amount', null)
            this.setLocalStoragePayment('difference', null)
        },
        sleep(ms) {
            return new Promise(resolve => setTimeout(resolve, ms));
        },
        async asignPlateNumberToItems() {
            if (this.form.plate_number) {

                await this.form.items.forEach(item => {

                    let at = _.find(item.attributes, {'attribute_type_id': '5010'})

                    if (!at) {
                        item.attributes.push({
                            attribute_type_id: '7000',
                            description: "Gastos Art. 37 Renta:  Número de Placa",
                            value: this.form.plate_number,
                            start_date: null,
                            end_date: null,
                            duration: null,
                        })
                    }
                });
            }
        },
        async clickPayment() {
            if (this._paymentDisposed || this.locked_submit) return
            const submissionForm = this.form
            this.locked_submit = true
            try {
            if (this.currencyBlocked || (typeof this.currencyBlockedCheck === 'function' && this.currencyBlockedCheck())) return this.$message.warning('Verifique la moneda y la tasa de cambio antes de cobrar.')
            if (this.stockBlocked) return this.$message.warning('Verifique la disponibilidad de los productos antes de generar.')
            if (this.form.document_type_id === '01' && this.enabled_discount && !applyInvoiceCheckoutDiscount(this)) return
            // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
            if (this.singleAmountInvalid) return this.$message.warning('Indique un monto válido.')
            // ######## FIN MONEDA DEL MEDIO DE COBRO ########

            if(this.businessTurns.active) {
                if(this.form.document_type_id == '01' && !this.form.plate_number) {
                    return this.$message.warning('Debe ingresar placa');
                }
            }

            if(this.rowsItems < 1) {
                return this.$message.warning('Debe agregar productos');
            }

            if (this.form.document_type_id === '01') {
                for (const item of this.form.items) {
                    const error = posInvoiceQuantityError(item);
                    if (error) return this.$message.error(error);
                }
            }

            if (!moment(moment().format("YYYY-MM-DD")).isSame(this.form.date_of_issue)) {
                return this.$message.error('La fecha de emisión no coincide con la del día actual');
            }

            if (!this.form.series_id) {
                return this.$message.warning('El sucursal no tiene series disponibles para el comprobante');
            }

            this.form.created_from_pos = true;
            this.form.show_terms_condition = true;
            const cfg = this.config || this.configuration || {};
            if (cfg.terms_condition_sale) {
                this.form.terms_condition = cfg.terms_condition_sale;
            }

            if (this.form.document_type_id === "80") {
                this.form.prefix = "NV";
                this.form.paid = 1;
                this.resource_documents = "sale-notes";
                this.resource_payments = "sale_note_payments";
                this.resource_options = this.resource_documents;
            } else {
                this.form.prefix = null;
                this.resource_documents = "documents";
                this.resource_payments = "document_payments";
                this.resource_options = this.resource_documents;
                await this.asignPlateNumberToItems()
                if (this._paymentDisposed || this.form !== submissionForm || (typeof this.paymentState === 'function' && this.paymentState() !== submissionForm)) return
                if (this.currencyBlocked || (typeof this.currencyBlockedCheck === 'function' && this.currencyBlockedCheck())) return this.$message.warning('Verifique la moneda y la tasa de cambio antes de cobrar.')
            }

            if (!await this.ensureFiscalPaymentsReady(this.form.payments)) return
            if (this._paymentDisposed || this.form !== submissionForm || (typeof this.paymentState === 'function' && this.paymentState() !== submissionForm)) return
            if (this.currencyBlocked || (typeof this.currencyBlockedCheck === 'function' && this.currencyBlockedCheck())) return this.$message.warning('Verifique la moneda y la tasa de cambio antes de cobrar.')
            if (this.stockBlocked) return this.$message.warning('Verifique la disponibilidad de los productos antes de generar.')

            this.loading_submit = true

            const payload = withoutDraftRetentions(this.form)
            const submittedType = payload.document_type_id
            const submittedSnapshot = JSON.stringify(payload)
            const isCurrentSubmission = () => !this._paymentDisposed && this.form === submissionForm &&
                (typeof this.paymentState !== 'function' || this.paymentState() === submissionForm) &&
                JSON.stringify(withoutDraftRetentions(this.form)) === submittedSnapshot
            await this.$http.post(`/${this.resource_documents}`, this.prepareCalculationSubmission(payload)).then(async (response) => {
                if (response.data.success) {
                    const cashDocument = submittedType === '80'
                        ? {document_id: null, sale_note_id: response.data.data.id, require_existing_cash_link: true}
                        : {document_id: response.data.data.id, sale_note_id: null, require_existing_cash_link: true}
                    if (!isCurrentSubmission()) {
                        this.$message.warning(`Venta registrada: ${response.data.data.number_full || response.data.data.id}. Consulte el comprobante y verifique su caja antes de continuar.`)
                        return
                    }
                    let response_sent = response
                    this.form_cash_document = cashDocument
                    if (submittedType !== '80') this.statusDocument = response.data.data.response

                    this.documentNewId   = response.data.data.id;
                    this.printTicketUrl  = response.data?.links?.print_ticket ?? null;
                    this.showDialogOptions = true;

                    // this.savePaymentMethod();
                    this.saveCashDocument();

                    // this.initFormPayment() ;
                    this.cleanLocalStoragePayment()
                    this.amount = 0
                    this.enter_amount = 0
                    this.difference = 0
                    this.payments = []
                    if(this.isPrint){
                        this.gethtml();
                    }
                    this.$eventHub.$emit('saleSuccess', submissionForm);
                } else {
                    this.$message.error(response.data.message);
                }
            }).catch(error => {
                if (!isCurrentSubmission()) return this.$message.warning('No se pudo confirmar el resultado de la venta anterior. Consulte el listado antes de crearla nuevamente.')
                if (this.handleCalculationChanged(error, withoutDraftRetentions(this.form))) return;
                if (error.response && error.response.status === 422) {
                    this.errors = error.response.data?.errors || error.response.data || {};
                    this.$message.error(checkoutValidationMessage(error.response.data));
                    if (this.errors.quoted_tax_amount) this.refreshFiscalQuote(this.form.payments);
                } else {
                    this.$message.error(error.response?.data?.message || 'No se pudo confirmar el guardado. Consulte el listado antes de crear nuevamente la venta.');
                }
            });
            } finally {
                this.loading_submit = false;
                this.locked_submit = false
            }
        },
        gethtml(){
            this.form.datahtml="";
            var doc='salenote';
            var route = `/printticket/document/${this.documentNewId}/ticket`;
            if(this.resource_documents!=='documents'){
                route = `/sale-notes/ticket/${this.documentNewId}/ticket`;
            }

            // console.log(route);

            this.$http.get(route)
            .then(response => {
                if (response.data.length>0) {
                    this.form.datahtml=response.data;
                    this.printticket();
                }

            })
            .catch(error => {
                console.log(error);
            })
        },
        // ########## INICIO CAMBIO SIN XML CDR SUNAT
        // No se expone un método de envío fiscal en el pago rápido local.
        // ######### FIN CAMBIO SIN XML CDR SUNAT
        async printticket(){
            //getUpdatedConfig();
            await this.sleep(400);
            const url = this.printTicketUrl;
            if (url) {
                // Centraliza la impresión vía backend → Redis → BenahiaPrinter agent
                await this.printDocument(url, this.configuration?.printer_name_documents);
            } else {
                console.warn('[BenahiaPrinter] print_ticket URL no disponible.');
            }
        },
        saveCashDocument(payload = this.form_cash_document) {
            this.$http.post(`/cash/cash_document`, payload)
                .then(response => {
                    if (response.data.success) {
                        // console.log(response)
                    } else {
                        this.$message.error(response.data.message);
                    }
                })
                .catch(error => {
                    console.log(error);
                    this.$message.warning('No se pudo confirmar la asociación del comprobante a caja. Revise la caja antes de continuar.');
                })
        },
        savePaymentMethod() {
            this.$http.post(`/${this.resource_payments}`, this.form_payment)
                .then(response => {
                    if (response.data.success) {
                        // console.log(response)
                    } else {
                        this.$message.error(response.data.message);
                    }
                })
                .catch(error => {
                    if (error.response.status === 422) {
                        this.records[index].errors = error.response.data;
                    } else {
                        console.log(error);
                    }
                })
        },
        getTables() {
            const draft = this.form
            return this.$http.get(`/${this.resource}/payment_tables`)
                .then(response => {
                    if (this._paymentDisposed || this.form !== draft || (typeof this.paymentState === 'function' && this.paymentState() !== draft)) return
                    this.all_series = response.data.series
                    this.payment_method_types = response.data.payment_method_types
                    this.payment_destinations = response.data.payment_destinations || []
                    this.filterSeries()
                })

        },
    }
}
</script>
