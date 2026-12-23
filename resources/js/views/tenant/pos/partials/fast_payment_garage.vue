<template>
<div class="row col-lg-12 m-0 p-0">
    <Keypress :key-code="113"
              key-event="keyup"
              @success="handleFn113"/>

    <table-items
          ref="table_items"
          @clickAddItem="clickAddItem"
          @clickWarehouseDetail="clickWarehouseDetail"
          @clickHistorySales="clickHistorySales"
          @clickHistoryPurchases="clickHistoryPurchases"
          v-if="place == 'cat3'"
          :records="items"
          :typeUser="typeUser"
          :visibleTagsCustomer="focusClienteSelect"
          :searchFromBarcode="searchFromBarcode"
    ></table-items>

    <div class="col-12 p-0 fp-payment-panel">

        <!-- Botones de acción (arriba del monto) -->
        <div class="fp-action-row px-3 pt-2 pb-1 d-flex" style="gap:8px">
            <button
                v-if="!disabledDiscountForSeller && enableGlobalDiscount"
                class="fp-action-btn flex-grow-1"
                :class="{'fp-action-btn--on': enabled_discount}"
                @click="userTouchedDiscount = true; toggleDiscount()"
            >
                <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-tag"><path stroke="none" d="M0 0h24v24H0z" fill="none" /><path d="M6.5 7.5a1 1 0 1 0 2 0a1 1 0 1 0 -2 0" /><path d="M3 6v5.172a2 2 0 0 0 .586 1.414l7.71 7.71a2.41 2.41 0 0 0 3.408 0l5.592 -5.592a2.41 2.41 0 0 0 0 -3.408l-7.71 -7.71a2 2 0 0 0 -1.414 -.586h-5.172a3 3 0 0 0 -3 3" /></svg>
                {{ enabled_discount ? 'Quitar Dto.' : 'Descuento' }}
            </button>
            <button v-if="!['02','03'].includes(form.payment_condition_id)" class="fp-action-btn flex-grow-1" @click="clickAddPayment()">
                <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-cash"><path stroke="none" d="M0 0h24v24H0z" fill="none" /><path d="M7 15h-3a1 1 0 0 1 -1 -1v-8a1 1 0 0 1 1 -1h12a1 1 0 0 1 1 1v3" /><path d="M7 10a1 1 0 0 1 1 -1h12a1 1 0 0 1 1 1v8a1 1 0 0 1 -1 1h-12a1 1 0 0 1 -1 -1l0 -8" /><path d="M12 14a2 2 0 1 0 4 0a2 2 0 0 0 -4 0" /></svg>
                Pagos
            </button>
            <button v-if="businessTurns.active" class="fp-action-btn" @click="openPlateNumberDialog" title="Agregar Placa">
                <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M7 17m-2 0a2 2 0 1 0 4 0a2 2 0 1 0 -4 0"/><path d="M17 17m-2 0a2 2 0 1 0 4 0a2 2 0 1 0 -4 0"/><path d="M5 17h-2v-6l2 -5h9l4 5h1a2 2 0 0 1 2 2v4h-2m-4 0h-6m-6 -6h15m-6 0v-5"/></svg>
            </button>
        </div>

        <!-- Monto + descuento + vuelto -->
        <div class="fp-amount-row px-1 pt-1 pb-1 d-flex align-items-end" style="gap:8px">
            <div class="flex-grow-1 fp-field-wrap" v-if="enabled_discount">
                <label class="fp-field-label mb-0">
                    Descuento ({{ discount_type === '01' ? currencyTypeActive.symbol : '%' }})
                </label>
                <div class="position-relative">
                    <span class="fp-sym">{{ discount_type === '01' ? currencyTypeActive.symbol : '%' }}</span>
                    <el-input
                        v-model="discount_amount"
                        size="small"
                        min="0"
                        @focus="$event.target.select()"
                        inputmode="decimal"
                        @input="userTouchedDiscount = true; inputDiscountAmount()"
                        @blur="normalizeDiscountAmount()"
                        class="fp-amount-inp"
                    />
                </div>
            </div>
            <div v-if="!['02','03'].includes(form.payment_condition_id)" class="flex-grow-1 fp-field-wrap">
                <label class="fp-field-label mb-0">Total entregado por el cliente</label>
                <div class="position-relative">
                    <span class="fp-sym">{{ singleAmountLocked ? currencyTypeActive.symbol : singleTenderedSymbol || currencyTypeActive.symbol }}</span>
                    <el-input
                        ref="enter_amount"
                        :value="singleAmountLocked ? checkoutTenderedTotal : enter_amount"
                        :disabled="singleAmountLocked"
                        size="small"
                        @focus="$event.target.select()"
                        inputmode="decimal"
                        @input="enter_amount = $event; userTouchedAmount = true; enterAmount()"
                        @keyup.enter.native="keyupEnterAmount()"
                        class="fp-amount-inp"
                    />
                    <small v-if="singleAmountLocked">Modifique los importes en Pagos.</small>
                    <small v-if="singleAmountInvalid" class="text-danger">Indique un monto válido.</small>
                </div>
            </div>
            <div v-if="!['02','03'].includes(form.payment_condition_id)" class="fp-change-wrap garage-change"
                 :class="{'garage-change--ready': settlementDifferenceLabel === 'Vuelto'}">
                <small class="fp-field-label d-block" :class="{'text-danger': settlementDifferenceLabel === 'Faltante'}">
                    {{ settlementDifferenceLabel }}
                </small>
                <span class="fp-change-val" :class="{'text-danger': settlementDifferenceLabel === 'Faltante'}">
                    {{ settlementDifferenceDisplay }}
                </span>
            </div>
        </div>

        <ul v-if="checkoutReceipts.length > 1 && !['02','03'].includes(form.payment_condition_id)"
            class="list-unstyled mb-1 px-3" aria-label="Importes entregados por forma de pago">
            <li v-for="(receipt, index) in checkoutReceipts" :key="index"
                class="fp-total-row d-flex justify-content-between py-1">
                <span class="fp-total-label">{{ getDescriptionPaymentMethodType(form.payments[index].payment_method_type_id) }}</span>
                <span class="fp-total-val">{{ receipt.currency === 'USD' ? '$' : 'Bs.' }} {{ receipt.tendered }}</span>
            </li>
        </ul>

        <!-- Totales -->
    <div v-if="form.document_type_id === '01'"><label>Condición de pago</label><el-select :value="form.payment_condition_id || '01'" @change="changeFiscalPaymentCondition"><el-option value="01" label="Contado"/><el-option value="02" label="Crédito"/></el-select></div>
        <div class="fp-totals px-3 pt-2">

            <template>
                <div class="fp-total-row d-flex justify-content-between py-1">
                    <span class="fp-total-label">BI</span>
                    <span class="fp-total-val">{{ currencyTypeActive.symbol }} {{ checkoutSummaryAmount('total_taxed') }}</span>
                </div>
                <div class="fp-total-row d-flex justify-content-between py-1">
                    <!-- ########## INICIO CAMBIO AFECTACIÓN IVA -->
                    <span class="fp-total-label">IVA ({{ ivaPercentageLabel }}%)</span>
                    <!-- ######### FIN CAMBIO AFECTACIÓN IVA -->
                    <!-- ########### FIN CAMBIO IVA VENEZUELA -->
                    <span class="fp-total-val">{{ currencyTypeActive.symbol }} {{ checkoutSummaryAmount('total_igv') }}</span>
                </div>
                <div class="fp-total-row d-flex justify-content-between py-1" v-if="checkoutHasDiscount()">
                    <span class="fp-total-label">Descuento</span>
                    <span class="fp-total-val text-danger">- {{ currencyTypeActive.symbol }} {{ money(checkoutValue(form, 'total_discount')) }}</span>
                </div>
                <div class="fp-total-row d-flex justify-content-between py-1">
                    <strong class="fp-total-label">{{ form.document_type_id === '80' ? 'Total Nota de venta' : 'Total Factura' }}</strong>
                    <span class="fp-total-val">{{ currencyTypeActive.symbol }} {{ money(checkoutValue(form, 'total')) }}</span>
                </div>
                <div class="fp-total-row d-flex justify-content-between py-1">
                    <span class="fp-total-label">IGTF<span v-if="checkoutIgtfRate !== null"> ({{ checkoutIgtfRate }}%)</span></span>
                    <span class="fp-total-val">{{ checkoutIgtfAmount === null ? '—' : currencyTypeActive.symbol + ' ' + money(checkoutIgtfAmount) }}</span>
                </div>
            </template>
            <!-- Gran total -->
            <div class="fp-grand d-flex justify-content-between align-items-center pt-2 pb-1">
                <span class="fp-grand-label">TOTAL A PAGAR</span>
                <span class="fp-grand-amount">{{ currencyTypeActive.symbol }} {{ (localTotalPayable === null ? '—' : money(localTotalPayable)) }}</span>
            </div>
        </div>

        <calculation-review :context="localCalculationContext" v-if="useLocalCalculations" :summary="localCalculationReview && localCalculationReview.summary" :loading="igtfQuoteLoading" :error="igtfQuoteError" :retryable="!localCalculationContext" @retry="refreshLocalContext(true)" />
                <div v-if="fiscalPaymentsApplicable && !['02','03'].includes(form.payment_condition_id)" class="col-12">
            <igtf-settings-status v-if="!useLocalCalculations" />
                    <igtf-quote-summary v-if="fiscalPaymentsApplicable" :quote="igtfQuote" :loading="igtfQuoteLoading" :error="igtfQuoteError" :currency="fiscalQuoteCurrency" />
            <igtf-payment-fields :total-tendered="true" :igtf-rate="igtfSettings.rate" :local-calculation="useLocalCalculations" :local-context="localCalculationContext" :payment-methods="payment_method_types" v-for="(row, fiscalIndex) in form.payments" v-if="!isRecordedReceipt(row)" :key="'fiscal-' + fiscalIndex"
                @receipt-edited="userTouchedAmount = true" :payment="row" :igtf-enabled="igtfEnabled" :settings-version="igtfSettings.revision" :document-currency="form.currency_type_id"
                :document-rate="form.exchange_rate_sale" :customer-id="form.customer_id" />
        </div>
                    <receipt-currency-fields @received-edited="userTouchedAmount = true" @receipt-edited="userTouchedAmount = true" v-for="(row, currencyIndex) in form.payments" v-if="form.document_type_id === '80' && !['02','03'].includes(form.payment_condition_id) && !isRecordedReceipt(row)" :key="'currency-' + currencyIndex" :row="row" :methods="payment_method_types" :document-currency="form.currency_type_id" :document-rate="form.exchange_rate_sale" />
        <!-- Botón Pagar -->
        <div class="px-1 pt-1 pb-1">
            <el-button
                :disabled="stockBlocked || currencyBlocked || singleAmountInvalid || (settlementPaymentBlocked && form.payment_condition_id !== '02')"
                :loading="loading_submit"
                class="fp-pay-btn garage-pay-btn w-100"
                @click="clickPayment"
            >
                Pagar
            </el-button>
        </div>

        <!-- Cancelar -->
        <div class="px-1 pb-2">
            <button class="fp-cancel-btn btn btn-link w-100" :disabled="locked_submit" @click="clickCancel">
                <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-trash-x"><path stroke="none" d="M0 0h24v24H0z" fill="none" /><path d="M4 7h16" /><path d="M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2 -2l1 -12" /><path d="M9 7v-3a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v3" /><path d="M10 12l4 4m0 -4l-4 4" /></svg>
                Cancelar Venta
            </button>
        </div>

        <!-- Dialog Placa -->
        <template>
            <el-dialog
                title="Agregar Placa"
                :visible.sync="showDialogPlateNumber"
                width="30%"
                :close-on-click-modal="false">
                <div class="row">
                    <div class="col-md-12 col-lg-12">
                        <div class="form-group">
                            <label class="control-label mb-0">Número de Placa</label>
                            <template v-if="config_tap.save_plates_client">
                                <a v-if="!btn_save_plates" href="#" @click.prevent="btn_save_plates = true">[+ Nuevo]</a>
                                <a v-else href="#" @click.prevent="btn_save_plates = false">[ Cancelar]</a>
                            </template>
                            <template v-if="!config_tap.save_plates_client">
                                <el-input v-model="form.plate_number" type="text">
                                    <el-tooltip slot="append" placement="right" v-if="btn_save_plates">
                                        <div slot="content" v-html="messageBoxPlate"></div>
                                        <el-button :disabled="!Boolean(form.customer_id)" @click="savePlates" icon="el-icon-folder-add"></el-button>
                                    </el-tooltip>
                                </el-input>
                            </template>
                            <template v-else>
                                <el-select v-if="!btn_save_plates" v-model="form.plate_number" filterable placeholder="Seleccione Placa">
                                    <el-option v-for="option in current_plates" :key="option" :label="option.value" :value="option.value"></el-option>
                                </el-select>
                                <el-input v-else v-model="form.plate_number" type="text">
                                    <el-tooltip slot="append" placement="right" v-if="btn_save_plates">
                                        <div slot="content" v-html="messageBoxPlate"></div>
                                        <el-button :disabled="!Boolean(form.customer_id)" @click="savePlates" icon="el-icon-folder-add"></el-button>
                                    </el-tooltip>
                                </el-input>
                            </template>
                        </div>
                    </div>
                </div>
                <span slot="footer" class="dialog-footer">
                    <el-button class="second-buton" @click="showDialogPlateNumber = false">Cancelar</el-button>
                    <el-button type="primary" @click="closeDialogPlateNumber">Aceptar</el-button>
                </span>
            </el-dialog>
        </template>
    </div>
    <person-form
            :showDialog.sync="showDialogNewPerson"
            type="customers"
            :input_person="input_person"
            :external="true"
            :document_type_id="form.document_type_id"
    ></person-form>
    <options-form
        :recordId="documentNewId"
        :resource="resource_options"
        :showDialog.sync="showDialogOptions"
        :statusDocument="statusDocument"
    ></options-form>

    <multiple-payment-form
        :payments="payments"
        :payment-state="getGarageDialogPaymentState"
        :payment-total="getGarageDialogPaymentTotal"
        :currency-type-id="form.currency_type_id" :exchange-rate-sale="form.exchange_rate_sale" :customer-id="form.customer_id" :payment-condition-id="form.payment_condition_id" :document-type-id="form.document_type_id"
        :showDialog.sync="showDialogMultiplePayment"
        :total="collectionTarget"
        @add="addRow"
        ref="componentMultiplePaymentGarage"
    ></multiple-payment-form>

    <history-sales-form
        :showDialog.sync="showDialogHistorySales"
        :item_id="history_item_id"
        :customer_id="form.customer_id"
    ></history-sales-form>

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

/* ── POS · Venta Rápida — Panel de pago ───────────────────────
   Los estilos `.fp-*` (panel de pago: tabs documento, totales,
   botón Pagar, Cancelar, Descuento/Pagos, montos) viven en
   storage/app/public/skins/tu-quipu.css
   No duplicar aquí. */

.el-radio-button--small .el-radio-button__inner {
    padding: 9px 6px;
    font-size: 10px;
}

.el-radio-button {
    margin-bottom: 0px;
}
</style>

<style scoped>
/* ######## INICIO VUELTO Y PAGO INDIGO GARAGE ######## */
.fp-payment-panel {
    --garage-indigo: #4a3b86;
    --garage-change-text: var(--garage-indigo);
    --garage-change-bg: #f4f1fd;
    --garage-change-border: #e1d9f6;
}

html.dark .fp-payment-panel {
    --garage-change-text: #dcd0ff;
    --garage-change-bg: #29223c;
    --garage-change-border: #594a78;
}

.fp-payment-panel .garage-change--ready {
    border: 1px solid var(--garage-change-border);
    border-inline-start: 4px solid var(--garage-change-text);
    border-radius: 8px;
    background: var(--garage-change-bg);
    padding: 7px 10px;
    text-align: start;
}

.fp-payment-panel .garage-change--ready .fp-field-label,
.fp-payment-panel .garage-change--ready .fp-change-val {
    color: var(--garage-change-text);
}

.fp-payment-panel .garage-change--ready .fp-change-val {
    font-size: 14px;
    line-height: 1.35;
    font-variant-numeric: tabular-nums;
    overflow-wrap: anywhere;
}

.fp-payment-panel .garage-pay-btn:not(:disabled) {
    /* El skin de Garage fija estas dos propiedades con !important. */
    background: var(--garage-indigo) !important;
    border-color: var(--garage-indigo) !important;
    color: #fff;
    box-shadow: 0 4px 12px color-mix(in srgb, var(--garage-indigo) 25%, transparent);
}

.fp-payment-panel .garage-pay-btn:hover:not(:disabled) {
    filter: brightness(1.06);
}
/* ######## FIN VUELTO Y PAGO INDIGO GARAGE ######## */
</style>

<script>
import fiscalPaymentSettings from "@mixins/fiscal-payment-settings"
// ######## INICIO MONEDA DEL MEDIO DE COBRO ########
import paymentSettlementSummary from "@mixins/payment-settlement-summary"
import checkoutTenderSummary from "@mixins/checkout-tender-summary"
// ######## FIN MONEDA DEL MEDIO DE COBRO ########
import {suggestRemainingPayment, withoutDraftRetentions} from "@helpers/document-creation"
import {appliedReceiptAmount,exactAmount,exactSum} from '../../../../helpers/exchange-rate-math'
import {sameInvoiceRecordId} from '../../../../helpers/invoice-lots'
import {posInvoiceQuantityError, samePosId} from '../../../../helpers/pos-invoice-line'

import {applyInvoiceCheckoutDiscount, checkoutTotals, isExactPositive, isExactPositiveInteger} from '../../../../helpers/exact-commercial'

import documentCreationMixin from "@mixins/document-creation"
import IgtfPaymentFields from "../../documents/partials/igtf_fields.vue"
import ReceiptCurrencyFields from "@components/ReceiptCurrencyFields.vue"
import {defaultCashForCurrency, checkoutValidationMessage} from '@helpers/payment-classification'
import Keypress from 'vue-keypress'

import SaleNotesOptions from '../../sale_notes/partials/options.vue'
import OptionsForm from './options.vue'
import MultiplePaymentForm from './multiple_payment_garage.vue'
import PersonForm from '../../../tenant/persons/form.vue'
import { benahiaPrinter } from '@mixins/benahiaPrinter'

export default {
    localCalculations: true,
    cashChangeOutflows: true,
    components: {IgtfPaymentFields,ReceiptCurrencyFields,OptionsForm, SaleNotesOptions, MultiplePaymentForm, Keypress, PersonForm},
    mixins: [paymentSettlementSummary, checkoutTenderSummary, fiscalPaymentSettings, documentCreationMixin,benahiaPrinter],

    props: [
        'stockBlocked',
        'currencyBlocked',
        'currencyBlockedCheck',
        'paymentState',
        'form',
        'customer',
        'currencyTypeActive',
        // ########## INICIO CAMBIO AFECTACIÓN IVA
        'percentageIgv',
        // ######### FIN CAMBIO AFECTACIÓN IVA
        'exchangeRateSale',
        'is_payment',
        'companyEnvironment',
        'businessTurns',
        'isPrint',
        'rowsItems',
        'configuration',
        'typeUser',
        'customer_email',
        'config'
    ],
    data() {
        return {
            showDialogPlateNumber: false,
            messageBoxPlate: '',
            btn_save_plates: false,
            current_plates: [],
            enabled_discount: false,
            discount_amount: 0,
            discount_type: '01',
            loading_submit: false,
            showDialogOptions: false,
            showDialogMultiplePayment: false,
            showDialogSaleNote: false,
            documentNewId: null,
            printTicketUrl: null,
            saleNotesNewId: null,
            resource_options: null,
            resource: 'pos',
            showDialogNewPerson: false,
            resource_documents: 'documents',
            resource_payments: 'document_payments',
            amount: 0,
            enter_amount: 0,
            difference: 0,
            button_payment: false,
            input_item: '',
            form_payment: {},
            input_person: {},
            config_tap: {},
            fiscalQuoteInline: true,
            series: [],
            all_series: [],
            cancel: false,
            form_cash_document: {},
            statusDocument: {},
            payment_method_types: [],
            payments: [],
            locked_submit: false,
            all_customers: [],
            focusClienteSelect: false,
            loading_submit_cancel: false,
            show_discount: false,
            userSelectedDocType: false,
            userTouchedDiscount: false,
            userTouchedAmount: false,
        }
    },
    watch: {
        series(newSeries) {
            this.$emit('series-filtered', newSeries.length);
        },
        customer: {
            handler(valueNew) {
                if (valueNew?.id != null) {
                    if (!this.userTouchedDiscount) {
                        this.enabled_discount = valueNew.has_discount;
                        this.discount_type = valueNew.discount_type;
                        this.discount_amount = valueNew.discount_amount;
                    }
                    if (!this.customerById(valueNew.id)) this.all_customers.push(valueNew);
                    if (!samePosId(this.form.customer_id, valueNew.id)) this.form.customer_id = valueNew.id;
                } else {
                    this.form.customer_id = null;
                    this.enabled_discount = false;
                    this.discount_type = '01';
                    this.discount_amount = 0;
                    this.userTouchedDiscount = false;
                }

                this.inputDiscountAmount();
            }
        },
    },
    async created() {

        await this.initLStoPayment()
        if (this._paymentDisposed) return
        await this.getTables()
        if (this._paymentDisposed) return
        this.initFormPayment()
        this.inputAmount()
        if (!Array.isArray(this.form.payments)) this.$set(this.form,'payments',[])


        this.events();

        await this.setInitialAmount()
        if (this._paymentDisposed) return

        await this.getFormPosLocalStorage()
        if (this._paymentDisposed) return
        this.checkPaymentGarage()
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
        // ########## INICIO CAMBIO AFECTACIÓN IVA
        ivaPercentageLabel()
        {
            if (this.form?.document_type_id === '01') {
                const rate = this.percentageIgv == null || this.percentageIgv === '' ? '0.16' : this.percentageIgv;
                return exactAmount(rate).times(100).decimal();
            }
            return Number((Number(this.percentageIgv) || 0.16) * 100).toFixed(0);
        },
        // ######### FIN CAMBIO AFECTACIÓN IVA
        disabledDiscountForSeller()
        {
            return this.configuration.restrict_seller_discount && this.typeUser === 'seller';
        },
        enableGlobalDiscount()
        {
            return !!(this.configuration && this.configuration.enable_global_discount);
        }
    },
    beforeDestroy() {
        this._paymentDisposed = true;
        for (const [event, handler] of this._garageListeners || []) this.$eventHub.$off(event, handler);
        this._garageListeners = [];
    },
    methods: {
        customerById(id) {
            return this.all_customers.find(customer => samePosId(customer?.id, id));
        },
        money(value) { try { return exactAmount(value).final(2); } catch (_) { return String(value); } },
        changeFiscalPaymentCondition(value) {
            this.$set(this.form, 'payment_condition_id', value)
            if (value === '02' && !this.useLocalCalculations) {
                this.form.payments = []; this.payments = [];
                this.amount = 0; this.enter_amount = 0;
            }
            this.inputAmount()
        },
        openPlateNumberDialog() {
            this.showDialogPlateNumber = true;
            const customer = this.customerById(this.form.customer_id);

            if (!customer) {
                this.messageBoxPlate =  'Debe seleccionar un cliente para guardar la placa.'
            } else {
                this.messageBoxPlate = `Se guardara la placa al cliente: ${customer.name}.`
                this.getPlates()
            }

            this.$nextTick(() => {
                this.$refs.plateNumberInput.focus();
            });
        },
        closeDialogPlateNumber() {
            this.showDialogPlateNumber = false;
            // Enfocar el campo de monto después de cerrar
            this.$nextTick(() => {
                this.$refs.enter_amount.$el.getElementsByTagName('input')[0].focus();
            });
        },
        toggleDiscount() {
            this.enabled_discount = !this.enabled_discount;
            this.changeEnabledDiscount();
        },
        clickDeleteCustomer() {
            this.form.customer_id = null;
            this.messageBoxPlate = '';
            this.customer = null;
            this.userSelectedDocType = false;
            this.setLocalStorageIndex("customer", null);
            this.setFormPosLocalStorage();
        },
        setLocalStorageIndex(key, obj) {
            localStorage.setItem(key, JSON.stringify(obj));
        },
        clickHistorySales(item_id) {
            if (!this.form.customer_id)
                return this.$message.error("Debe seleccionar el cliente");

            this.history_item_id = item_id;
            this.showDialogHistorySales = true;
            // console.log(item)
        },
        changeCustomer() {
            // console.log('clien 13')

            this.customer = this.customerById(this.form.customer_id) ?? null;

            // Solo cambia el tipo de documento si el usuario no ha seleccionado manualmente
            if (!this.userSelectedDocType) {
                // ########## INICIO CAMBIO SOLO FACTURAS Y NOTAS DE VENTA
                if (this.configuration.default_document_type_80) {
                    this.form.document_type_id = "80";
                } else {
                    this.form.document_type_id = "01";
                }
                // ######### FIN CAMBIO SOLO FACTURAS Y NOTAS DE VENTA
            }

            // console.log(this.customer);

            //if (this.$refs.componentFastPaymentGarage)
            //    this.$refs.componentFastPaymentGarage.filterSeries();

            this.filterSeries();

            if (!this.form.customer_id) {
                this.userSelectedDocType = false;
            }

            this.setLocalStorageIndex("customer", this.customer);
            this.setFormPosLocalStorage();
        },
        selectDefaultCustomer() {
            if (this.establishment.customer_id && !this.form.customer_id) {
                this.form.customer_id = this.establishment.customer_id;
                this.changeCustomer();
            }
        },
        reloadDataCustomers(customer_id) {
            this.$http
                .get(`/${this.resource}/table/customers`)
                .then(response => {
                    if (this._paymentDisposed) return;
                    this.all_customers = response.data;
                    this.form.customer_id = customer_id;
                    this.changeCustomer();
                });
        },
        keyupCustomer(e) {
            if (this.place == "cat3") {
                return false;
            }

            if (e.key !== "Enter") {
                this.input_person.number = this.$refs.select_person.$el.getElementsByTagName(
                    "input"
                )[0].value;
                let exist_persons = this.all_customers.filter(customer => {
                    let pos = customer.description.search(
                        this.input_person.number
                    );
                    return pos > -1;
                });

                this.input_person.number =
                    exist_persons.length == 0 ? this.input_person.number : null;
            }
        },
        keyupEnterCustomer() {
            if (this.place == "cat3") {
                return false;
            }

            if (this.form.customer_id) {
                this.clickPayment();
                return;
            }

            this.openDialogNewPerson();
        },
        handleFn113() {
            const code = this.form.document_type_id
            // ########## INICIO CAMBIO SOLO FACTURAS Y NOTAS DE VENTA
            this.form.document_type_id = code == '01' ? '80' : '01'
            // ######### FIN CAMBIO SOLO FACTURAS Y NOTAS DE VENTA

            this.filterSeries()
        },
        handleFn115() {
            this.openDialogNewPerson();
        },
        openDialogNewPerson() {
            if (this.input_person.number) {
                if (!isNaN(parseInt(this.input_person.number))) {
                    switch (this.input_person.number.length) {
                        case 8:
                            this.input_person.identity_document_type_id = "1";
                            this.showDialogNewPerson = true;
                            break;

                        case 11:
                            this.input_person.identity_document_type_id = "6";
                            this.showDialogNewPerson = true;
                            break;
                        default:
                            this.input_person.identity_document_type_id = "6";
                            this.showDialogNewPerson = true;
                            break;
                    }
                }
            }
        },
        keyupEnterAmount() {

            if (this.settlementPaymentBlocked && this.form.payment_condition_id !== '02') {
                return this.$message.warning("El monto a pagar es menor al total")
            }

            if (this.locked_submit) return;

            this.clickPayment()

        },
        async setInitialAmount() {
            const rows = this.form.payments || []
            this.enter_amount = rows.length ? this.checkoutSingleTendered ?? this.enteredReceiptAmount(rows) : (this.collectionTarget ?? this.form.total)
            if (rows.length) { this.amount = this.appliedReceiptTotal(rows); this.userTouchedAmount = true }
            await this.$nextTick();
            if (this._paymentDisposed) return;
            const amountField = this.$refs.enter_amount;
            const input = amountField && amountField.$el.querySelector('input');
            if (input) {
                input.focus();
                input.select();
            }
        },
        changeEnabledDiscount() {
            if (!this.enabled_discount) {
                this.discount_amount = 0
                if (this.form.document_type_id !== '01') this.deleteDiscountGlobal()
                this.reCalculateTotal()
            }
        },
        normalizeDiscountAmount() {
            if (this.form.document_type_id === '01') {
                if (this.discount_amount === '' || this.discount_amount === null) this.discount_amount = 0
                return
            }
            if (this.discount_amount === '' || this.discount_amount === null || isNaN(parseFloat(this.discount_amount))) {
                this.discount_amount = 0
                this.inputDiscountAmount()
            }
        },
        inputDiscountAmount() {
            if (this.form.document_type_id === '01') return applyInvoiceCheckoutDiscount(this)
            if (!this.enabled_discount) return
            try {
                const discount = exactAmount(this.discount_amount || '0')
                if (discount.compare(0) < 0) throw new Error('El descuento no puede ser negativo.')
                if (this.discount_type === '01' && discount.compare(this.form.total) >= 0)
                    throw new Error('El monto de descuento debe ser menor al total de venta')
                if (this.discount_type !== '01' && discount.compare(100) > 0)
                    throw new Error('El porcentaje de descuento no puede superar 100.')
                this.reCalculateTotal()
            } catch (error) {
                return this.$message.error(error.message)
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
        syncEnterAmount() {
            const value = exactAmount(this.enter_amount || '0').decimal() || 0

            if (this.form.payments && this.form.payments.length > 0) {
                const ind = this.form.payments.length - 1
                this.form.payments[ind].payment = value

                const r_item = _.last(this.payments)
                if (r_item) {
                    r_item.payment = value
                }

                let acum_payment = 0
                this.form.payments.forEach((item) => {
                    acum_payment = exactAmount(acum_payment).plus(item.payment || '0').decimal()
                })
                this.amount = acum_payment
            } else {
                this.amount = value
            }

            this.inputAmount()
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

            let form_pos = localStorage.getItem('form_pos_garage');
            form_pos = JSON.parse(form_pos)
            if (form_pos) {
                if (Array.isArray(form_pos.payments)) this.form.payments = form_pos.payments
                if (form_pos.payment_condition_id === '02') {
                    this.$set(this.form, 'payment_condition_id', '02')
                }
                if ((this.form.payments || []).length || this.form.payment_condition_id === '02') {
                    this.userTouchedAmount = (this.form.payments || []).length > 0
                    this.amount = this.localInvoiceSettlement
                        ? this.appliedReceiptTotal(this.form.payments || [])
                        : exactSum((this.form.payments || []).map(row=>row.payment || '0')).decimal()
                    this.enter_amount = this.useLocalCalculations
                        ? this.checkoutSingleTendered ?? this.enteredReceiptAmount(this.form.payments || [])
                        : this.amount
                    this.inputAmount()
                }
            }

        },
        // ######## INICIO BORRADOR VIVO DE PAGOS DE GARAGE ########
        getGarageDialogPaymentState() {
            if (this._paymentDisposed || this.currencyBlocked || this.currencyBlockedCheck?.()) return null
            return this.form
        },
        getGarageDialogPaymentTotal() {
            return this.collectionTarget ?? this.form.total_payable ?? this.form.total
        },
        clickAddPayment() {
            if (!this.getGarageDialogPaymentState()) {
                return this.$message.warning('Verifique la moneda y la tasa de cambio antes de cobrar.')
            }
            this.showDialogMultiplePayment = true
        },
        // ######## FIN BORRADOR VIVO DE PAGOS DE GARAGE ########

        getDescriptionPaymentMethodType(id) {
            let payment_method_type = _.find(this.payment_method_types, {'id': id})
            return (payment_method_type) ? payment_method_type.description : ''

        },

        addRow(payments) {
            this.userTouchedAmount = true
            this.form.payments=payments;
            this.setAmount(exactSum(payments.map(row=>row.payment || '0')).decimal());
        },
        setAmount(amount) {
            this.amount=exactAmount(amount || '0').decimal();
            const rows = this.form.payments || [];
            const receipt = rows.length === 1 ? rows[0] : null;
            this.enter_amount = receipt?.tendered_amount ?? receipt?.original_amount ?? this.amount;
            this.inputAmount();
        },
        setAmountCash(amount) {
            const row=_.last(this.payments);
            if (!row) return;
            row.payment=exactAmount(row.payment || '0').plus(amount).decimal();
            this.form.payments=this.payments;
            this.setAmount(exactSum(this.payments.map(row=>row.payment || '0')).decimal());
        },
        setFormPosLocalStorage(form_param = null) {
            if (form_param) {
                localStorage.setItem(
                    "form_pos_garage",
                    JSON.stringify(form_param)
                );
            } else {
                localStorage.setItem(
                    "form_pos_garage",
                    JSON.stringify(this.form)
                );
            }
        },
        // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
        async enterAmount() {
            const rows = this.form.payments || []
            if (rows.length !== 1 || this.singleAmountLocked || this.singleAmountInvalid) return
            const text = String(this.enter_amount ?? '').trim()
            if (text && !/^\d+(?:\.\d*)?$/.test(text)) return
            const entered = exactAmount(!text ? '0' : (text.endsWith('.') ? text.slice(0, -1) : text)).decimal()
            const row = rows[0]
            const currency = row.currency_type_id || this.form.currency_type_id
            const rate = row.exchange_rate ?? this.form.exchange_rate_sale
            const received = this.form.document_type_id === '80' ? entered : exactAmount(entered).final(2)
            let applied = exactAmount(received).decimal()
            if (currency !== this.form.currency_type_id && applied !== '0') {
                try {
                    applied = appliedReceiptAmount({currency_type_id: currency, original_amount: received, exchange_rate: rate},
                        this.form.currency_type_id).decimal()
                } catch (error) {
                    this.$message.warning(error.message)
                    return
                }
            }
            if (this.useLocalCalculations && this.form.document_type_id === '01') {
                this.$set(row, 'tendered_amount', entered)
                this.$set(row, '_tendered_edited', true)
            }
            this.$set(row, 'original_amount', received)
            this.$set(row, 'exchange_rate', rate)
            row.payment = applied
            this.payments = rows
            this.amount = applied
            this.inputAmount()
        },
        // ######## FIN MONEDA DEL MEDIO DE COBRO ########
        getLocalStoragePayment(key, re_default = null) {

            let ls_obj = localStorage.getItem(key + '_garage');
            ls_obj = JSON.parse(ls_obj)

            if (ls_obj) {
                return ls_obj
            }

            return re_default
        },
        setLocalStoragePayment(key, obj) {
            const ky = `${key}_garage`
            localStorage.setItem(ky, JSON.stringify(obj));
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

            this.$eventHub.$emit('eventSetFormPosLocalStorageGarage', this.form)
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

            /*
            this.form_cash_document = {
                document_id: null,
                sale_note_id: null
            }
            */

            this.initFormCashDocument()

        },
        initFormCashDocument()
        {
            this.form_cash_document = {
                document_id: null,
                sale_note_id: null
            }
        },
        filterSeries() {
            this.userSelectedDocType = true;

            this.series = _.filter(this.all_series, {'document_type_id': this.form.document_type_id});
            // Cambiar el cliente o recargar las opciones no debe reemplazar la serie elegida.
            const selectedSeries = this.series.find(series => sameInvoiceRecordId(series.id, this.form.series_id));
            this.form.series_id = selectedSeries ? selectedSeries.id : (this.series.length > 0 ? this.series[0].id : null);

            if (!this.form.series_id) {
                return this.$message.warning('El sucursal no tiene series disponibles para el comprobante');
            }
        },
        async clickCancel() {
            const cancelledDraft = this.form
            if (this._paymentDisposed || this.locked_submit || (typeof this.paymentState === 'function' && this.paymentState() !== cancelledDraft)) return

            try {
                await this.$confirm(
                    '¿Desea cancelar la venta? Se eliminarán todos los productos, el cliente seleccionado y los pagos ingresados.',
                    'Cancelar Venta',
                    {
                        confirmButtonText: 'Sí, cancelar',
                        cancelButtonText: 'No',
                        type: 'warning'
                    }
                )
            } catch (e) {
                return
            }

            if (this._paymentDisposed || this.locked_submit || this.form !== cancelledDraft || (typeof this.paymentState === 'function' && this.paymentState() !== cancelledDraft)) return

            this.loading_submit_cancel = true
            await this.sleep(400);
            this.loading_submit_cancel = false
            if (this._paymentDisposed || this.locked_submit || this.form !== cancelledDraft || (typeof this.paymentState === 'function' && this.paymentState() !== cancelledDraft)) return

            this.enabled_discount = false
            this.discount_amount = 0
            this.discount_type = '01'
            this.userTouchedDiscount = false
            this.enter_amount = 0
            this.amount = 0
            this.userTouchedAmount = false
            this.difference = 0
            this.payments = []
            this.cleanLocalStoragePayment()

            this.$eventHub.$emit('cancelSaleGarage', cancelledDraft)
            this.$message.success('Venta cancelada')

        },
        events() {
            if (this._paymentDisposed) return;
            this._garageListeners = [
                ['localSPaymentsGarage', payments => { this.payments = payments; }],
                ['initInputPerson', () => this.initInputPerson()],
                ['reloadDataPersons', customerId => { this.reloadDataCustomers(customerId); this.setFormPosLocalStorage(); }],
                ['eventCheckPaymentGarage', () => this.checkPaymentGarage()],
            ];
            for (const [event, handler] of this._garageListeners) this.$eventHub.$on(event, handler);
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
        cleanPayments() {
            this.payments = []
        },
        initDataComponent() {
            this.cleanPayments()
            // this.filterSeries()
        },
        async autoSendPdfMail(document = {}) {
            // Digital invoices send through the shared dialog with an explicit attempt UUID.
            if (document.fiscal_emission && document.fiscal_emission.status !== null) return;
            if (!(this.config || this.configuration || {}).auto_send_pdf_email) return;

            if (!this.customer_email) {
                this.$message.warning('El cliente no tiene correo registrado.');
                return;
            }

            this.$http.post(`/${this.resource_documents}/email`, {
                customer_email: this.customer_email,
                id: this.documentNewId
            }).then(response => {
                if (response.data.success) {
                    this.$message.success('El correo fue enviado satisfactoriamente');
                } else {
                    this.$message.error('Error al enviar el correo');
                }
            }).catch(() => {
                this.$message.error('Error al enviar el correo');
            });
        },
        async clickPayment() {
            if (this._paymentDisposed || this.locked_submit) return
            const submissionForm = this.form
            this.locked_submit = true
            try {
            if (this._paymentDisposed || this.currencyBlocked || (typeof this.currencyBlockedCheck === 'function' && this.currencyBlockedCheck())) return this.$message.warning('Verifique la moneda y la tasa de cambio antes de cobrar.');
            if (this.stockBlocked) return this.$message.warning('Verifique la disponibilidad de los productos antes de generar.')
            if (this.form.document_type_id === '01' && this.enabled_discount && !applyInvoiceCheckoutDiscount(this)) return
            // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
            if (this.singleAmountInvalid) return this.$message.warning('Indique un monto válido.')
            // ######## FIN MONEDA DEL MEDIO DE COBRO ########

            if (this.rowsItems < 1) {
                return this.$message.warning('Debe agregar productos antes de pagar');
            }

            if (!this.form.customer_id) {
                this.$emit('customer-required');
                return this.$message.warning('Debe seleccionar un cliente');
            }

            if (this.businessTurns.active) {
                if (this.form.document_type_id == '01' && !this.form.plate_number) {
                    return this.$message.warning('Debe ingresar placa');
                }
            }

            if (this.settlementPaymentBlocked && this.form.payment_condition_id !== '02') {
                return this.$message.warning('El monto a pagar es menor al total');
            }

            let unit_type_notAllowed = ['SERV','UND'];

            const isInvoice = this.form.document_type_id === '01'
            let invoiceQuantityError
            let errorZeroQuantity = false
            let errorFloatQuantity = false
            let existError = this.form.items.some(item => {
                if (isInvoice) {
                    invoiceQuantityError = posInvoiceQuantityError(item)
                    return Boolean(invoiceQuantityError)
                }
                if (!isExactPositive(item.quantity)) {
                    errorZeroQuantity = true
                    return true;
                }

                if (unit_type_notAllowed.includes(item.unit_type_id) && !isExactPositiveInteger(item.quantity)) {
                    errorFloatQuantity =  true
                    return  true
                }
                return item.quantity == 0 ? true : false
            });

            if(existError) {
                if (isInvoice) return this.$message.error(invoiceQuantityError)
                if (errorZeroQuantity) {
                    this.$message.error('Los productos deben tener cantidades mayor a 0');
                }
                if (errorFloatQuantity) {
                    this.$message.error('El producto con ese tipo de unidad no permite cantidad en decimales');
                }

                return
            }

            if (!moment(moment().format("YYYY-MM-DD")).isSame(this.form.date_of_issue)) {
                return this.$message.error('La fecha de emisión no coincide con la del día actual');
            }

            if (!this.form.series_id) {
                return this.$message.warning('El sucursal no tiene series disponibles para el comprobante');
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
            }

            if (this._paymentDisposed || this.currencyBlocked || (typeof this.currencyBlockedCheck === 'function' && this.currencyBlockedCheck())) return this.$message.warning('Verifique la moneda y la tasa de cambio antes de cobrar.');

            if (this.configuration.show_terms_condition_pos) {
                this.form.terms_condition = this.configuration.terms_condition_sale;
            }

            if (!await this.ensureFiscalPaymentsReady(this.form.payments)) return
            if (this._paymentDisposed || this.form !== submissionForm || (typeof this.paymentState === 'function' && this.paymentState() !== submissionForm)) return
            if (this._paymentDisposed || this.currencyBlocked || (typeof this.currencyBlockedCheck === 'function' && this.currencyBlockedCheck())) return this.$message.warning('Verifique la moneda y la tasa de cambio antes de cobrar.');
            if (this.stockBlocked) return this.$message.warning('Verifique la disponibilidad de los productos antes de generar.')

            this.loading_submit = true

            const payload = withoutDraftRetentions(this.form)
            const submittedType = payload.document_type_id
            const submittedSnapshot = JSON.stringify(payload)
            const isCurrentSubmission = () => !this._paymentDisposed && this.form === submissionForm &&
                (typeof this.paymentState !== 'function' || this.paymentState() === submissionForm) &&
                JSON.stringify(withoutDraftRetentions(this.form)) === submittedSnapshot
            const request = this.prepareCalculationSubmission(payload)
            if (submittedType === '80') request.separate_cash_change = true
            await this.$http.post(`/${this.resource_documents}`, request).then(async (response) => {
                let response_sent = null
                if (response.data.success) {
                    const cashDocument = submittedType === '80'
                        ? {document_id: null, sale_note_id: response.data.data.id, require_existing_cash_link: true}
                        : {document_id: response.data.data.id, sale_note_id: null, require_existing_cash_link: true}
                    if (!isCurrentSubmission()) {
                        this.$message.warning(`Venta registrada: ${response.data.data.number_full || response.data.data.id}. Consulte el comprobante y verifique su caja antes de continuar.`)
                        return
                    }
                    this.form_cash_document = cashDocument
                    this.documentNewId = response.data.data.id;

                    // Almacena la URL del PDF de ticket para impresión con BenahiaPrinter
                    this.printTicketUrl = response.data?.links?.print_ticket ?? null;
                    this.autoSendPdfMail(response.data.data);
                    this.showDialogOptions = true;

                    // this.savePaymentMethod();
                    this.saveCashDocument();

                    // this.initFormPayment() ;
                    this.cleanLocalStoragePayment()
                    if (this.isPrint) {
                        this.gethtml();
                    }
                    this.$eventHub.$emit('saleSuccess', submissionForm);

                    this.initDataComponent()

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
                    this.$message.error(error.response && error.response.data && error.response.data.message || 'No se pudo confirmar el guardado. Consulte el listado antes de crear nuevamente la factura.');
                }
            });
            } finally {
                this.loading_submit = false;
                this.locked_submit = false
            }
        },
        gethtml() {
            this.form.datahtml = "";
            var doc = 'salenote';
            var route = `/printticket/document/${this.documentNewId}/ticket`;
            if (this.resource_documents !== 'documents') {
                route = `/sale-notes/ticket/${this.documentNewId}/ticket`;
            }

            // console.log(route);

            this.$http.get(route)
                .then(response => {
                    if (response.data.length > 0) {
                        this.form.datahtml = response.data;
                        this.printticket();
                    }

                })
                .catch(error => {
                    console.log(error);
                })
        },
        async printticket() {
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
        saveCashDocument(payload = this.form_cash_document, expectedForm = this.form) {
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
                .finally(() => {
                    if (expectedForm && !this._paymentDisposed && this.form === expectedForm && (typeof this.paymentState !== 'function' || this.paymentState() === expectedForm)) this.initFormCashDocument()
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
                    if (error.response && error.response.status === 422) {
                        this.records[index].errors = error.response.data;
                    } else {
                        console.log(error);
                    }
                })
        },
        async getTables() {
            await this.$http.get(`/${this.resource}/payment_tables`)
                .then(response => {
                    if (this._paymentDisposed) return;
                    this.all_series = response.data.series
                    this.payment_method_types = response.data.payment_method_types
                    this.filterSeries()
                });

            if (this._paymentDisposed) return;
            await this.$http.get(`/${this.resource}/tables`).then(response => {
                if (this._paymentDisposed) return;
                //this.all_items = response.data.items;
                this.config_tap = response.data.config_tap || {};
                this.affectation_igv_types =
                    response.data.affectation_igv_types;
                this.all_customers = response.data.customers;
                this.establishment = response.data.establishment;
                this.currency_types = response.data.currency_types;
                this.user = response.data.user;
                this.form.establishment_id = this.establishment.id;
                // The parent owns the cart currency, including restored drafts.
                // this.renderCategories(response.data.categories);
                // this.currency_type = _.find(this.currency_types, {'id': this.form.currency_type_id})
                // this.changeCurrencyType();
                //this.filterItems();
                // this.changeDateOfIssue();
                // this.changeExchangeRate();
            });

        },
        initForm() {
            this.form = {
                customer_id: null
            };

            this.initFormItem();
            // this.changeDateOfIssue();
            this.initInputPerson();
        },
        initInputPerson() {
            this.input_person = {
                number: "",
                identity_document_type_id: ""
            };
        },
        // ########## INICIO CAMBIO SIN XML CDR SUNAT
        // No se expone un método de envío fiscal en el pago de garaje local.
        // ######### FIN CAMBIO SIN XML CDR SUNAT
        checkPaymentGarage() {
            this.inputDiscountAmount()

            if (!this.form.items?.length) {
                this._garageSuggestion = null
                this.userTouchedAmount = false
                this.form.payments = []
                this.payments = []
                this.setAmount(0)
                return
            }

            if (['02', '03'].includes(this.form.payment_condition_id)) return
            if (!this.form.payments.length) {
                const row = this.$refs.componentMultiplePaymentGarage.buildPaymentRow(0)
                this.form.payments = [row]
                this._garageSuggestion = row
                this.userTouchedAmount = false
            }

            this.payments = this.form.payments
            const row = this.payments[0]
            // Solo la sugerencia de esta venta sigue al carrito. Los pagos restaurados
            // o aceptados en el diálogo tienen identidad propia.
            if (this.payments.length === 1 && row === this._garageSuggestion && !this.userTouchedAmount && !row._tendered_edited) {
                const previous = row.payment
                suggestRemainingPayment(this.form, this.payments, {refreshSuggested: true})
                if (row.payment !== previous && row.tendered_amount != null && row.igtf_status !== 'subject') {
                    row.tendered_amount = row.payment
                }
            }
            this.setAmount(exactSum(this.payments.map(row => row.payment || '0')).decimal())
        },
        savePlates()
        {
            this.$http
                .post(`\\bussiness_turns\\plates`, {
                    plates: this.form.plate_number,
                    person_id: this.form.customer_id
                })
                .then((response) => {
                    if (response.data.success) {
                        this.$message.success(response.data.message);
                        this.getPlates()
                    }
                })
                .finally(() => {
                    this.btn_save_plates = false
                });
        },
        getPlates()
        {
            this.$http
                .get(`\\bussiness_turns\\plates\\${this.form.customer_id}`)
                .then((response) => {
                    if (response.data.success) {
                        this.current_plates = response.data.plates
                    }
                });
        }
    }
}
</script>
