<template>
    <div class="item_sets">
        <div class="page-header pe-0">
            <h2><a href="/item-sets">
                <svg  xmlns="http://www.w3.org/2000/svg" style="margin-top: -5px;"  width="24"  height="24"  viewBox="0 0 24 24"  fill="none"  stroke="currentColor"  stroke-width="2"  stroke-linecap="round"  stroke-linejoin="round"  class="icon icon-tabler icons-tabler-outline icon-tabler-category-2"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M14 4h6v6h-6z" /><path d="M4 14h6v6h-6z" /><path d="M17 17m-3 0a3 3 0 1 0 6 0a3 3 0 1 0 -6 0" /><path d="M7 7m-3 0a3 3 0 1 0 6 0a3 3 0 1 0 -6 0" /></svg>
            </a></h2>
            <ol class="breadcrumbs">
                <li class="active"><span>Productos</span></li>
                <li><span class="text-muted">Productos compuestos</span></li>
            </ol>
            <div class="right-wrapper pull-right">
                <div class="btn-group flex-wrap">
                    <div class="dropdown d-inline">
                        <button type="button" 
                                class="btn btn-custom btn-sm mt-2 me-2 dropdown-toggle"
                                data-bs-toggle="dropdown" aria-expanded="false">
                            <i class="fa fa-upload"></i> Importar
                        </button>
                        <ul class="dropdown-menu">
                            <li>
                                <a class="dropdown-item text-1" href="#" @click.prevent="clickImportSet()">
                                    1. Productos compuestos
                                </a>
                            </li>
                            <li>
                                <a class="dropdown-item text-1" href="#" @click.prevent="clickImportSetIndividual()">
                                    2. Detalle productos compuestos
                                </a>
                            </li>
                        </ul>
                    </div>
                </div>
                <template
                >
                    <!-- <button type="button" class="btn btn-custom btn-sm  mt-2 me-2" @click.prevent="clickImport()"><i class="fa fa-upload"></i> Importar</button> -->
                    <button
                        type="button"
                        class="btn btn-custom btn-sm  mt-2 me-2"
                        @click.prevent="clickCreate()"
                        v-if="can_add_new_product"
                    >
                        <i class="fa fa-plus-circle"></i> Nuevo
                    </button>
                </template>
            </div>
        </div>
        <div class="card tab-content-default row-new mb-0">
            <div v-if="$slots['table-heading']" class="card-header bg-info">
                <h3 class="my-0"><slot name="table-heading"></slot></h3>
            </div>
            <div class="data-table-visible-columns">
                <el-dropdown :hide-on-click="false">
                    <el-button type="secondary">
                        Mostrar columnas<i class="el-icon-arrow-down el-icon--right"></i>
                    </el-button>
                    <el-dropdown-menu slot="dropdown">
                        <el-dropdown-item v-for="(column, index) in columnsComputed" :key="index">
                            <el-checkbox
                                v-if="column.title !== undefined && column.visible !== undefined"
                                v-model="column.visible" @change="saveColumnVisibility"
                            >{{ column.title }}
                            </el-checkbox>
                        </el-dropdown-item>
                    </el-dropdown-menu>
                </el-dropdown>
            </div>
            <div class="card-body">
                <data-table :resource="resource">
                    <tr slot="heading" width="100%">
                        <!-- <th>#</th> -->
                        <th class="text-end" style="width: 89px;">Cód. Interno</th>
                        <th>Unidad</th>
                        <th>Nombre</th>
                        <th v-if="columns.description.visible">Descripción</th>
                        <th v-if="columns.model.visible">Modelo</th>
                        <!-- <th v-if="columns.brand.visible">Marca</th>  -->
                        <!-- ########## INICIO CAMBIO NELSON: RETIRO CÓDIGO SUNAT -->
                        <!-- Encabezado fiscal item_code retirado del listado de packs. -->
                        <!-- ######### FIN CAMBIO NELSON: RETIRO CÓDIGO SUNAT -->
                        <!-- <th  class="text-start">Stock</th> -->
                        <th class="text-end">P.Unitario (Venta)</th>
                        <!-- ########## INICIO CAMBIO IGV A IVA -->
                        <th class="text-start">Tiene IVA</th>
                        <!-- ######### FIN CAMBIO IGV A IVA -->
                        <th class="text-end">Acciones</th>
                    <tr>
                    <tr
                        slot-scope="{ index, row }"
                        :class="{ disable_color: !row.active }"
                    >
                        <!-- <td>{{ index }}</td> -->
                        <td class="text-end">{{ row.internal_id }}</td>
                        <td>{{ row.unit_type_id }}</td>
                        <td>
                            <span
                                class="customer-link"
                                role="button"
                                tabindex="0"
                                @click="clickDetail(row)"
                                @keyup.enter.prevent="clickDetail(row)"
                            >
                                {{ row.description }}
                            </span>
                        </td>
                        <td v-if="columns.description.visible">{{ row.name }}</td>
                        <td v-if="columns.model.visible">{{ row.model }}</td>
                        <!-- ########## INICIO CAMBIO NELSON: RETIRO CÓDIGO SUNAT -->
                        <!-- Celda fiscal item_code retirada para mantener alineado el listado. -->
                        <!-- ######### FIN CAMBIO NELSON: RETIRO CÓDIGO SUNAT -->
                        <!-- <td>
                            <template v-if="typeUser=='seller' && row.unit_type_id !='SERV'">{{ row.stock }}</template>
                            <template v-else-if="typeUser!='seller'&& row.unit_type_id !='SERV'">
                                <button type="button" class="btn waves-effect waves-light btn-xs btn-info" @click.prevent="clickWarehouseDetail(row.warehouses)"><i class="fa fa-search"></i></button>
                            </template>
                        </td> -->
                        <td class="text-end">{{ displayUnitPrice(row, 'sale_unit_price') }}</td>
                        <td class="text-start">{{ row.has_igv_description }}</td>
                        <td class="text-end">
                            <button
                                type="button"
                                class="btn btn-xs btn-secondary btn-shad me-1"
                                title="Ver detalle"
                                @click.prevent="clickDetail(row)"
                            >
                                <i class="fa fa-search"></i>
                            </button>
                            <template v-if="typeUser === 'admin'">
                                <button type="button" class="btn btn-xs btn-primary btn-shad me-1" title="Historial"
                                        @click.prevent="clickHistory(row.id)">
                                    <i class="fa fa-history"></i>
                                </button>
                                <button type="button" class="btn btn-xs btn-info btn-shad me-1" title="Editar"
                                        @click.prevent="clickCreate(row.id)">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-edit"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M7 7h-1a2 2 0 0 0 -2 2v9a2 2 0 0 0 2 2h9a2 2 0 0 0 2 -2v-1" /><path d="M20.385 6.585a2.1 2.1 0 0 0 -2.97 -2.97l-8.415 8.385v3h3l8.385 -8.415" /><path d="M16 5l3 3" /></svg>
                                </button>
                                <button type="button" class="btn btn-xs btn-danger btn-shad" title="Eliminar"
                                        @click.prevent="clickDelete(row.id)">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-trash"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M4 7l16 0" /><path d="M10 11l0 6" /><path d="M14 11l0 6" /><path d="M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2 -2l1 -12" /><path d="M9 7v-3a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v3" /></svg>
                                </button>
                                <button
                                    v-if="row.active"
                                    class="btn btn-xs btn-danger btn-shad"
                                    title="Inhabilitar"
                                    @click.prevent="clickDisable(row.id)"
                                >
                                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                    <circle cx="12" cy="12" r="9"/>
                                    <line x1="5" y1="5" x2="19" y2="19"/>
                                    </svg>
                                </button>
                                <button
                                    v-else
                                    class="btn btn-xs btn-primary btn-shad"
                                    title="Habilitar"
                                    @click.prevent="clickEnable(row.id)"
                                >
                                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="currentColor" viewBox="0 0 16 16">
                                    <path d="M16 8A8 8 0 1 1 0 8a8 8 0 0 1 16 0zM6.97 11.03l5-5-1.414-1.414L6.97 8.202 5.354 6.586 3.94 8l3.03 3.03z"/>
                                    </svg>
                                </button>
                            </template>
                        </td>
                    </tr>
                </data-table>
            </div>

            <items-form :showDialog.sync="showDialog"
                        :recordId="recordId"></items-form>

            <items-import :showDialog.sync="showImportSetDialog"></items-import>

            <items-import-set-individual :showDialog.sync="showImportSetIndividualDialog"></items-import-set-individual>

            <warehouses-detail
                :showDialog.sync="showWarehousesDetail"
                :warehouses="warehousesDetail">
            </warehouses-detail>

            <items-history
                :showDialog.sync="showDialogHistory"
                :recordId="historyRecordId">
            </items-history>

            <item-set-detail-drawer
                :showDrawer.sync="showDetailDrawer"
                :recordId="detailRecordId"
                :initialRow.sync="detailInitialRow"
                :resource="resource"
                :typeUser="typeUser"
                @edit="openEditFromDrawer"
            ></item-set-detail-drawer>

        </div>
    </div>
</template>
<style scoped>
.item-set-name-link {
    color: inherit;
    cursor: pointer;
    font-weight: inherit;
    text-decoration: underline;
}

.item-set-name-link:hover,
.item-set-name-link:focus {
    color: inherit;
    font-weight: inherit;
    text-decoration: underline;
    outline: none;
}
</style>
<script>

import ItemsForm from './form.vue'
import WarehousesDetail from './partials/warehouses.vue'
import ItemsImport from './import.vue'
import DataTable from '../../../components/DataTable.vue'
import {deletable} from '../../../mixins/deletable'
import ItemsImportSetIndividual from './partials/import_set_individual.vue'
import ItemsHistory from "@viewsModuleItem/items/history.vue";
import ItemSetDetailDrawer from './partials/detail-drawer.vue'
import {mapActions, mapState} from "vuex/dist/vuex.mjs";

export default {
    props: [
        'configuration',
        'typeUser',
    ],
    mixins: [deletable],
    components: {
        ItemsForm,
        ItemsImport,
        DataTable,
        WarehousesDetail,
        ItemsImportSetIndividual,
        ItemsHistory,
        ItemSetDetailDrawer,
    },
    computed: {
        ...mapState([
            'config',
        ]),
        columnsComputed: function () {
            return this.columns;
        }
    },
    data() {
        return {
            can_add_new_product: false,
            showDialog: false,
            showImportSetDialog: false,
            showImportSetIndividualDialog: false,
            showWarehousesDetail: false,
            showDialogHistory: false,
            historyRecordId: null,
            showDetailDrawer: false,
            detailRecordId: null,
            detailInitialRow: null,
            resource: 'item-sets',
            recordId: null,
            warehousesDetail: [],
            // config: {},
            columns: {
                description: {
                    title: 'Descripción',
                    visible: true
                },
                // ########## INICIO CAMBIO NELSON: RETIRO CÓDIGO SUNAT
                // La columna fiscal item_code ya no se ofrece en el selector de packs.
                // ######### FIN CAMBIO NELSON: RETIRO CÓDIGO SUNAT
                /*
                purchase_unit_price: {
                    title: 'P.Unitario (Compra)',
                    visible: false
                },
                purchase_has_igv_description: {
                    // ########## INICIO CAMBIO IGV A IVA
                    title: 'Tiene IVA (Compra)',
                    // ######### FIN CAMBIO IGV A IVA
                    visible: false
                },*/
                model: {
                    title: 'Modelo',
                    visible: false
                },
                /*
                brand: {
                    title: 'Marca',
                    visible: false
                },
                sanitary: {
                    title: 'N° Sanitario',
                    visible: false
                },
                cod_digemid: {
                    title: 'DIGEMID',
                    visible: false
                },

                 */
            },
        }
    },
    created() {
        this.loadColumnVisibility();
        this.loadConfiguration()
        this.$store.commit('setConfiguration', this.configuration)
        if (this.config.is_pharmacy !== true) {
            // delete this.columns.sanitary;
            // delete this.columns.cod_digemid;
        }
        this.canCreateProduct();

    },
    methods: {
        clickDisable(id) {
            this.disable(`/items/disable/${id}`)
                .then(() => this.$eventHub.$emit("reloadData"));
        },

        clickEnable(id) {
            this.enable(`/items/enable/${id}`)
                .then(() => this.$eventHub.$emit("reloadData"));
        },
        saveColumnVisibility() {
            localStorage.setItem('columnVisibilityItemsets', JSON.stringify(this.columns));
        },
        loadColumnVisibility() {
            const savedColumns = localStorage.getItem('columnVisibilityItemsets');
            if (savedColumns) {
                this.columns = JSON.parse(savedColumns);
            }
        },
        ...mapActions([
            'loadConfiguration',
        ]),
        canCreateProduct() {
            if (this.typeUser === 'admin') {
                this.can_add_new_product = true
            } else if (this.typeUser === 'seller') {
                if (this.config !== undefined && this.config.seller_can_create_product !== undefined) {
                    this.can_add_new_product = this.config.seller_can_create_product;
                }
            }
            return this.can_add_new_product;
        },
        clickImportSetIndividual() {
            this.showImportSetIndividualDialog = true
        },
        clickWarehouseDetail(warehouses) {
            this.warehousesDetail = warehouses
            this.showWarehousesDetail = true
        },
        clickCreate(recordId = null) {
            this.recordId = recordId
            this.showDialog = true
        },
        clickDetail(row) {
            this.detailRecordId = row.id
            this.detailInitialRow = { ...row }
            this.showDetailDrawer = true
        },
        openEditFromDrawer(recordId) {
            this.showDetailDrawer = false
            this.clickCreate(recordId)
        },
        clickHistory(recordId) {
            this.historyRecordId = recordId
            this.showDialogHistory = true
        },
        clickImportSet() {
            this.showImportSetDialog = true
        },
        clickDelete(id) {
            this.destroy(`/${this.resource}/${id}`).then(() =>
                this.$eventHub.$emit('reloadData')
            )
        }
    }
}
</script>
