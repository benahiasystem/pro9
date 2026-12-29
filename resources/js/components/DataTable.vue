<template>
    <div v-loading="loading_submit">
        <div class="row ">
            <div class="filter-container"
            :class="{
              'col-md-12 col-lg-12 col-xl-12': !fromEcommerce && !fromRestaurant,
              'col-md-6 col-lg-6 col-xl-6': fromEcommerce || fromRestaurant
            }">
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
                <div class="row filter-content m-0" v-if="applyFilter && isVisible">
                    <div class="col-sm-12 pb-2"
                    :class="{
                      'col-lg-4 col-md-4': !fromEcommerce && !fromRestaurant,
                      'col-md-6 col-lg-6': fromEcommerce || fromRestaurant
                    }">
                        <div class="d-flex">
                            <div class="d-flex align-items-center me-2 text-nowrap">
                                Filtrar por:
                            </div>
                            <el-select
                                v-model="search.column"
                                placeholder="Select"
                                @change="changeClearInput"
                            >
                                <el-option
                                    v-for="(label, key) in columns"
                                    :key="key"
                                    :value="key"
                                    :label="label"
                                ></el-option>
                            </el-select>
                        </div>
                    </div>
                    <div class="col-sm-12 pb-2"
                    :class="{
                      'col-lg-3 col-md-3': !fromEcommerce && !fromRestaurant,
                      'col-md-5 col-lg-5': fromEcommerce || fromRestaurant
                    }">
                        <template
                            v-if="
                                search.column === 'date_of_issue' ||
                                search.column === 'date_of_due' ||
                                search.column === 'date_of_payment' ||
                                search.column === 'delivery_date'
                            "
                        >
                            <el-date-picker
                                v-model="search.value"
                                type="date"
                                style="width: 100%;"
                                placeholder="Buscar"
                                value-format="yyyy-MM-dd"
                                @change="getRecords"
                            >
                            </el-date-picker>
                        </template>
                        <template v-else>
                            <el-input
                                placeholder="Buscar"
                                v-model="search.value"
                                style="width: 100%;"
                                prefix-icon="el-icon-search"
                                @input="getRecords"
                            >
                            </el-input>
                        </template>
                    </div>
                    <div
                        v-if="showProductFilter"
                        class="col-lg-4 col-md-5 col-sm-12 pb-2 d-flex align-items-center justify-content-lg-end ms-auto"
                    >
                        <div class="datatable-product-filter">
                            <span class="datatable-filter-label" :title="filterLabel">{{ filterLabel }}</span>
                            <el-select
                                class="datatable-filter-select"
                                v-model="showDisabledValue"
                                :placeholder="filterPlaceholder"
                                size="small"
                                @change="handleShowDisabledChange"
                            >
                                <el-option label="Todos" value="all"></el-option>
                                <el-option :label="filterEnabledLabel" value="enabled"></el-option>
                                <el-option :label="filterDisabledLabel" value="disabled"></el-option>
                            </el-select>
                        </div>
                    </div>
                    <div v-if="showStockFilter" class="col-lg-3 col-md-3 col-sm-12 pb-2 d-flex">
                        <div class="d-flex align-items-center me-2 text-nowrap">
                            Stock:
                        </div>
                        <el-select
                          v-model="stock_filter"
                          size="small"
                          @change="handleStockChange"
                          placeholder="Seleccionar"
                          style="width: 100%"
                        >
                          <el-option label="Todos" value="all"></el-option>
                          <el-option label="Stock > 0" value="positive"></el-option>
                          <el-option label="Stock < 0" value="negative"></el-option>
                          <el-option label="Stock = 0" value="zero"></el-option>
                          <el-option label="0 < Stock <= Stock min" value="min_alert"></el-option>
                          <el-option label="Stock > Stock min" value="safe"></el-option>
                        </el-select>
                    </div>
                    <div v-if="showStatusFilter" class="col-lg-3 col-md-3 col-sm-12 pb-2 d-flex">
                        <div class="d-flex align-items-center me-2 text-nowrap">
                            Estado:
                        </div>
                        <el-select
                            v-model="status_order_filter"
                            size="small"
                            clearable
                            @change="handleStatusOrderChange"
                            placeholder="Todos"
                            style="width: 100%"
                        >
                            <el-option
                                v-for="item in statusOptions"
                                :key="item.id"
                                :label="item.description"
                                :value="item.id"
                            ></el-option>
                        </el-select>
                    </div>
                    <div v-if="showWarehouseFilter" class="col-lg-3 col-md-3 col-sm-12 pb-2 d-flex ms-auto">
                        <div class="d-flex align-items-center me-2 text-nowrap">
                            Almacén:
                        </div>
                        <el-select
                          v-model="warehouse_id"
                          size="small"
                          @change="handleWarehouseChange"
                          placeholder="Seleccionar"
                        >
                          <el-option label="Todos" value="all"></el-option>
                          <el-option
                            v-for="warehouse in warehouses"
                            :key="warehouse.id"
                            :label="warehouse.description"
                            :value="warehouse.id"
                          ></el-option>
                        </el-select>
                    </div>
                </div>
            </div>
            <div class="col-md-6 col-lg-6 col-xl-6">
                <div class="row mx-0" v-if="fromRestaurant||fromEcommerce">
                    <div class="col-lg-12 col-md-12 col-sm-12 pb-2 d-flex flex-wrap justify-content-end align-items-center">
                        <div class="d-flex col-12 col-md-6 mb-2 mb-md-0 px-0" v-if="fromRestaurant||fromEcommerce">
                            <div class="my-auto w-100 text-end">
                                <button  @click="methodVisibleAllProduct" class="btn btn-custom btn-sm" title="Mostrar todos los productos">
                                    <span class="d-inline d-lg-none">Mostrar todos</span>
                                    <span class="d-none d-lg-inline">Mostrar todos los productos</span>
                                    <el-tooltip
                                        class="item"
                                        content="Solo se mostrarán productos con código interno registrado. Esta opción aplica para el canal actual."
                                        effect="dark"
                                        placement="top-start"
                                    >
                                        <i class="fa fa-info-circle ms-1"></i>
                                    </el-tooltip>
                                </button>
                            </div>
                        </div>

                        <div class="d-flex col-12 col-md-6 ps-0 ps-md-2 pe-0">
                            <el-select
                                class="pe-0"
                                v-model="search.list_value"
                                placeholder="Select"
                                @change="handleListValueChange"
                            >
                                <el-option
                                    v-for="(label, key) in list_columns"
                                    :key="key"
                                    :value="key"
                                    :label="label"
                                ></el-option>
                            </el-select>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-12 position-relative">
                <div class="scroll-shadow shadow-left" v-show="showLeftShadow"></div>
                <div class="scroll-shadow shadow-right" v-show="showRightShadow"></div>

                <div class="table-responsive table-responsive-new" ref="scrollContainer">
                    <table class="table">
                        <thead>
                            <slot name="heading" :sort="handleSort" :showRestaurantStock="showRestaurantStock"></slot>
                        </thead>
                        <tbody>
                            <!-- FILAS DE DATOS -->
                            <slot
                                v-for="(row, index) in records"
                                :row="row"
                                :index="customIndex(index)"
                                :showRestaurantStock="showRestaurantStock"
                            ></slot>
                            <tr v-if="records.length === 0">
                                <td colspan="100" style="border: none; padding: 0;">
                                    <empty-state />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                
                    <!-- PAGINACIÓN (solo si hay datos) -->
                    <div v-if="records.length > 0">
                        <el-pagination
                            @current-change="getRecords"
                            layout="total, prev, pager, next"
                            :total="pagination.total"
                            :current-page.sync="pagination.current_page"
                            :page-size="pagination.per_page"
                        >
                        </el-pagination>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
<style>
.btn-show-filter {
    display: block !important;
}
.button-truncate, .list-products-container {
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
  display: inline-block;
  text-align: left;
}
.btn-show-filter.shift {
    display: block !important;
}

.datatable-product-filter {
    display: flex;
    align-items: center;
    justify-content: end;
    gap: 8px;
    width: 100%;
}

.datatable-filter-label {
    display: inline-block;
    max-width: 140px;
    overflow: hidden;
    white-space: nowrap;
    text-overflow: ellipsis;
}

.datatable-filter-select {
    width: 100%;
    max-width: 220px;
}

.btn-show-all-products__info {
    position: absolute;
    right: 16px;
    top: 50%;
    transform: translateY(-50%);
    color: #fff;
}
</style>
<script>
import queryString from "query-string";

export default {
    props: {
        productType: {
            type: String,
            required: false,
            default: ''
        },
        resource: String,
        applyFilter: {
            type: Boolean,
            default: true,
            required: false
        },
        pharmacy: Boolean,
        restaurant: Boolean,
        ecommerce: Boolean,
        sortField: {
            type: String,
            default: 'id'
        },
        sortDirection: {
            type: String,
            default: 'desc'
        },
        showProductFilter: {
            type: Boolean,
            default: false,
            required: false
        },
        filterLabel: {
            type: String,
            default: 'Listar productos',
            required: false
        },
        filterPlaceholder: {
            type: String,
            default: 'Filtrar productos',
            required: false
        },
        filterEnabledLabel: {
            type: String,
            default: 'Habilitados',
            required: false
        },
        filterDisabledLabel: {
            type: String,
            default: 'Inhabilitados',
            required: false
        },
        customListColumns: {
            type: Object,
            required: false,
            default: null
        },
        extraFilters: {
            type: Object,
            default: () => ({})
        },
        statusOptions: {
            type: Array,
            default: () => []
        }
    },
    data() {
        return {
            search: {
                column: null,
                value: null,
                list_value: 'all',
            },
            stock_filter: 'all',
            columns: [],
            records: [],
            pagination: {},
            isVisible: false,
            loading_submit: false,
            fromPharmacy: false,
            fromRestaurant: false,
            fromEcommerce: false,
            list_columns: {
                all:'Todos',
                visible:'Visibles',
                hidden:'Ocultos'
            },
            currentSort: {
                field: this.sortField,
                direction: this.sortDirection
            },
            showLeftShadow: false,
            showRightShadow: false,
            showDisabledValue: 'all',
            warehouse_id: 'all',
            warehouses: [],
            status_order_filter: null,
        };
    },
    computed: {
        showRestaurantStock() {
            return this.search.list_value === 'with_supplies';
        },
        showWarehouseFilter() {
            return this.resource === 'inventory' && window.location.pathname === '/inventory';
        },
        showStockFilter() {
            return this.resource === 'inventory' && window.location.pathname === '/inventory';
        },
        showStatusFilter() {
            return this.resource === 'orders';
        }
    },
    created() {
        if(this.pharmacy !== undefined && this.pharmacy === true){
            this.fromPharmacy = true;
        }
        if(this.ecommerce !== undefined && this.ecommerce === true){
            this.fromEcommerce = true;
        }
        if(this.restaurant !== undefined && this.restaurant === true){
            this.fromRestaurant = true;
        }

        // Si se proporcionan columnas personalizadas, usarlas
        if (this.customListColumns) {
            this.list_columns = this.customListColumns;
        }

        const storedShowDisabled = localStorage.getItem(this.getShowDisabledStorageKey());
        if (['all', 'enabled', 'disabled'].includes(storedShowDisabled)) {
            this.showDisabledValue = storedShowDisabled;
        }

        const storedListValue = localStorage.getItem(this.getListValueStorageKey());
        if (storedListValue && Object.prototype.hasOwnProperty.call(this.list_columns, storedListValue)) {
            this.search.list_value = storedListValue;
        }

        this.$eventHub.$on("reloadData", () => {
            // mounted() ya consulta los registros al terminar de cargar las columnas.
            if (this.search.column === null) return;
            this.getRecords();
        });
        this.$root.$refs.DataTable = this;
    },
    async mounted() {
        let column_resource = _.split(this.resource, "/");
        await this.$http
            .get(`/${_.head(column_resource)}/columns`)
            .then(response => {
                this.columns = response.data;
                this.search.column = _.head(Object.keys(this.columns));
            });
        
        // Cargar almacenes si debe mostrar el filtro de almacén
        if (this.resource === 'inventory' && window.location.pathname === '/inventory') {
            await this.loadWarehouses();
        }
        
        await this.getRecords();

        this.$nextTick(() => {
            const el = this.$refs.scrollContainer;
            if (el) {
                el.addEventListener('scroll', this.checkScrollShadows);
                this.checkScrollShadows();
            }
        });
    },
    methods: {
                handleListValueChange() {
                        localStorage.setItem(this.getListValueStorageKey(), this.search.list_value);
                        this.getRecords();
                },
        handleShowDisabledChange() {
          localStorage.setItem(this.getShowDisabledStorageKey(), this.showDisabledValue);
          this.getRecords();
        },
        getShowDisabledStorageKey() {
            // Key única por recurso/tipo para evitar colisiones entre pantallas
            const resourceKey = this.resource || 'resource';
            const typeKey = this.productType || 'type';
            return `datatable_show_disabled:${resourceKey}:${typeKey}`;
        },
        getListValueStorageKey() {
            const resourceKey = this.resource || 'resource';
            const typeKey = this.productType || 'type';
            return `datatable_list_value:${resourceKey}:${typeKey}`;
        },
        async loadWarehouses() {
            try {
                const response = await this.$http.get('/inventory/tables');
                if (response.data && response.data.warehouses) {
                    this.warehouses = response.data.warehouses;
                }
            } catch (error) {
                console.error('Error al cargar almacenes:', error);
            }
        },
        handleWarehouseChange() {
            this.getRecords();
        },
        handleStockChange() {
            this.getRecords();
        },
        handleStatusOrderChange() {
            this.getRecords();
        },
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
            return (
                this.pagination.per_page * (this.pagination.current_page - 1) +
                index +
                1
            );
        },
        getRecords() {
            this.loading_submit = true;
            return this.$http
                .get(`/${this.resource}/records?${this.getQueryParameters()}`)
                .then(response => {
                    this.records = response.data.data;
                    if (this.fromEcommerce) {
                        this.records =  response.data.data.filter(r => !r.parent_item_id)
                    }

                    this.pagination = response.data.meta;
                    this.pagination.per_page = parseInt(
                        response.data.meta.per_page
                    );

                    this.$emit('records-changed', this.records);
                })
                .catch(error => {})
                .then(() => {
                    this.loading_submit = false;
                });
        },
        getQueryParameters() {
            if (this.productType == 'SERV') {
                this.search.type = 'SERV';
            }
            if (this.productType == 'PRODUCTS') {
                this.search.type = this.productType;
            }
            return queryString.stringify({
                page: this.pagination.current_page,
                limit: this.limit,
                isPharmacy:this.fromPharmacy,
                isRestaurant:this.fromRestaurant,
                isEcommerce:this.fromEcommerce,
                sort_field: this.currentSort.field,
                sort_direction: this.currentSort.direction,
                show_disabled: this.showDisabledValue,
                warehouse_id: this.warehouse_id,
                stock_filter: this.stock_filter,
                ...this.extraFilters,
                status_order_id: this.status_order_filter || undefined,
                ...this.search
            });
        },
        changeClearInput() {
            this.search.value = "";
            this.getRecords();
        },
        getSearch() {
            return this.search;
        },
        async methodVisibleAllProduct() {
            let response = await this.$http.post(`/${this.resource}/visibleMassive`,{
                resource: this.fromRestaurant ? 'restaurant' : 'ecommerce',
            });
            console.log(response);

            if (response.status === 200) {
                this.$message.success(response.data.message);
                this.getRecords()
            } else {
                this.$message.error(response.data.message);

            }
        },
        handleSort(field) {
            if (this.currentSort.field === field) {
                if (this.currentSort.direction === 'asc') {
                    this.currentSort.direction = 'desc';
                } else if (this.currentSort.direction === 'desc' && field === 'description') {
                    this.currentSort.field = 'id';
                    this.currentSort.direction = 'desc';
                } else {
                    this.currentSort.direction = 'asc';
                }
            } else {
                this.currentSort.field = field;
                this.currentSort.direction = 'asc';
            }

            this.$emit('sort-change', this.currentSort);
            this.getRecords();
        }
    },
    watch: {
        // Si el componente cambia de resource/tipo, recargar preferencia
        resource() {
            const storedShowDisabled = localStorage.getItem(this.getShowDisabledStorageKey());
            this.showDisabledValue = ['all', 'enabled', 'disabled'].includes(storedShowDisabled)
                ? storedShowDisabled
                : 'all';

            const storedListValue = localStorage.getItem(this.getListValueStorageKey());
            this.search.list_value = (storedListValue && Object.prototype.hasOwnProperty.call(this.list_columns, storedListValue))
                ? storedListValue
                : 'all';
        },
        productType() {
            const storedShowDisabled = localStorage.getItem(this.getShowDisabledStorageKey());
            this.showDisabledValue = ['all', 'enabled', 'disabled'].includes(storedShowDisabled)
                ? storedShowDisabled
                : 'all';

            const storedListValue = localStorage.getItem(this.getListValueStorageKey());
            this.search.list_value = (storedListValue && Object.prototype.hasOwnProperty.call(this.list_columns, storedListValue))
                ? storedListValue
                : 'all';
        },
        showDisabled(newVal) {
            if (newVal) {
              this.getRecords();
            }
        },
        sortField(newVal) {
            this.currentSort.field = newVal;
        },
        sortDirection(newVal) {
            this.currentSort.direction = newVal;
        },
        extraFilters: {
            handler() {
                this.getRecords();
            },
            deep: true
        }
    }
};
</script>