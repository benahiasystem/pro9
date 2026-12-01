<!-- ######## INICIO MIGRACIÓN MONEDA VENEZUELA ######## -->
<template>
    <div>
        <div class="page-header pe-0">
            <h2><a href="/finances/income">
                <svg  xmlns="http://www.w3.org/2000/svg" style="margin-top: -5px;" width="24"  height="24"  viewBox="0 0 24 24"  fill="none"  stroke="currentColor"  stroke-width="2"  stroke-linecap="round"  stroke-linejoin="round"  class="icon icon-tabler icons-tabler-outline icon-tabler-calculator"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M4 3m0 2a2 2 0 0 1 2 -2h12a2 2 0 0 1 2 2v14a2 2 0 0 1 -2 2h-12a2 2 0 0 1 -2 -2z" /><path d="M8 7m0 1a1 1 0 0 1 1 -1h6a1 1 0 0 1 1 1v1a1 1 0 0 1 -1 1h-6a1 1 0 0 1 -1 -1z" /><path d="M8 14l0 .01" /><path d="M12 14l0 .01" /><path d="M16 14l0 .01" /><path d="M8 17l0 .01" /><path d="M12 17l0 .01" /><path d="M16 17l0 .01" /></svg>
            </a></h2>
            <ol class="breadcrumbs">
                <li class="active"><span> Nuevo Ingreso </span></li>
            </ol>
        </div>
        <div class="card mb-0 pt-2 pt-md-0">
            <!-- <div class="card-header bg-info ">
                <h3 class="my-0">Nuevo Ingreso</h3>
            </div> -->
            <div class="tab-content tab-content-default row-new">
                <div class="invoice p-3">
                <form autocomplete="off" @submit.prevent="submit">
                    <div class="form-body">

                        <div class="row">
                             <div class="col-lg-4">
                                <div class="form-group" :class="{'has-danger': errors.income_type_id}">
                                    <label class="control-label">Tipo comprobante</label>
                                    <el-select v-model="form.income_type_id"  >
                                        <el-option v-for="option in income_types" :key="option.id" :value="option.id" :label="option.description"></el-option>
                                    </el-select>
                                    <small class="form-control-feedback" v-if="errors.income_type_id" v-text="errors.income_type_id[0]"></small>
                                </div>
                            </div>

                            <!-- <div class="col-lg-2">
                                <div class="form-group" :class="{'has-danger': errors.number}">
                                    <label class="control-label">Número <span class="text-danger">*</span></label>
                                    <el-input v-model="form.number"></el-input>

                                    <small class="form-control-feedback" v-if="errors.number" v-text="errors.number[0]"></small>
                                </div>
                            </div> -->
                            <div class="col-lg-2">
                                <div class="form-group" :class="{'has-danger': errors.currency_type_id}">
                                    <label class="control-label">Moneda</label>
                                    <el-select v-model="form.currency_type_id" @change="changeCurrencyType">
                                        <el-option v-for="option in currency_types" :key="option.id" :value="option.id" :label="option.description"></el-option>
                                    </el-select>
                                    <small class="form-control-feedback" v-if="errors.currency_type_id" v-text="errors.currency_type_id[0]"></small>
                                </div>
                            </div>


                            <div class="col-lg-2">
                                <div class="form-group" :class="{'has-danger': errors.exchange_rate_sale}">
                                    <label class="control-label">Tasa VES por USD
                                        <!-- ########## INICIO CAMBIO NELSON: RETIRO PALABRA SUNAT -->
                                        <el-tooltip class="item" effect="dark" content="Tipo de cambio del día" placement="top-end">
                                            <i class="fa fa-info-circle"></i>
                                        </el-tooltip>
                                        <!-- ######### FIN CAMBIO NELSON: RETIRO PALABRA SUNAT -->
                                    </label>
                                    <el-input v-model="form.exchange_rate_sale" @focus="$event.target.select()"></el-input>
                                    <small class="form-control-feedback" v-if="errors.exchange_rate_sale" v-text="errors.exchange_rate_sale[0]"></small>
                                </div>
                            </div>
                            <div class="col-lg-2">
                                <div class="form-group" :class="{'has-danger': errors.date_of_issue}">
                                    <label class="control-label">Fec Emisión</label>
                                    <el-date-picker v-model="form.date_of_issue" type="date" value-format="yyyy-MM-dd" :clearable="false" @change="changeDateOfIssue"></el-date-picker>
                                    <small class="form-control-feedback" v-if="errors.date_of_issue" v-text="errors.date_of_issue[0]"></small>
                                </div>
                            </div>
                            <div class="col-lg-2">
                                <div class="form-group" :class="{'has-danger': errors.income_reason_id}">
                                    <label class="control-label">Motivo</label>
                                    <el-select v-model="form.income_reason_id"  >
                                        <el-option v-for="option in income_reasons" :key="option.id" :value="option.id" :label="option.description"></el-option>
                                    </el-select>
                                    <small class="form-control-feedback" v-if="errors.income_reason_id" v-text="errors.income_reason_id[0]"></small>
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-lg-6">
                                <div class="form-group" :class="{'has-danger': errors.customer}">
                                    <label class="control-label">
                                        Cliente
                                    </label>
                                    <el-input v-model="form.customer" @focus="$event.target.select()"></el-input>
                                    <small class="form-control-feedback" v-if="errors.customer" v-text="errors.customer[0]"></small>
                                </div>
                            </div>


                        </div>
                        <div class="row">
                            <div class="col-lg-2 col-md-6 mt-4">
                                <div class="form-group">
                                    <button type="button" class="btn waves-effect waves-light btn-primary" @click.prevent="showDialogAddItem = true">+ Agregar detalle</button>
                                </div>
                            </div>
                        </div>
                        <div class="row mt-2" v-if="form.items.length > 0">
                            <div class="col-md-12">
                                <div class="table-responsive">
                                    <table class="table">
                                        <thead>
                                            <tr>
                                                <th>#</th>
                                                <th class="font-weight-bold">Descripción</th>
                                                <th class="text-end font-weight-bold">Total</th>
                                                <th></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr v-for="(row, index) in form.items" :key="index">
                                                <td>{{ index + 1 }}</td>
                                                <td>{{ row.description }}</td>
                                                <td class="text-end">{{ currency_type.symbol }} {{ row.total }}</td>
                                                <td class="text-end">
                                                    <button type="button" class="btn waves-effect waves-light btn-xs btn-danger" @click.prevent="clickRemoveItem(index)">x</button>
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <div class="col-md-12">
                                <h3 class="text-end" v-if="form.total > 0"><b>TOTAL: </b>{{ currency_type.symbol }} {{ form.total }}</h3>
                            </div>
                        </div>
<div v-if="form.items.length" class="commercial-payment-section col-12 col-lg-7 ms-auto mt-3">

                            <div class="d-flex align-items-center justify-content-between mb-2">
                                        <h4 class="mb-0">Pagos</h4>
                                        <button type="button" class="btn btn-link" @click="clickAddPayment">+ Agregar pago</button>
                                    </div>
                                    <div class="table-responsive">
                                    <table v-if="form.payments.length" class="table table-sm commercial-payment-table" aria-label="Pagos">

                                <thead>
                                    <tr width="100%">
                                        <th v-if="form.payments.length>0">Método de pago</th>
                                        <th v-if="form.payments.length>0" >Destino</th>
                                        <th v-if="form.payments.length>0">Referencia</th>
                                        <th v-if="form.payments.length>0">Total entregado</th>
                                        <th scope="col"><span class="visually-hidden">Acciones</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="(row, index) in form.payments" :key="row.draftKey || row.id || index">
                                        <td>
                                            <div class="form-group mb-2 me-2">
                                                <el-select v-model="row.payment_method_type_id" @change="changeDraftPaymentMethod(row); selectIncomeAccount(row)" >
                                                    <el-option v-for="option in payment_method_types" :key="option.id" :value="option.id" :label="option.description"></el-option>
                                                </el-select>
                                                <small v-if="!row.payment_method_type_id" class="text-muted">No hay efectivo activo para la moneda del documento; seleccione un método.</small>

                                            </div>
                                        </td>
                                        <td>
                                            <div class="form-group mb-2 me-2">
                                                <el-select v-model="row.payment_destination_id" filterable :disabled="classifiedPaymentDestinationDisabled(payment_destinations, row)">
                                                    <el-option v-for="option in classifiedPaymentDestinations(payment_destinations, row)" :key="option.id" :value="option.id" :label="option.description"></el-option>
                                                </el-select>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="form-group mb-2 me-2">
                                                <el-input v-model="row.reference" @focus="$event.target.select()"></el-input>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="form-group mb-2 me-2">
                                                <receipt-currency-fields :row="row" :methods="payment_method_types" :document-currency="form.currency_type_id" :document-rate="form.exchange_rate_sale" direct-receipt @received-edited="markDraftPaymentEdited" />
                                            </div>
                                        </td>
                                        <td class="series-table-actions text-center">
                                            <button  type="button" class="btn waves-effect waves-light btn-xs btn-danger" @click.prevent="clickCancel(index)">
                                                <i class="fa fa-trash"></i>
                                            </button>
                                        </td>

                                    </tr>
                                </tbody>
                            </table>
                                    </div>
                                    <div class="text-end" aria-live="polite">
                                        <span>Pagado <strong>{{ draftPaymentSummary.paid }}</strong></span>
                                        <span class="ms-2 text-danger">Falta <strong>{{ draftPaymentSummary.missing }}</strong></span>
                                    </div>

                        </div>
                                            </div>
                    <div class="form-actions d-flex justify-content-between mt-4">
                        <el-button class="second-buton btn btn-default second-buton-default" @click.prevent="close()">Cancelar</el-button>
                        <el-button type="primary" class="btn btn-primary btn-submit-default" native-type="submit" :loading="loading_submit" v-if="form.items.length > 0">Generar</el-button>
                    </div>
                </form>
                </div>
            </div>

            <income-form-item :showDialog.sync="showDialogAddItem"
                               :currency-type="currency_type"
                               :exchange-rate-sale="form.exchange_rate_sale"
                               @add="addRow"></income-form-item>


            <income-options :showDialog.sync="showDialogOptions"
                              :recordId="incomeNewId"
                              :showClose="false"></income-options>
        </div>
    </div>
</template>

<script>
// ######## INICIO TASAS OCHO DECIMALES ########
import { exactAmount } from "../../../../../../../resources/js/helpers/exchange-rate-math"
import ReceiptCurrencyFields from "../../../../../../../resources/js/components/ReceiptCurrencyFields.vue"
import {defaultCashForCurrency, paymentValidationMessage} from '@helpers/payment-classification'
// ######## FIN TASAS OCHO DECIMALES ########


    import IncomeFormItem from './partials/item.vue'
    import IncomeOptions from './partials/options.vue'
    import {functions, exchangeRate} from '@mixins/functions'


    // ######## INICIO SECCION COMPARTIDA DE PAGOS ########
import commercialDraftPayments from '@mixins/commercial-draft-payments'

// ######## FIN SECCION COMPARTIDA DE PAGOS ########
export default {
        components: {IncomeFormItem, IncomeOptions, ReceiptCurrencyFields},
        mixins: [commercialDraftPayments, functions, exchangeRate],
        data() {
            return {
                resource: 'finances/income',
                showDialogAddItem: false,
                showDialogNewPerson: false,
                showDialogOptions: false,
                loading_submit: false,
                errors: {},
                form: {},
                aux_customer:null,
                income_types: [],
                currency_types: [],
                suppliers: [],
                establishment: {},
                currency_type: {},
                payment_method_types: [],
                payment_destinations:  [],
                income_reasons: [],
                expenseNewId: null,
                incomeNewId:null
            }
        },
        created() {
            this.initForm()
            this.$http.get(`/${this.resource}/tables`)
                .then(response => {

                    this.income_reasons = response.data.income_reasons
                    this.payment_method_types = response.data.payment_method_types
                    this.income_types = response.data.income_types
                    this.currency_types = response.data.currency_types
                    this.establishment = response.data.establishment
                    this.form.currency_type_id = (this.currency_types.length > 0) ? this.currency_types[0].id : null
                    this.form.establishment_id = (this.establishment.id) ? this.establishment.id : null
                    this.form.income_type_id = (this.income_types.length > 0) ? this.income_types[0].id : null
                    this.form.income_reason_id = (this.income_reasons.length > 0)?this.income_reasons[0].id:null
                    this.payment_destinations = response.data.payment_destinations
                    const method = defaultCashForCurrency(this.payment_method_types, this.form.currency_type_id)
                    this.form.payments.forEach(row => {
                        if (!row.id && !row.payment_method_type_id) row.payment_method_type_id = method?.id || null
                        if (!row.id && row.payment_destination_id == null && String(row.payment_method_type_id) === String(method?.id) && method?.collection_kind === 'cash' && this.payment_destinations.some(destination => destination.id === 'cash')) row.payment_destination_id = 'cash'
                    })

                    this.changeDateOfIssue()

                    this.changeCurrencyType()
                })

            this.$eventHub.$on('reloadDataPersons', (customer) => {
                this.reloadDataSuppliers(customer)
           })
        },
        methods: {
            initForm() {
                this.errors = {}
                this.form = {
                    establishment_id: null,
                    income_type_id: null,
                    income_reason_id: null,
                    number: null,
                    date_of_issue: moment().format('YYYY-MM-DD'),
                    time_of_issue: moment().format('HH:mm:ss'),
                    customer: null,
                    currency_type_id: null,
                    exchange_rate_sale: 0,
                    total: 0,
                    items: [],
                    payments: [],
                }

                this.clickAddPayment()
                // this.changeExpenseMethodType()
            },
            resetForm() {
                this.initForm()
                this.form.currency_type_id = (this.currency_types.length > 0)?this.currency_types[0].id:null
                this.form.establishment_id = this.establishment.id
                this.form.income_type_id = (this.income_types.length > 0)?this.income_types[0].id:null
                this.form.income_reason_id = (this.income_reasons.length > 0)?this.income_reasons[0].id:null

                this.changeDateOfIssue()
                this.changeCurrencyType()
            },
            changeDateOfIssue() {
                this.form.date_of_due = this.form.date_of_issue
                this.searchExchangeRateByDate(this.form.date_of_issue).then(response => {
                    this.form.exchange_rate_sale = response
                })
            },
            // ######## INICIO DESTINO DEL INGRESO ########
            selectIncomeAccount(row) {
                if (!this.classifiedPaymentDestinationDisabled(this.payment_destinations, row)) return
                row.payment_destination_id = this.classifiedPaymentDestinations(this.payment_destinations, row)[0]?.id ?? null
            },
            // ######## FIN DESTINO DEL INGRESO ########
            clickCancel(index) {
                this.form.payments.splice(index, 1);
            },
            clickAddPayment() {
                const method = defaultCashForCurrency(this.payment_method_types, this.form.currency_type_id)
                this.form.payments.push({
                    id: null,
                    income_id: null,
                    date_of_payment:  moment().format('YYYY-MM-DD'),
                    payment_method_type_id: method?.id || null,
                    payment_destination_id: method?.collection_kind === 'cash' && this.payment_destinations.some(destination => destination.id === 'cash') ? 'cash' : null,
                    reference: null,
                    payment: 0,
                });
            this.registerDraftPayment?.(this.form.payments[this.form.payments.length - 1]);
            },
            addRow(row) {
                this.form.items.push(row)
                this.calculateTotal()
            },
            clickRemoveItem(index) {
                this.form.items.splice(index, 1)
                this.calculateTotal()
            },
            changeCurrencyType() {
                this.currency_type = _.find(this.currency_types, {'id': this.form.currency_type_id})
                let items = []
                this.form.items.forEach((row) => {
                    items.push(this.calculateRowItem(row, this.form.currency_type_id, this.form.exchange_rate_sale))


                });
                this.form.items = items
                this.calculateTotal()
            },
            calculateRowItem(row, currency_type_id,exchange_rate_sale){

                let currency_type_id_old = row.currency_type_id

                row.total = row.total_original

                if (currency_type_id_old === 'VES' && currency_type_id_old !== currency_type_id)
                {
                    row.total = exactAmount(row.total_original).dividedBy(exactAmount(exchange_rate_sale)).final(2);
                }

                if (currency_type_id === 'VES' && currency_type_id_old !== currency_type_id)
                {
                    row.total = exactAmount(row.total_original).times(exactAmount(exchange_rate_sale)).final(2);
                }

                row.total = exactAmount(row.total).final(2)

                return row
            },
            calculateTotal() {
                let total = exactAmount('0')
                this.form.items.forEach((row) => {
                    total = total.plus(row.total)
                });
                this.form.total = total.final(2)
            },
            submit() {

                const payments = this.validatedDraftPaymentPayload()
                if (!payments) return
                const validate = this.validate_payments(payments)
                if(validate.acum_total.compare(this.form.total) !== 0 || validate.error_by_item > 0) {
                    return this.$message.error('Los montos ingresados no coinciden con el monto total o son incorrectos');
                }

                if (this.form.customer == null) {
                    this.form.customer = '-';
                }

                this.loading_submit = true
                this.$http.post(`/${this.resource}`, {...this.form, payments})
                    .then(response => {

                        if (response.data.success) {
                            this.resetForm()
                            this.incomeNewId = response.data.data.id
                            this.showDialogOptions = true
                        } else {
                            this.$message.error(response.data.message)
                        }
                    })
                    .catch(error => {
                        const mensaje = paymentValidationMessage(error.response?.data) ||
                            (typeof error.response?.data?.message === 'string' ? error.response.data.message : 'Ocurrió un error inesperado');
                        // ✅ Si es error 400 o 422 (validación)
                        if (error.response?.status === 400 || error.response?.status === 422) {
                            this.$alert(mensaje, 'Advertencia', {
                                confirmButtonText: 'Entendido',
                                type: 'warning'
                            });
                        } else {
                            this.$message.error(mensaje);
                        }
                    })

                    .then(() => {
                        this.loading_submit = false
                    })
            },
            validate_payments(payments = this.form.payments){

                let error_by_item = 0
                let acum_total = exactAmount('0')

                payments.forEach((item)=>{
                    try {
                        const amount = exactAmount(item.payment)
                        acum_total = acum_total.plus(amount)
                        if (amount.compare(0) <= 0) error_by_item++
                    } catch (e) { error_by_item++ }
                })

                return  {
                    error_by_item : error_by_item,
                    acum_total : acum_total
                }

            },
            close() {
                location.href = `/${this.resource}`
            },
            reloadDataSuppliers(customer) {

                this.$http.get(`/${this.resource}/table/suppliers`).then((response) => {

                    this.form.customer = customer
                    this.suppliers = response.data

                })
            },
        }
    }
</script>

<!-- ######## FIN MIGRACIÓN MONEDA VENEZUELA ######## -->

<style scoped src="@components/commercial-payment-section.css"></style>
