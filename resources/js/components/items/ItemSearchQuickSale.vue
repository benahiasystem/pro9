<template>
    <div class="m-0 p-0 content-products">
        <el-select
            ref="selectBarcode"
            v-model="item_id"
            :loading="loading_search"
            :remote-method="searchRemoteItems"
            remote
            filterable
            placeholder="Buscar/Agregar producto"
            @change="changeItem"
            @keyup.native="changeInputEnter"
            @keyup.enter.native="searchRemoteItemsWithEnter"
            :disabled="!is_mounted"
            popper-class="list-result"
            :reserve-keyword="false">
            <template v-for="(row, index) in items">
                <el-option
                    class="item-result"
                    :key="row.id"
                    :label="itemOptionDescriptionView(row)"
                    :value="row.id">
                    <div class="row" @click="handleOptionClick($event, row)">
                        <div class="col-1 p-1 align-self-center">
                            <img
                                class="custom-image"
                                v-catalog-image="{ small: row.image_url_small, original: row.image_url, eager: index < 4 }"
                                :alt="row.description"
                            >
                        </div>
                        <div class="col full-description align-self-center">
                                {{ itemOptionDescriptionView(row) }}
                                <span v-if="row.variations_count > 0" class="variation-badge">{{ row.variations_count }} variaciones</span>
                                <i v-if="row.variations_count > 0" :class="expanded_parent_ids.includes(row.id) ? 'el-icon-arrow-up' : 'el-icon-arrow-down'"></i>
                                <br>
                                <b class="custom-price pt-1 pb-1 text-primary">{{ row.currency_type_symbol }} {{ displayUnitPrice(searchDisplayPrice(row)) }}</b>
                        </div>
                        <div class="col-4 text-end">
                            <b v-if="row.variations_count > 0"
                               :class="{'text-danger': variationsTotalStock(row) <= 0, 'text-success': variationsTotalStock(row) > 0}"
                               class="py-1 mx-3">
                                    <i class="fas fa-cubes"></i> {{ parseStock(variationsTotalStock(row)) }} en variaciones
                                </b>
                            <b v-else :class="{'text-danger': row.stock <= 0, 'text-success': row.stock > 0}" class="py-1 mx-3">
                                    <i class="fas fa-cube"></i> {{ parseStock(row.stock) }}
                                </b>
                            <div class="d-flex justify-content-end">
                                <button v-if="showDetailButton" type="button" class="el-button el-button--default el-button--mini m-1 btn-warning" @click.stop.prevent="clickDetail(row.id)">
                                    <span>Ver Detalle</span>
                                </button>
                                <button type="button" class="el-button el-button--default el-button--mini m-1 btn-primary" @click.stop.prevent="clickStock(row)">
                                    <span>Ver stock</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </el-option>
                <template v-if="row.variations_count > 0 && expanded_parent_ids.includes(row.id)">
                    <el-option
                        v-for="variation in row.variations"
                        :key="'variation-' + variation.id"
                        class="variation-child-option"
                        :label="variation.description"
                        :value="variation.id">
                        <div class="d-flex align-items-center justify-content-between" @click.stop="selectVariation(variation)">
                            <span>
                                <span class="text-muted me-1">└</span>{{ variation.variation_label || variation.description }}
                                <small class="text-muted d-block ms-3">{{ variation.internal_id }}<template v-if="variation.barcode"> · {{ variation.barcode }}</template></small>
                            </span>
                            <span class="text-end" style="line-height: 1.3;">
                                <b class="text-primary">{{ displayUnitPrice(variation, 'sale_unit_price') }}</b>
                                <small class="d-block" :class="variation.stock > 0 ? 'text-success' : 'text-danger'">Stock: {{ parseStock(variation.stock) }}</small>
                            </span>
                        </div>
                    </el-option>
                </template>
            </template>
        </el-select>

        <div class="w-100 ps-0 pt-2">
            <el-checkbox v-model="searchOnEnter" @change="changeSearchOnEnter" >Buscar solo al presionar Enter</el-checkbox>
            <el-checkbox ref="searchItemCheckbox" v-model="search_item_by_barcode" @change="focusInputSearch(); saveSearchByBarcodeSetting()">Buscar por código de barras</el-checkbox>
        </div>


        <warehouses-stock
            :showDialog.sync="showDialogStock"
            :warehouses="warehouses"
            :itemName="itemName">
        </warehouses-stock>

        <!-- <item-detail-form
            :recordId="dialogItemId"
            :showDialog.sync="showDialogItem"
            :onlyShowAllDetails="showDetailButton"
        >
        </item-detail-form> -->

    </div>
</template>

<style>
.list-result {
    margin: 0px !important;
    margin-top: 10px !important;
    margin-bottom: 10px;
}


</style>

<script>

    import WarehousesStock from './partials/WarehousesStock.vue'
    import { ItemOptionDescription } from '@helpers/modal_item'
    import ItemDetailForm from '@views/items/form.vue'

    export default {
        props: {
            resource: {
                type: String,
                required: true,
            },
            showDetailButton: {
                type: Boolean,
                required: false,
                default: false,
            },
            selectedOptionPrice: {
                type: Number|String,
                required: false,
                default: false,
            },
            configuration: {
                type: Object,
                required: true,
                default: false,
            }
        },
        components: {
            WarehousesStock,
            // ItemDetailForm
        },
        data() {
            return {
                item_id: null,
                loading_search: false,
                all_items: [],
                items: [],
                is_mounted: false,
                showDialogStock: false,
                warehouses: [],
                showDialogItem: false,
                itemName: null,
                dialogItemId: null,
                searchOnEnter: false,
                search_item_by_barcode:false,
                inputEnter: '',
                expanded_parent_ids: [],
            }
        },
        async created()
        {
            await this.initialItems()
        },
        mounted()
        {
            this.is_mounted = true

            const storedSearchByBarcode = localStorage.getItem('search_item_by_barcode');
            if (storedSearchByBarcode !== null) {
                this.search_item_by_barcode = JSON.parse(storedSearchByBarcode);
            }
            const storedSearchOnEnter = localStorage.getItem('search_on_enter');
            if (storedSearchOnEnter !== null) {
                this.searchOnEnter = JSON.parse(storedSearchOnEnter);
                if (this.searchOnEnter) {
                    this.items = [];
                }
            }
        },
        methods:
        {
            focusInputSearch() {
                if (this.search_item_by_barcode) {
                    this.$refs.selectBarcode.focus()
                }
            },
            saveSearchByBarcodeSetting() {
                localStorage.setItem('search_item_by_barcode', JSON.stringify(this.search_item_by_barcode));
            },
            blurSelect() {
                this.search_item_by_barcode = false;
            },
            parseStock(stock)
            {
                return parseFloat(stock)
            },
            cleanValue()
            {
                this.item_id = null
            },
            clickDetail(id)
            {
                // this.dialogItemId = id
                // this.showDialogItem = true
                window.open(`/items/show-item-detail/${id}`)

            },
            clickStock(row)
            {
                this.warehouses = row.warehouses
                this.itemName = row.full_description
                this.showDialogStock = true
            },
            handleOptionClick(event, row)
            {
                if (row.variations_count > 0) {
                    event.stopPropagation()
                    this.toggleExpandVariations(row)
                }
            },
            toggleExpandVariations(row)
            {
                const index = this.expanded_parent_ids.indexOf(row.id)
                if (index === -1) {
                    this.expanded_parent_ids.push(row.id)
                } else {
                    this.expanded_parent_ids.splice(index, 1)
                }
            },
            variationsTotalStock(row)
            {
                return (row.variations || []).reduce((total, variation) => total + parseFloat(variation.stock || 0), 0)
            },
            async selectVariation(variation)
            {
                this.loading_search = true
                try {
                    const response = await this.$http.get(`/${this.resource}/search/item/${variation.id}`)
                    const full_item = (response.data.items || [])[0]
                    if (!full_item) {
                        return this.$message.error('No se pudo cargar la variación seleccionada')
                    }
                    if (this.$refs.selectBarcode) {
                        this.$refs.selectBarcode.blur()
                    }
                    this.emitItem({ ...full_item })
                } finally {
                    this.loading_search = false
                }
            },
            changeItem()
            {
                const found = _.find(this.items, { id : this.item_id})
                if (!found) {
                    return
                }

                // El padre con variaciones no es vendible: se expande para elegir una variación
                if (found.variations_count > 0) {
                    this.item_id = null
                    if (!this.expanded_parent_ids.includes(found.id)) {
                        this.expanded_parent_ids.push(found.id)
                    }
                    this.$nextTick(() => {
                        if (this.$refs.selectBarcode) {
                            this.$refs.selectBarcode.visible = true
                        }
                    })
                    return
                }

                this.emitItem({ ...found })
            },
            emitItem(item)
            {
                // Asignar el precio correcto según el selectedOptionPrice antes de emitir
                if(item && !this.configuration.enable_list_product && this.selectedOptionPrice !== 1) {
                    if(item.item_unit_types && item.item_unit_types.length > 0) {
                        let first_list = item.item_unit_types[0];

                        // Extraer price_label_id del selectedOptionPrice
                        let priceLabelId = null;
                        if(typeof this.selectedOptionPrice === 'string' && this.selectedOptionPrice.startsWith('price_label_')) {
                            priceLabelId = parseInt(this.selectedOptionPrice.replace('price_label_', ''));
                        }

                        // Buscar y asignar el precio correspondiente usando 'id'
                        if(priceLabelId && first_list.prices && first_list.prices.length > 0) {
                            const priceObj = first_list.prices.find(p => p.price_label_id === priceLabelId);
                            if(priceObj && priceObj.price > 0) {
                                item.sale_unit_price = parseFloat(priceObj.price);
                            }
                            // Si no se encuentra o es 0, mantener el sale_unit_price original
                        }
                    }
                }

                this.$emit('changeItem', item)
                if(this.search_item_by_barcode){
                    this.items= [];
                    setTimeout(() => {
                        this.$refs.selectBarcode.$el.getElementsByTagName('input')[0].focus();
                    }, 200);
                }
                if(this.searchOnEnter) {
                    this.items= [];
                    this.$refs.selectBarcode.$el.getElementsByTagName('input')
                    setTimeout(() => {
                        this.$refs.selectBarcode.$el.getElementsByTagName('input')[0].blur()
                        this.$refs.selectBarcode.blur();
                    }, 200);
                    setTimeout(() => {
                        this.$refs.selectBarcode.$el.getElementsByTagName('input')[0].focus();
                    }, 200);

                }
            },
            async initialItems()
            {
                await this.$http.get(`/${this.resource}/table/items`).then((response) => {
                    this.all_items = response.data
                    this.filterItems()
                })
            },
            itemOptionDescriptionView(row)
            {
                return ItemOptionDescription(row)
            },
            async searchRemoteItems(input)
            {
                if (this.searchOnEnter) {
                    return;
                }

                if (input.length > 2)
                {
                    this.loading_search = true

                    const params = {
                        input: input,
                        search_by_barcode: (this.search_item_by_barcode)?1:0,
                        search_item_by_barcode_presentation: 0,
                        search_factory_code_items: 0
                    }
                    await this.$http.get(`/${this.resource}/search-items`, { params })
                            .then(response => {
                                this.items = response.data.items
                                this.enabledSearchItemsBarcode(input)
                                if (this.items.length == 0){
                                    this.filterItems();
                                    this.items=[];
                                }
                            })
                            .catch(() => {
                                this.$message.error('No se pudo completar la búsqueda de productos')
                            })
                            .then(() => {
                                this.loading_search = false
                            })

                    return
                }
                await this.filterItems()
            },
            async searchRemoteItemsWithEnter(){
                if(this.inputEnter.length > 2 && this.searchOnEnter){
                    this.loading_search = true
                    const params = {
                        input: this.inputEnter,
                        search_by_barcode: (this.search_item_by_barcode)?1:0,
                        search_item_by_barcode_presentation: 0,
                        search_factory_code_items: 0
                    }
                    await this.$http.get(`/${this.resource}/search-items`, { params })
                            .then(response => {
                                this.items = response.data.items
                                this.enabledSearchItemsBarcode(this.inputEnter)
                                if (this.items.length == 0){
                                    this.filterItems();
                                    this.items=[];
                                }
                            })
                            .catch(() => {
                                this.$message.error('No se pudo completar la búsqueda de productos')
                            })
                            .then(() => {
                                this.loading_search = false
                            })
                    return
                }
            },
            enabledSearchItemsBarcode(input) {
                if (this.search_item_by_barcode) {

                    if (this.items.length == 0){

                        this.$refs.selectBarcode.$el.getElementsByTagName('input')[0].blur()
                        this.$refs.selectBarcode.blur();
                        setTimeout(() => {
                            this.$refs.selectBarcode.$el.getElementsByTagName('input')[0].focus();
                        }, 200);
                    }

                    if (this.items.length == 1) {
                        this.item_id = this.items[0].id;
                        if (this.$refs.selectBarcode) {
                            //this.$refs.selectBarcode.$el
                            //.getElementsByTagName("input")[0]
                            //.focus();
                            this.$refs.selectBarcode.$el.getElementsByTagName('input')[0].blur()
                            this.$refs.selectBarcode.blur();
                        }
                        this.changeItem();
                    }
                }
            },
            filterItems()
            {
                if(!this.searchOnEnter) {
                    this.items = this.all_items
                }
            },
            changeSearchOnEnter() {
                localStorage.setItem('search_on_enter', JSON.stringify(this.searchOnEnter));
                if(this.searchOnEnter) {
                    this.items = []
                }
            },
            searchDisplayPrice(row) {
                this.itemSetSaleUnitPrice(row)
                const labelId = /^price_label_(\d+)$/.exec(this.selectedOptionPrice)?.[1]
                const price = !this.configuration.enable_list_product && labelId
                    ? row.item_unit_types?.[0]?.prices?.find(entry => String(entry.price_label_id) === labelId)
                    : null
                return price?.calculation_snapshot?.values?.price ?? price?.price
                    ?? row.calculation_snapshot?.values?.sale_unit_price ?? row.sale_unit_price
            },
            itemSetSaleUnitPrice(row)
            {
                if(!this.configuration.enable_list_product && this.selectedOptionPrice !== 1) {
                    if(row.item_unit_types.length) {
                        let first_list = row.item_unit_types[0];

                        // Extraer price_label_id del selectedOptionPrice (formato: "price_label_2")
                        let priceLabelId = null;
                        if(typeof this.selectedOptionPrice === 'string' && this.selectedOptionPrice.startsWith('price_label_')) {
                            priceLabelId = parseInt(this.selectedOptionPrice.replace('price_label_', ''));
                        }

                        // Buscar el precio correspondiente en el array prices usando 'id'
                        if(priceLabelId && first_list.prices && first_list.prices.length > 0) {
                            const priceObj = first_list.prices.find(p => p.price_label_id === priceLabelId);
                            if(priceObj) {
                                return row.unit_price_value = parseFloat(priceObj.price).toFixed(2);
                            }
                        }

                        // Fallback: usar unit_price_value por defecto
                        return row.unit_price_value = parseFloat(row.sale_unit_price).toFixed(2);
                    } else {
                        return row.unit_price_value = parseFloat(row.sale_unit_price).toFixed(2);
                    }
                }
                return  parseFloat(row.sale_unit_price).toFixed(2);
            },
            changeInputEnter() {
                let value = this.$refs.selectBarcode.$el.getElementsByTagName('input')[0].value
                this.inputEnter = value
            }
        }
    }
</script>

<style scoped>

    .custom-image {
        width: 100%;
        max-width: 64px;
        object-fit: contain;
    }

    .full-description {
        font-size: 0.85rem;
        white-space: normal;
        line-height: 1.5rem;
        text-overflow: ellipsis;
        overflow: hidden;
    }

    .el-select-dropdown__item{
        height: auto !important
    }

li.el-select-dropdown__item.item-result {
    border-bottom: 1px solid #e0e6f8;
}

</style>
<style>

    .list-result .el-select-dropdown__wrap {
        max-height: 360px !important;
    }

    .list-result .el-select-dropdown__list{
        padding: 0;
    }

    .list-result .variation-child-option {
        padding-left: 34px;
        background: #faf9ff;
        height: auto;
        line-height: 1.4;
        padding-top: 6px;
        padding-bottom: 6px;
        border-bottom: 1px solid #f0f2f7;
    }

    .list-result .variation-badge {
        display: inline-block;
        font-size: 11px;
        font-weight: 700;
        color: #4b3fd4;
        background: #eceafd;
        border-radius: 99px;
        padding: 1px 8px;
        margin-left: 6px;
        vertical-align: middle;
    }
</style>