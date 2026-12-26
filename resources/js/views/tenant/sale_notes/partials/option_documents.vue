<template>
    <div>
        <el-dialog :title="titleDialog" :visible="show" @open="create" width="50%"
                :close-on-click-modal="false"
                :close-on-press-escape="false"
                :show-close="false">
            <div class="row">
                <div class="col-lg-8">
                    <div class="form-group" :class="{'has-danger': errors.document_type_id}">
                        <label class="control-label">Tipo comprobante</label>
                        <el-select v-model="document.document_type_id" @change="changeDocumentType" popper-class="el-select-document_type" dusk="document_type_id" class="border-left rounded-left border-info">
                            <el-option v-for="option in document_types" :key="option.id" :value="option.id" :label="option.description"></el-option>
                        </el-select>
                        <small class="form-control-feedback" v-if="errors.document_type_id" v-text="errors.document_type_id[0]"></small>
                        <!-- <el-checkbox  v-model="generate_dispatch">Generar Orden de entrega</el-checkbox> -->
                    </div>
                </div>
                <div v-if="showSeriesSelector || errors.series_id" class="col-lg-4">
                    <div class="form-group" :class="{'has-danger': errors.series_id}">
                        <template v-if="showSeriesSelector">
                            <label class="control-label">Serie</label>
                            <el-select v-model="document.series_id">
                                <el-option v-for="option in series" :key="option.id" :value="option.id" :label="option.number || '\u00a0'"></el-option>
                            </el-select>
                        </template>
                        <small class="form-control-feedback" v-if="errors.series_id" v-text="errors.series_id[0]"></small>
                    </div>
                </div>
                <div class="col-lg-12">
                    <div class="form-group">
                        <label class="control-label">Observaciones</label>
                        <el-input
                                type="textarea"
                                autosize
                                v-model="document.additional_information">
                        </el-input>
                    </div>
                </div>
                <div class="col-lg-4 col-md-4">
                    <div :class="{'has-danger': errors.seller_id}" class="form-group">
                        <label class="control-label">Vendedor</label>
                        <el-select v-model="document.seller_id" clearable>
                            <el-option v-for="option in sellers" :key="option.id" :label="option.name"
                                       :value="option.id">{{ option.name }}
                            </el-option>
                        </el-select>
                    </div>
                </div>
                <div class="col-lg-4">
                    <div class="form-group" :class="{'has-danger': errors.payment_condition_id}">
                        <!--<label class="control-label">Fecha de emisión</label>-->
                        <label class="control-label">Condición de pago</label>
                        <el-select v-model="document.payment_condition_id" @change="changePaymentCondition" popper-class="el-select-document_type" dusk="document_type_id">
                            <el-option value="02" label="Crédito"></el-option>
                            <el-option value="01" label="Contado"></el-option>
                        </el-select>
                        <small
                            class="form-control-feedback"
                            v-if="errors.date_of_due"
                            v-text="errors.date_of_due[0]"
                        ></small>
                    </div>
                </div>

                <div class="col-lg-4">
                    <div class="form-group" :class="{'has-danger': errors.date_of_issue}">
                        <label class="control-label">Fecha de emisión</label>
                        <el-date-picker
                            v-model="document.date_of_issue"
                            type="date"
                            value-format="yyyy-MM-dd"
                            :clearable="false"
                            :picker-options="disabledDateOfIssue"
                            @change="changeDateOfIssue"
                        ></el-date-picker>
                        <small
                            class="form-control-feedback"
                            v-if="errors.date_of_issue"
                            v-text="errors.date_of_issue[0]"
                        ></small>
                    </div>
                </div>

                <div class="col-lg-4">
                    <div class="form-group" :class="{'has-danger': errors.date_of_issue}">
                        <!--<label class="control-label">Fecha de emisión</label>-->
                        <label class="control-label">Fecha de vencimiento</label>
                        <el-date-picker
                            v-model="document.date_of_due"
                            type="date"
                            value-format="yyyy-MM-dd"
                            :clearable="false"
                        ></el-date-picker>
                        <small
                            class="form-control-feedback"
                            v-if="errors.date_of_due"
                            v-text="errors.date_of_due[0]"
                        ></small>
                    </div>
                </div>
                <br />
                <div class="col-lg-8 mt-3">
                    <div class="form-group" :class="{'has-danger': errors.dipatch_id}">
                        <!-- <label class="control-label">Tipo comprobante</label> -->
                        <el-checkbox  v-model="generate_dispatch">Generar Orden de entrega</el-checkbox>
                        <el-select v-model="dispatch_id" popper-class="el-select-document_type" filterable  class="border-left rounded-left border-info" v-if="generate_dispatch">
                            <el-option v-for="option in dispatches" :key="option.id" :value="option.id" :label="option.number_full"></el-option>
                        </el-select>
                        <small class="form-control-feedback" v-if="errors.dipatch_id" v-text="errors.dipatch_id[0]"></small>
                    </div>
                </div>

                <div class="col-lg-12 pt-2" v-show="document.payment_condition_id === '02'">
                    <table v-if="document.fee.length>0" width="100%">
                        <thead>
                        <tr>
                            <th>Fecha</th>
                            <th>Monto</th>
                            <th style="width: 30px">
                                <a
                                    style="font-size:18px"
                                    href="#"
                                    @click.prevent="clickAddFee"
                                    class="text-center font-weight-bold text-center text-info"
                                >[+]</a>
                            </th>
                        </tr>
                        </thead>
                        <tbody>
                        <tr v-for="(row, index) in document.fee" :key="index">
                            <td v-if="document.fee.length>0">
                                <div class="form-group mb-2 mr-2">
                                    <el-date-picker v-model="row.date" type="date"
                                                    value-format="yyyy-MM-dd"
                                                    format="dd/MM/yyyy"
                                                    @change="changeDatePaymentCondition(index)"
                                                    :clearable="false"></el-date-picker>
                                </div>
                            </td>
                            <td v-if="document.fee.length>0">
                                <div class="form-group mb-2 mr-2">
                                    <el-input v-model="row.amount"></el-input>
                                </div>
                            </td>
                            <td class="series-table-actions text-center">
                                <button
                                    type="button"
                                    class="btn waves-effect waves-light btn-xs btn-danger"
                                    @click.prevent="clickRemoveFee(index)"
                                >
                                    <i class="fa fa-trash"></i>
                                </button>
                            </td>
                        </tr>
                        </tbody>
                    </table>
                </div>
                <div class="col-lg-12">
                    <table>
                        <thead>
                            <tr width="100%">
                                <th v-if="document.payments.length>0">M.Pago</th>
                                <th v-if="document.payments.length>0">Destino</th>
                                <th v-if="document.payments.length>0">Referencia</th>
                                <th v-if="document.payments.length>0">Monto</th>
                                <th width="5%">
                                    <a
                                        style="font-size:18px"
                                        href="#"
                                        @click.prevent="clickAddPayment"
                                        class="text-center font-weight-bold text-center text-info"
                                    >[+]</a>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(row, index) in document.payments" :key="index">
                                <td>
                                    <div class="form-group mb-2 mr-2">
                                        <span v-if="isRecordedReceipt(row)">{{ (row.payment_method_snapshot || {}).description || (row.payment_method_type || {}).description || row.payment_method_type_id }}</span>
                                        <el-select v-else v-model="row.payment_method_type_id">
                                            <el-option
                                                v-for="option in payment_method_types"
                                                :key="option.id"
                                                :value="option.id"
                                                :label="option.description"
                                            ></el-option>
                                        </el-select>
                                        <small v-if="!row.payment_method_type_id" class="text-muted">No hay efectivo activo para la moneda del documento; seleccione un método.</small>
                                        <template v-if="isRecordedReceipt(row)">
                                            <small class="d-block">Cobro registrado: {{ row.original_amount || row.payment }} {{ row.currency_type_id || document.currency_type_id }}; aplicado: {{ row.payment }} {{ document.currency_type_id }}.</small>
                                            <small v-if="row.currency_type_id && row.currency_type_id !== document.currency_type_id" class="d-block">Tasa VES por USD: {{ row.exchange_rate }}</small>
                                            <!-- ######## INICIO INTERMEDIACION AUTOMATICA DEL COBRO ######## -->
                                            <!-- El cobro registrado conserva su contexto original. -->
                                            <!-- ######## FIN INTERMEDIACION AUTOMATICA DEL COBRO ######## -->
                                        </template>
                                        <template v-else>
                                            <igtf-settings-status />
                                            <igtf-payment-fields :payment="row" :payment-methods="payment_method_types"
                                                :document-currency="document.currency_type_id" :document-rate="document.exchange_rate_sale"
                                                :customer-id="document.customer_id" :igtf-enabled="igtfEnabled" :settings-version="igtfSettings.revision" />
                                        </template>
                                    </div>
                                </td>
                                <td>
                                    <div class="form-group mb-2 mr-2">
                                        <span v-if="isRecordedReceipt(row)">{{ row.payment_destination_description || 'Destino registrado' }}</span>
                                        <el-select v-else
                                            v-model="row.payment_destination_id"
                                            filterable
                                            :disabled="classifiedPaymentDestinationDisabled(payment_destinations, row)"
                                        >
                                            <el-option
                                                v-for="option in classifiedPaymentDestinations(payment_destinations, row)"
                                                :key="option.id"
                                                :value="option.id"
                                                :label="option.description"
                                            ></el-option>
                                        </el-select>
                                    </div>
                                </td>
                                <td>
                                    <div class="form-group mb-2 mr-2">
                                        <el-input v-model="row.reference" :disabled="isRecordedReceipt(row)"></el-input>
                                    </div>
                                </td>
                                <td>
                                    <div class="form-group mb-2 mr-2">
                                        <el-input v-model="row.payment" :disabled="isRecordedReceipt(row)"></el-input>
                                    </div>
                                </td>
                                <td class="series-table-actions text-center">
                                    <button
                                        v-if="!isRecordedReceipt(row)"
                                        type="button"
                                        class="btn waves-effect waves-light btn-xs btn-danger"
                                        @click.prevent="clickCancel(index)"
                                    >
                                        <i class="fa fa-trash"></i>
                                    </button>
                                </td>
                                <br />
                            </tr>
                        </tbody>
                    </table>
                </div>

                <template v-if="fnApplyRestrictSaleItemsCpe">
                    <list-restrict-items
                        v-if="load_list_document_items"
                        :form="document"
                        :configuration="configuration"
                        :globalDiscountTypes="global_discount_types"
                        @items-changed="document.payment_condition_id === '02' && calculateFee()"
                        class="mt-3"
                        >
                    </list-restrict-items>
                </template>

            </div>
            <span slot="footer" class="dialog-footer">
                <el-button class="second-buton" @click="clickClose">Cerrar</el-button>
                <el-button class="submit" type="primary" @click="submit" :disabled="!dateValid" :loading="loading_submit" v-if="flag_generate">Generar</el-button>
            </span>

            <document-options :showDialog.sync="showDialogDocumentOptions"
                              :recordId="documentNewId"
                              :generatDispatch="generate_dispatch"
                              :dispatchId="dispatch_id"
                              :isContingency="false"
                              :showClose="true"></document-options>
            <div class="col-lg-12" v-show="document.total > 0">
                <div class="form-group pull-right">
                    <label class="control-label"> Total </label> <br>
                    <label class="control-label">{{document.currency_type_id}} {{ document.total }}</label>
                </div>
                <br>
            </div>
        </el-dialog>
    </div>
</template>

<script>
import { postInvoiceWithSaleNoteIgtf } from '@helpers/collect-sale-note-igtf';
import { hasNamedSeries } from '@helpers/document-series';

    import DocumentOptions from '../../documents/partials/options.vue'
    import moment from "moment";
    import ListRestrictItems from '@components/secondary/ListRestrictItems.vue'
    import {fnRestrictSaleItemsCpe} from '@mixins/functions'
    import fiscalPaymentSettings from '@mixins/fiscal-payment-settings'
    import {suggestInstallments} from '../../../../helpers/document-creation'
    import {exactAmount} from '../../../../helpers/exchange-rate-math'
    import IgtfPaymentFields from '../../documents/partials/igtf_fields.vue'
    import {defaultCashForCurrency, paymentValidationMessage, isRecordedReceipt} from '../../../../helpers/payment-classification'
    // ######## INICIO MONEDA VENEZUELA HOTEL ########
    import {ensureExchangeRateSale} from '../../../../helpers/ensure-exchange-rate-sale'
    // ######## FIN MONEDA VENEZUELA HOTEL ########
    import {normalizeInvoiceLots, resolveIdLoteSelected, validateItemsLots} from '../../../../helpers/invoice-lots'

    import {resolveSalesRate} from '../../../../mixins/sales-rate'
    import {confirmInvoiceSourcePrice} from '../../../../helpers/confirm-invoice-source-price'
    export default {
        components: {DocumentOptions, ListRestrictItems, IgtfPaymentFields},
        mixins: [
            fnRestrictSaleItemsCpe, fiscalPaymentSettings
        ],
        props: [
            'show',
            'recordId',
            'showClose',
            'showGenerate',
        ],
        data() {
            return {
                sellers: [],
                titleDialog: null,
                loading: false,
                resource: 'sale-notes',
                resource_documents: 'documents',
                errors: {},
                dateValid: false,
                form: {},
                document:{},
                document_types: [],
                all_document_types: [],
                all_series: [],
                series: [],
                generate:false,
                loading_submit:false,
                showDialogDocumentOptions: false,
                documentNewId: null,
                flag_generate:true,
                dispatches: [],
                generate_dispatch:false,
                dispatch_id:null,
                payment_destinations: [],
                payment_method_types: [],
                payment_condition_id: '01',
                fee: [],
                configuration: {},
                global_discount_types: [],
                load_list_document_items: false,
                disabledDateOfIssue: {
                    disabledDate: (time) => {
                        return false;
                    }
                },
            }
        },
        // ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
        watch: {
            'document.payments': {
                deep: true,
                handler() {
                    if (this.document.payment_condition_id === '02') suggestInstallments(this.document);
                },
            },
        },
        // ######## FIN CLASIFICACION DE COBROS Y CAJA ########
        created() {
            this.initForm()
            this.initDocument()
            this.validateDateOfIssue()

           // console.log(moment().format('YYYY-MM-DD'))
        },
        computed: {
            showSeriesSelector() {
                return hasNamedSeries(this.series);
            },
        },
        methods: {
            /**
             * Regenera IdLoteSelected en cada ítem (fila + item),
             * igual que invoice_generate.ensureItemsLotsForSubmit().
             */
            ensureItemsLotsForSubmit() {
                if (!Array.isArray(this.document.items)) return true;
                try {
                    this.document.items.forEach(row => {
                        const resolved = resolveIdLoteSelected(row);
                        if (resolved == null) return;

                        const normalized = normalizeInvoiceLots(resolved);
                        this.$set(row, 'IdLoteSelected', normalized);
                        if (row.item) this.$set(row.item, 'IdLoteSelected', normalized);
                    });
                    return true;
                } catch (error) {
                    this.$message.error(error.message);
                    return false;
                }
            },
            firstLotValidationError(errors) {
                if (!errors || typeof errors !== 'object') return null;
                const keys = Object.keys(errors);
                const preferred = keys.find(key => key.includes('IdLoteSelected'));
                const key = preferred || keys[0];
                if (!key) return null;
                const messages = errors[key];
                return Array.isArray(messages) ? messages[0] : String(messages);
            },
            changeDatePaymentCondition(index)
            {
                const max_date = _.maxBy(this.document.fee, 'date')

                if(max_date) this.document.date_of_due = max_date.date

            },
            // ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
            changePaymentCondition() {
                if (this.document.payment_condition_id === '02' && !this.document.fee.length) {
                    this.document.fee = this.getFeesData(this.form.sale_note);
                    if (!this.document.fee.length) this.clickAddFee();
                }
            },
            // ######## FIN CLASIFICACION DE COBROS Y CAJA ########
            validateDateOfIssue() {
                let minDate = moment().subtract(
                    this.configuration.shipping_time_days,
                    "days"
                );
                // validar fecha de factura sin considerar configuracion
                let now = moment(this.document.date_of_issue);

                if (
                    now.isBefore(minDate) &&
                    this.document.document_type_id === "01"
                ) {
                    this.dateValidError();
                } else if (
                    now.isBefore(minDate) &&
                    this.configuration.restrict_receipt_date
                ) {
                    this.dateValidError();
                } else {
                    this.dateValid = true;
                }
            },
        dateValidError() {
            this.$message.error(
                `No puede seleccionar una fecha menor a ${
                    this.configuration.shipping_time_days
                } día(s).`
            );
            // this.$message.error('No puede seleccionar una fecha menor a 6 días.');
            this.dateValid = false;
        },
        async changeDateOfIssue() {
            this.validateDateOfIssue();
        },
            clickRemoveFee(index) {
                this.document.fee.splice(index, 1);
                this.calculateFee();
            },
            clickAddFee() {
                if(this.document.fee === undefined)this.document.fee = [];
                this.document.fee.push({
                    id: null,
                    date: moment().format('YYYY-MM-DD'),
                    currency_type_id: this.document.currency_type_id,
                    amount: 0,
                });
                this.calculateFee();
            },
            calculateFee() {
                suggestInstallments(this.document);
            },
            clickCancel(index) {
                // ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
                if (isRecordedReceipt(this.document.payments[index])) return;
                // ######## FIN CLASIFICACION DE COBROS Y CAJA ########
                this.document.payments.splice(index, 1);
            },
            clickAddPayment() {
                this.document.payments.push({
                    id: null,
                    document_id: null,
                    date_of_payment: moment().format("YYYY-MM-DD"),
                    payment_method_type_id: defaultCashForCurrency(this.payment_method_types, this.document.currency_type_id)?.id || null,
                    payment_destination_id: null,
                    reference: null,
                    payment: 0,
                });
            },
            initForm() {
                this.generate = (this.showGenerate) ? true:false
                this.errors = {}
                this.form = {
                    id: null,
                    external_id: null,
                    identifier: null,
                    number_full: null,
                    date_of_issue: moment().format('YYYY-MM-DD'),
                    seller_id:null,
                    sale_note:null,
                }
                this.generate_dispatch = false
            },
            initDocument(){
                this.document = {
                    document_type_id:null,
                    series_id:null,
                    establishment_id: null,
                    number: '#',
                    date_of_issue: null,
                    time_of_issue: null,
                    customer_id: null,
                    currency_type_id: null,
                    purchase_order: null,
                    exchange_rate_sale: 0,
                    total_prepayment: 0,
                    total_charge: 0,
                    total_discount: 0,
                    total_exportation: 0,
                    total_free: 0,
                    total_taxed: 0,
                    total_unaffected: 0,
                    total_exonerated: 0,
                    total_igv: 0,


                    total_base_other_taxes: 0,
                    total_other_taxes: 0,
                    total_taxes: 0,
                    total_value: 0,
                    subtotal: 0,
                    total_igv_free: 0,
                    total: 0,
                    operation_type_id: null,
                    date_of_due: null,
                    items: [],
                    charges: [],
                    discounts: [],
                    attributes: [],
                    guides: [],
                    additional_information:null,
                    actions: {
                        format_pdf:'a4',
                    },
                    quotation_id:null,
                    sale_note_id:null,
                    payments: [],
                    seller_id: null,
                    fee: [],
                    hotel: {},
                }
            },
            resetDocument()
            {
                this.generate = (this.showGenerate) ? true:false
                this.flag_generate = true
                this.initDocument()
                this.document.document_type_id = (this.document_types.length > 0)?this.document_types[0].id:null
                this.changeDocumentType()

                this.load_list_document_items = false
            },
            validatePaymentDestination(){

                let error_by_item = 0
                let message = ""

                this.document.payments.forEach((item)=>{
                    if(!isRecordedReceipt(item) && item.payment_destination_id == null){
                        error_by_item++;
                        message = "El destino del pago es obligatorio";
                    }
                })

                return  {
                    error_by_item : error_by_item,
                    message: message
                }

            },
            validatePaymentDate() {
                if (this.document.payment_condition_id !== '02') return {error_by_item: 0, message: ''}

                let error_by_item = 0
                let message = ""
                this.document.fee.forEach((item)=>{
                    // console.error(item)
                    var date_issue = moment(this.document.date_of_issue).format('YYYY-MM-DD')
                    var date_payment = moment(item.date).format('YYYY-MM-DD')
                    if(date_issue >= date_payment){
                        error_by_item++;
                        message = "Verificar fechas de pago, no pueden ser anteriores o igual a la fecha de emisión";
                    }
                })

                return  {
                    error_by_item : error_by_item,
                    message: message
                }
            },
            async submit()
            {
                // validacion restriccion de productos
                const validate_restrict_sale_items_cpe = this.fnValidateRestrictSaleItemsCpe(this.document)
                if(!validate_restrict_sale_items_cpe.success) return this.$message.error(validate_restrict_sale_items_cpe.message)

                if(this.document.items.length === 0) return this.$message.error('No tiene productos agregados.')

                // Regenerar IdLoteSelected antes de validar/enviar (mismo flujo que invoice_generate)
                if (!this.ensureItemsLotsForSubmit()) return;

                const lotsValidation = validateItemsLots(this.document.items);
                if (!lotsValidation.valid) {
                    return this.$message.error(lotsValidation.message);
                }

                if(this.generate_dispatch){
                    if(!this.dispatch_id){
                        return this.$message.error('Debe seleccionar una orden de entrega base')
                    }
                }

                let validate_payment_destination = await this.validatePaymentDestination()

                if(validate_payment_destination.error_by_item > 0) {
                    return this.$message.error(validate_payment_destination.message);
                }

                let validate_payment_date = this.validatePaymentDate()
                // console.log(validate_payment_date)

                if(validate_payment_date.error_by_item > 0) {
                    return this.$message.error(validate_payment_date.message);
                }

                // ######## INICIO MONEDA VENEZUELA HOTEL ########
                try {
                    await ensureExchangeRateSale(this.document, this.$http);
                    // Conservar la tasa validada al enviar la factura.
                } catch (error) {
                    return this.$message.error(error.message || 'No se pudo obtener el tipo de cambio.');
                }
                // ######## FIN MONEDA VENEZUELA HOTEL ########
                if (!await this.ensureFiscalPaymentsReady(this.document.payments)) return;
                // Reasegurar lotes justo antes del POST (por si mutaron en validaciones previas)
                if (!this.ensureItemsLotsForSubmit()) return;
                this.loading_submit = true;

                const approved = await confirmInvoiceSourcePrice(this, {
                    ...this.document, fee: this.document.payment_condition_id === '02' ? this.document.fee : [],
                }, resolveSalesRate)
                if (!approved) { this.loading_submit = false; return }
                await postInvoiceWithSaleNoteIgtf(this, '/' + this.resource_documents, approved).then( async (response) => {
                        if (!response) return;
                        if (response.data.success) {
                            this.documentNewId = response.data.data.id;
                            let response_sent = response
                            // ########## INICIO CAMBIO SIN XML CDR SUNAT
                            // El documento convertido queda registrado localmente sin reenvío fiscal.
                            // ######### FIN CAMBIO SIN XML CDR SUNAT

                            this.showDialogDocumentOptions = true;
                            this.$http.get(`/${this.resource}/changed/${this.form.id}`).then(() => {
                                this.$eventHub.$emit('reloadData');
                                // this.flag_generate = false
                            });
                            this.resetDocument()

                            this.$emit('hasGeneratedDocument')

                            this.$emit('update:show', false)
                        } else {
                            this.$message.error(response.data.message);
                        }
                    }).catch(error => {
                        if (error.response && error.response.status === 422) {
                            this.errors = error.response.data;
                            const paymentError = paymentValidationMessage(error.response.data);
                            const lotError = this.firstLotValidationError(error.response.data);
                            if (paymentError || lotError) {
                                this.$message.error(paymentError || lotError);
                            }
                        }
                        else {
                            this.$message.error((error.response && error.response.data && error.response.data.message) || 'Ocurrió un error al generar el comprobante');
                        }
                    }).then(() => {
                        this.loading_submit = false;
                        $.each($('.v-modal'),function(a,b){
                            /* v-modal se le resta 5 z-index para que no se sobreponga en el modal*/
                            $(b).css('z-index', $(b).css('z-index') - 5);
                        })
                    });
            },
            // ########## INICIO CAMBIO SIN XML CDR SUNAT
            // No se expone un método de envío fiscal tras convertir la nota.
            // ######### FIN CAMBIO SIN XML CDR SUNAT
            validatePaymentDates(){

                var valid = _.filter(this.document.payments, (item) => {
                    return true
                })

                return valid
            },
            getPaymentsData(q)
            {
                let sale_note_payments = q.payments

                if(this.form.payments !== undefined && Array.isArray(this.form.payments))
                {
                    let new_payments = []

                    this.form.payments.forEach((row)=>{

                        const payment = { ...row }

                        // ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
                        // Un destino histórico puede dejar de aparecer entre las cuentas activas.
                        // El servidor verifica el origen y su destino al reutilizar el recibo.
                        if(!isRecordedReceipt(row) &&
                            !(this.payment_destinations || []).some(destination => String(destination.id) === String(row.payment_destination_id)))
                        {
                            payment.payment_destination_id = null
                        }
                        // ######## FIN CLASIFICACION DE COBROS Y CAJA ########

                        new_payments.push(payment)
                    })

                    sale_note_payments = new_payments
                }

                return sale_note_payments
            },
            getFeesData(q) {
                const fees = (q && Array.isArray(q.fee)) ? q.fee : []

                return fees.map((row) => {

                    const date = (row.date && moment(row.date).isValid())
                        ? moment(row.date).format('YYYY-MM-DD')
                        : moment().format('YYYY-MM-DD')

                    return {
                        id: null,
                        document_id: null,
                        payment_method_type_id: row.payment_method_type_id || null,
                        date: date,
                        currency_type_id: row.currency_type_id || this.document.currency_type_id,
                        amount: exactAmount(row.amount ?? 0).final(2),
                    }
                })
            },
            assignDocument(){
                let q = this.form.sale_note;
                // console.log(q);

                this.document.establishment_id = q.establishment_id
                this.document.date_of_issue =  moment().format('YYYY-MM-DD')//q.date_of_issue
                this.document.date_of_due = q.due_date || moment().format('YYYY-MM-DD')//q.date_of_issue
                this.document.time_of_issue = q.time_of_issue
                this.document.customer_id = q.customer_id
                this.document.currency_type_id = q.currency_type_id
                this.document.purchase_order = null
                this.document.exchange_rate_sale = q.exchange_rate_sale
                this.document.total_prepayment = q.total_prepayment
                this.document.total_charge = q.total_charge
                this.document.total_discount = q.total_discount
                this.document.total_exportation = q.total_exportation
                this.document.total_free = q.total_free
                this.document.total_taxed = q.total_taxed
                this.document.total_unaffected = q.total_unaffected
                this.document.total_exonerated = q.total_exonerated
                this.document.total_igv = q.total_igv
                this.document.total_igv_free = q.total_igv_free


                this.document.total_base_other_taxes = q.total_base_other_taxes
                this.document.total_other_taxes = q.total_other_taxes
                this.document.total_taxes = q.total_taxes
                this.document.total_value = q.total_value
                this.document.subtotal = q.subtotal
                this.document.total = q.total
                this.document.operation_type_id = '0101'

                this.document.items = q.items
                this.document.purchase_order = q.purchase_order || ''
                this.document.additional_information = q.observation || ''
                this.document.charges = q.charges
                this.document.discounts = q.discounts
                this.document.attributes = []
                this.document.guides = q.guides;
                this.document.actions = {
                    format_pdf : 'a4'
                };
                this.document.sale_note_id = this.form.id;
                // this.document.payments = q.payments;
                this.document.payments = this.getPaymentsData(q)
                this.document.seller_id = q.seller_id;
                this.document.user_id = q.user_id;
                this.document.fee = this.getFeesData(q)
                this.document.payment_condition_id =q.payment_condition_id;
                if(!this.document.payment_condition_id) {
                    this.document.payment_condition_id = "01";
                }

                // Precargar/regenerar lotes desde la NV (item.IdLoteSelected o lots_group)
                this.ensureItemsLotsForSubmit();

                this.assignPlateNumberToItems(q)
                //console.log(this.document);
            },
            async assignPlateNumberToItems(sale_note) {

                if(sale_note.plate_number) {

                    await this.document.items.forEach(item => {

                        let empty_attributes = _.isEmpty(item.attributes)

                        if(empty_attributes){

                            item.attributes = []
                            let attribute = _.find(item.attributes, {'attribute_type_id': '7000'})

                            if(!attribute){
                                item.attributes.push({
                                    attribute_type_id: '7000',
                                    description: "Gastos Art. 37 Renta:  Número de Placa",
                                    value: sale_note.plate_number,
                                    start_date: null,
                                    end_date: null,
                                    duration: null,
                                })
                            }
                        }
                    });
                }
            },
            async create() {

                await this.$http.get(`/${this.resource}/option/tables`).then(response => {
                    this.all_document_types = response.data.document_types_invoice;
                    this.all_series = response.data.series;
                    this.payment_destinations = response.data.payment_destinations;
                    this.payment_method_types = response.data.payment_method_types;
                    this.sellers = response.data.sellers
                    this.configuration = response.data.configuration
                    this.global_discount_types = response.data.global_discount_types

                    this.updateDatePickerOptions();

                    // this.document.document_type_id = (this.document_types.length > 0)?this.document_types[0].id:null;
                    // this.changeDocumentType();
                });

                await this.$http.get(`/${this.resource}/record/${this.recordId}`)
                    .then(response => {
                        this.form = response.data.data
                        this.validateIdentityDocumentType()

                        this.assignDocument();
                        this.load_list_document_items = true
                        this.titleDialog = 'Nota de venta registrada: '+this.form.number_full
                    })


                await this.$http.get(`/${this.resource}/dispatches`)
                    .then(response => {
                        this.dispatches = response.data
                    })
            },
            changeDocumentType() {
                this.filterSeries();
            },
            async validateIdentityDocumentType(){
                // ########## INICIO CAMBIO SOLO FACTURAS Y NOTAS DE VENTA
                this.document_types = _.filter(this.all_document_types, {'id': '01'})
                // ######### FIN CAMBIO SOLO FACTURAS Y NOTAS DE VENTA

                this.document.document_type_id = (this.document_types.length > 0)?this.document_types[0].id:null
                await this.changeDocumentType()

            },
            filterSeries() {
                this.document.series_id = null
                this.series = _.filter(this.all_series, {'document_type_id': this.document.document_type_id})
                this.document.series_id = (this.series.length > 0)?this.series[0].id:null
            },
            clickFinalize() {
                location.href = `/${this.resource}`
            },
            clickNewQuotation() {
                this.clickClose()
            },
            clickClose() {
                this.$emit('update:show', false)
                this.initForm()
                this.resetDocument()
                // this.flag_generate = true
            },
            clickToPrint(){
                window.open(`/downloads/saleNote/sale_note/${this.form.external_id}`, '_blank');
            },
            updateDatePickerOptions() {
                if (this.configuration && this.configuration.shipping_time_days) {
                    const minDate = moment().subtract(this.configuration.shipping_time_days, 'days');
                    const maxDate = moment().add(this.configuration.shipping_time_days, 'days');

                    this.disabledDateOfIssue = {
                        disabledDate: (time) => {
                            return time.getTime() < minDate.startOf('day').valueOf() ||
                                   time.getTime() > maxDate.endOf('day').valueOf();
                        }
                    };
                }
            }
        }
    }
</script>
