<!-- ######## INICIO MIGRACIÓN MONEDA VENEZUELA ######## -->
<template>
    <div>
        <div class="row ">

            <div class="col-md-12 col-lg-12 col-xl-12 filter-container">
                <div class="btn-filter-content">
                    <el-button
                        type="secondary"
                        class="btn-show-filter mb-2"
                        :class="{ shift: isVisible }"
                        @click="toggleInformation"
                    >
                        {{ isVisible ? "Ocultar filtros" : "Mostrar filtros" }}
                    </el-button>
                </div>
                <div v-if="applyFilter && isVisible"
                     class="row mx-0">
                    <div class="col-12 pb-3">Filtrar por:</div>
                    <div class="col-lg-2 col-md-4 col-sm-12 pb-2">
                        <div class="d-flex">
                            <el-select v-model="search.column"
                                       placeholder="Filtrar por"
                                       @change="changeColumn">
                                <el-option v-for="(label, key) in columns"
                                           :key="key"
                                           :label="label"
                                           :value="key"></el-option>
                            </el-select>
                        </div>
                    </div>
                    <div class="col-lg-3 col-md-4 col-sm-12 pb-2">
                        <template v-if="search.column=='date_of_issue'">
                            <el-date-picker
                                v-model="search.value"
                                placeholder="Buscar"
                                style="width: 100%;"
                                type="date"
                                value-format="yyyy-MM-dd">
                            </el-date-picker>
                        </template>
                        <template v-else>
                            <el-input v-model="search.value"
                                      :placeholder="searchPlaceholder"
                                      style="width: 100%;">
                            </el-input>
                        </template>
                    </div>
                    <div class="col-lg-2 col-md-3 form-group">
                        <el-select v-model="search.order_status"
                                   clearable
                                   placeholder="Estado de pago">
                            <el-option value="paid" label="Pagado"></el-option>
                            <el-option value="pending" label="Pendiente"></el-option>
                            <el-option value="rejected" label="Rechazado"></el-option>
                            <el-option value="expired" label="Expirado"></el-option>
                            <el-option value="canceled" label="Cancelado"></el-option>
                        </el-select>
                    </div>
                    <!--
                    <div class="col-lg-2 col-md-2 form-group">
                        <el-input v-model="search.purchase_order"
                                  clearable
                                  placeholder="Orden de compra"></el-input>
                    </div>
                    -->
                    <div class="col-lg-1 col-md-2 form-group">
                        <el-button class="w-100"
                                   type="primary"
                                   @click="getRequestData">
                            <i class="fa fa-search"></i>
                        </el-button>
                    </div>
                </div>

            </div>


            <div class="col-md-12 position-relative">
                <div class="scroll-shadow shadow-left" v-show="showLeftShadow"></div>
                <div class="scroll-shadow shadow-right" v-show="showRightShadow"></div>
                <div class="table-responsive" ref="scrollContainer">
                    <table class="table">
                        <thead>
                        <slot name="heading"></slot>
                        </thead>
                        <tbody>
                        <slot v-for="(row, index) in records"
                              :index="customIndex(index)"
                              :row="row"></slot>
                        </tbody>
                    </table>

                    <div class="mb-3 text-muted">
                        Los importes de las órdenes no se suman porque cada orden no conserva su moneda.
                    </div>

                    <div>
                        <el-pagination
                            :current-page.sync="pagination.current_page"
                            :page-size="pagination.per_page"
                            :total="pagination.total"
                            layout="total, prev, pager, next"
                            @current-change="getRecords">
                        </el-pagination>
                    </div>
                </div>
            </div>
        </div>

    </div>
</template>


<script>

import moment from 'moment'
import queryString from 'query-string'

export default {
    props: {
        resource: String,
        extraquery: {
            type: Object,
            default: {},
            required: false
        },
        applyFilter: {
            type: Boolean,
            default: true,
            required: false
        }
    },
    data() {
        return {
            search: {
                column: null,
                value: null,
                order_status: null
            },
            columns: [],
            records: [],
            pagination: {},
            isVisible: false,
            showLeftShadow: false,
            showRightShadow: false,
        }
    },
    computed: {
        searchPlaceholder() {
            const label = this.columns[this.search.column]
            return label ? `Buscar ${label.toLowerCase()}` : 'Buscar'
        }
    },
    created() {
        this.$eventHub.$on('reloadData', () => {
            this.getRecords()
        })
    },
    async mounted() {
        const response = await this.$http.get('/full-suscription/receipts/columns')
        this.columns = response.data || {}
        this.search.column = Object.keys(this.columns)[0] || null
        await this.getRecords()

        this.$nextTick(() => {
            const el = this.$refs.scrollContainer;
            if (el) {
                el.addEventListener('scroll', this.checkScrollShadows);
                this.checkScrollShadows();
            }
        });
    },
    methods: {
        checkScrollShadows() {
            const el = this.$refs.scrollContainer;
            if (!el) return;

            const scrollLeft = el.scrollLeft;
            const scrollRight = el.scrollWidth - el.clientWidth - scrollLeft;

            this.showLeftShadow = scrollLeft > 1;
            this.showRightShadow = scrollRight > 1;
        },
        toggleInformation() {
            this.isVisible = !this.isVisible;
        },
        customIndex(index) {
            return (this.pagination.per_page * (this.pagination.current_page - 1)) + index + 1
        },
        getRecords() {
            return this.$http.get(`/full-suscription/receipts/records?${this.getQueryParameters()}`).then((response) => {
                this.records = response.data.data
                this.pagination = response.data.meta
                this.pagination.per_page = parseInt(response.data.meta.per_page)
            });
        },
        getQueryParameters() {
            return queryString.stringify({
                page: this.pagination.current_page,
                limit: this.limit,
                ...this.search,
                ...this.extraquery
            })
        },
        async changeClearInput() {
            this.search.value = ''
            this.pagination.current_page = 1
            await this.getRecords()

        },
        changeColumn() {
            this.search.value = null
            this.pagination.current_page = 1
        },
        async getRequestData() {
            this.pagination.current_page = 1
            await this.getRecords()
        }
    }
}
</script>

<!-- ######## FIN MIGRACIÓN MONEDA VENEZUELA ######## -->
