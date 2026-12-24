<template>
    <div>
        <div class="row">

            <div class="col-md-12 col-lg-12 col-xl-12 ">

                <div class="row mt-2">
                    <!-- Tipo de rango -->
                        <div class="col-lg-3 col-md-3" >
                            <div class="form-group">
                                <label class="control-label">Tipo de rango
                                </label>

                                <el-select v-model="form.date_range_type_id" filterable >
                                    <el-option v-for="option in date_range_types" :key="option.id" :value="option.id" :label="option.description"></el-option>
                                </el-select>

                            </div>
                        </div>
                    <!-- Fecha del -->
                        <div class="col-md-3">
                            <label class="control-label">Fecha del</label>
                            <el-date-picker v-model="form.date_start" type="date"
                                            @change="changeDisabledDates"
                                            value-format="yyyy-MM-dd" format="dd/MM/yyyy" :clearable="false"></el-date-picker>
                        </div>
                    <!-- Fecha al -->

                        <div class="col-md-3">
                            <label class="control-label">Fecha al</label>
                            <el-date-picker v-model="form.date_end" type="date"
                                            :picker-options="pickerOptionsDates"
                                            value-format="yyyy-MM-dd" format="dd/MM/yyyy" :clearable="false"></el-date-picker>
                        </div>
                    <!--  Estado - cuando NO ES reports/sales-consolidated -->

                        <template v-if="resource != 'reports/sales-consolidated'">
                            <div class="col-lg-3 col-md-3" >
                                <div class="form-group">
                                    <label class="control-label">Estado
                                    </label>

                                    <el-select v-model="form.order_state_type_id" filterable >
                                        <el-option v-for="option in order_state_types" :key="option.id" :value="option.id" :label="option.description"></el-option>
                                    </el-select>

                                </div>
                            </div>
                        </template>
                    <!--  Tipo documento - cuando ES reports/sales-consolidated -->

                    <template v-else>
                            <div class="col-lg-3 col-md-3" >
                                <div class="form-group">
                                    <label class="control-label">Tipo documento
                                    </label>
                                    <el-select v-model="form.document_type_id" multiple filterable clearable
                                               collapse-tags>
                                        <el-option v-for="option in document_types" :key="option.id" :value="option.id" :label="option.description"></el-option>
                                    </el-select>

                                </div>
                            </div>
                        </template>
                    <!-- Cliente -->

                        <div class="col-lg-6 col-md-6" >
                            <div class="form-group">
                                <label class="control-label">Cliente
                                </label>

                                <el-select v-model="form.person_id" filterable remote  popper-class="el-select-customers"  clearable
                                    placeholder="Nombre o número de documento"
                                    :remote-method="searchRemotePersons"
                                    :loading="loading_search"
                                    @change="changePersons">
                                    <el-option v-for="option in persons" :key="option.id" :value="option.id" :label="option.description"></el-option>
                                </el-select>

                            </div>
                        </div>

                    <!-- seleccion de vendedor si no hay datos para users -->
                    <template v-if="users.length < 1">

                        <div
                            class="col-lg-6 col-md-6">
                            <div class="form-group">
                                <label class="control-label">Vendedor
                                </label>

                                <!-- <el-select v-model="form.seller_id" filterable  popper-class="el-select-customers"  clearable
                                    placeholder="Nombre"
                                    @change="changeSellers">
                                    <el-option v-for="option in sellers" :key="option.id" :value="option.id" :label="option.name"></el-option>
                                </el-select> -->

                                <el-select v-model="form.sellers"
                                           clearable
                                           filterable
                                           multiple
                                           placeholder="Nombre"
                                           popper-class="el-select-customers"
                                           @change="changeSellers">
                                    <el-option v-for="option in sellers"
                                               :key="option.id"
                                               :label="option.name"
                                               :value="option.id"></el-option>
                                </el-select>
                            </div>
                        </div>
                    </template>
                    <!-- seleccion de creador/vendedor si hay datos para users -->
                    <template v-else>
                        <div class="col-md-2 form-group"
                        >
                            <label class="control-label">Tipo de usuario</label>
                            <el-select v-model="form.user_type"
                                       clearable
                                       @change="ChangedSalesnote">
                                <el-option key="CREADOR"
                                           label="Registrado por"
                                           value="CREADOR"></el-option>
                                <el-option key="VENDEDOR"
                                           label="Vendedor asignado"
                                           value="VENDEDOR"></el-option>
                            </el-select>
                        </div>
                        <!-- seleccion de usuarios -->
                        <div class="col-md-2 form-group"
                        >
                            <label class="control-label">
                                {{ form.user_type === 'CREADOR' ? 'Usuario' : 'Vendedor' }}</label>
                            <el-select v-model="form.user_id"
                                       filterable
                                       multiple
                                       clearable>
                                <el-option v-for="user in users"
                                           :key="user.id"
                                           :label="user.name"
                                           :value="user.id"></el-option>
                            </el-select>
                        </div>
                    </template>

                    <!-- Serie -->
                    <div class="col-lg-3 col-md-3" >
                        <div class="form-group">
                            <label class="control-label">Serie
                            </label>
                            <el-select v-model="form.series" filterable clearable>
                                <el-option v-for="option in series" :key="option.number" :value="option.number || '__without_series__'" :label="option.number || 'Sin serie'"></el-option>
                            </el-select>

                        </div>
                    </div>

                    <!-- Establecimiento -->
                    <div class="col-lg-3 col-md-3" >
                        <div class="form-group">
                            <label class="control-label">Sucursal
                            </label>
                            <el-select v-model="form.establishment_id" filterable clearable>
                                <el-option v-for="option in establishment_id" :key="option.id" :value="option.id" :label="option.description"></el-option>
                            </el-select>

                        </div>
                    </div>
                    <!-- Botones de accion -->

                    <div class="col-12 mt-3 d-flex flex-wrap align-items-center gap-2">
                        <el-button type="primary" @click.prevent="getRecordsByFilter" :loading="loading_submit" icon="el-icon-search">Buscar</el-button>
                        <span v-if="appliedQuery && hasUnappliedFilters">Pulsa Buscar para aplicar los cambios.</span>
                    </div>
                </div>
            </div>
            <div class="col-12 mt-3">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <el-radio-group size="small" :value="view" @input="changeView" :disabled="loading_submit || !!appliedQuery && hasUnappliedFilters" aria-label="Vista del reporte">
                        <el-radio-button label="products">Consolidado por producto</el-radio-button>
                        <el-radio-button label="detail">Detalle de ventas</el-radio-button>
                    </el-radio-group>
                    <div v-if="records.length && !loading_submit && !hasUnappliedFilters" class="d-flex flex-wrap gap-2">
                        <el-button size="small" type="success" icon="fa fa-file-excel" @click.prevent="clickDownload('excel')">Excel</el-button>
                        <el-button size="small" type="danger" icon="fa fa-file-pdf" @click.prevent="clickDownload('pdf')">PDF A4</el-button>
                        <template v-if="isProducts">
                            <el-button size="small" @click.prevent="clickDownload('ticket')">Ticket 58 mm</el-button>
                            <el-button size="small" @click.prevent="clickDownload('ticket80')">Ticket 80 mm</el-button>
                            <el-button size="small" @click.prevent="clickTotalByItem">Revisar para entrega</el-button>
                        </template>
                    </div>
                </div>
                <div v-if="period && !loading_submit" class="mt-3">
                    <div class="row g-2" aria-label="Indicadores del período">
                        <div class="col-12 col-sm-6 col-xl-3" v-for="(label, key) in indicators" :key="key">
                            <div class="border rounded p-3 h-100">
                                <div class="text-muted">{{ label }}</div>
                                <strong class="h5 mb-0">{{ key === 'product_count' ? period.product_count : 'Bs. ' + money(period.display[key]) }}</strong>
                            </div>
                        </div>
                    </div>
                    <p v-if="!records.length" class="mt-3">No se encontraron ventas para la consulta.</p>
                </div>
                <div v-if="records.length && !loading_submit" class="mt-3">
                    <small class="text-muted">Importes en bolívares (Bs.), salvo la columna de moneda original.</small>
                    <div class="table-responsive" :key="view">
                        <table class="table table-hover sales-table">
                            <thead><slot name="heading" :products="isProducts"></slot></thead>
                            <tbody>
                                <slot v-for="row in records" :row="row" :products="isProducts"></slot>
                            </tbody>
                        </table>
                    </div>
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-2">
                        <span>Total de esta página <strong>Bs. {{ money(totals_sale) }}</strong>
                            <span v-if="pageQuantity !== null"> · Cantidad neta {{ pageQuantity }}</span>
                        </span>
                        <el-pagination @current-change="getRecords" layout="total, prev, pager, next"
                            :total="pagination.total" :current-page="pagination.current_page" :page-size="pagination.per_page" />
                    </div>
                    <small v-if="isProducts" class="d-block mt-2 text-muted">
                        El precio promedio divide la venta neta sin IVA entre la cantidad neta. La participación usa el total de ventas del período.
                        El guion indica que el divisor es cero.
                    </small>
                    <small class="d-block text-muted">Los otros ajustes incluyen impuestos distintos del IVA y descuentan los anticipos aplicados.</small>
                </div>
            </div>
        </div>

        <totals-by-item-form
            :showDialog.sync="showDialog"
            :parameters="appliedQuery"
            :resource="'reports/sales-consolidated'"
        ></totals-by-item-form>
    </div>
</template>
<style>
.font-custom{
    font-size:15px !important
}
</style>
<script>

import moment from 'moment'
import queryString from 'query-string'
import TotalsByItemForm from './partials/totals_by_item.vue'

export default {
        components: {TotalsByItemForm},
        props: {
            resource: String,
        },
        data () {
            return {
                view: 'products',
                period: null,
                indicators: {product_count: 'Productos distintos', net_sale: 'Venta neta sin IVA', iva: 'IVA', total_sale: 'Total de ventas'},
                showDialog: false,
                loading_submit:false,
                persons: [],
                all_persons: [],
                loading_search:false,
                columns: [],
                records: [],
                date_range_types: [],
                document_types: [],
                order_state_types: [],
                sellers: [],
                users: [],
                series: [],
                pagination: {},
                search: {},
                totals_sale: "0",
                pageQuantity: null,
                establishment: null,
                establishment_id: null,
                appliedQuery: '',
                requestId: 0,
                form: {
                    user_type: null,
                    user_id: [],
                },
                pickerOptionsDates: {
                    disabledDate: (time) => {
                        time = moment(time).format('YYYY-MM-DD')
                        return this.form.date_start > time
                    }
                },

            }
        },
        computed: {
            isProducts() {
                return this.view === 'products'
            },
            hasUnappliedFilters() {
                return this.appliedQuery !== this.getQueryParameters()
            },
        },
        created() {
            this.initForm()
            this.$eventHub.$on('reloadData', this.getRecordsByFilter)
        },
        beforeDestroy() {
            this.$eventHub.$off('reloadData', this.getRecordsByFilter)
        },
        async mounted () {

            await this.$http.get(`/${this.resource}/filter`)
                .then(response => {
                    this.all_persons = response.data.persons
                    this.order_state_types = response.data.order_state_types
                    this.date_range_types = response.data.date_range_types
                    this.sellers = response.data.sellers
                    this.document_types = response.data.document_types
                    this.series = response.data.series
                    this.establishment_id = response.data.establishment_id
                        if(response.data.users !== undefined) {

                            this.users = response.data.users
                        }
                });


            this.filterPersons()
            this.form.type_person = 'customers'
        },
        methods: {
            money(value) {
                const [whole, fraction = ''] = String(value).split('.')
                return whole.replace(/\B(?=(\d{3})+(?!\d))/g, '.') + ',' + fraction.padEnd(2, '0')
            },
            changeView(view) {
                if (this.loading_submit || view === this.view || (this.appliedQuery && this.hasUnappliedFilters)) return
                this.view = view
                if (this.appliedQuery) return this.getRecords(1)
            },
            clickTotalByItem(){
                if (!this.hasUnappliedFilters && !this.loading_submit) this.showDialog = true
            },
            changeDisabledDates() {
                if (this.form.date_end < this.form.date_start) {
                    this.form.date_end = this.form.date_start
                }
                // this.loadAll();
            },
            changePersons(){
                // this.form.seller_id = null
                this.$eventHub.$emit('changeFilterColumn', 'person')
                // this.records = []
            },
            changeSellers(){
                this.$eventHub.$emit('changeFilterColumn', 'seller')
                // this.records = []
            },
            searchRemotePersons(input) {

                if (input.length > 0) {

                    this.loading_search = true
                    let parameters = `input=${input}`

                    this.form.type_person = 'customers'

                    this.$http.get(`/reports/data-table/persons/${this.form.type_person}?${parameters}`)
                            .then(response => {
                                this.persons = response.data.persons
                                this.loading_search = false

                                if(this.persons.length == 0){
                                    this.filterPersons()
                                }
                            })
                } else {
                    this.filterPersons()
                }

            },
            filterPersons() {
                this.persons = this.all_persons
            },
            async clickDownload(type) {
                if (this.hasUnappliedFilters || this.loading_submit) return
                const route = this.isProducts ? type + '-totals' : type
                const mode = this.isProducts ? 'Consolidado' : 'Detalle'
                const mimeTypes = {
                    excel: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    pdf: 'application/pdf',
                };
                const extensions = {
                    excel: 'xlsx',
                    pdf: 'pdf',
                };

                try {
                    const response = await this.$http.get(
                        `/${this.resource}/${route}?${this.appliedQuery}`,
                        { responseType: 'blob' }
                    );

                    if (response.data.type === 'application/json') {
                        const text = await response.data.text();
                        const data = JSON.parse(text);
                        this.$message.success(
                            data.message || 'El reporte se está procesando; revísalo en la bandeja de descargas.'
                        );
                        return;
                    }

                    const blob = new Blob([response.data], { type: mimeTypes[type] || response.data.type });
                    const url = window.URL.createObjectURL(blob);
                    const extension = extensions[type] || 'pdf';
                    const a = document.createElement('a');
                    a.href = url;
                    a.download = `${mode}_de_ventas_por_producto_${Date.now()}.${extension}`;
                    document.body.appendChild(a);
                    a.click();
                    a.remove();
                    setTimeout(() => window.URL.revokeObjectURL(url), 10000);
                } catch (error) {
                    console.log(error);
                    this.$message.error('Ocurrió un error al generar el reporte');
                }
            },
            initForm(){

                this.form = {
                    person_id: null,
                    document_type_id: [],
                    series: null,
                    establishment_id: null,
                    date_range_type_id: 'date_of_issue',
                    order_state_type_id: 'all_states',
                    type_person:null,
                    user_type: null,
                    user_id: [],
                    sellers:[],
                    date_start: moment().startOf('month').format('YYYY-MM-DD'),
                    date_end: moment().endOf('month').format('YYYY-MM-DD'),
                }

            },
            getRecordsByFilter() {
                this.appliedQuery = this.getQueryParameters()
                return this.getRecords(1)
            },
            async getRecords(page = this.pagination.current_page || 1) {
                if (!this.appliedQuery) return this.getRecordsByFilter()
                const id = ++this.requestId
                this.loading_submit = true
                try {
                    const {data} = await this.$http.get(`/${this.resource}/records?${this.appliedQuery}&view=${this.view}&page=${page}`)
                    if (id !== this.requestId) return
                    this.records = data.data
                    this.period = data.period
                    this.totals_sale = data.page_total
                    this.pageQuantity = data.summary && !data.summary.mixed_units ? data.summary.quantity : null
                    this.pagination = data.meta
                } catch (error) {
                    if (id !== this.requestId) return
                    this.records = []
                    this.pagination = {}
                    this.period = null
                    this.$message.error(error.response?.data?.message || 'No se pudo consultar el consolidado.')
                } finally {
                    if (id === this.requestId) this.loading_submit = false
                }
            },
            getQueryParameters() {
                const {sellers, user_id, user_type, document_type_id, ...filters} = this.form
                return queryString.stringify({
                    ...filters,
                    user_type: user_type || 'VENDEDOR',
                    user_id: JSON.stringify(user_id.length ? user_id : sellers),
                    document_type_id: JSON.stringify(document_type_id),
                })
            },

            ChangedSalesnote(){
                this.form.user_id = [];
                this.$eventHub.$emit('changeFilterColumn', 'seller')
            },

        }
    }
</script>
