<!-- ######## INICIO MIGRACIÓN MONEDA VENEZUELA ######## -->
<template>
    <div>
        <div class="page-header pe-0">
            <h2><a href="/finances/to-pay">
                <svg  xmlns="http://www.w3.org/2000/svg" style="margin-top: -5px;" width="24"  height="24"  viewBox="0 0 24 24"  fill="none"  stroke="currentColor"  stroke-width="2"  stroke-linecap="round"  stroke-linejoin="round"  class="icon icon-tabler icons-tabler-outline icon-tabler-calculator"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M4 3m0 2a2 2 0 0 1 2 -2h12a2 2 0 0 1 2 2v14a2 2 0 0 1 -2 2h-12a2 2 0 0 1 -2 -2z" /><path d="M8 7m0 1a1 1 0 0 1 1 -1h6a1 1 0 0 1 1 1v1a1 1 0 0 1 -1 1h-6a1 1 0 0 1 -1 -1z" /><path d="M8 14l0 .01" /><path d="M12 14l0 .01" /><path d="M16 14l0 .01" /><path d="M8 17l0 .01" /><path d="M12 17l0 .01" /><path d="M16 17l0 .01" /></svg>
            </a></h2>
            <ol class="breadcrumbs">
                <li class="active"><span> Cuentas por pagar </span></li>
            </ol>
        </div>
        <div class="card tab-content-default row-new mb-0 pt-2 pt-md-0">
            <!-- <div class="card-header bg-info">
                <h3 class="my-0">Cuentas por pagar</h3>
            </div> -->
            <div class="card mb-0">
                <div class="card-body">
                    <div class="btn-filter-content">
                        <el-button
                            type="secondary"
                            class="btn-show-filter"
                            :class="{ shift: isVisible }"
                            @click="toggleInformation"
                        >
                            {{ isVisible ? "Ocultar filtros" : "Mostrar filtros" }}
                        </el-button>
                    </div>
                    <div class="row">

                        <div class="col-xl-12">
                            <section >
                            <div>
                                <div class="row" v-if="isVisible">
                                    <div class="col-md-2" >
                                        <div class="form-group">
                                            <label class="control-label">Usuario</label>
                                            <el-select v-model="form.user" @change="loadToPay()">
                                                <el-option v-for="option in users" :key="option.id" :value="option.id" :label="option.name"></el-option>
                                            </el-select>
                                        </div>
                                    </div>

                                    <div class="col-md-2">
                                        <div class="form-group">
                                            <label class="control-label">Sucursal</label>
                                            <el-select v-model="form.establishment_id" @change="loadToPay()">
                                                <el-option v-for="option in establishments" :key="option.id" :value="option.id" :label="option.name"></el-option>
                                            </el-select>
                                        </div>
                                    </div>

                                    <div class="col-md-2 form-modern">
                                        <label class="control-label">Periodo</label>
                                        <el-select v-model="form.period" @change="changePeriod">
                                            <el-option key="month" value="month" label="Por mes"></el-option>
                                            <el-option key="between_months" value="between_months" label="Entre meses"></el-option>
                                            <el-option key="date" value="date" label="Por fecha"></el-option>
                                            <el-option key="between_dates" value="between_dates" label="Entre fechas"></el-option>
                                        </el-select>
                                    </div>
                                    <template v-if="form.period === 'month' || form.period === 'between_months'">
                                        <div class="col-md-3">
                                            <label class="control-label">Mes de</label>
                                            <el-date-picker v-model="form.month_start" type="month"
                                                            @change="changeDisabledMonths"
                                                            value-format="yyyy-MM" format="MM/yyyy" :clearable="false"></el-date-picker>
                                        </div>
                                    </template>
                                    <template v-if="form.period === 'between_months'">
                                        <div class="col-md-3">
                                            <label class="control-label">Mes al</label>
                                            <el-date-picker v-model="form.month_end" type="month" @change="loadToPay()"
                                                            :picker-options="pickerOptionsMonths"
                                                            value-format="yyyy-MM" format="MM/yyyy" :clearable="false"></el-date-picker>
                                        </div>
                                    </template>
                                    <template v-if="form.period === 'date' || form.period === 'between_dates'">
                                        <div class="col-md-3 form-modern">
                                            <label class="control-label">Fecha del</label>
                                            <el-date-picker v-model="form.date_start" type="date"
                                                            @change="changeDisabledDates"
                                                            value-format="yyyy-MM-dd" format="dd/MM/yyyy" :clearable="false"></el-date-picker>
                                        </div>
                                    </template>
                                    <template v-if="form.period === 'between_dates'">
                                        <div class="col-md-3 form-modern">
                                            <label class="control-label">Fecha al</label>
                                            <el-date-picker v-model="form.date_end" type="date" @change="loadToPay()"
                                                            :picker-options="pickerOptionsDates"
                                                            value-format="yyyy-MM-dd" format="dd/MM/yyyy" :clearable="false"></el-date-picker>
                                        </div>
                                    </template>

                                    <div class="col-md-4 form-modern">
                                        <label class="control-label">Proveedor</label>
                                        <el-select
                                            filterable
                                            clearable
                                            v-model="form.supplier_id"
                                            remote
                                            :remote-method="searchSuppliers"
                                            :loading="loadingSuppliers"
                                            @visible-change="openSupplierSearch"
                                            @change="changeSupplier"
                                            placeholder="Todos · Buscar por nombre o documento"
                                            >
                                            <el-option
                                                v-for="item in supplierOptions"
                                                :key="item.id"
                                                :label="item.number ? item.number + ' - ' + item.name : item.name"
                                                :value="item.id"
                                            ></el-option>
                                        </el-select>
                                    </div>
                                    <div class="col-md-8" style="margin-top:29px">
                                        <el-button type="primary" @click="loadToPay()" :loading="loading" class="mb-2 me-2">
                                            <i class="fa fa-search me-2"></i>
                                            Buscar
                                        </el-button>
                                        <el-button
                                            class="submit mb-2"
                                            type="success"
                                            :disabled="!canExportResults"
                                            @click.prevent="clickOpen()"
                                            >
                                            <i class="fa fa-file-excel"></i> Exportar Todo
                                        </el-button>

                                        <el-button
                                            class="submit mb-2"
                                            type="success"
                                            :disabled="!canExportResults"
                                            @click.prevent="clickDownload('excel')"
                                            >
                                            <i class="fa fa-file-excel"></i> Exportar Excel
                                        </el-button>

                                        <el-tooltip class="item" effect="dark" content="Reporte por formas de pago (Días)" placement="top-start">
                                            <el-button
                                                class="submit mb-2"
                                                type="primary"
                                                :disabled="!canExportResults"
                                                @click.prevent="clickDownloadPaymentMethod()"
                                                >
                                                <i class="fa fa-file-excel"></i> Formas de pago (Días)
                                            </el-button>
                                        </el-tooltip>

                                        <el-button
                                            class="submit mb-2"
                                            type="danger"
                                            :disabled="!canExportResults"
                                            @click.prevent="clickDownload('pdf')"
                                            >
                                            <i class="fa fa-file-pdf"></i> Exportar PDF
                                        </el-button>
                                    </div>
                                </div>
                                <div class="row mt-5 mb-3 text-end">
                                    <div class="col-md-1 text-end">
                                    </div>

                                    <!-- ######## INICIO CALCULOS EXACTOS SAB ######## -->
                                        <div class="col-12 mt-3"><strong>Saldo consolidado (Bs.): {{ summary.consolidated_balance_ves ?? '0' }}</strong>
                                            <span class="ms-3">Total documental equivalente (Bs.): {{ summary.consolidated_total_ves ?? '0' }}</span></div>
                                        <!-- ######## FIN CALCULOS EXACTOS SAB ######## -->
                                        <div class="col-md-2 text-end">
                                        <el-badge :value="getTotalRowsUnpaid" class="item">
                                        <span size="small">Total comprobantes</span>
                                        </el-badge>
                                    </div>
                                    <div class="col-md-2 text-end">
                                        <el-badge :value="getTotalAmountUnpaid" class="item">
                                        <span size="small">Monto general (VES)</span>
                                        </el-badge>
                                    </div>
                                    <div class="col-md-2 text-end">
                                        <el-badge :value="getCurrentBalance" class="item">
                                        <span size="small">Saldo corriente (VES)</span>
                                        </el-badge>
                                    </div>
                                    <div class="col-md-2 text-end">
                                        <el-badge :value="getTotalAmountUnpaidUsd" class="item">
                                        <span size="small">Monto general (USD)</span>
                                        </el-badge>
                                    </div>
                                    <div class="col-md-2 text-end">
                                        <el-badge :value="getCurrentBalanceUsd" class="item">
                                        <span size="small">Saldo corriente (USD)</span>
                                        </el-badge>
                                    </div>
                                </div>
                                <div class="col-md-12 position-relative" v-loading="loading">
                                <div class="scroll-shadow shadow-left" v-show="showLeftShadow"></div>
                                <div class="scroll-shadow shadow-right" v-show="showRightShadow"></div>
                                <div class="table-responsive" ref="scrollContainer">
                                <table class="table">
                                    <thead>
                                    <tr>
                                        <!-- <th>#</th> -->
                                        <th>F.Emisión</th>
                                        <th>F.Vencimiento</th>
                                        <th>Número</th>
                                        <th>Proveedor</th>
                                        <th>Días de retraso</th>
                                        <th>Ver Cartera</th>
                                        <th>Moneda</th>
                                        <th class="text-end">Por pagar</th>
                                        <th class="text-end">Total</th>
                                        <th></th>
                                    </tr>
                                    </thead>
                                    <tbody>
                                        <template v-for="(row, index) in records">
                                            <tr :key="row.report_key">
                                                <!-- <td>{{ index + 1 }}</td> -->
                                                <td>{{ row.date_of_issue }}</td>
                                                <td>{{ row.date_of_due ? row.date_of_due : 'No tiene fecha de vencimiento.'}}</td>
                                                <td>{{ row.number_full }}</td>
                                                <td>{{ row.supplier_name }}</td>
                                                <td>{{ row.delay_payment ? row.delay_payment : 'No tiene días atrasados.' }}</td>

                                                <td>
                                                    <el-popover placement="right" width="300" trigger="click">
                                                    <p>
                                                        Saldo actual:
                                                        <span class="custom-badge">{{ row.total_to_pay }}</span>
                                                    </p>
                                                    <p>
                                                        Fecha ultimo pago:
                                                        <span
                                                        class="custom-badge"
                                                        >{{ row.date_payment_last ? row.date_payment_last : 'No registra pagos.' }}</span>
                                                    </p>

                                                    <!-- <p>
                                                        Dia de retraso en el pago:
                                                        <span
                                                        class="custom-badge"
                                                        >{{ row.delay_payment ? row.delay_payment : 'No tiene días atrasados.'}}</span>
                                                    </p> -->

                                                    <!-- <p>
                                                        Fecha de vencimiento:
                                                        <span
                                                        class="custom-badge"
                                                        >{{ row.date_of_due ? row.date_of_due : 'No tiene fecha de vencimiento.'}}</span>
                                                    </p> -->
                                                    <el-button icon="el-icon-view" slot="reference"></el-button>
                                                    </el-popover>
                                                </td>
                                                    <td>{{row.currency_type_id}}</td>
                                                <td class="text-end text-danger">{{ row.total_to_pay }}<small v-if="row.currency_type_id === 'USD'" class="d-block">Bs. {{ row.balance_ves_equivalent }}</small></td>
                                                <td class="text-end">{{ row.total }}<small v-if="row.currency_type_id === 'USD'" class="d-block">Bs. {{ row.total_ves_equivalent }}</small>
                                                    <small v-if="hasSettlementAdjustment(row)" class="d-block">Liquidable: {{ row.total_payable }} · Ajuste: {{ settlementAdjustmentText(row) }}</small>
                                                </td>
                                                <td class="text-end">
                                                    <button
                                                        type="button"
                                                        style="min-width: 41px"
                                                        class="btn waves-effect waves-light btn-xs btn-info m-1__2"
                                                        @click.prevent="openPayments(row)"
                                                    >Pagos</button>
                                                </td>
                                            </tr>
                                        </template>
                                    </tbody>
                                </table>
                                <!-- ######## INICIO CALCULOS EXACTOS SAB ######## -->
                                <el-pagination :current-page.sync="pagination.current_page" :page-size="pagination.per_page" :total="pagination.total" layout="prev, pager, next, total" @current-change="loadToPay" />
                                <!-- ######## FIN CALCULOS EXACTOS SAB ######## -->
                                </div>
                                </div>
                            </div>
                            </section>
                        </div>
                    </div>
                </div>
            </div>

            <purchase-payments v-if="paymentType === 'purchase'" :key="'purchase:' + recordId"
                :showDialog.sync="showPayments" :purchaseId="recordId" :external="true" />
            <expense-payments v-if="paymentType === 'expense'" :key="'expense:' + recordId"
                :showDialog.sync="showPayments" :expenseId="recordId" :external="true" />
            <loan-payments v-if="paymentType === 'bank_loans'" :key="'bank_loans:' + recordId"
                :showDialog.sync="showPayments" :expenseId="recordId" :external="true" />

        </div>
    </div>
</template>

<script>
import {exactValue} from '../../../../../../../resources/js/helpers/exchange-rate-math';

    import ExpensePayments from "@viewsModuleExpense/expense_payments/payments.vue";
    import PurchasePayments from "@viewsModulePurchase/purchase_payments/payments.vue";
    import LoanPayments from "@viewsModuleExpense/loan_payments/payments.vue";
    import queryString from "query-string";

    export default {
        props: ["activeEstablishmentId"],
        components: {ExpensePayments, PurchasePayments, LoanPayments},
        data() {
            return {
                isVisible: false,
                resource: 'finances/to-pay',
                users: [],
                form: {},
                suppliers: [],
                selectedSupplier: null,
                supplierSearchOpen: false,
                loadingSuppliers: false,
                supplierSequence: 0,
                filtersLoaded: false,
                filtersLoading: false,
                recordsSequence: 0,
                loading: false,
                recordId: null,
                records:[],
                summary: {},
                pagination: {current_page: 1, per_page: 50, total: 0},
                establishments: [],
                pickerOptionsDates: {
                    disabledDate: (time) => {
                        time = moment(time).format('YYYY-MM-DD')
                        return this.form.date_start > time
                    }
                },
                pickerOptionsMonths: {
                    disabledDate: (time) => {
                        time = moment(time).format('YYYY-MM')
                        return this.form.month_start > time
                    }
                },
                paymentType: null,
                showPayments: false,
                showLeftShadow: false,
                showRightShadow: false,
            }
        },
        created() {
            this.$eventHub.$on("establishmentChanged", this.updateEstablishment);
            this.$eventHub.$on("outstandingChanged", this.refreshBalances);
            this.$eventHub.$on("reloadDataToPay", this.reloadPage);
            this.initForm();
            this.changePeriod();
        },
        beforeDestroy() {
            this.$eventHub.$off("establishmentChanged", this.updateEstablishment);
            this.$eventHub.$off("outstandingChanged", this.refreshBalances);
            this.$eventHub.$off("reloadDataToPay", this.reloadPage);
            this.recordsSequence++;
            this.supplierSequence++;
            this.recordsRequest?.abort();
            this.supplierRequest?.abort();
            this.$refs.scrollContainer?.removeEventListener('scroll', this.checkScrollShadows);
        },
        computed: {
            supplierOptions() {
                const selected = this.selectedSupplier;
                return !this.supplierSearchOpen && selected && !this.suppliers.some(item => item.id === selected.id)
                    ? [selected, ...this.suppliers] : this.suppliers;
            },
            // ######## INICIO CALCULOS EXACTOS SAB ########
            getCurrentBalance() { return this.summary.VES_balance ?? '0'; },
            getCurrentBalanceUsd() { return this.summary.USD_balance ?? '0'; },
            getTotalRowsUnpaid() { return this.summary.count ?? 0; },
            getTotalAmountUnpaid() { return this.summary.VES_total ?? '0'; },
            getTotalAmountUnpaidUsd() { return this.summary.USD_total ?? '0'; },
            // ######## FIN CALCULOS EXACTOS SAB ########
            canExportResults() {
                return !this.loading && this.getTotalRowsUnpaid > 0;
            }
        },
        async mounted() {
            this.$nextTick(() => {
                const el = this.$refs.scrollContainer;
                if (el) {
                    el.addEventListener('scroll', this.checkScrollShadows);
                    this.checkScrollShadows();
                }
            });
        },
        methods: {
            hasSettlementAdjustment(row) { return exactValue(row, 'settlement_adjustment').compare('0') !== 0; },
            settlementAdjustmentText(row) {
                const amount = exactValue(row, 'settlement_adjustment');
                const text = amount.decimal();
                if (text !== '0' || amount.compare('0') === 0) return text;
                const fraction = amount.fraction();
                return `${fraction.n}/${fraction.d}`;
            },
            checkScrollShadows() {
                const el = this.$refs.scrollContainer;
                if (!el) return;

                const scrollLeft = el.scrollLeft;
                const scrollRight = el.scrollWidth - el.clientWidth - scrollLeft;

                const threshold = 2;

                this.showLeftShadow = scrollLeft > threshold;
                this.showRightShadow = scrollRight > threshold;
            },
            toggleInformation(){
                this.isVisible = !this.isVisible;
                if (this.isVisible && !this.filtersLoaded && !this.filtersLoading) this.filter();
            },
            clickDownloadPaymentMethod() {
                if (!this.canExportResults) {
                    return;
                }

                let query = queryString.stringify({
                    ...this.reportFilters()
                });
                window.open(`/${this.resource}/report-payment-method-days/?${query}`, "_blank");
            },
            updateEstablishment(id) {
                const branch = Number(id);
                if (!Number.isInteger(branch) || branch <= 0 || branch === this.form.establishment_id) return;
                this.form.establishment_id = branch;
                return this.loadToPay();
            },
            initForm() {
                this.form = {
                    establishment_id: this.activeEstablishmentId || 0,
                    period: 'between_dates',
                    date_start: moment().format('YYYY-MM-DD'),
                    date_end: moment().format('YYYY-MM-DD'),
                    month_start: moment().format('YYYY-MM'),
                    month_end: moment().format('YYYY-MM'),
                    supplier_id: null,
                    user: null,
                };
            },
            async filter() {
                this.filtersLoading = true;
                try {
                    const {data} = await this.$http.get(`/${this.resource}/filter`, {params: {remote_suppliers: 1}});
                    this.establishments = data.establishments;
                    this.users = data.users;
                    this.filtersLoaded = true;
                } catch {
                    this.$message.error("No se pudieron cargar los filtros. Vuelve a abrirlos para reintentar.");
                } finally {
                    this.filtersLoading = false;
                }
            },
            openSupplierSearch(open) {
                this.supplierSearchOpen = open;
                if (open) return this.searchSuppliers("");
                this.supplierSequence++;
                this.supplierRequest?.abort();
                this.loadingSuppliers = false;
            },
            async searchSuppliers(search) {
                const sequence = ++this.supplierSequence;
                this.supplierRequest?.abort();
                this.supplierRequest = typeof AbortController === 'undefined' ? null : new AbortController();
                this.loadingSuppliers = true;
                try {
                    const {data} = await this.$http.get(`/${this.resource}/suppliers`, {
                        params: {search}, signal: this.supplierRequest?.signal
                    });
                    if (sequence === this.supplierSequence) this.suppliers = data;
                } catch {
                    if (sequence !== this.supplierSequence) return;
                    this.suppliers = [];
                    this.$message.error("No se pudieron consultar los proveedores.");
                } finally {
                    if (sequence === this.supplierSequence) this.loadingSuppliers = false;
                }
            },
            changeSupplier(id) {
                this.selectedSupplier = this.suppliers.find(item => item.id === id) || null;
                return this.loadToPay();
            },
            reportFilters() {
                // GET exports receive the branch as a string. Keep the same scope as the JSON listing.
                return this.form.establishment_id === 0
                    ? {...this.form, withBankLoan: 1, stablishmentTopaidAll: 1} : {...this.form};
            },
            refreshBalances(register) {
                const ready = register();
                const request = this.loadToPay(this.pagination.current_page, ready);
                this.balanceRequest = request;
                request.finally(() => {
                    if (this.balanceRequest === request) this.balanceRequest = null;
                });
            },
            reloadPage() {
                if (this.balanceRequest) return this.balanceRequest;
                return this.loadToPay(this.pagination.current_page);
            },
            async loadToPay(page = 1, ready = null) {
                const sequence = ++this.recordsSequence;
                this.recordsRequest?.abort();
                this.recordsRequest = typeof AbortController === 'undefined' ? null : new AbortController();
                if (!ready) this.loading = true;
                try {
                    const {data} = await this.$http.post(`/${this.resource}/records`, {
                        ...this.reportFilters(), page, per_page: this.pagination.per_page
                    }, {signal: this.recordsRequest?.signal});
                    if (sequence !== this.recordsSequence) return;
                    const last = Math.max(1, Math.ceil(data.meta.total / data.meta.per_page));
                    if (page > last) return await this.loadToPay(last, ready);
                    if (ready && !await ready()) return;
                    if (sequence !== this.recordsSequence) return;
                    this.records = data.records;
                    this.summary = data.summary;
                    this.pagination = data.meta;
                } catch {
                    if (sequence !== this.recordsSequence) return;
                    if (ready) {
                        await ready();
                        if (sequence === this.recordsSequence) this.$message.error("No se pudieron actualizar los saldos.");
                        return;
                    }
                    this.records = [];
                    this.summary = {};
                    this.pagination = {current_page: 1, per_page: this.pagination.per_page, total: 0};
                    this.$message.error("No se pudieron cargar las cuentas por pagar.");
                } finally {
                    if (ready) ready();
                    if (sequence === this.recordsSequence) this.loading = false;
                }
            },
            openPayments(row) {
                this.paymentType = row.type;
                this.recordId = row.id;
                this.$nextTick(() => { this.showPayments = true; });
            },
            clickDownloadDispatch(download) {
                window.open(download, "_blank");
            },
            clickDownload(type) {
                if (!this.canExportResults) {
                    return;
                }

                let query = queryString.stringify({
                    ...this.reportFilters()
                });

                if(type == 'pdf'){
                    return window.open(`/${this.resource}/${type}?${query}`, "_blank");
                }

                window.open(`/${this.resource}/to-pay/?${query}`, "_blank");
            },
            clickOpen(){
                if (!this.canExportResults) {
                    return;
                }
                window.open(`/${this.resource}/to-pay-all`, "_blank");
            },
            changeDisabledDates() {
                if (this.form.date_end < this.form.date_start) {
                    this.form.date_end = this.form.date_start
                }
                this.loadToPay();
            },
            changeDisabledMonths() {
                if (this.form.month_end < this.form.month_start) {
                    this.form.month_end = this.form.month_start
                }
                this.loadToPay();
            },
            changePeriod() {
                if(this.form.period === 'month') {
                    this.form.month_start = moment().format('YYYY-MM');
                    this.form.month_end = moment().format('YYYY-MM');
                }
                if(this.form.period === 'between_months') {
                    this.form.month_start = moment().startOf('year').format('YYYY-MM'); //'2019-01';
                    this.form.month_end = moment().endOf('year').format('YYYY-MM');;
                }
                if(this.form.period === 'date') {
                    this.form.date_start = moment().format('YYYY-MM-DD');
                    this.form.date_end = moment().format('YYYY-MM-DD');
                }
                if(this.form.period === 'between_dates') {
                    this.form.date_start = moment().startOf('month').format('YYYY-MM-DD');
                    this.form.date_end = moment().endOf('month').format('YYYY-MM-DD');
                }
                return this.loadToPay();
            },

        }
    }
</script>

<!-- ######## FIN MIGRACIÓN MONEDA VENEZUELA ######## -->
