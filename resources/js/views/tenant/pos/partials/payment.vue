<template>
<div v-loading="loading_submit"
     class="pos-payment pos-checkout row col-lg-12 m-0 p-0">
    <Keypress :key-code="113"
              key-event="keyup"
              @success="handleFn113"/>

    <!-- ============ Resumen de la venta ============ -->
    <aside class="col-lg-4 col-md-6 pos-checkout__summary">

        <header class="pos-checkout__summary-header">
            <span class="pos-checkout__summary-title">Resumen de la venta</span>
            <span class="pos-checkout__summary-count">
                {{ form.items.length }} {{ form.items.length === 1 ? 'producto' : 'productos' }}
            </span>
        </header>

        <div class="pos-checkout__customer">
            <span class="pos-checkout__label">Cliente</span>
            <b class="pos-checkout__customer-name">{{ customer.description }}</b>

            <!-- sistema por puntos -->
            <div v-if="enabledPointSystem" class="pos-checkout__points">
                <p class="pos-checkout__point-row">
                    Puntos acumulados: <span>{{ customer_accumulated_points }}</span>
                    <template v-if="hasExchangePoints()">
                        - <b class="text-danger">{{ total_exchange_points }}</b>
                        = <b>{{ calculate_customer_accumulated_points }}</b>
                    </template>
                </p>
                <p class="pos-checkout__point-row pos-checkout__point-row--success">
                    Puntos por la compra: <span>{{ total_points_by_sale }}</span>
                </p>
            </div>
            <!-- sistema por puntos -->
        </div>

        <div class="pos-checkout__items">
            <div v-for="(item, index) in form.items"
                 :key="index"
                 class="pos-checkout__item">

                <span class="pos-checkout__item-qty">{{ item.quantity }}</span>

                <div class="pos-checkout__item-body">
                    <p class="pos-checkout__item-name">{{ item.item.description }}</p>

                    <!-- sistema por puntos -->
                    <el-checkbox v-if="isAvailablePointSystem(item)"
                                 v-model="item.item.exchanged_for_points"
                                 class="pos-checkout__item-flag"
                                 @change="changeRowExchangePoints(item, index)">
                        <b>{{ getExchangePointDescription(item) }}</b>
                    </el-checkbox>
                    <!-- sistema por puntos -->

                    <!-- restriccion venta productos -->
                    <span v-if="isRestrictedForSale(item.item)"
                          class="pos-checkout__item-alert">
                        Restringido para venta en CPE
                    </span>
                    <!-- restriccion venta productos -->
                </div>

                <span class="pos-checkout__item-total">
                    {{ currencyTypeActive.symbol }} {{ money(checkoutValue(item, 'total')) }}
                </span>
            </div>
        </div>

        <footer class="pos-checkout__summary-footer">
            <div class="pos-checkout__totals">
                <div class="pos-checkout__total-row">
                    <span>BI</span>
                    <span>{{ currencyTypeActive.symbol }} {{ checkoutSummaryAmount('total_taxed') }}</span>
                </div>
                <div class="pos-checkout__total-row">
                    <!-- ########## INICIO CAMBIO IGV A IVA -->
                    <span>IVA ({{ checkoutIvaRate }}%)</span>
                    <!-- ######### FIN CAMBIO IGV A IVA -->
                    <span>{{ currencyTypeActive.symbol }} {{ checkoutSummaryAmount('total_igv') }}</span>
                </div>
                <div class="pos-checkout__total-row" v-if="checkoutHasDiscount()">
                    <span>Descuento</span>
                    <span>- {{ currencyTypeActive.symbol }} {{ money(checkoutValue(form, 'total_discount')) }}</span>
                </div>
                <div class="pos-checkout__total-row">
                    <strong class="pos-checkout__document-total">{{ isInvoiceDocument ? 'Total Factura' : 'Total Nota de venta' }}</strong>
                    <span>{{ currencyTypeActive.symbol }} {{ money(checkoutValue(form, 'total')) }}</span>
                </div>
                <div class="pos-checkout__total-row">
                    <span>IGTF<template v-if="checkoutIgtfRate !== null"> ({{ checkoutIgtfRate }}%)</template></span>
                    <span>{{ checkoutIgtfAmount === null ? '—' : currencyTypeActive.symbol + ' ' + money(checkoutIgtfAmount) }}</span>
                </div>
            </div>

            <div class="pos-checkout__grand-total">
                <span>TOTAL A PAGAR</span>
                <span>{{ currencyTypeActive.symbol }} {{ (localTotalPayable === null ? '—' : money(localTotalPayable)) }}</span>
            </div>

            <button :disabled="stockBlocked || currencyBlocked || singleAmountInvalid || settlementPaymentBlocked"
                    class="pos-checkout__confirm"
                    type="button"
                    @click="clickPayment">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M17 8v-3a1 1 0 0 0 -1 -1h-10a2 2 0 0 0 0 4h12a1 1 0 0 1 1 1v3m0 4v3a1 1 0 0 1 -1 1h-12a2 2 0 0 1 -2 -2v-12" /><path d="M20 12v4h-4a2 2 0 0 1 0 -4h4" /></svg>
                <span>CONFIRMAR PAGO</span>
            </button>

            <p v-if="settlementPaymentBlocked && (!localInvoiceSettlement || localQuoteReady)"
               class="pos-checkout__confirm-hint">
                Falta cubrir {{ currencyTypeActive.symbol }} {{ differenceText }} para completar el pago.
            </p>

            <button class="pos-checkout__cancel"
                    type="button"
                    :disabled="locked_submit"
                    @click="clickCancel">Cancelar compra
            </button>
        </footer>
    </aside>

    <!-- ============ Formulario de cobro ============ -->
    <div class="col-lg-8 col-md-6 pos-checkout__main">
        <div class="pos-checkout__form">

            <!-- Comprobante -->
            <section class="pos-card pos-card--voucher">
                <button class="pos-checkout__back"
                        type="button"
                        @click="back">
                    <i class="fas fa-angle-left"></i> Volver al carrito
                </button>

                <div class="pos-card__voucher-fields">
                    <div class="pos-field">
                        <!-- ######## INICIO SELECTOR DE COMPROBANTE POS ######## -->
                        <div class="pos-doctype" role="group" aria-label="Tipo de comprobante">
                            <button v-for="option in [{id: '01', label: 'FACTURA'}, {id: '80', label: 'N. VENTA'}]"
                                    :key="option.id" type="button"
                                    :aria-pressed="form.document_type_id === option.id ? 'true' : 'false'"
                                    @click="selectDocumentType(option.id)">
                                {{ option.label }}
                            </button>
                        </div>
                        <!-- ######## FIN SELECTOR DE COMPROBANTE POS ######## -->
                    </div>

                    <div v-if="hasNamedSeries" class="pos-field pos-field--series">
                        <el-select v-model="form.series_id" placeholder="Serie">
                            <el-option v-for="option in series"
                                       :key="option.id"
                                       :label="option.number || '\u00a0'"
                                       :value="option.id">
                            </el-option>
                        </el-select>
                    </div>
                </div>
            </section>

            <!-- Monto a cobrar -->
            <section v-if="!['02','03'].includes(form.payment_condition_id)" class="pos-card pos-card--amount">
                <div class="pos-amount">
                    <span class="pos-amount__label">Monto a cobrar</span>
                    <span class="pos-amount__value">
                        {{ currencyTypeActive.symbol }} {{ (localTotalPayable === null ? '—' : money(localTotalPayable)) }}
                    </span>
                </div>

                <div class="pos-amount__grid">
                    <div class="pos-field">
                        <label class="pos-field__label">Total entregado por el cliente</label>
                        <div class="pos-money-input">
                            <span class="pos-money-input__symbol">{{ currencyTypeActive.symbol }}</span>
                            <el-input ref="enter_amount"
                                      inputmode="decimal"
                                      :value="checkoutAmountLocked ? checkoutTenderedTotal : enter_amount"
                                      :disabled="checkoutAmountLocked"
                                      @input="enter_amount = $event; enterAmount()"
                                      @focus="valueInputSelect"
                                      @click.native="valueInputSelect"
                                      @keyup.enter.native="keyupEnterAmount()">
                            </el-input>
                        </div>

                        <div v-if="form.payments && form.payments.length === 1 && payment_method_types.some(method => String(method.id) === String(form.payments[0].payment_method_type_id) && method.collection_kind === 'cash')"
                             class="pos-quick-cash">
                            <button type="button"
                                    class="pos-quick-cash__btn pos-quick-cash__btn--exact"
                                    :disabled="checkoutAmountLocked"
                                    @click="setExactAmount()">Importe exacto
                            </button>
                            <!-- ########## INICIO CAMBIO QUITAR SELECCIÓN DE BILLETES -->
                            <!-- El importe se captura manualmente; no se muestran denominaciones rápidas. -->
                            <!-- ######### FIN CAMBIO QUITAR SELECCIÓN DE BILLETES -->
                        </div>
                        <small v-if="checkoutAmountLocked">Modifique los importes en Agregar pagos.</small>
                        <small v-if="singleAmountInvalid" class="text-danger">Indique un monto válido.</small>
                    </div>

                    <div class="pos-change"
                         :class="isMissingAmount ? 'is-missing' : 'is-change'">
                        <span class="pos-change__label"
                              v-text="settlementDifferenceLabel"></span>
                        <span class="pos-change__value">
                            {{ settlementDifferenceDisplay }}
                        </span>
                    </div>
                </div>
            </section>

            <!-- Descuento y propina -->
            <div class="pos-card-row"
                 v-if="(!disabledDiscountForSeller && enableGlobalDiscount) || enabledTipsPos">

                <!-- Descuento -->
                <section class="pos-card pos-card--compact" v-if="!disabledDiscountForSeller && enableGlobalDiscount">
                    <div class="pos-card__head">
                        <h5 class="pos-card__title">Descuento</h5>
                        <el-switch v-model="enabled_discount"
                                   @change="changeEnabledDiscount"></el-switch>
                    </div>

                    <div v-if="enabled_discount" class="pos-card__body">
                        <div class="pos-money-input pos-money-input--sm">
                            <span class="pos-money-input__symbol">
                                {{ is_discount_amount ? currencyTypeActive.symbol : '%' }}
                            </span>
                            <el-input v-model="discount_amount"
                                      inputmode="decimal"
                                      :disabled="!enabled_discount"
                                      @focus="valueInputSelect"
                                      @click.native="valueInputSelect"
                                      @change="inputDiscountAmount()">
                            </el-input>
                        </div>

                        <div class="pos-card__foot">
                            <el-checkbox v-model="is_discount_amount"
                                         @change="changeTypeDiscount">
                                Aplicar como monto
                            </el-checkbox>
                            <el-tooltip class="item"
                                        v-if="global_discount_type && global_discount_type.description"
                                        :content="global_discount_type.description"
                                        effect="dark"
                                        placement="top">
                                <i class="fa fa-info-circle"></i>
                            </el-tooltip>
                        </div>
                    </div>
                    <p v-else class="pos-card__hint">Descuento global sobre el total.</p>
                </section>

                <!-- Propinas -->
                <section class="pos-card pos-card--compact" v-if="enabledTipsPos">
                    <div class="pos-card__head">
                        <h5 class="pos-card__title">
                            Propina
                            <el-tooltip class="item"
                                        content="No se incluye en el comprobante ni en el importe a cobrar: sólo queda registrada para el reporte de propinas del empleado. Debe indicar el empleado y un monto mayor a 0."
                                        effect="dark"
                                        placement="top">
                                <i class="fa fa-info-circle"></i>
                            </el-tooltip>
                        </h5>
                    </div>

                    <div class="pos-card__body pos-tip">
                        <el-input v-model="form.worker_full_name_tips"
                                  placeholder="Empleado"></el-input>
                        <div class="pos-money-input pos-money-input--sm pos-tip__amount">
                            <span class="pos-money-input__symbol">{{ currencyTypeActive.symbol }}</span>
                            <el-input v-model="form.total_tips"
                                      inputmode="decimal"
                                      @focus="valueInputSelect"
                                      @click.native="valueInputSelect"
                                      @input="sanitizeTipAmount"></el-input>
                        </div>
                    </div>
                </section>
            </div>

            <calculation-review :context="localCalculationContext" v-if="useLocalCalculations" :summary="localCalculationReview && localCalculationReview.summary" :loading="igtfQuoteLoading" :error="igtfQuoteError" :retryable="!localCalculationContext" @retry="refreshLocalContext(true)" />
            <!-- Pagos agregados -->
            <section v-if="!['02','03'].includes(form.payment_condition_id)" class="pos-card">
                <div class="pos-card__head">
                    <div>
                        <h5 class="pos-card__title">Formas de pago</h5>
                        <p class="pos-card__hint">Importes entregados antes del vuelto.</p>
                    </div>
                    <button type="button"
                            class="pos-btn-outline"
                            @click="clickAddPayment()">
                        <i class="fas fa-plus"></i> Agregar
                    </button>
                </div>

                <ul class="pos-payments">
                    <li v-for="(pay, index) in form.payments"
                        :key="index"
                        class="pos-payments__row">
                        <span class="pos-payments__idx">{{ index + 1 }}</span>
                        <span class="pos-payments__method">
                            {{ getDescriptionPaymentMethodType(pay.payment_method_type_id) }}
                        </span>
                        <!-- ######## INICIO IMPORTE Y DETALLE EN MONEDA RECIBIDA ######## -->
                        <template v-for="detail in [checkoutReceipts[index]]">
                            <el-popover v-if="detail.currency === 'USD'" :key="'receipt-' + index" placement="top" trigger="hover">
                                <div class="text-start">
                                    <small class="d-block">USD</small>
                                    <small class="d-block">Principal recibido: {{ detail.principal }} USD</small>
                                    <small class="d-block">IGTF: {{ detail.tax }} USD</small>
                                    <small class="d-block"><strong>Total cobrado: {{ detail.total }} USD ⇄ {{ detail.equivalent }}</strong></small>
                                </div>
                                <span slot="reference" class="pos-payments__amount" tabindex="0">$ {{ detail.tendered }}</span>
                            </el-popover>
                            <span v-else :key="'receipt-' + index" class="pos-payments__amount">Bs. {{ detail.tendered }}</span>
                        </template>
                        <!-- ######## FIN IMPORTE Y DETALLE EN MONEDA RECIBIDA ######## -->
                    </li>
                    <li v-if="form.payments.length === 0" class="pos-payments__empty">
                        Aún no se ha registrado ninguna forma de pago.
                    </li>
                </ul>
                <div v-if="fiscalPaymentsApplicable && !['02','03'].includes(form.payment_condition_id)" class="mt-2">
                    <igtf-settings-status v-if="!useLocalCalculations" />
                    <igtf-quote-summary v-if="fiscalPaymentsApplicable" :quote="igtfQuote" :loading="igtfQuoteLoading" :error="igtfQuoteError" :currency="fiscalQuoteCurrency" />
                    <igtf-payment-fields :total-tendered="true" :igtf-rate="igtfSettings.rate" :local-calculation="useLocalCalculations" :local-context="localCalculationContext" :payment-methods="payment_method_types" v-for="(row, fiscalIndex) in form.payments" v-if="!isRecordedReceipt(row)" :key="'fiscal-' + fiscalIndex"
                        :payment="row" :igtf-enabled="igtfEnabled" :settings-version="igtfSettings.revision" :document-currency="form.currency_type_id"
                        :document-rate="form.exchange_rate_sale" :customer-id="form.customer_id" />
                </div>
                    <receipt-currency-fields v-for="(row, currencyIndex) in form.payments" v-if="form.document_type_id === '80' && !['02','03'].includes(form.payment_condition_id) && !isRecordedReceipt(row)" :key="'currency-' + currencyIndex" :row="row" :methods="payment_method_types" :document-currency="form.currency_type_id" :document-rate="form.exchange_rate_sale" />
            </section>

            <!-- Datos adicionales -->
            <section class="pos-card">
                <div class="pos-card__head">
                    <div>
                        <h5 class="pos-card__title">Datos adicionales</h5>
                        <p class="pos-card__hint">Información opcional que se imprime en el comprobante.</p>
                    </div>
                </div>

                <div class="pos-card__body">
                    <div class="pos-field mb-2" v-if="configuration.enabled_sales_agents">
                        <search-agent @changeAgent="changeAgent"></search-agent>
                    </div>

                    <div :class="{ 'pos-card__body--grid': businessTurns.active }">
                        <div class="pos-field">
                            <label class="pos-field__label">Datos de referencia</label>
                            <el-input v-model="form.reference_data" type="textarea"></el-input>
                        </div>

                        <div class="pos-field pos-field--narrow" v-if="businessTurns.active">
                            <label class="pos-field__label">N° Placa</label>
                            <el-input v-model="form.plate_number" type="text"></el-input>
                        </div>
                    </div>
                </div>
            </section>

        </div>
    </div>

    <options-form
        :recordId="documentNewId"
        :resource="resource_options"
        :showDialog.sync="showDialogOptions"
        :statusDocument="statusDocument"
        :fromPos="true"
        :isPrint="isPrint"
    ></options-form>

    <div v-if="form.document_type_id === '01'"><label>Condición de pago</label><el-select :value="form.payment_condition_id || '01'" @change="changeFiscalPaymentCondition"><el-option value="01" label="Contado"/><el-option value="02" label="Crédito"/></el-select></div>
        <multiple-payment-form
        :payments="payments"
        :parent-owns-payments="true"
        :payment-state="getCurrentPaymentForm"
        :payment-total="getTotal"
        :can-suggest-payment="canSuggestInitialPayment"
        :currency-type-id="form.currency_type_id" :exchange-rate-sale="form.exchange_rate_sale" :customer-id="form.customer_id" :payment-condition-id="form.payment_condition_id" :document-type-id="form.document_type_id"
        :showDialog.sync="showDialogMultiplePayment"
        :total="getTotal()"
        @add="addRow"
        @setPaymentMethod="setPaymentMethod"

    ></multiple-payment-form>

    <discount-permission-form
                :showDialog.sync="showDialogDiscountPermission"
                :totalDiscountPercentage ="totalDiscountPercentage"
                :sellers-discount-limit="configuration.sellers_discount_limit"
                @tokenValidated="tokenValidated"></discount-permission-form>
</div>
</template>

<script>
import IgtfPaymentFields from "../../documents/partials/igtf_fields.vue"
import ReceiptCurrencyFields from "@components/ReceiptCurrencyFields.vue"
import {defaultCashForCurrency, checkoutValidationMessage} from '@helpers/payment-classification'
import fiscalPaymentSettings from "@mixins/fiscal-payment-settings"
// ######## INICIO MONEDA DEL MEDIO DE COBRO ########
import paymentSettlementSummary from "@mixins/payment-settlement-summary"
import checkoutTenderSummary from "@mixins/checkout-tender-summary"
// ######## FIN MONEDA DEL MEDIO DE COBRO ########
import {withoutDraftRetentions, suggestRemainingPayment} from "@helpers/document-creation"
import {applyInvoiceCheckoutDiscount, checkoutTotals} from '../../../../helpers/exact-commercial'

import {documentTotals} from "../../../../helpers/exact-document"
import {exactAmount, exactSum, exactValue} from "../../../../helpers/exchange-rate-math"

import documentCreationMixin from "@mixins/document-creation"
import Keypress from 'vue-keypress'

import SaleNotesOptions from '../../sale_notes/partials/options.vue'
import OptionsForm from './options.vue'
import MultiplePaymentForm from './multiple_payment.vue'
import {pointSystemFunctions} from '@mixins/functions'
import { benahiaPrinter } from '@mixins/benahiaPrinter'
import {calculateRowItem} from "@helpers/functions"
import {applyPosScalePrices, withoutPosScalePrices} from '@helpers/pos-scale-prices'
import DiscountPermissionForm from './discount_permission.vue'
import SearchAgent from '@components/SearchAgent.vue'

// El carrito conserva el borrador aunque se desmonte el diálogo de cobro.
const invoiceDiscountByDraft = new WeakMap()

export default {
    localCalculations: true,
    cashChangeOutflows: true,
    components: {IgtfPaymentFields,ReceiptCurrencyFields,OptionsForm, SaleNotesOptions, MultiplePaymentForm, Keypress, DiscountPermissionForm, SearchAgent},
    mixins: [paymentSettlementSummary, checkoutTenderSummary, fiscalPaymentSettings, documentCreationMixin,pointSystemFunctions, benahiaPrinter],

    props: [
        'stockBlocked',
        'currencyBlocked',
        'currencyBlockedCheck',
        'paymentState',
        'form',
        'customer',
        'currencyTypeActive',
        'exchangeRateSale',
        'is_payment',
        'companyEnvironment',
        'businessTurns',
        'isPrint',
        'globalDiscountTypeId',
        'enabledTipsPos',
        'hidePdfViewDocuments',
        'enabledPointSystem',
        'affectationIgvTypes',
        'percentageIgv',
        'configuration',
        'typeUser',
        'authUser',
        'customer_email',
        'config'
    ],

    data() {
        const savedDiscount = invoiceDiscountByDraft.get(this.form)
        const invoiceDiscount = savedDiscount?.currency === this.form?.currency_type_id ? savedDiscount : undefined
        return {
            enabled_discount: invoiceDiscount !== undefined,
            discount_amount: invoiceDiscount?.amount ?? 0,
            loading_submit: false,
            showDialogOptions: false,
            showDialogMultiplePayment: false,
            showDialogSaleNote: false,
            documentNewId: null,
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
            responseForm: {},
            series: [],
            all_series: [],
            cancel: false,
            form_cash_document: {},
            statusDocument: {},
            payment_method_types: [],
            payments: JSON.parse(JSON.stringify(this.form?.payments || [])),
            locked_submit: false,
            global_discount_types: [],
            global_discount_type: {},
            error_global_discount: false,
            is_discount_amount: invoiceDiscount?.isAmount ?? false,
            payment_method_type_id: null,
            showDialogDiscountPermission: false,
            totalDiscountPercentage: 0,
        }
    },
    beforeDestroy() { this._paymentDisposed = true },
    async created() {

        await this.initLStoPayment()
        if (this._paymentDisposed || (typeof this.paymentState === 'function' && this.paymentState() !== this.form)) return
        await this.getTables()
        if (this._paymentDisposed || (typeof this.paymentState === 'function' && this.paymentState() !== this.form)) return
        if (this.form.payments == null) this.$set(this.form,'payments',[])
        else if (!Array.isArray(this.form.payments)) return this.$message.error('El borrador contiene cobros inválidos.')
        this.initFormPayment()
        this.inputAmount()


        await this.setInitialAmount()
        if (this._paymentDisposed || (typeof this.paymentState === 'function' && this.paymentState() !== this.form)) return

        // La conexión directa con BenahiaPrinter ya no es necesaria desde el frontend.
        // La impresión se centraliza vía PrintOrder → Redis → BenahiaPrinter agent.
        // if (!this.isBenahiaPrinterActive && this.isPrint) {
        //     this.startBenahiaPrinterConnection();
        // }

        if(this.enabledPointSystem)
        {
            await this.setCustomerAccumulatedPoints(this.form.customer_id, true)
            if (this._paymentDisposed || (typeof this.paymentState === 'function' && this.paymentState() !== this.form)) return
            this.setTotalExchangePoints()
            this.checkUsedPointsByItem()
        }
        await this.getFormPosLocalStorage()
        if (this._paymentDisposed || (typeof this.paymentState === 'function' && this.paymentState() !== this.form)) return


        this.setTotalPointsBySale(this.configuration)


    },
    mounted() {
        // console.log(this.currencyTypeActive)
    },
    computed: {
        // ########## INICIO CAMBIO AFECTACIÓN IVA
        checkoutIvaRate() {
            const rate = this.percentageIgv == null || this.percentageIgv === '' ? '0.16' : this.percentageIgv
            return exactAmount(rate).times(100).decimal()
        },
        // ######### FIN CAMBIO AFECTACIÓN IVA
        hasNamedSeries() {
            return this.series.some(option => (option.number || '').trim() !== '')
        },
        isGlobalDiscountBase: function () {
            return (this.globalDiscountTypeId === '02')
        },
        isInvoiceDocument()
        {
            return ['01', '03'].includes(this.form.document_type_id)
        },
        applyRestrictSaleItemsCpe()
        {
            if (this.configuration) return this.configuration.restrict_sale_items_cpe

            return false
        },
        // ########### INICIO CAMBIO TURNOS POS VENEZUELA
        isBusinessTurnActive()
        {
            return Boolean(this.businessTurns && this.businessTurns.active)
        },
        // ########### FIN CAMBIO TURNOS POS VENEZUELA
        disabledDiscountForSeller()
        {
            return this.configuration.restrict_seller_discount && this.typeUser === 'seller';
        },
        enableGlobalDiscount()
        {
            return !!(this.configuration && this.configuration.enable_global_discount);
        },
        /**
         * El resumen muestra el bloque de retención (importe total + retención).
         */

        /**
         * true cuando lo entregado por el cliente no cubre el total.
         */
        isMissingAmount()
        {
            return this.difference !== '-' && exactAmount(this.difference || '0').compare(0) < 0
        },
        /**
         * Vuelto/faltante siempre en positivo y con 2 decimales: la etiqueta
         * indica el signo.
         */
        differenceText()
        {
            if (this.localInvoiceSettlement && this.localQuoteReady) return this.igtfQuote.balance;
            if (this.difference === '-') return '0.00';
            const value=exactAmount(this.difference || '0');
            return (value.compare(0) < 0 ? exactAmount(0).minus(value) : value).final(2);
        },
        checkoutAmountLocked() {
            return this.singleAmountLocked || (this.checkoutReceipts.length === 1 &&
                this.checkoutReceipts[0].currency !== this.form.currency_type_id)
        },
    },
    methods:
    {
        getCurrentPaymentForm() {
            const current = typeof this.paymentState === 'function' ? this.paymentState() : this.form
            return current === this.form && !this._paymentDisposed ? current : null
        },
        canSuggestInitialPayment() { return !!this.getCurrentPaymentForm() && !this.showDialogMultiplePayment },
        changeFiscalPaymentCondition(value) {
            this.$set(this.form, 'payment_condition_id', value)
            if (value === '02' && !this.useLocalCalculations) {
                this.form.payments = []
                this.payments = []
                this.amount = 0
                this.enter_amount = 0
            }
            this.setDifference(exactAmount(this.amount || '0').minus(this.getTotal()).decimal())
            this.$eventHub.$emit('eventSetFormPosLocalStorage', this.form)
        },
        setDefaultDocumentType(from_function) {
            this.default_series_type = this.authUser.serie;
            this.default_document_type = this.authUser.document_id;
            // if (this.default_document_type === undefined) this.default_document_type = null;
            // if (this.default_series_type === undefined) this.default_series_type = null;

            if (this.default_document_type !== null) {
                const documentType = this.default_document_type
                if (!this.selectDocumentType(documentType, false)) return
                const defaultSeries = _.find(this.series, { id: this.default_series_type });

                if (defaultSeries) {
                    this.form.series_id = defaultSeries.id;
                }
            }
        },
        isRestrictedForSale(item)
        {
            return this.applyRestrictSaleItemsCpe && this.isInvoiceDocument && (item != undefined && item.restrict_sale_cpe)
        },
        changeAgent(agent_id)
        {
            this.form.agent_id = agent_id
        },
        // ########### INICIO CAMBIO DOCUMENTOS POS VENEZUELA
        selectDocumentType(documentTypeId, saveDraft = true)
        {
            const previousType = this.form.document_type_id
            this.form.document_type_id = documentTypeId
            if (!this.refreshScaleTotals()) {
                this.form.document_type_id = previousType
                return false
            }
            this.filterSeries()
            if (saveDraft && this.form.items?.some(row => row._pos_scale_prices)) this.inputAmount()
            return true
        },
        // ########### FIN CAMBIO DOCUMENTOS POS VENEZUELA
        checkUsedPointsByItem()
        {
            this.form.items.forEach(row => {
                this.recalculateUsedPointsForExchange(row)
            })
        },
        isAvailablePointSystem(row)
        {
            return (this.enabledPointSystem && this.hasAccumulatedPoints() && row.item.exchange_points)
        },
        changeRowExchangePoints(row, index)
        {
            row.item.used_points_for_exchange = row.item.exchanged_for_points ? this.getUsedPoints(row) : null
            this.setTotalExchangePoints()
            this.changeRowFreeAffectationIgv(row, index)
        },
        async changeRowFreeAffectationIgv(row, index)
        {
            this.form.items[index].affectation_igv_type_id = (row.item.exchanged_for_points) ? '15' : this.form.items[index].item.original_affectation_igv_type_id
            this.form.items[index].affectation_igv_type = await _.find(this.affectationIgvTypes, {id: this.form.items[index].affectation_igv_type_id})

            let new_row = await calculateRowItem(row, this.form.currency_type_id, this.form.exchange_rate_sale, this.percentageIgv)
            new_row['unit_type_id'] = row.unit_type_id

            this.form.items[index] = new_row
            await this.reCalculateTotal()
        },
        handleFn113() {
            const code = this.form.document_type_id
            this.selectDocumentType(code === '01' ? '80' : '01')
        },
        keyupEnterAmount() {

            if (this.settlementPaymentBlocked) {
                return this.$message.warning("El monto a pagar es menor al total")
            }

            if (this.locked_submit) return;

            this.clickPayment()

        },
        /**
         * Formatea un importe para mostrarlo siempre con 2 decimales.
         */
        money(value) {
            try { return exactAmount(value || '0').final(2); } catch (_) { return '0.00'; }
        },
        /**
         * La propina sólo admite un importe numérico.
         */
        sanitizeTipAmount() {
            const raw = (this.form.total_tips === null || this.form.total_tips === undefined)
                ? ''
                : String(this.form.total_tips)

            let clean = raw.replace(/[^\d.]/g, '')
            const parts = clean.split('.')

            if (parts.length > 2) {
                clean = parts.shift() + '.' + parts.join('')
            }

            if (clean !== raw) this.form.total_tips = clean
        },
        /**
         * Coloca en el campo de cobro el importe exacto de la venta.
         */
        setExactAmount() {
            if (this.checkoutAmountLocked || this.singleAmountLocked) return
            this.enter_amount = this.getTotal()
            this.enterAmount()
        },
        async setInitialAmount() {
            const rows = this.form.payments || []
            this.enter_amount = rows.length ? this.enteredReceiptAmount(rows) : this.getTotal()
            if (rows.length) this.amount = this.enter_amount
            // this.form.payments = this.payments
            // this.$eventHub.$emit('eventSetFormPosLocalStorage', this.form)
            await this.$refs.enter_amount.$el.getElementsByTagName('input')[0].focus()
            await this.$refs.enter_amount.$el.getElementsByTagName('input')[0].select()
            // console.log(this.$refs.enter_amount.$el.getElementsByTagName('input')[0])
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
        changeEnabledDiscount() {

            if (!this.enabled_discount) {

                invoiceDiscountByDraft.delete(this.form)
                this.discount_amount = 0
                if (this.form.document_type_id !== '01') this.deleteDiscountGlobal()
                this.reCalculateTotal()

            }

        },
        changeTypeDiscount() {
            this.inputDiscountAmount()
        },
        inputDiscountAmount() {
            if (this.form.document_type_id === '01') return applyInvoiceCheckoutDiscount(this)
            if (!this.enabled_discount) return
            try {
                const discount = exactAmount(this.discount_amount || '0')
                if (discount.compare(0) < 0) throw new Error('El descuento no puede ser negativo.')
                if (this.is_discount_amount && discount.compare(this.form.total) >= 0)
                    throw new Error('El monto de descuento debe ser menor al total de venta')
                if (!this.is_discount_amount && discount.compare(100) > 0)
                    throw new Error('El porcentaje de descuento no puede superar 100.')
                this.reCalculateTotal()
                invoiceDiscountByDraft.delete(this.form)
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
        setConfigGlobalDiscountType()
        {
            this.global_discount_type = _.find(this.global_discount_types, { id : this.globalDiscountTypeId})
        },
        setGlobalDiscount(factor, amount, base, amount_without_rounded)
        {
            let discount_text = '';
            if(this.global_discount_type && this.global_discount_type.description){
                discount_text = this.global_discount_type.description
            }
            this.form.discounts.push({
                discount_type_id: this.global_discount_type.id,
                description: discount_text,
                factor: factor,
                amount: _.round(amount, 2),
                base: base,
                amount_without_rounded: amount_without_rounded
            })
        },
        async discountGlobal(ctx) {
            checkoutTotals(this);

        },
        // ######## INICIO CALCULOS EXACTOS SAB ########
        reCalculateTotal() {
            checkoutTotals(this);
            if (this.form.document_type_id === '01' && this.enabled_discount) {
                invoiceDiscountByDraft.set(this.form, {
                    amount: this.discount_amount,
                    isAmount: this.is_discount_amount,
                    currency: this.form.currency_type_id,
                })
            }
            this.calculatePayments();
        },
        // ######## FIN CALCULOS EXACTOS SAB ########
        calculatePayments() {
            suggestRemainingPayment(this.form);
        },
        calculateAmountToPayments() {
            // if(this.form.payments.length > 0){
            //     // this.form.payments[0].payment = this.form.total_pending_payment
            // }
            this.calculatePayments();
            // this.calculateFee();
        },
        getTotal() {
            let total_pay = this.collectionTarget;
            // if (this.form.has_retention && this.form.total > 700) {
            //     total_pay -= this.form.retention.amount;
            // }

            ;

            // console.log('2');
            return total_pay
        },
        deleteDiscountGlobal(kkj) {

            this.form.discounts = []
            this.form.total_discount = 0

            // let discount = _.find(this.form.discounts, {'discount_type_id': '03'})
            // let index = this.form.discounts.indexOf(discount)
            // // let is_exonerated = this.isExonerated()

            // if (index > -1) {
            //     this.form.discounts.splice(index, 1)
            //     this.form.total_discount = 0
            //     // this.setDiscountByItem(0, is_exonerated)
            // }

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
        setPaymentMethod(id){
            this.payment_method_type_id = id;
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
            if (rows.length !== 1 || this.checkoutAmountLocked || this.singleAmountLocked || this.singleAmountInvalid) return
            const text = String(this.enter_amount ?? '').trim()
            if (text && !/^\d+(?:\.\d*)?$/.test(text)) return
            const entered = exactAmount(!text ? '0' : (text.endsWith('.') ? text.slice(0, -1) : text)).decimal()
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
        /**
         * Actualiza el vuelto/faltante y habilita el botón de cobro sólo si el
         * importe entregado cubre el total.
         */
        setDifference(difference) {

            if (isNaN(difference)) {
                this.button_payment = true
                this.difference = 0
                return
            }

            this.difference = exactAmount(difference).decimal()

            this.button_payment = !['02', '03'].includes(this.form.payment_condition_id) && (this.difference < 0)
        },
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

            this.setDifference(exactAmount(this.amount || '0').minus(this.getTotal()).decimal())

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
                payment: this.getTotal(),
            }

            this.form_cash_document = {
                document_id: null,
                sale_note_id: null
            }

            console.log(this.form_payment);

            this.is_discount_amount = true

        },

        filterSeries() {
            this.form.series_id = null
            this.series = _.filter(this.all_series, {'document_type_id': this.form.document_type_id});
            this.form.series_id = (this.series.length > 0) ? this.series[0].id : null

            if (!this.form.series_id) {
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
        getDiscountPercentages()
        {
            return exactSum((this.form.discounts || []).map(discount => exactValue(discount, 'factor'))).times(100)
        },
        tokenValidated()
        {
            this.form.token_validated_for_discount = true
        },
        validateRestrictSellerDiscount()
        {
            if(this.configuration.restrict_seller_discount && this.typeUser !== 'admin')
            {
                const percentage = this.getDiscountPercentages()
                const limit = this.configuration.sellers_discount_limit
                const exceedsLimit = limit != null && limit !== '' && percentage.compare(limit) > 0

                if(exceedsLimit && !this.form.token_validated_for_discount)
                {
                    this.totalDiscountPercentage = percentage.decimal(2)
                    this.showDialogDiscountPermission = true

                    return {
                        success: false,
                    }
                }
            }

            return {
                success: true
            }
        },
        validateRestrictSaleItemsCpe()
        {
            if(this.applyRestrictSaleItemsCpe)
            {
                let errors_restricted = 0

                this.form.items.forEach(row => {
                    if(this.isRestrictedForSale(row.item)) errors_restricted++
                })

                if(errors_restricted > 0) return this.getObjectResponse(false, 'No puede generar el comprobante, tiene productos restringidos.')
            }


            return this.getObjectResponse()
        },
        getObjectResponse(success = true, message = null)
        {
            return {
                success: success,
                message: message,
            }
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
        refreshScaleTotals() {
            const items = this.form.items
            try {
                if (applyPosScalePrices(this.form, this.percentageIgv)) this.reCalculateTotal()
                return true
            } catch (error) {
                this.form.items = items
                this.$message.error(error.message)
                return false
            }
        },
        async clickPayment()
        {
            if (this._paymentDisposed || this.locked_submit) return
            const submissionForm = this.form
            this.locked_submit = true
            try {
            if (this.currencyBlocked || (typeof this.currencyBlockedCheck === 'function' && this.currencyBlockedCheck())) return this.$message.warning('Verifique la moneda y la tasa de cambio antes de cobrar.')
            if (this.stockBlocked) return this.$message.warning('Verifique la disponibilidad de los productos antes de generar.')
            if (!this.refreshScaleTotals()) return
            const isInvoice = this.form.document_type_id === '01'
            if (isInvoice && this.enabled_discount && !applyInvoiceCheckoutDiscount(this)) return
            // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
            if (this.singleAmountInvalid) return this.$message.warning('Indique un monto válido.')
            // ######## FIN MONEDA DEL MEDIO DE COBRO ########
            // validacion restriccion de productos
            const validate_restrict_sale_items_cpe = this.validateRestrictSaleItemsCpe()
            if(!validate_restrict_sale_items_cpe.success) return this.$message.error(validate_restrict_sale_items_cpe.message)

            // validacion restriccion de descuento
            const validate_restrict_seller_discount = this.validateRestrictSellerDiscount()
            if(!validate_restrict_seller_discount.success) return

            if (!isInvoice && this.form.payments?.length === 0) {
                this.form.payment_condition_id = "02";
            }

            // validacion sistema por puntos
            if(this.enabledPointSystem)
            {
                const validate_exchange_points = this.validateExchangePoints()
                if(!validate_exchange_points.success) return this.$message.error(validate_exchange_points.message)
            }
            else
            {
                const invalidTotal = isInvoice
                    ? exactValue(this.form, 'total').compare(0) <= 0
                    : this.form.total <= 0
                if (invalidTotal) return this.$message.error('El total debe ser mayor a 0')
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

            ;

            if (!await this.ensureFiscalPaymentsReady(this.form.payments)) return
            if (this._paymentDisposed || this.form !== submissionForm || (typeof this.paymentState === 'function' && this.paymentState() !== submissionForm)) return
            if (this.currencyBlocked || (typeof this.currencyBlockedCheck === 'function' && this.currencyBlockedCheck())) return this.$message.warning('Verifique la moneda y la tasa de cambio antes de cobrar.')
            if (this.stockBlocked) return this.$message.warning('Verifique la disponibilidad de los productos antes de generar.')
            if (isInvoice && this.settlementPaymentBlocked) return this.$message.warning('El monto a pagar es menor al total')

            this.loading_submit = true

            const payload = withoutPosScalePrices(withoutDraftRetentions(this.form))
            const submittedType = payload.document_type_id
            const submittedSnapshot = JSON.stringify(payload)
            const isCurrentSubmission = () => !this._paymentDisposed && this.form === submissionForm &&
                (typeof this.paymentState !== 'function' || this.paymentState() === submissionForm) &&
                JSON.stringify(withoutPosScalePrices(withoutDraftRetentions(this.form))) === submittedSnapshot
            await this.$http.post(`/${this.resource_documents}`, this.prepareCalculationSubmission(payload)).then(async (response) => {
                if (response.data.success) {
                    const cashDocument = submittedType === '80'
                        ? {document_id: null, sale_note_id: response.data.data.id, require_existing_cash_link: true}
                        : {document_id: response.data.data.id, sale_note_id: null, require_existing_cash_link: true}
                    if (!isCurrentSubmission()) {
                        this.$message.warning(`Venta registrada: ${response.data.data.number_full || response.data.data.id}. Consulte el comprobante y verifique su caja antes de continuar.`)
                        return
                    }
                    let response_sent = null
                    this.responseForm = response.data
                    this.form_cash_document = cashDocument


                    this.documentNewId = response.data.data.id;
                    // this.showDialogOptions = true;
                    this.autoSendPdfMail(response.data.data);
                    this.showOptionsDialog(response_sent)

                    // this.savePaymentMethod();
                    this.saveCashDocument();

                    // this.initFormPayment() ;
                    this.cleanLocalStoragePayment()
                    // if(this.isPrint){
                    //     this.gethtml();
                    // migrado a options
                    // }
                    this.$eventHub.$emit('saleSuccess', submissionForm);
                } else {
                    this.$message.error(response.data.message);
                }
            }).catch(error => {
                if (!isCurrentSubmission()) return this.$message.warning('No se pudo confirmar el resultado de la venta anterior. Consulte el listado antes de crearla nuevamente.')
                if (this.handleCalculationChanged(error, withoutPosScalePrices(withoutDraftRetentions(this.form)))) return;
                console.log(error);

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

        showOptionsDialog(response){

            if(this.hidePdfViewDocuments)
            {

                if(this.form.document_type_id === '80')
                {
                    this.$message.success(`Nota de venta registrada: ${this.responseForm.data.number_full}`)
                }
                else
                {
                    if (response) {
                        const response_data = response.data
                        this.$message.success(response_data.message)
                    }
                    else
                    {
                        this.$message.success(`Comprobante registrado: ${this.responseForm.data.number_full}`)
                    }
                }




                if (this.isPrint) {
                    this.autoPrint();
                }
                this.$emit('update:is_payment', false)

            }
            else
            {
                this.showDialogOptions = true
            }

        },
        async autoPrint() {
            if (!this.isPrint) return;
            if (!this.responseForm || !this.responseForm.links ) return;

            try {
                // Centraliza la impresión vía backend → Redis → BenahiaPrinter agent
                await this.printDocument(this.responseForm.links.print_ticket, this.configuration?.printer_name_documents);
            } catch (e) {
                console.error('payment autoPrint error', e);
            }
        },

        // ########## INICIO CAMBIO SIN XML CDR SUNAT
        // No se expone un método de envío fiscal en el pago local.
        // ######### FIN CAMBIO SIN XML CDR SUNAT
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
        async printticket(){
            await this.sleep(400);
            const configg = this.getUpdatedConfig();
            if (!this.form.datahtml) return;
            // Reutiliza el print_ticket PDF del último comprobante guardado
            const url = this.responseForm?.links?.print_ticket;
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
                    if (error.response && error.response.status === 422) {
                        this.records[index].errors = error.response.data;
                    } else {
                        console.log(error);
                    }
                })
        },
        async getTables() {
            return this.$http.get(`/${this.resource}/payment_tables`)
                .then(response => {
                    if (this._paymentDisposed || (typeof this.paymentState === 'function' && this.paymentState() !== this.form)) return
                    this.all_series = response.data.series
                    this.payment_method_types = response.data.payment_method_types
                    this.global_discount_types = response.data.global_discount_types
                    this.filterSeries()
                    this.setConfigGlobalDiscountType()
                    this.setDefaultDocumentType()
                })

        },

    }
}
</script>

<style scoped>
.pos-checkout__document-total {
    color: var(--pos-text);
}

/* ######## INICIO VUELTO Y CONFIRMACION INDIGO POS ######## */
.pos-checkout {
    --checkout-indigo: #4a3b86;
    --checkout-change-text: var(--checkout-indigo);
    --checkout-change-bg: #f4f1fd;
    --checkout-change-border: #e1d9f6;
}

html.dark .pos-checkout {
    --checkout-change-text: #dcd0ff;
    --checkout-change-bg: #29223c;
    --checkout-change-border: #594a78;
}

.pos-checkout .pos-change.is-change {
    align-items: flex-start;
    min-height: 58px;
    padding: 9px 12px;
    border-color: var(--checkout-change-border);
    border-inline-start: 4px solid var(--checkout-change-text);
    background: var(--checkout-change-bg);
}

.pos-checkout .pos-change.is-change .pos-change__value,
.pos-checkout .pos-change.is-change .pos-change__label {
    color: var(--checkout-change-text);
}

.pos-checkout .pos-change.is-change .pos-change__value {
    font-size: 15px;
    line-height: 1.35;
    overflow-wrap: anywhere;
}

.pos-checkout .pos-checkout__confirm:not(:disabled) {
    background: var(--checkout-indigo);
    box-shadow: 0 4px 12px color-mix(in srgb, var(--checkout-indigo) 25%, transparent);
}

.pos-checkout .pos-checkout__confirm:focus-visible,
.pos-doctype button:focus-visible {
    outline: 2px solid var(--pos-primary);
    outline-offset: 3px;
}
/* ######## FIN VUELTO Y CONFIRMACION INDIGO POS ######## */

/* ######## INICIO SELECTOR DE COMPROBANTE POS ######## */
.pos-doctype {
    display: inline-flex;
    border: 1px solid var(--pos-border-strong);
    border-radius: 4px;
}

.pos-doctype button {
    padding: 8px 14px;
    border: 0;
    border-radius: 3px;
    background: var(--pos-surface);
    color: var(--pos-text);
    font-size: 12px;
    font-weight: 700;
    letter-spacing: .02em;
    cursor: pointer;
}

.pos-doctype button[aria-pressed="false"]:hover {
    background: var(--pos-surface-2);
}

.pos-doctype button[aria-pressed="true"] {
    background: var(--pos-primary);
    color: #fff;
}
/* ######## FIN SELECTOR DE COMPROBANTE POS ######## */
</style>
