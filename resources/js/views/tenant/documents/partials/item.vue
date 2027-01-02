<!-- ######## INICIO MIGRACIÓN MONEDA VENEZUELA ######## -->
<template>
    <el-dialog
        :append-to-body="true"
        :close-on-click-modal="false"
        :title="titleDialog"
        :visible="showDialog"
        top="7vh"
        @close="close"
        @open="create"
    >
        <Keypress key-event="keyup" @success="checkKey" />

        <form
            autocomplete="off"
            @submit.prevent="clickAddItem"
            v-loading="loading_dialog"
        >
            <div class="form-body">
                <div class="row">
                    <div class="col-12">
                        <el-checkbox
                            v-model="various_item"
                            @change="setVariousItem"
                            :disabled="recordItem != null"
                            >Producto manual
                        </el-checkbox>
                    </div>
                    <div
                        class="product-model position-relative"
                        :class="{'col-md-7 col-lg-7 col-xl-7': affectation_igv_types.length > 1, 'col-12': affectation_igv_types.length <= 1}"
                    >
                        <template v-if="various_item">
                            <div class="form-group">
                                <label class="control-label"
                                    >Descripción del Producto/Servicio</label
                                >
                                <el-input
                                    v-model="form.item.description"
                                    ref="inputItemDescription"
                                    maxlength="500"
                                >
                                </el-input>
                            </div>
                        </template>
                        <template v-else>
                            <div class="tooltips-container item-actions-tooltip" style="top: 46px;" v-show="hasSelectedItem">
                                <el-tooltip
                                    slot="append"
                                    :disabled="recordItem != null"
                                    class="item"
                                    content="Ver Stock del Producto"
                                    effect="dark"
                                    placement="bottom"
                                >
                                    <el-button
                                        :disabled="isEditItemNote"
                                        @click.prevent="clickWarehouseDetail()"
                                        class="d-flex align-items-center"
                                    >
                                        <i class="fa fa-search"></i>
                                    </el-button>
                                </el-tooltip>
                                <el-tooltip
                                    slot="append"
                                    :disabled="recordItem != null"
                                    class="item"
                                    content="Historial de ventas"
                                    effect="dark"
                                    placement="bottom"
                                >
                                    <el-button
                                        :disabled="isEditItemNote"
                                        @click.prevent="clickHistorySales()"
                                        class="d-flex align-items-center"
                                    >
                                        <i class="fa fa-list"></i>
                                    </el-button>
                                </el-tooltip>
                            </div>
                            <div
                                id="custom-select"
                                :class="{ 'has-danger': errors.item_id }"
                                class="form-group more-width-input"
                            >
                                <label class="control-label d-flex align-items-center">
                                    Producto/Servicio
                                    <span
                                        class="btn-add-new-product"
                                        v-if="can_add_new_product"
                                        @click.prevent="
                                            showDialogNewItem = true
                                        "
                                    >
                                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-plus"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M12 5l0 14" /><path d="M5 12l14 0" /></svg>
                                    </span>
                                </label>

                                <template
                                    v-if="!search_item_by_barcode"
                                    id="select-append"
                                >
                                    <el-input id="custom-input" class="input-search-product">
                                        <el-select
                                            id="select-width"
                                            ref="selectSearchNormal"
                                            slot="prepend"
                                            v-model="form.item_id"
                                            :disabled="recordItem != null"
                                            :loading="loading_search"
                                            :remote-method="searchRemoteItems"
                                            filterable
                                            placeholder="Buscar"
                                            popper-class="el-select-items"
                                            remote
                                            :tabindex="'1'"
                                            @change="changeItem"
                                            @focus="focusSelectItem"
                                            @visible-change="focusTotalItem"
                                        >
                                            <template v-for="option in items">
                                                <el-tooltip
                                                    :key="option.id"
                                                    :disabled="option.variations_count > 0"
                                                    placement="left"
                                                >
                                                    <div
                                                        slot="content"
                                                        v-html="
                                                            ItemSlotTooltipView(
                                                                option
                                                            )
                                                        "
                                                    ></div>
                                                    <el-option
                                                        :label="
                                                            ItemOptionDescriptionView(
                                                                option
                                                            )
                                                        "
                                                        :value="option.id"
                                                    >
                                                        <div v-if="option.variations_count > 0"
                                                             class="d-flex align-items-center justify-content-between"
                                                             @click.stop="toggleExpandVariations(option)">
                                                            <span>
                                                                {{ ItemOptionDescriptionView(option) }}
                                                                <el-tag type="info">{{ option.variations_count }} variaciones</el-tag>
                                                            </span>
                                                            <span class="d-flex align-items-center">
                                                                <small class="me-2"
                                                                       :class="variationStockClass({stock: variationsTotalStock(option)})">
                                                                    Stock en variaciones: {{ variationsTotalStock(option) }}
                                                                </small>
                                                                <i :class="expanded_parent_ids.includes(option.id) ? 'el-icon-arrow-up' : 'el-icon-arrow-down'"></i>
                                                            </span>
                                                        </div>
                                                    </el-option>
                                                </el-tooltip>
                                                <template v-if="option.variations_count > 0 && expanded_parent_ids.includes(option.id)">
                                                    <template v-for="group in variationGroups(option)">
                                                        <div v-if="group.name"
                                                             :key="'variation-group-' + option.id + '-' + group.key"
                                                             class="variation-group-header">
                                                            <span v-if="group.color"
                                                                  class="variation-group-header__dot"
                                                                  :style="{ background: group.color }"></span>
                                                            <span class="variation-group-header__name">{{ group.name }}</span>
                                                            <small class="text-muted">{{ formatVariationStock(group.stock) }} en stock</small>
                                                        </div>
                                                        <el-option
                                                            v-for="variation in group.variations"
                                                            :key="'variation-' + variation.id"
                                                            :label="variation.description"
                                                            :value="variation.id"
                                                            class="variation-child-option"
                                                        >
                                                            <div class="d-flex align-items-center justify-content-between"
                                                                 @click.stop="selectVariation(variation)">
                                                                <span class="d-flex align-items-center">
                                                                    <variation-chips v-if="variation.rest_attributes.length"
                                                                                     :attributes="variation.rest_attributes"></variation-chips>
                                                                    <template v-else>{{ variation.variation_label || variation.description }}</template>
                                                                    <small class="text-muted ms-2">{{ variation.internal_id }}<template v-if="variation.barcode"> · {{ variation.barcode }}</template></small>
                                                                </span>
                                                                <span class="text-end" style="line-height: 1.3;">
                                                                    {{ option.currency_type_symbol }} {{ displayUnitPrice(variation, 'sale_unit_price') }}
                                                                    <small class="d-block" :class="variationStockClass(variation)">
                                                                        <template v-if="variationStockClass(variation) !== 'text-danger'">{{ formatVariationStock(variation.stock) }} disponibles</template>
                                                                        <template v-else>Sin stock</template>
                                                                    </small>
                                                                </span>
                                                            </div>
                                                        </el-option>
                                                    </template>
                                                </template>
                                            </template>
                                            <template slot="empty">
                                                <p v-if="loading_search" class="el-select-dropdown__empty">
                                                    Cargando...
                                                </p>

                                                <p v-else class="el-select-dropdown__empty">
                                                    No se encontraron resultados
                                                </p>

                                                <div
                                                    v-if="!loading_search"
                                                    class="el-select-dropdown__item new-option"
                                                    @click.stop="openNewItemDialog"
                                                >
                                                    <span>{{ itemSearchTerm ? `Crear producto "${itemSearchTerm}"` : 'Crear producto' }}</span>
                                                </div>
                                            </template>
                                        </el-select>
                                    </el-input>
                                </template>
                                <template v-else>
                                    <el-input id="custom-input" class="input-search-product">
                                        <el-select
                                            id="select-width"
                                            ref="selectBarcode"
                                            slot="prepend"
                                            v-model="form.item_id"
                                            :disabled="recordItem != null"
                                            :loading="loading_search"
                                            :remote-method="searchRemoteItems"
                                            filterable
                                            placeholder="Buscar"
                                            popper-class="el-select-items"
                                            remote
                                            value-key="id"
                                            @change="changeItem"
                                        >
                                            <el-option
                                                v-for="option in items"
                                                :key="option.id"
                                                :label="option.full_description"
                                                :value="option.id"
                                            ></el-option>
                                        </el-select>
                                        <el-tooltip
                                            slot="append"
                                            :disabled="recordItem != null"
                                            class="item"
                                            content="Ver Stock del Producto"
                                            effect="dark"
                                            placement="bottom"
                                        >
                                            <el-button
                                                :disabled="isEditItemNote"
                                                @click.prevent="
                                                    clickWarehouseDetail()
                                                "
                                            >
                                                <i class="fa fa-search"></i>
                                            </el-button>
                                        </el-tooltip>
                                    </el-input>
                                </template>

                                <template v-if="hasSelectedItem">
                                    <span
                                        v-if="isRestrictedForSale"
                                        class="text-danger mt-1 mb-2 d-block"
                                        >Restringido para venta</span
                                    >
                                </template>

                                <template v-if="!is_client">
                                    <el-checkbox
                                        v-model="search_item_by_barcode"
                                        :disabled="recordItem != null"
                                        >Buscar por código de barras
                                    </el-checkbox>
                                    <br />
                                    <template v-if="search_item_by_barcode">
                                        <el-checkbox
                                            v-model="
                                                search_item_by_barcode_presentation
                                            "
                                            >Por presentación
                                        </el-checkbox>
                                        <br />
                                    </template>
                                </template>

                                <small
                                    v-if="errors.item_id"
                                    class="form-control-feedback"
                                    v-text="errors.item_id[0]"
                                ></small>
                            </div>
                        </template>
                    </div>
                    <div class="col-md-5" v-if="affectation_igv_types.length > 1">
                        <div
                            :class="{
                                'has-danger': errors.affectation_igv_type_id
                            }"
                            class="form-group"
                        >
                            <!-- ########## INICIO CAMBIO IGV A IVA -->
                            <!-- ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES -->
                            <label class="control-label">%IVA</label>
                            <!-- ######### FIN CAMBIO CATÁLOGOS DE NOMBRES -->
                            <!-- ######### FIN CAMBIO IGV A IVA -->
                            <el-select
                                v-model="form.affectation_igv_type_id"
                                :disabled="!change_affectation_igv_type_id"
                                filterable
                            >
                                <el-option
                                    v-for="option in affectation_igv_types"
                                    :key="option.id"
                                    :label="option.description"
                                    :value="option.id"
                                ></el-option>
                            </el-select>
                            <el-checkbox
                                v-model="change_affectation_igv_type_id"
                                :disabled="recordItem != null"
                            >
                                Editar
                            </el-checkbox>
                            <small
                                v-if="errors.affectation_igv_type_id"
                                class="form-control-feedback"
                                v-text="errors.affectation_igv_type_id[0]"
                            ></small>
                        </div>
                    </div>

                    <div class="col-4">
                        <div
                            :class="{ 'has-danger': errors.quantity }"
                            class="form-group"
                        >
                            <label class="control-label">Cantidad</label>
                            <el-input
                                ref="inputQuantity"
                                v-model="form.quantity"
                                @change="onQuantityChange"
                                :disabled="form.item.calculate_quantity"
                                inputmode="decimal"
                            >
                                <el-button slot="prepend" icon="el-icon-minus" aria-label="Reducir cantidad" :disabled="form.item.calculate_quantity" @click="clickDecrease"></el-button>
                                <el-button slot="append" icon="el-icon-plus" aria-label="Aumentar cantidad" :disabled="form.item.calculate_quantity" @click="clickIncrease"></el-button>
                            </el-input>
                            <small
                                v-if="errors.quantity"
                                class="form-control-feedback"
                                v-text="errors.quantity[0]"
                            ></small>
                        </div>
                    </div>

                    <div class="col-4">
                        <div
                            :class="{ 'has-danger': errors.unit_price_value }"
                            class="form-group"
                        >
                            <label class="control-label">
                                {{ isExportation ? 'Precio sin IVA' : 'Precio Unitario' }}

                                <el-tooltip
                                    v-if="itemLastPrice"
                                    class="item"
                                    :content="itemLastPrice"
                                    effect="dark"
                                    placement="top-start"
                                >
                                    <i class="fa fa-info-circle"></i>
                                </el-tooltip>
                            </label>

                            <template
                                v-if="applyChangeCurrencyItem && isFromInvoice"
                            >
                            <div class="position-relative el-select-currency-container">
                                <template
                                    v-if="
                                        form.item.currency_type_symbol
                                    "
                                >
                                    <el-select
                                        slot="prepend"
                                        v-model="
                                            form.item.currency_type_id
                                        "
                                        class="el-select-currency"
                                        @change="markManualPrice"
                                    >
                                        <el-option
                                            v-for="option in currencyTypes"
                                            :key="option.id"
                                            :label="option.symbol"
                                            :value="option.id"
                                        ></el-option>
                                    </el-select>
                                </template>
                                <template v-if="form.item">
                                    <el-input
                                        v-model="form.unit_price_value"
                                        ref="inputUnitPrice"
                                        class="currency-container input-with-select"
                                        :tabindex="'3'"
                                        :disabled="
                                            !hasPermissionEditItemPrices(
                                                permissionEditItemPrices
                                            )
                                        "
                                        @input="onManualPriceInput"
                                    >
                                    </el-input>
                                </template>
                            </div>
                            </template>
                            <template v-else>
                                <el-input
                                    v-model="form.unit_price_value"
                                    ref="inputUnitPrice"
                                    class="currency-container"
                                    :tabindex="'3'"
                                    :disabled="
                                        !hasPermissionEditItemPrices(
                                            permissionEditItemPrices
                                        )
                                    "
                                    @input="onManualPriceInput"
                                >
                                    <template
                                        v-if="form.item.currency_type_symbol"
                                        slot="prepend"
                                    >
                                        {{ form.item.currency_type_symbol }}
                                    </template>
                                </el-input>
                            </template>

                            <small
                                v-if="errors.unit_price_value"
                                class="form-control-feedback"
                                v-text="errors.unit_price[0]"
                            ></small>
                        </div>
                    </div>

                    <div class="col-4">
                        <div class="form-group">
                            <label class="control-label">Total</label>
                            <el-input
                                v-model="readonly_total"
                                readonly
                                @input="calculateTotal"
                            ></el-input>
                        </div>
                    </div>

                    <div
                        v-if="showLots"
                        class="col-6 col-sm-4"
                        style="padding-top: 1%;"
                    >
                        <a
                            class="text-center font-weight-bold text-info"
                            href="#"
                            @click.prevent="clickLotGroup"
                            >[&#10004; Seleccionar lote]</a
                        >
                    </div>

                    <div
                        v-if="showSeries"
                        class="col-6 col-sm-4"
                        style="padding-top: 1%;"
                    >
                        <a
                            class="text-center font-weight-bold text-info"
                            href="#"
                            @click.prevent="clickSelectLots"
                            >[&#10004; Seleccionar series]</a
                        >
                    </div>
                    <div
                        v-show="form.item.calculate_quantity"
                        class="col-md-3 col-sm-6"
                    >
                        <div
                            :class="{ 'has-danger': errors.total_item }"
                            class="form-group"
                        >
                            <label class="control-label"
                                >Total venta producto</label
                            >
                            <el-input
                                ref="total_item"
                                v-model="total_item"
                                :min="0.01"
                                @input="calculateQuantity"
                            >
                                <template
                                    v-if="form.item.currency_type_symbol"
                                    slot="prepend"
                                >
                                    {{ form.item.currency_type_symbol }}
                                </template>
                            </el-input>
                            <small
                                v-if="errors.total_item"
                                class="form-control-feedback"
                                v-text="errors.total_item[0]"
                            ></small>
                        </div>
                    </div>

                    <template v-if="configShowLastPriceSale">
                        <div class="col-md-4" v-if="form.item_id">
                            <div class="form-group">
                                <label class="control-label">
                                    Último precio de venta
                                    <el-tooltip
                                        class="item"
                                        effect="dark"
                                        content="El último precio mostrado corresponde al historial del cliente."
                                        placement="top-start"
                                    >
                                        <i class="fa fa-info-circle"></i>
                                    </el-tooltip>
                                </label>
                                <el-input
                                    :value="value_item_last_price"
                                    readonly
                                >
                                </el-input>
                            </div>
                        </div>

                        <div class="col-md-4" v-if="form.item">
                            <div class="form-group">
                                <label class="control-label"
                                    >Costo unitario</label
                                >
                                <el-input
                                    :value="form.item.purchase_unit_price"
                                    readonly
                                >
                                </el-input>
                            </div>
                        </div>

                        <div class="col-md-4" v-if="form.item_id">
                            <weighted-average-cost
                                :item-id="form.item_id"
                            ></weighted-average-cost>
                        </div>
                    </template>

                    <div
                        v-if="config.edit_name_product"
                        class="col-md-12 col-sm-12 mt-2"
                    >
                        <div class="form-group">
                            <label class="control-label">
                                <template
                                    v-if="canAddDescriptionToDocumentItem"
                                >
                                    Reemplazar nombre
                                </template>
                                <template v-else>
                                    Nombre producto en PDF
                                </template>
                            </label>
                            <deferred-classic-editor v-model="form.name_product_pdf" />
                        </div>
                    </div>
                    <template v-if="canShowExtraData">
                        <!-- resources/js/views/tenant/components/partials/item_extra_info.vue -->
                        <tenant-item-aditional-info-selector
                            :errors="errors"
                            :form="form"
                        ></tenant-item-aditional-info-selector>
                    </template>
                    <template v-if="!is_client">
                        <div
                            v-if="form.item_unit_types.length > 0"
                            class="col-md-12"
                        >
                            <div class="table-responsive" style="margin:3px">
                                <h5 class="separator-title">
                                    Lista de Precios
                                    <el-tooltip
                                        class="item"
                                        content="Aplica para realizar compra/venta en presentacion de diferentes precios y/o cantidades"
                                        effect="dark"
                                        placement="top"
                                    >
                                        <i class="fa fa-info-circle"></i>
                                    </el-tooltip>
                                </h5>
                                <table class="table">
                                    <thead class="bg-light">
                                        <tr>
                                            <th class="text-center">Unidad</th>
                                            <th class="text-center">
                                                Descripción
                                            </th>
                                            <th class="text-center">Factor</th>
                                            <th class="text-center">Precios</th>
                                            <!-- <th class="text-center">Precio Default</th>
                                        <th></th> -->
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr
                                            v-for="(row,
                                            index) in form.item_unit_types"
                                            :key="index"
                                        >
                                            <td
                                                class="text-center align-middle"
                                            >
                                                {{ row.unit_type_id }}
                                            </td>
                                            <td
                                                class="text-center align-middle"
                                            >
                                                {{ row.description }}
                                            </td>
                                            <td
                                                class="text-center align-middle"
                                            >
                                                {{ row.quantity_unit }}
                                            </td>
                                            <td class="text-center align-middle">
                                                <div v-if="row.prices && row.prices.length" class="d-flex justify-content-center flex-wrap gap-1">
                                                    <el-button
                                                        v-for="p in row.prices"
                                                        v-show="p.is_active"
                                                        :key="p.id"
                                                        size="small"
                                                        :type="isSelectedUnitPrice(row, p) ? 'primary' : 'default'"
                                                        @click.prevent="selectManualPrice(row, p)"
                                                    >{{ p.label }} - {{ displayUnitPrice(p, 'price') }}</el-button>
                                                </div>
                                                <div v-else class="text-muted">
                                                    <small>Sin precios configurados</small>
                                                </div>
                                            </td>
                                            <!-- <td class="text-center">Precio {{ row.price_default }}</td>
                                        <td class="series-table-actions text-right">
                                            <button :class="getSelectedClass(row)"
                                                    class="btn waves-effect waves-light btn-xs"
                                                    type="button"
                                                    @click.prevent="selectedPrice(row)">
                                                <i class="el-icon-check"></i>
                                            </button>
                                        </td> -->
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- ######## INICIO HOTEL SIN DESCUENTOS/CARGOS/ATRIBUTOS ######## -->
                        <div v-if="showDiscounts && showDiscountsChargesAttributes !== false" class="col-md-12 mt-2">
                            <el-collapse v-model="activePanel">
                                <!--                                <el-collapse-item-->
                                <!--                                    v-if="!(recordItem != null)"-->
                                <!--                                    name="1"-->
                                <!--                                    title="+ Agregar Descuentos/Cargos/Atributos especiales">-->

                                <el-collapse-item
                                    name="1"
                                    title="+ Agregar Descuentos/Cargos/Atributos especiales"
                                    v-if="showSpecialData"
                                >
                                    <template v-if="!isCreditNote">

                                    <div v-if="discount_types.length > 0">
                                        <label class="control-label">
                                            Descuentos
                                            <a
                                                href="#"
                                                @click.prevent="
                                                    clickAddDiscount
                                                "
                                                >[+ Agregar]</a
                                            >
                                        </label>
                                        <div class="table-overflow-x-auto">
                                            <table class="table">
                                                <thead>
                                                    <tr>
                                                        <th style="min-width: 145px;">Tipo</th>
                                                        <th style="min-width: 155px;">Descripción</th>
                                                        <th style="min-width: 145px;">Porcentaje</th>
                                                        <th style="min-width: 48px;"></th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <tr
                                                        v-for="(row,
                                                        index) in form.discounts"
                                                        :key="index"
                                                    >
                                                        <td>
                                                            <el-select
                                                                v-model="
                                                                    row.discount_type_id
                                                                "
                                                                @change="
                                                                    changeDiscountType(
                                                                        index
                                                                    )
                                                                "
                                                            >
                                                                <el-option
                                                                    v-for="option in discount_types"
                                                                    :key="option.id"
                                                                    :label="
                                                                        option.description
                                                                    "
                                                                    :value="
                                                                        option.id
                                                                    "
                                                                ></el-option>
                                                            </el-select>
                                                        </td>
                                                        <td>
                                                            <el-input
                                                                v-model="
                                                                    row.description
                                                                "
                                                            ></el-input>
                                                        </td>
                                                        <td>
                                                            <template
                                                                v-if="row.is_amount"
                                                            >
                                                                <el-input
                                                                    v-model="
                                                                        row.amount
                                                                    "
                                                                    @input.native="forgetRestoredDiscount(row, $event)"
                                                                    @compositionend.native="forgetRestoredDiscount(row, $event)"
                                                                ></el-input>
                                                            </template>
                                                            <template v-else>
                                                                <el-input
                                                                    v-model="
                                                                        row.percentage
                                                                    "
                                                                ></el-input>
                                                            </template>
                                                            <br />
                                                            <el-checkbox
                                                                class="ml-1"
                                                                v-model="
                                                                    row.is_amount
                                                                "
                                                                @change="
                                                                    changeIsDiscountAmount(
                                                                        index
                                                                    )
                                                                "
                                                                >Ingresar monto fijo
                                                            </el-checkbox>
                                                        </td>
                                                        <td>
                                                            <button
                                                                class="btn btn-transparent btn-trash"
                                                                type="button"
                                                                @click.prevent="clickRemoveDiscount(index)"
                                                            >
                                                                <svg  xmlns="http://www.w3.org/2000/svg"  width="20"  height="20"  viewBox="0 0 24 24"  fill="none"  stroke="currentColor"  stroke-width="2"  stroke-linecap="round"  stroke-linejoin="round"  class="icon icon-tabler icons-tabler-outline icon-tabler-trash text-danger"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M4 7l16 0" /><path d="M10 11l0 6" /><path d="M14 11l0 6" /><path d="M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2 -2l1 -12" /><path d="M9 7v-3a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v3" /></svg>
                                                            </button>
                                                        </td>
                                                    </tr>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                    </template>
                                    <div v-if="charge_types.length > 0">
                                        <label class="control-label">
                                            Cargos
                                            <a
                                                href="#"
                                                @click.prevent="clickAddCharge"
                                                >[+ Agregar]</a
                                            >
                                        </label>
                                        <div class="table-overflow-x-auto">
                                            <table class="table">
                                                <thead>
                                                    <tr>
                                                        <th style="min-width: 145px;">Tipo</th>
                                                        <th style="min-width: 155px;">Descripción</th>
                                                        <th style="min-width: 145px;">Porcentaje</th>
                                                        <th style="min-width: 48px;"></th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <tr
                                                        v-for="(row,
                                                        index) in form.charges"
                                                        :key="index"
                                                    >
                                                        <td>
                                                            <el-select
                                                                v-model="
                                                                    row.charge_type_id
                                                                "
                                                                @change="
                                                                    changeChargeType(
                                                                        index
                                                                    )
                                                                "
                                                            >
                                                                <el-option
                                                                    v-for="option in charge_types"
                                                                    :key="option.id"
                                                                    :label="
                                                                        option.description
                                                                    "
                                                                    :value="
                                                                        option.id
                                                                    "
                                                                ></el-option>
                                                            </el-select>
                                                        </td>
                                                        <td>
                                                            <el-input
                                                                v-model="
                                                                    row.description
                                                                "
                                                            ></el-input>
                                                        </td>
                                                        <td>
                                                            <el-input
                                                                v-model="
                                                                    row.percentage
                                                                "
                                                            ></el-input>
                                                        </td>
                                                        <td>
                                                            <button
                                                                class="btn btn-transparent btn-trash"
                                                                type="button"
                                                                @click.prevent="
                                                                    clickRemoveCharge(
                                                                        index
                                                                    )
                                                                "
                                                            >
                                                                <svg  xmlns="http://www.w3.org/2000/svg"  width="20"  height="20"  viewBox="0 0 24 24"  fill="none"  stroke="currentColor"  stroke-width="2"  stroke-linecap="round"  stroke-linejoin="round"  class="icon icon-tabler icons-tabler-outline icon-tabler-trash text-danger"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M4 7l16 0" /><path d="M10 11l0 6" /><path d="M14 11l0 6" /><path d="M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2 -2l1 -12" /><path d="M9 7v-3a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v3" /></svg>
                                                            </button>
                                                        </td>
                                                    </tr>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                    <div v-if="attribute_types.length > 0">
                                        <label class="control-label">
                                            Atributos
                                            <a
                                                href="#"
                                                @click.prevent="
                                                    clickAddAttribute
                                                "
                                                >[+ Agregar]</a
                                            >
                                        </label>
                                        <div class="table-overflow-x-auto">
                                            <table class="table">
                                                <thead>
                                                    <tr>
                                                        <th style="min-width: 145px;">Tipo</th>
                                                        <th style="min-width: 155px;">Descripción</th>
                                                        <th style="min-width: 48px;"></th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <tr
                                                        v-for="(row,
                                                        index) in form.attributes"
                                                        :key="index"
                                                    >
                                                        <td>
                                                            <el-select
                                                                v-model="
                                                                    row.attribute_type_id
                                                                "
                                                                filterable
                                                                @change="
                                                                    changeAttributeType(
                                                                        index
                                                                    )
                                                                "
                                                            >
                                                                <el-option
                                                                    v-for="option in attribute_types"
                                                                    :key="option.id"
                                                                    :label="
                                                                        option.description
                                                                    "
                                                                    :value="
                                                                        option.id
                                                                    "
                                                                ></el-option>
                                                            </el-select>
                                                        </td>
                                                        <td>
                                                            <el-input
                                                                v-model="row.value"
                                                                @input="
                                                                    inputAttribute(
                                                                        index
                                                                    )
                                                                "
                                                            ></el-input>
                                                        </td>
                                                        <td
                                                            class="text-start"
                                                            style="width: 5.7% !important;"
                                                        >
                                                            <button
                                                                class="btn btn-transparent btn-trash"
                                                                type="button"
                                                                @click.prevent="
                                                                    clickRemoveAttribute(
                                                                        index
                                                                    )
                                                                "
                                                            >
                                                                <svg  xmlns="http://www.w3.org/2000/svg"  width="20"  height="20"  viewBox="0 0 24 24"  fill="none"  stroke="currentColor"  stroke-width="2"  stroke-linecap="round"  stroke-linejoin="round"  class="icon icon-tabler icons-tabler-outline icon-tabler-trash text-danger"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M4 7l16 0" /><path d="M10 11l0 6" /><path d="M14 11l0 6" /><path d="M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2 -2l1 -12" /><path d="M9 7v-3a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v3" /></svg>
                                                            </button>
                                                        </td>
                                                    </tr>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </el-collapse-item>
                            </el-collapse>
                        </div>
                        <!-- ######## FIN HOTEL SIN DESCUENTOS/CARGOS/ATRIBUTOS ######## -->
                    </template>
                </div>
            </div>
            <!-- @todo: Mejorar evitando duplicar codigo -->
            <!-- Mostrar en cel -->
            <!-- @todo: Mejorar evitando duplicar codigo -->
            <!-- Mostrar en cel -->
            <!-- @todo: Mejorar evitando duplicar codigo -->
            <!-- Ocultar en cel -->

            <div class="form-actions text-end pt-2">
                <el-button class="second-buton me-2" @click.prevent="close()"
                    >Cerrar</el-button
                >
                <el-button
                    v-if="form.item_id"
                    class="add"
                    native-type="submit"
                    type="primary"
                >
                    {{ titleAction }}
                </el-button>
            </div>
            <!-- @todo: Mejorar evitando duplicar codigo -->
            <!-- Ocultar en cel -->
        </form>
        <item-form
            :external="true"
            :showDialog.sync="showDialogNewItem"
            :input_item="itemSearchTerm"
        ></item-form>
        <warehouses-detail
            :isUpdateWarehouseId="isUpdateWarehouseId"
            :showDialog.sync="showWarehousesDetail"
            :warehouses="warehousesDetail"
        >
        </warehouses-detail>
        <history-sales-form
            :showDialog.sync="showDialogHistorySales"
            :item_id="history_item_id"
            :customer_id="this.customerId"
            :type="true"
        ></history-sales-form>
        <lots-group
            :lots-group="form.lots_group"
            :itemId="form.item_id"
            :quantity="form.quantity"
            :exact-quantities="Boolean(isFromInvoice || isOpenFromInvoice || isEditItemNote)"
            :showDialog.sync="showDialogLots"
            @addRowLotGroup="addRowLotGroup"
        >
        </lots-group>

        <!--        <lots-group-->
        <!--            :showDialog.sync="showDialogLots"-->
        <!--            :itemId="form.item_id"-->
        <!--            :lots-group-all="lotsGroupAll"-->
        <!--            :lots_group="form.lots_group"-->
        <!--            :quantity="form.quantity"-->
        <!--            @addRowLotGroup="addRowLotGroup"-->
        <!--            :compromise-all-quantity="true">-->
        <!--        </lots-group>-->

        <select-lots-form
            :showDialog.sync="showDialogSelectLots"
            :documentItemId="documentItem"
            :itemId="form.item_id"
            :lots="lots"
            :quantity="form.quantity"
            :exact-quantities="Boolean(isFromInvoice || isOpenFromInvoice || isEditItemNote)"
            :exact-quantity="serialPickerExactQuantity"
            @addRowSelectLot="addRowSelectLot"
            :inputSearch="input_search_by_serie"
            :documentId="documentId"
        >
        </select-lots-form>
    </el-dialog>
</template>
<style>
.el-select-dropdown {
    margin-right: 5% !important;
    max-width: 80% !important;
}
.el-select-items .variation-child-option {
    padding-left: 34px;
    background: #faf9ff;
    height: auto;
    line-height: 1.4;
    padding-top: 6px;
    padding-bottom: 6px;
}
.el-select-items .variation-group-header {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 5px 20px 5px 20px;
    background: #f2f2f5;
    font-size: 12px;
    font-weight: 600;
    color: #606266;
}
.el-select-items .variation-group-header small {
    margin-left: auto;
    font-weight: 400;
}
.el-select-items .variation-group-header__dot {
    display: inline-block;
    width: 12px;
    height: 12px;
    border-radius: 50%;
    border: 1px solid rgba(0, 0, 0, 0.15);
}
.el-select-items .variation-badge {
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
.el-button + .el-button {
    margin-left: 0;
}
.el-select-currency {
    width: 59px;
}
</style>

<script>
import {exactAmount, exactInput, exactValue} from "../../../../helpers/exchange-rate-math"

import ItemForm from "../../items/form.vue";
import VariationChips from "../../items/partials/variation_chips.vue";
import LotsGroup from "./lots_group.vue";

import {
    calculateRowItem,
    getQuantityPrecisionByUnitType,
    resolveSelectableAffectationType
} from "../../../../helpers/functions";
import WarehousesDetail from "./select_warehouses.vue";
import SelectLotsForm from "./lots.vue";
import {serialIdKey, sameInvoiceRecordId} from "../../../../helpers/invoice-lots";

import DeferredClassicEditor from "@components/DeferredClassicEditor.vue";
import { mapActions, mapState } from "vuex/dist/vuex.mjs";
import {
    ItemOptionDescription,
    ItemSlotTooltip
} from "../../../../helpers/modal_item";
import Keypress from "vue-keypress";
import HistorySalesForm from "../../../../../../modules/Pos/Resources/assets/js/views/history/sales.vue";
import { checkPermissionEditPrices } from "@mixins/check-permission-edit-prices";
import WeightedAverageCost from "@components/items/WeightedAverageCost.vue";

export default {
    inject: {prepareSalesRate: {default: null}},
    name: "DocumentPartialItem",
    props: [
        "recordItem",
        "showDialog",
        "operationTypeId",
        "currencyTypeIdActive",
        "exchangeRateSale",
        "typeUser",
        "isEditItemNote",
        "configuration",
        "documentTypeId",
        "noteCreditOrDebitTypeId",
        "displayDiscount",
        "customerId",
        "currencyTypes",
        "isFromInvoice",
        "percentageIgv",
        "isUpdateDocument",
        "permissionEditItemPrices",
        "selectedOptionPrice",
        "documentId",
        'isCreditNote',
        'showDiscountsChargesAttributes'
    ],
    components: {
        ItemForm,
        VariationChips,
        WarehousesDetail,
        Keypress,
        LotsGroup,
        SelectLotsForm,
        HistorySalesForm,
        DeferredClassicEditor,
        WeightedAverageCost
    },
    mixins: [checkPermissionEditPrices],
    data() {
        return {
            selected_price_id: null,
            showDiscounts: true,
            extra_temp: undefined,
            can_add_new_product: false,
            loading_search: false,
            titleAction: "",
            is_client: false,
            titleDialog: "",
            resource: "documents",
            showDialogNewItem: false,
            has_list_prices: false,
            errors: {},
            form: {},
            all_items: [],
            items: [],
            tablesLoaded: false,
            tablesPromise: null,
            operation_types: [],
            all_affectation_igv_types: [],
            aux_items: [],
            affectation_igv_types: [],

            discount_types: [],
            charge_types: [],
            attribute_types: [],
            use_price: 1,
            change_affectation_igv_type_id: false,
            activePanel: 0,
            total_item: 0,
            editedOriginalPriceInput: null,
            priceDirty: false,
            priceTextDirty: false,
            catalogItemCurrencyTypeId: null,
            item_unit_types: [],
            item_unit_type: {},
            showWarehousesDetail: false,
            warehousesDetail: [],
            showListStock: false,
            search_item_by_barcode: false,
            expanded_parent_ids: [],
            isUpdateWarehouseId: null,
            showDialogLots: false,
            showDialogSelectLots: false,
            lots: [],
            value1: "hello",
            readonly_total: 0,
            itemLastPrice: null,
            value_item_last_price: 0,
            search_item_by_barcode_presentation: false,
            showDialogHistorySales: false,
            history_item_id: null,
            loading_dialog: false,
            validate_stock_add_item: false,
            //item_unit_type: {}
            input_search_by_serie: "",
            various_item: false,
            various_item_barcode: "VARIOUS_ITEM",
            itemSearchTerm: ''
        };
    },
    watch: {
        showDialog(newVal) {
            if (newVal) {
                this.itemSearchTerm = ''
            }
        }
    },
    created() {
        this.loadConfiguration();

        this.$store.commit("setConfiguration", this.configuration);
        this.initForm();
        this.$eventHub.$on("reloadDataItems", item_id => {
            this.reloadDataItems(item_id);
            this.itemSearchTerm = ''
        });
        this.$eventHub.$on("establishmentChanged", () => {
            this.getTables(true);
        });
        if (this.displayDiscount !== undefined) {
            if (this.displayDiscount == true) {
                this.showDiscounts = true;
            } else {
                this.showDiscounts = false;
            }
        }
    },
    mounted() {
        this.getTables();
        this.$eventHub.$on("reloadDataItems", item_id => {
            this.reloadDataItems(item_id);
        });

        this.$eventHub.$on("selectWarehouseId", warehouse_id => {
            this.form.warehouse_id = warehouse_id;
        });
        this.canCreateProduct();
    },
    computed: {
        serialPickerExactQuantity() {
            if (!(this.isFromInvoice || this.isOpenFromInvoice || this.isEditItemNote)) return null;
            try { return this.currentExactQuantity().fraction(); }
            catch (_) { return null; }
        },
        isExportation() {
            return ['0201', '0202', '0203'].includes(this.operationTypeId);
        },
        ...mapState([
            "colors",
            "CatItemUnitsPerPackage",
            "CatItemMoldProperty",
            "CatItemUnitBusiness",
            "CatItemStatus",
            "CatItemPackageMeasurement",
            "CatItemMoldCavity",
            "CatItemProductFamily",
            "CatItemSize",
            "extra_colors",
            "extra_CatItemUnitsPerPackage",
            "extra_CatItemMoldProperty",
            "extra_CatItemSize",
            "extra_CatItemUnitBusiness",
            "extra_CatItemStatus",
            "extra_CatItemPackageMeasurement",
            "extra_CatItemMoldCavity",
            "extra_CatItemProductFamily",
            "deb",
            "config"
        ]),
        canShowExtraData: function() {
            if (
                this.config &&
                this.config.show_extra_info_to_item !== undefined
            ) {
                return this.config.show_extra_info_to_item;
            }
            return false;
        },
        showLots() {
            // if (
            //     this.form.item_id &&
            //     this.form.item.lots_enabled &&
            //     this.form.lots_group.length > 0
            // )

            if (this.form.item_id && this.form.item.lots_enabled) {
                return true;
            }

            return false;
        },
        showSeries() {
            if (this.form.item_id && this.form.item.series_enabled) {
                return true;
            }
            return false;
        },
        documentItem() {

            if (
                this.recordItem !== undefined &&
                this.recordItem !== null &&
                this.recordItem.id !== undefined &&
                this.recordItem.id !== 0
            ) {
                this.form.document_item_id = this.recordItem.id;
                return this.recordItem.id;
            }
            return this.form.document_item_id;
        },
        edit_unit_price() {
            if (this.typeUser === "admin") {
                return true;
            }
            if (this.typeUser === "seller") {
                return this.config.allow_edit_unit_price_to_seller;
            }
            return false;
        },
        applyChangeCurrencyItem() {
            if (this.configuration)
                return this.configuration.change_currency_item;

            return false;
        },
        enabledSearchFactoryCodeItems() {
            if (this.configuration)
                return this.configuration.search_factory_code_items ? 1 : 0;
            return 0;
        },
        isOpenFromInvoice() {
            if (this.isFromInvoice !== undefined && this.isFromInvoice)
                return this.isFromInvoice;

            return false;
        },
        showSpecialData() {
            return (
                this.recordItem == null ||
                this.recordItem == undefined ||
                (!_.isEmpty(this.recordItem) && this.isOpenFromInvoice)
            );
        },
        applyRestrictSaleItemsCpe() {
            if (this.configuration)
                return this.configuration.restrict_sale_items_cpe;

            return false;
        },
        isRestrictedForSale() {
            return (
                this.applyRestrictSaleItemsCpe &&
                this.isOpenFromInvoice &&
                (this.form.item != undefined &&
                    this.form.item.restrict_sale_cpe)
            );
        },
        hasSelectedItem() {
            return this.form.item_id && !_.isEmpty(this.form.item);
        },
        canAddDescriptionToDocumentItem() {
            if (this.configuration)
                return this.configuration.add_description_to_document_item;

            return false;
        },
        hasFractionalQuantity() {
            return (
                this.form &&
                this.form.item &&
                getQuantityPrecisionByUnitType(this.form.item.unit_type_id) > 0
            );
        },
        quantityStep() {
            return this.hasFractionalQuantity ? 0.01 : 1;
        },
        configShowLastPriceSale() {
            return _.has(this.configuration, "show_last_price_sale")
                ? this.configuration.show_last_price_sale
                : false;
        }
    },
    methods: {
        async addItemQuickSale(item, operation_type_id) {
            // console.log("addItemQuickSale", item.id)

            const operation_type = _.find(this.operation_types, {
                id: operation_type_id
            });
            if (!operation_type)
                throw new Error(
                    "No se pudo cargar el tipo de operación del documento, intente dentro de unos segundos."
                );

            this.form.item_id = item.id;
            this.items = [{ ...item }];
            this.affectation_igv_types = _.filter(
                this.all_affectation_igv_types,
                { exportation: operation_type.exportation }
            );

            await this.changeItem();
            await this.generalSleep(500);

            const add_item = await this.clickAddItem();

            if (add_item == null || add_item == undefined) return add_item;

            throw new Error("No se pudo agregar el producto.");
        },
        ...mapActions(["loadConfiguration", "clearExtraInfoItem"]),
        hasAttributes() {
            if (
                this.form.item !== undefined &&
                this.form.item.attributes !== undefined &&
                this.form.item.attributes !== null &&
                this.form.item.attributes.length > 0
            ) {
                return true;
            }

            return false;
        },
        ItemSlotTooltipView(item) {
            return ItemSlotTooltip(item);
        },
        ItemOptionDescriptionView(item) {
            return ItemOptionDescription(item);
        },
        getTables(force = false) {
            if (this.tablesLoaded && !force) return Promise.resolve();
            if (this.tablesPromise && !force) return this.tablesPromise;

            this.tablesPromise = this.$http.get(`/${this.resource}/item/tables`).then(response => {
                let data = response.data;
                this.all_items = data.items;
                this.operation_types = data.operation_types;
                this.all_affectation_igv_types = data.affectation_igv_types;

                this.discount_types = data.discount_types;
                this.charge_types = data.charge_types;
                this.attribute_types = data.attribute_types;
                this.is_client = data.is_client;
                this.validate_stock_add_item = data.validate_stock_add_item;

                if (this.canShowExtraData) {
                    this.$store.commit("setColors", data.colors);
                    this.$store.commit(
                        "setCatItemUnitsPerPackage",
                        data.CatItemUnitsPerPackage
                    );
                    this.$store.commit("setCatItemStatus", data.CatItemStatus);
                    this.$store.commit(
                        "setCatItemMoldCavity",
                        data.CatItemMoldCavity
                    );
                    this.$store.commit(
                        "setCatItemMoldProperty",
                        data.CatItemMoldProperty
                    );
                    this.$store.commit(
                        "setCatItemUnitBusiness",
                        data.CatItemUnitBusiness
                    );
                    this.$store.commit(
                        "setCatItemPackageMeasurement",
                        data.CatItemPackageMeasurement
                    );
                    this.$store.commit(
                        "setCatItemProductFamily",
                        data.CatItemPackageMeasurement
                    );
                    this.$store.commit("setCatItemSize", data.CatItemSize);
                }
                this.$store.commit("setConfiguration", data.configuration);
                this.filterItems();
                this.tablesLoaded = true;
            }).finally(() => {
                this.tablesPromise = null;
            });
            return this.tablesPromise;
        },
        canCreateProduct() {
            if (this.typeUser === "admin") {
                this.can_add_new_product = true;
            } else if (this.typeUser === "seller") {
                if (
                    this.config !== undefined &&
                    this.config.seller_can_create_product !== undefined
                ) {
                    this.can_add_new_product = this.config.seller_can_create_product;
                }
            }
            return this.can_add_new_product;
        },
        normalizeDecimal(value) {
            if (value === null || value === undefined || value === "") {
                return value;
            }

            return String(value).replace(",", ".");
        },
        onQuantityChange(value) {
            const normalized = this.normalizeDecimal(value);
            let quantity;
            try { quantity = exactAmount(normalized || '0'); }
            catch (_) { this.errors = {...this.errors, quantity: ['Ingrese una cantidad decimal válida.']}; return; }
            if (this.errors) delete this.errors.quantity;
            const input = this.form.quantity_input;
            const inputQuantity = input ? exactAmount(input.amount).dividedBy(input.unit_price) : null;
            if (this.recordItem?._from_delivery_order) {
                const original = inputQuantity ?? exactValue(this.form, 'quantity');
                const displayed = original.decimal();
                if (quantity.compare(displayed) !== 0) {
                    try {
                        this.form.quantity_input = {amount: exactInput(normalized || '0'), unit_price: '1'};
                    } catch (error) {
                        this.form.quantity = displayed;
                        this.errors = {...this.errors, quantity: [error.message]};
                        return;
                    }
                }
            } else if (inputQuantity && quantity.decimal() !== inputQuantity.decimal()) {
                this.form.quantity_input = null;
            }
            this.form.quantity = normalized;
            this.calculateTotal();
        },
        validateQuantity() {
            if (this.isFromInvoice || this.isOpenFromInvoice) {
                try {
                    this.form.quantity = this.normalizeDecimal(this.form.quantity || '0');
                    const quantity = this.currentExactQuantity();
                    if (this.form.item.calculate_quantity) {
                        if (quantity.compare(0) <= 0) throw new Error('Indique una cantidad mayor que cero.');
                    } else if (quantity.compare(this.getMinQuantity()) < 0) {
                        this.setMinQuantity();
                        this.form.quantity_input = {amount: this.form.quantity, unit_price: '1'};
                    }
                    this.calculateTotal();
                    return true;
                } catch (error) {
                    this.$message.error(error.message);
                    return false;
                }
            }
            if (!this.form.quantity) {
                this.setMinQuantity();
            }

            let quantity;
            try { quantity = exactAmount(this.normalizeDecimal(this.form.quantity)); }
            catch (_) { this.$message.error('Ingrese una cantidad decimal válida.'); return false; }
            if (quantity.compare(this.getMinQuantity()) <= 0) {
                this.setMinQuantity();
            }

            this.calculateTotal();
        },
        changeValidateQuantity(event) {
            this.form.quantity_input = null;
            this.calculateTotal();
        },
        getMinQuantity() {
            return 0.01;
        },
        setMinQuantity() {
            this.form.quantity = String(this.getMinQuantity());
        },
        adjustInvoiceQuantity(step) {
            const minimum = exactAmount(this.getMinQuantity());
            const requested = this.currentExactQuantity().plus(step);
            const quantity = requested.compare(minimum) < 0 ? minimum : requested;
            this.form.quantity = quantity.decimal();
            // quantity_input represents a quotient. Use the reciprocal to keep the exact quantity.
            this.form.quantity_input = {amount: '1', unit_price: exactAmount(1).dividedBy(quantity).fraction()};
            this.calculateTotal();
        },
        clickDecrease() {
            if (this.isFromInvoice || this.isOpenFromInvoice) {
                this.adjustInvoiceQuantity(exactAmount(0).minus(this.quantityStep || 1));
                return;
            }
            this.form.quantity_input = null;
            this.form.quantity = exactAmount(this.form.quantity).minus(this.quantityStep || 1).decimal();

            if (exactAmount(this.form.quantity).compare(this.getMinQuantity()) <= 0) {
                this.setMinQuantity();
                return;
            }

            this.calculateTotal();
        },
        clickIncrease() {
            if (this.isFromInvoice || this.isOpenFromInvoice) {
                this.adjustInvoiceQuantity(this.quantityStep || 1);
                return;
            }
            this.form.quantity_input = null;
            this.form.quantity = exactAmount(this.form.quantity).plus(this.quantityStep || 1).decimal();
            this.calculateTotal();
        },
        async searchRemoteItems(input) {
            this.itemSearchTerm = input;

            if (input.length > 2) {
                this.loading_search = true;
                const params = {
                    input: input,
                    search_by_barcode: this.search_item_by_barcode ? 1 : 0,
                    search_item_by_barcode_presentation: this
                        .search_item_by_barcode_presentation
                        ? 1
                        : 0,
                    search_factory_code_items: this
                        .enabledSearchFactoryCodeItems
                };
                await this.$http
                    .get(`/${this.resource}/search-items/`, { params })
                    .then(response => {
                        this.items = response.data.items;
                        this.enabledSearchItemsBarcode(input);
                        this.enabledSearchItemBySeries(input);
                        if (this.items.length == 0) {
                            this.filterItems();
                            this.items = [];
                        }
                    })
                    .catch(() => {
                        this.$message.error('No se pudo completar la búsqueda de productos');
                    })
                    .then(() => {
                        // se ejecuta siempre: evita que el "Cargando..." quede colgado si la petición falla
                        this.loading_search = false;
                    });
            } else {
                await this.filterItems();
            }
        },
        filterItems() {
            this.items = this.all_items;
        },
        enabledSearchItemsBarcode(input) {
            if (this.search_item_by_barcode) {
                if (this.$refs.selectBarcode) {
                    this.$refs.selectBarcode.$data.selectedLabel = "";
                }

                //busqueda por presentacion
                if (this.search_item_by_barcode_presentation) {
                    if (this.items.length == 1) {
                        const item_unit_type = _.find(
                            this.items[0].item_unit_types,
                            { barcode: input }
                        );

                        if (!_.isEmpty(item_unit_type)) {
                            this.form.item_id = this.items[0].id;
                            this.$refs.selectBarcode.blur();
                            this.changeItem();
                            this.selectedPrice(item_unit_type);
                        }
                    }
                }
                //busqueda comun
                else {
                    if (this.items.length == 1) {
                        this.form.item_id = this.items[0].id;
                        if (this.$refs.selectBarcode) {
                            this.$refs.selectBarcode.blur();
                        }
                        this.changeItem();
                    }
                }
            }
        },
        async enabledSearchItemBySeries(input) {
            if (this.config.search_item_by_series && this.items.length == 1) {
                if (
                    this.items[0].lots.length > 0 &&
                    this.items[0].name !== input &&
                    this.items[0].description !== input &&
                    this.items[0].internal_id !== input
                ) {
                    this.form.item_id = this.items[0].id;

                    this.changeItem();

                    // los lotes se consultan al abrir modal
                    this.lots = await this.form.item.lots.map(lot => {
                        lot.has_sale = true;
                    });
                    // modal cambia la forma de leer las series
                    // this.input_search_by_serie = input
                    this.showDialogSelectLots = true;

                    // await this.clickAddItem()
                    this.$refs.selectSearchNormal.$data.selectedLabel = "";
                    // this.$notify({title: "Serie ubicada", message: "Producto añadido!", type: "success", duration: 1200});
                }
            }

            if (this.config.search_item_by_series && this.items.length == 0) {
                this.$notify({
                    title: "Serie no ubicada",
                    message: "",
                    type: "warning",
                    duration: 1200
                });
            }
        },
        filterMethod(query) {
            let item = _.find(this.items, { internal_id: query });

            if (item) {
                this.form.item_id = item.id;
                this.changeItem();
            }
        },
        clickWarehouseDetail() {
            if (!this.form.item_id) {
                return this.$message.error("Seleccione un item");
            }

            let item = _.find(this.items, { id: this.form.item_id });

            this.warehousesDetail = item.warehouses;
            this.showWarehousesDetail = true;
        },
        // filterItems(){
        //     this.items = this.items.filter(item => item.warehouses.length >0)
        // },
        initForm() {
            this.errors = {};
            this.readonly_total = 0;
            this.editedOriginalPriceInput = null;
            this.priceDirty = false;
            this.priceTextDirty = false;
            this.catalogItemCurrencyTypeId = null;

            this.form = {
                // category_id: [1],
                // edit: false,
                item_id: null,
                item: {},
                affectation_igv_type_id: null,
                affectation_igv_type: {},



                suggested_price: 0,
                quantity: '1',
                quantity_input: null,
                source_sale_note_items: [],
                price_input: null,
                unit_price: 0,
                unit_price_value: 0,
                input_unit_price: 0,
                input_unit_price_value: 0,
                charges: [],
                discounts: [],
                attributes: [],
                has_igv: null,
                is_set: false,
                item_unit_types: [],

                series_enabled: false,
                warehouse_id: null,
                lots_group: [],
                IdLoteSelected: null,
                document_item_id: null,
                name_product_pdf: ""
            };

            this.activePanel = 0;
            this.total_item = 0;
            this.item_unit_type = {};
            this.lots = [];
            this.has_list_prices = false;
        },
        // initializeFields() {
        //     this.form.affectation_igv_type_id = this.affectation_igv_types[0].id
        // },
        async create() {

            await this.getTables();

            // const inputEl = this.$refs.inputQuantity.$el.querySelector('input');
            // console.log('Input interno:', inputEl);
            this.extra_temp = undefined;

            this.titleDialog = this.recordItem
                ? " Editar Producto o Servicio"
                : " Agregar Producto o Servicio";
            this.titleAction = this.recordItem ? " Editar" : " Agregar";
            let operation_type = await _.find(this.operation_types, {
                id: this.operationTypeId
            });
            if (!operation_type) {
                this.$message.error("No se pudo cargar el tipo de operación del documento. Intente de nuevo.");
                return;
            }
            this.affectation_igv_types = await _.filter(
                this.all_affectation_igv_types,
                { exportation: operation_type.exportation }
            );
            //

            if (this.recordItem) {
                if (
                    this.recordItem.item !== undefined &&
                    this.recordItem.item.extra !== undefined
                ) {
                    this.extra_temp = this.recordItem.item.extra;
                }

                await this.reloadDataItems(this.recordItem.item_id);
                this.form.item_id = await this.recordItem.item_id;
                await this.changeItem();
                if (
                    this.recordItem.item.barcode === this.various_item_barcode
                ) {
                    this.various_item = true;
                    this.form.item.description = this.recordItem.item.description;
                } else {
                    this.various_item = false;
                }
                this.form.quantity = this.normalizeDecimal(this.recordItem.quantity);
                this.form.unit_price_value = this.recordItem.input_unit_price_value;
                this.restoreEditedPrice();

                this.form.warehouse_id = this.recordItem.warehouse_id;
                this.isUpdateWarehouseId = this.recordItem.warehouse_id;

                if (this.isOpenFromInvoice) {
                    this.form.attributes = this.recordItem.attributes;
                    this.form.charges = this.recordItem.charges;
                }

                if (this.isEditItemNote) {
                    if (!this.editedOriginalPriceInput) {
                        this.form.item.currency_type_id = this.currencyTypeIdActive;
                        this.form.item.currency_type_symbol = this.currencyTypeIdActive == "VES" ? "Bs." : "$";
                    }

                    if (
                        this.documentTypeId == "07" &&
                        this.noteCreditOrDebitTypeId == "07"
                    ) {
                        this.form.document_item_id = this.recordItem.id
                            ? this.recordItem.id
                            : this.recordItem.document_item_id;
                        this.form.item.lots = this.recordItem.item.lots;
                        await this.regularizeLots();
                        this.lots = this.form.item.lots;
                    }
                } else {
                    this.form.item.lots = this.recordItem.item.lots;
                    this.lots = this.recordItem.item.lots;
                }

                this.setPresentationEditItem();

                if (this.recordItem.item.name_product_pdf) {
                    this.form.name_product_pdf = this.recordItem.item.name_product_pdf;
                }
                // if(this.recordItem.name_product_pdf){
                //     this.form.name_product_pdf = this.recordItem.name_product_pdf
                // }

                if (this.recordItem.item.change_free_affectation_igv) {
                    this.form.affectation_igv_type_id = "15";
                    this.form.item.change_free_affectation_igv = true;
                } else {
                    if (this.recordItem.item.original_affectation_igv_type_id) {
                        this.form.affectation_igv_type_id = this.recordItem.item.original_affectation_igv_type_id;
                    }
                }
                if (this.isOpenFromInvoice) {
                    this.form.discounts = this.prepareDiscountsForEdit(this.recordItem.discounts);
                }
                this.restoreEditedQuantity();

                if (this.recordItem.item.exchanged_for_points)
                    this.form.item.exchanged_for_points = this.recordItem.item.exchanged_for_points;
            } else {
                this.isUpdateWarehouseId = null;

                if (this.various_item) {
                    await this.setFocusSelectItem();
                }
            }
            this.$refs.selectSearchNormal.$el
                .getElementsByTagName("input")[0]
                .focus();
        },
        setPresentationEditItem() {
            if (!_.isEmpty(this.recordItem.item.presentation)) {
                if (this.isFromInvoice || this.isOpenFromInvoice || this.isEditItemNote) {
                    const presentation = {...this.recordItem.item.presentation};
                    this.item_unit_type = presentation;
                    this.form.item_unit_type_id = presentation.id;
                    this.form.item.unit_type_id = presentation.unit_type_id;
                    this.selected_price_id = null;
                    return;
                }
                this.selectedPrice(this.recordItem.item.presentation);
                this.getSelectedClass(this.recordItem.item.presentation);
            }
        },
        async regularizeLots() {
            if (this.form.document_item_id && this.form.item.lots.length > 0) {
                await this.$http
                    .get(
                        `/${this.resource}/regularize-lots/${
                            this.form.document_item_id
                        }`
                    )
                    .then(response => {
                        const all_lots = this.form.item.lots;
                        if (!Array.isArray(response.data)) return;
                        const available = new Set(response.data.map(lot => serialIdKey(lot.id)));
                        available.delete(null);

                        const retained = all_lots.filter(lot => available.has(serialIdKey(lot.id)));
                        all_lots.splice(0, all_lots.length, ...retained);
                    })
                    .catch(error => {})
                    .then(() => {});
            }
        },
        itemToDocumentConversion() {
            const itemCurrency = this.form.item.currency_type_id || this.currencyTypeIdActive;
            if (itemCurrency === this.currencyTypeIdActive) return exactAmount(1);
            const rate = exactAmount(this.exchangeRateSale);
            return itemCurrency === 'VES' ? exactAmount(1).dividedBy(rate) : rate;
        },
        prepareDiscountsForEdit(discounts) {
            const list = discounts ? Object.values(discounts) : [];
            const ivaFactor = this.form.affectation_igv_type_id === '10' ? exactAmount(1).plus(this.percentageIgv) : exactAmount(1);

            return list.map(discount => {
                const row = {...discount};

                if (row.is_amount) {
                    // Los descuentos guardados usan la moneda documental. El input usa la del precio.
                    const onBase = row.discount_type?.base || row.discount_type_id === '00';
                    const stored = exactAmount(row.amount_exact ?? row.amount_without_rounded ?? row.amount ?? '0');
                    const gross = stored.times(onBase ? ivaFactor : 1).dividedBy(this.itemToDocumentConversion());
                    row.amount = gross.decimal();
                    row._edit_fixed_gross = {input: row.amount, exact: gross.fraction()};
                }

                return row;
            });
        },
        clickAddDiscount() {
            this.form.discounts.push({
                discount_type_id: "00",
                discount_type: _.find(this.discount_types, { id: "00" }) || null,
                description: null,
                percentage: 0,
                factor: 0,
                amount: 0,
                base: 0,
                amount_exact: 0,
                is_amount: false,
                use_input_amount: true
            });
        },
        clickRemoveDiscount(index) {
            this.form.discounts.splice(index, 1);
        },
        changeDiscountType(index) {
            let discount_type_id = this.form.discounts[index].discount_type_id;
            this.form.discounts[index].discount_type = _.find(
                this.discount_types,
                { id: discount_type_id }
            );
        },
        forgetRestoredDiscount(discount, event) {
            // Element UI can suppress its input emission when the decimal equals the visible value.
            if (event.isComposing || event.target?.tagName !== 'INPUT') return;
            delete discount._edit_fixed_gross;
        },
        changeIsDiscountAmount(index) {
            const discount = this.form.discounts[index];
            delete discount._edit_fixed_gross;
            discount.amount = 0;
            discount.percentage = 0;
        },
        clickAddCharge() {
            this.form.charges.push({
                charge_type_id: null,
                charge_type: null,
                description: null,
                percentage: 0,
                factor: 0,
                amount: 0,
                base: 0
            });
        },
        clickRemoveCharge(index) {
            this.form.charges.splice(index, 1);
        },
        changeChargeType(index) {
            let charge_type_id = this.form.charges[index].charge_type_id;
            this.form.charges[index].charge_type = _.find(this.charge_types, {
                id: charge_type_id
            });
        },
        clickAddAttribute() {
            this.form.attributes.push({
                attribute_type_id: null,
                description: null,
                value: null,
                start_date: null,
                end_date: null,
                duration: null
            });
        },
        clickRemoveAttribute(index) {
            this.form.attributes.splice(index, 1);
        },
        changeAttributeType(index) {
            let attribute_type_id = this.form.attributes[index]
                .attribute_type_id;
            let attribute_type = _.find(this.attribute_types, {
                id: attribute_type_id
            });
            this.form.attributes[index].description =
                attribute_type.description;
            this.inputAttribute(index);
        },
        inputAttribute(index) {
            let value = this.form.attributes[index].value;
            let hotelAttributes = ["4003", "4004"];

            this.form.attributes[index].start_date = hotelAttributes.includes(
                this.form.attributes[index].attribute_type_id
            )
                ? value
                : null;
        },
        close() {
            this.initForm();
            this.$emit("update:showDialog", false);
        },
        toggleExpandVariations(option) {
            const index = this.expanded_parent_ids.indexOf(option.id)
            if (index === -1) {
                this.expanded_parent_ids.push(option.id)
            } else {
                this.expanded_parent_ids.splice(index, 1)
            }
        },
        variationsTotalStock(option) {
            return (option.variations || [])
                .reduce((total, variation) => total.plus(variation.stock || '0'), exactAmount(0))
                .decimal()
        },
        variationGroups(option) {
            const groups = []
            const index = {}

            ;(option.variations || []).forEach(variation => {
                const attributes = variation.variation_attributes || []
                const color_attribute = attributes.find(attribute => attribute.color)
                const key = color_attribute ? `color-${color_attribute.value}` : 'sin-color'

                if (!index[key]) {
                    index[key] = {
                        key,
                        name: color_attribute ? color_attribute.value : null,
                        color: color_attribute ? color_attribute.color : null,
                        stock: exactAmount(0),
                        variations: [],
                    }
                    groups.push(index[key])
                }

                index[key].stock = index[key].stock.plus(variation.stock || '0')
                index[key].variations.push({
                    ...variation,
                    rest_attributes: attributes.filter(attribute => attribute !== color_attribute),
                })
            })

            return groups
        },
        formatVariationStock(stock) {
            return exactAmount(stock || '0').decimal(2)
        },
        variationStockClass(variation) {
            const stock = exactAmount(variation.stock || '0')
            if (stock.compare(0) <= 0) return 'text-danger'
            return stock.compare(variation.stock_min || '0') <= 0 ? 'text-warning' : 'text-success'
        },
        async selectVariation(variation) {
            this.loading_search = true
            try {
                const response = await this.$http.get(`/${this.resource}/search/item/${variation.id}`)
                const full_item = (response.data.items || [])[0]
                if (!full_item) {
                    return this.$message.error('No se pudo cargar la variación seleccionada')
                }
                const existingIndex = this.items.findIndex(row => sameInvoiceRecordId(row.id, full_item.id));
                if (existingIndex === -1) {
                    this.items.push(full_item)
                } else {
                    this.items.splice(existingIndex, 1, full_item)
                }
                this.form.item_id = full_item.id
                if (this.$refs.selectSearchNormal) {
                    this.$refs.selectSearchNormal.blur()
                }
                await this.changeItem()
            } finally {
                this.loading_search = false
            }
        },
        async changeItem() {
            const selected_item = this.items.find(row => sameInvoiceRecordId(row.id, this.form.item_id));
            if (!selected_item) {
                return;
            }

            // El padre con variaciones no es vendible: se expande para elegir una variación
            if (selected_item.variations_count > 0) {
                this.form.item_id = null;
                if (this.showDialog && !this.search_item_by_barcode) {
                    if (!this.expanded_parent_ids.includes(selected_item.id)) {
                        this.expanded_parent_ids.push(selected_item.id);
                    }
                    this.$nextTick(() => {
                        if (this.$refs.selectSearchNormal) {
                            this.$refs.selectSearchNormal.visible = true;
                        }
                    });
                } else {
                    this.$message.warning('Este producto tiene variaciones: selecciona una variación específica');
                }
                return;
            }

            this.clearExtraInfoItem();

            this.clearExtraInfoItem()

            this.form.item_id = selected_item.id;
            this.form.item = {...selected_item};
            this.form.item = this.setExtraFieldOfitem(this.form.item)
            this.catalogItemCurrencyTypeId = this.form.item.currency_type_id;
            this.form.item_unit_types = selected_item.item_unit_types
            this.form.unit_price_value = this.form.item.sale_unit_price;
            this.form.has_igv = this.isExportation ? false : this.form.item.has_igv;
            if (this.isFromInvoice) this.editedOriginalPriceInput = null;

            // Aplicar precio según la opción seleccionada
            if (this.selectedOptionPrice !== 1 && this.form.item_unit_types.length) {
                let price_label_id = null;
                if (typeof this.selectedOptionPrice === 'string') {
                    if (this.selectedOptionPrice.startsWith('price_label_')) {
                        price_label_id = this.selectedOptionPrice.replace('price_label_', '');
                    } else if (this.selectedOptionPrice.startsWith('price')) {
                        price_label_id = this.selectedOptionPrice.replace('price', '');
                    }
                }

                if (price_label_id) {
                    let first_list = this.form.item_unit_types[0];
                    if (first_list.prices && Array.isArray(first_list.prices)) {
                        const foundPrice = first_list.prices.find(p => this.isFromInvoice
                            ? String(p.price_label_id) === price_label_id
                            : p.price_label_id === parseInt(price_label_id));
                        if (foundPrice && (this.isFromInvoice ? exactValue(foundPrice, 'price').compare(0) > 0 : Number(foundPrice.price) > 0)) {
                            this.selectedPrice(first_list, foundPrice);
                        }
                    }
                }
            }

            this.lots = this.form.item.lots;

            // ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES
            const selectableAffectation = resolveSelectableAffectationType(
                this.isExportation ? "EXP" : this.form.item.sale_affectation_igv_type_id,
                this.affectation_igv_types,
                this.isExportation
            );
            this.form.affectation_igv_type_id = selectableAffectation
                ? selectableAffectation.id
                : null;
            // ######### FIN CAMBIO CATÁLOGOS DE NOMBRES
            this.form.quantity = 1;
            this.cleanTotalItem();
            this.showListStock = true;
            this.readonly_total = this.form.unit_price_value;

            //asignar variables isc




            if (this.hasAttributes()) {
                const contex = this;
                this.form.item.attributes.forEach(row => {
                    contex.form.attributes.push({
                        attribute_type_id: row.attribute_type_id,
                        description: row.description,
                        value: row.value,
                        start_date: row.start_date,
                        end_date: row.end_date,
                        duration: row.duration
                    });
                });
            }

            this.form.lots_group = this.form.item.lots_group;
            this.setExtraElements(this.form.item);

            // if (!this.recordItem) {
            //     await this.form.item.warehouses.forEach(element => {
            //         if(element.checked){
            //             this.form.warehouse_id = element.warehouse_id
            //         }
            //     });
            // }

            //this.item_unit_types = this.form.item.item_unit_types;
            //(this.item_unit_types.length > 0) ? this.has_list_prices = true : this.has_list_prices = false;
            if (
                this.form.item.name_product_pdf &&
                this.config.item_name_pdf_description
            ) {
                this.form.name_product_pdf = this.form.item.name_product_pdf;
            }

            this.addDescriptionToDocumentItem();

            this.getLastPriceItem();
        },
        addDescriptionToDocumentItem() {
            if (this.canAddDescriptionToDocumentItem) {
                const name = this.form.item.description
                    ? `<p>${this.form.item.description}</p>`
                    : "";
                const description = this.form.item.name
                    ? `<p>${this.form.item.name}</p>`
                    : "";

                this.form.name_product_pdf = `${name}${description}`;
            }
        },
        focusTotalItem(change) {
            if (!change && this.form.item.calculate_quantity) {
                this.$refs.total_item.$el
                    .getElementsByTagName("input")[0]
                    .focus();
                this.total_item = this.form.unit_price_value;
            }
        },
        // ######## INICIO CALCULOS EXACTOS SAB ########
        restoreEditedPrice(saved = this.recordItem?.price_input || this.recordItem?.calculation_snapshot?.inputs?.price_input) {
            this.editedOriginalPriceInput = null;
            if (!saved) return;
            const amount = exactAmount(saved.amount);
            this.editedOriginalPriceInput = {...saved, amount:amount.fraction(), display:amount.decimal(),
                catalog_currency_type_id:this.form.item.currency_type_id};
            this.form.item.currency_type_id = saved.currency_type_id;
            this.form.item.currency_type_symbol = saved.currency_type_id === 'VES' ? 'Bs.' : '$';
            this.form.unit_price_value = amount.decimal();
            this.form.has_igv = saved.includes_iva !== false;
        },
        markManualPrice() { if (this.isFromInvoice) { this.priceDirty = true; this.priceTextDirty = true; } },
        onManualPriceInput() { this.markManualPrice(); this.calculateQuantity(); },
        selectManualPrice(row, price) { if (this.isFromInvoice) { this.priceDirty = true; this.priceTextDirty = false; } return this.selectedPrice(row, price); },
        currentPriceInputAmount() {
            const original = this.editedOriginalPriceInput;
            const displayed = String(this.form.unit_price_value || '0');
            if (!this.priceTextDirty && original && exactAmount(displayed).compare(original.display) === 0
                && this.form.item.currency_type_id === original.currency_type_id
                && (this.form.has_igv !== false) === (original.includes_iva !== false)) {
                return original.amount;
            }
            return displayed;
        },
        restoreEditedQuantity() {
            const row = this.recordItem;
            this.form.record_id = row.record_id || row.id || null;
            this.form.source_sale_note_items = (row.source_sale_note_items || []).map(source => ({...source}));
            this.form.source_item_id = row.source_item_id || null;
            this.form._from_delivery_order = !!row._from_delivery_order;
            this.form.source_price_mode = row.source_price_mode || null;
            this.form.quantity = this.normalizeDecimal(row.quantity);
            this.form.calculation_snapshot = row.calculation_snapshot || null;
            this.form.quantity_input = row.quantity_input || row.calculation_snapshot?.inputs?.quantity_input || null;
            if (this.form.item.calculate_quantity) {
                const price = this.isFromInvoice ? this.currentPriceInputAmount() : this.form.unit_price_value || '0';
                this.total_item = exactValue(row, 'quantity').times(price).decimal();
            }
            this.calculateTotal();
        },
        calculateQuantity() {
            if (this.form.item.calculate_quantity) {
                const price = this.isFromInvoice ? this.currentPriceInputAmount() : String(this.form.unit_price_value || '0');
                if (exactAmount(price).compare(0) > 0) {
                    this.form.quantity_input = {amount: String(this.total_item || '0'), unit_price: price};
                    this.form.quantity = exactAmount(this.total_item || '0').dividedBy(price).decimal();
                }
            }
            this.calculateTotal();
        },
        currentExactQuantity() {
            if (this.form.quantity_input) return exactAmount(this.form.quantity_input.amount).dividedBy(this.form.quantity_input.unit_price);
            if (this.form.calculation_snapshot && exactValue(this.form, 'quantity').decimal() === exactAmount(this.form.quantity || '0').decimal()) {
                return exactValue(this.form, 'quantity');
            }
            return exactAmount(this.form.quantity || '0');
        },
        calculateTotal() {
            const quantity = this.form.quantity_input
                ? exactAmount(this.form.quantity_input.amount).dividedBy(this.form.quantity_input.unit_price)
                : this.currentExactQuantity();
            const price = this.isFromInvoice ? this.currentPriceInputAmount() : this.form.unit_price_value || '0';
            this.readonly_total = quantity.times(price).decimal();
        },
        // ######## FIN CALCULOS EXACTOS SAB ########
        cleanTotalItem() {
            this.total_item = null;
        },
        async validateCurrentStock() {
            this.loading_dialog = true;
            const quantity = this.currentExactQuantity();
            const data = {
                item_id: this.form.item_id,
                quantity: quantity.decimal(),
                quantity_exact: quantity.fraction(),
                warehouse_id: this.form.warehouse_id,
                presentation: this.item_unit_type
            };

            try {
                const response = await this.$http.post('/validate-current-item-stock', data);
                return response.data;
            } finally {
                this.loading_dialog = false;
            }
        },
        applyValidateStock() {
            return (
                this.validate_stock_add_item &&
                (this.isFromInvoice !== undefined && this.isFromInvoice) &&
                (this.isUpdateDocument !== undefined && !this.isUpdateDocument)
            );
        },
        async clickAddItem() {
            if (this.prepareSalesRate && !await this.prepareSalesRate()) return false
            if (this.isExportation && this.form.item.unit_type_id === 'SERV') {
                this.$message.error('La exportación de servicios todavía no está habilitada.');
                return false;
            }
            if (!resolveSelectableAffectationType(this.form.affectation_igv_type_id, this.affectation_igv_types, this.isExportation)) {
                this.$message.error('Seleccione una afectación de IVA vigente: Gravado o Exento.');
                return false;
            }
            if (this.isRestrictedForSale)
                return this.$message.error(
                    "No puede agregar el producto, está restringido para venta."
                );

            if (
                !this.form.item.description ||
                !this.form.item.description.trim().length
            ) {
                return this.$message.error("La descripción es requerida");
            }

            const displayedPrice = String(this.form.unit_price_value);
            const validPriceSyntax = /^\d+(?:\.\d{0,12})?$/.test(displayedPrice);
            const priceInputAmount = validPriceSyntax ? this.currentPriceInputAmount() : null;
            if (!validPriceSyntax || exactAmount(this.isFromInvoice ? priceInputAmount : displayedPrice).compare(0) <= 0) {
                return this.$message.error("El Precio Unitario debe ser mayor a 0");
            }

            // if(this.form.quantity < this.getMinQuantity()){
            //     return this.$message.error(`La cantidad no puede ser inferior a ${this.getMinQuantity()}`);
            // }
            if (this.validateQuantity() === false) return false;

            if (this.applyValidateStock()) {
                const validate_current_stock = await this.validateCurrentStock();
                if (!validate_current_stock.success)
                    return this.$message.error(validate_current_stock.message);
            }

            if (this.form.item.lots_enabled) {
                if (!this.form.IdLoteSelected)
                    return this.$message.error("Debe seleccionar lote.");
            }
            let extra = this.form.item.extra;

            if (this.validateTotalItem().total_item) return;

            let affectation_igv_type_id = this.form.affectation_igv_type_id;
            // let unit_price = (this.form.has_igv) ? this.form.unit_price_value : this.form.unit_price_value * 1.18;
            const originalPrice = this.editedOriginalPriceInput;
            let exactUnitPrice = exactAmount(priceInputAmount);
            let unit_price = exactUnitPrice.decimal();
            if (this.form.has_igv === false) {
                if (
                    affectation_igv_type_id === "20" ||
                    affectation_igv_type_id === "21" ||
                    affectation_igv_type_id === "EXP"
                ) {
                    // do nothing
                    // exonerado de igv
                } else {
                    exactUnitPrice = exactUnitPrice.times(exactAmount(1).plus(this.percentageIgv));
                    unit_price = exactUnitPrice.decimal();
                }
            }

            //validar precio compra y venta
            if (this.config.condition_sale_purchase_price_to_item || this.configuration?.validate_purchase_sale_unit_price) {
                    let val_purchase_unit_price = exactValue(this.form.item,'purchase_unit_price');
                    const costCurrency = this.catalogItemCurrencyTypeId || originalPrice?.catalog_currency_type_id || this.form.item.currency_type_id;
                    if (costCurrency !== this.form.item.currency_type_id) {
                        val_purchase_unit_price = costCurrency === 'VES' ? val_purchase_unit_price.dividedBy(this.exchangeRateSale)
                            : val_purchase_unit_price.times(this.exchangeRateSale);
                    }
                    if (val_purchase_unit_price.compare(exactUnitPrice) > 0) {
                        return this.$message.error(
                            `El precio de compra no puede ser superior al precio de venta (P. Compra: ${val_purchase_unit_price.decimal()})`
                        );
                    }
            }

            this.form.input_unit_price_value = this.form.unit_price_value;

            this.form.price_input = {amount: priceInputAmount, currency_type_id: this.form.item.currency_type_id || this.currencyTypeIdActive, includes_iva: this.form.has_igv !== false};
            if (this.isFromInvoice && this.priceDirty) this.form.source_price_mode = 'manual';
            this.form.unit_price = unit_price;
            this.form.item.unit_price = unit_price;
            this.form.item.presentation = this.item_unit_type;

            let operation_type = await _.find(this.operation_types, {
                id: this.operationTypeId
            });

            if (operation_type.exportation) {
               this.form.affectation_igv_type = _.find(
                    this.affectation_igv_types,
                    { id: "EXP" }
               )
               this.form.affectation_igv_type_id = this.form.affectation_igv_type.id
            } else {
                this.form.affectation_igv_type = _.find(
                    this.affectation_igv_types,
                    { id: affectation_igv_type_id }
                );

            }


            let IdLoteSelected = this.form.IdLoteSelected;
            let document_item_id = this.form.document_item_id;


            // Configurar base, amount, porcentaje y factor de cada descuento
            // ######## INICIO CALCULOS EXACTOS SAB ########
            const igvFactor = affectation_igv_type_id === '10' ? exactAmount(1).plus(this.percentageIgv) : exactAmount(1);
            const quantity = this.currentExactQuantity();
            const itemCurrency = this.form.item.currency_type_id || this.currencyTypeIdActive;
            const conversion = this.itemToDocumentConversion();
            const gross = exactUnitPrice.times(quantity).times(conversion);
            const preparedDiscounts = this.form.discounts.map(discount => {
                const onBase = discount.discount_type?.base || discount.discount_type_id === '00';
                const base = onBase ? gross.dividedBy(igvFactor) : gross;
                const restored = discount._edit_fixed_gross;
                const fixedGross = restored && exactAmount(discount.amount || '0').compare(restored.input) === 0
                    ? exactAmount(restored.exact) : exactAmount(discount.amount || '0');
                const amount = discount.is_amount
                    ? fixedGross.times(conversion).dividedBy(onBase ? igvFactor : 1)
                    : base.times(discount.percentage || '0').dividedBy(100);
                const prepared = {...discount, base: base.decimal(), amount: amount.decimal(), amount_exact: amount.fraction(),
                    amount_without_rounded: amount.decimal(), factor: base.compare(0) > 0 ? amount.dividedBy(base).decimal() : '0', use_input_amount: true};
                delete prepared._edit_fixed_gross;
                return prepared;
            });
            // ######## FIN CALCULOS EXACTOS SAB ########

            const catalogCurrency = this.catalogItemCurrencyTypeId || originalPrice?.catalog_currency_type_id || itemCurrency;
            const catalogPrice = catalogCurrency === itemCurrency ? exactUnitPrice
                : itemCurrency === 'VES' ? exactUnitPrice.dividedBy(this.exchangeRateSale) : exactUnitPrice.times(this.exchangeRateSale);
            const calculationItem = {...this.form.item, currency_type_id:catalogCurrency,
                currency_type_symbol:catalogCurrency === 'VES' ? 'Bs.' : '$', unit_price:catalogPrice.decimal()};
            this.row = calculateRowItem(
                {...this.form, item:calculationItem, discounts: preparedDiscounts},
                this.currencyTypeIdActive,
                this.exchangeRateSale,
                this.percentageIgv,
                this.isExportation
            );

            this.row.item.name_product_pdf = this.row.name_product_pdf || "";
            if (this.recordItem) {
                this.row.indexi = this.recordItem.indexi;
            }

            let select_lots = await _.filter(this.row.item.lots, {
                has_sale: true
            });
            let un_select_lots = await _.filter(this.row.item.lots, {
                has_sale: false
            });

            if (this.form.item.series_enabled) {
                const mismatchedSeries = this.isFromInvoice
                    ? quantity.compare(select_lots.length) !== 0
                    : select_lots.length != this.form.quantity;
                if (mismatchedSeries)
                    return this.$message.error(
                        "La cantidad de series seleccionadas son diferentes a la cantidad a vender"
                    );
            }

            // this.row.edit = false;
            this.initForm();
            this.row.item.extra = extra;
            //this.initializeFields()

            if (this.recordItem) {
                this.row.indexi = this.recordItem.indexi;
            }

            this.row.IdLoteSelected = IdLoteSelected;
            this.row.document_item_id = document_item_id;
            this.row.various_item = this.various_item


            this.$emit("add", this.row);

            if (this.search_item_by_barcode) {
                this.cleanItems();
            }

            if (this.recordItem) {
                this.close();
            } else {
                this.setFocusSelectItem();
            }
        },
        cleanItems() {
            this.items = [];
            this.$refs.selectBarcode.$el
                .getElementsByTagName("input")[0]
                .focus();
            // console.log("add cart barcode")
        },
        validateTotalItem() {
            this.errors = {};

            if (!this.form.item.calculate_quantity) return this.errors;
            let belowMinimum;
            if (this.isFromInvoice || this.isOpenFromInvoice) {
                try {
                    belowMinimum = exactAmount(this.total_item || '0').compare('0.01') < 0;
                } catch (_) {
                    belowMinimum = true;
                }
            } else {
                belowMinimum = this.total_item < 0.01;
            }
            if (belowMinimum) {
                this.$set(this.errors, "total_item", [
                    "total venta item debe ser mayor a 0.01"
                ]);
            }
            return this.errors;
        },
        async reloadDataItems(item_id) {
            if (!item_id) {
                await this.$http
                    .get(`/${this.resource}/table/items`)
                    .then(response => {
                        this.items = response.data;
                        this.form.item_id = item_id;
                        // if(item_id) this.changeItem()
                        // this.filterItems()
                    });
            } else {
                await this.$http
                    .get(`/${this.resource}/search/item/${item_id}`)
                    .then(response => {
                        this.items = response.data.items;
                        this.form.item_id = item_id;
                        this.changeItem();
                    });
            }
        },
        changePresentation() {
            let price = 0;

            this.item_unit_type = _.find(this.form.item.item_unit_types, {
                id: this.form.item_unit_type_id
            });

            switch (this.item_unit_type.price_default) {
                case 1:
                    price = this.item_unit_type.price1;
                    break;
                case 2:
                    price = this.item_unit_type.price2;
                    break;
                case 3:
                    price = this.item_unit_type.price3;
                    break;
            }

            this.form.unit_price_value = price;
            this.form.item.unit_type_id = this.item_unit_type.unit_type_id;
        },
        getSelectedClass(row) {
            if (this.isSelectedPrice(row)) return "btn-success";

            return "btn-secondary";
        },
        isSelectedPrice(item_unit_type) {
            if (!_.isEmpty(this.item_unit_type)) {
                return sameInvoiceRecordId(this.item_unit_type.id, item_unit_type.id);
            }
            return false;
        },
        selectedPrice(row, price = null) {
            if (this.isFromInvoice) this.editedOriginalPriceInput = null;
            if (this.isSelectedPrice(row) && !price) {
                this.form.item_unit_type_id = null;
                this.item_unit_type = {};
                this.form.unit_price = this.form.item.sale_unit_price;
                this.form.unit_price_value = this.form.item.sale_unit_price;
                this.form.item.unit_type_id = this.form.item.original_unit_type_id;
                this.selected_price_id = null;
            } else {
                let value = 0;

                if (price) {
                    value = price.price;
                    this.selected_price_id = price.id;
                    if (this.isFromInvoice && price.calculation_snapshot?.values?.price) {
                        this.restoreEditedPrice({
                            amount: exactValue(price, 'price').fraction(),
                            currency_type_id: this.form.item.currency_type_id || this.currencyTypeIdActive,
                            includes_iva: this.form.has_igv !== false,
                        });
                        value = this.form.unit_price_value;
                    }
                } else {
                    switch (row.price_default) {
                        case 1:
                            value = row.price1;
                            break;
                        case 2:
                            value = row.price2;
                            break;
                        case 3:
                            value = row.price3;
                            break;
                    }
                    this.selected_price_id = null;
                }

                this.form.item_unit_type_id = row.id;
                this.item_unit_type = row;
                this.form.unit_price = value;
                this.form.unit_price_value = value;
                this.form.item.unit_type_id = row.unit_type_id;
            }

            this.calculateQuantity();
        },
        isSelectedUnitPrice(row, price) {
            return String(this.form.item_unit_type_id) === String(row.id) &&
                String(this.selected_price_id) === String(price.id);
        },
        addRowLotGroup(id) {
            this.form.IdLoteSelected = id;
        },
        clickLotGroup() {
            this.showDialogLots = true;
        },
        async clickSelectLots() {
            this.showDialogSelectLots = true;
        },
        addRowSelectLot(lots) {
            this.lots = lots;
        },
        focusSelectItem() {
            this.$refs.selectSearchNormal.$el
                .getElementsByTagName("input")[0]
                .focus();
        },
        async setFocusSelectItem() {
            if (this.various_item) {
                await this.setVariousItem();
                this.$refs.inputItemDescription.$el
                    .getElementsByTagName("input")[0]
                    .focus();
            } else {
                if (this.$refs.selectSearchNormal)
                    this.$refs.selectSearchNormal.$el
                        .getElementsByTagName("input")[0]
                        .focus();
            }
        },
        setExtraFieldOfitem(item) {
            if (this.canShowExtraData) {
                if (item.extra === undefined) item.extra = {};
                if (item.extra.colors === undefined) item.extra.colors = null;
                if (item.extra.CatItemUnitsPerPackage === undefined)
                    item.extra.CatItemUnitsPerPackage = null;
                if (item.extra.CatItemMoldProperty === undefined)
                    item.extra.CatItemMoldProperty = null;
                if (item.extra.CatItemUnitBusiness === undefined)
                    item.extra.CatItemUnitBusiness = null;
                if (item.extra.CatItemStatus === undefined)
                    item.extra.CatItemStatus = null;
                if (item.extra.CatItemPackageMeasurement === undefined)
                    item.extra.CatItemPackageMeasurement = null;
                if (item.extra.CatItemMoldCavity === undefined)
                    item.extra.CatItemMoldCavity = null;
                if (item.extra.CatItemProductFamily === undefined)
                    item.extra.CatItemProductFamily = null;
                if (item.extra.CatItemSize === undefined)
                    item.extra.CatItemSize = null;

                if (this.extra_temp !== undefined) {
                    item.extra = this.extra_temp;
                }
            }
            return item;
        },
        setExtraElements(item) {
            this.clearExtraInfoItem();
            if (this.canShowExtraData) {
                let temp = [];
                this.colors.find(obj => {
                    for (var i = 0, iLen = item.colors.length; i < iLen; i++) {
                        if (item.colors[i] === obj.id) {
                            temp.push(obj);
                        }
                    }
                });
                this.$store.commit("setExtraColors", temp);
                temp = [];
                this.CatItemUnitsPerPackage.find(obj => {
                    for (
                        var i = 0, iLen = item.CatItemUnitsPerPackage.length;
                        i < iLen;
                        i++
                    ) {
                        if (item.CatItemUnitsPerPackage[i] === obj.id) {
                            temp.push(obj);
                        }
                    }
                });
                this.$store.commit("setExtraCatItemUnitsPerPackage", temp);
                temp = [];
                this.CatItemMoldProperty.find(obj => {
                    for (
                        var i = 0, iLen = item.CatItemMoldProperty.length;
                        i < iLen;
                        i++
                    ) {
                        if (item.CatItemMoldProperty[i] === obj.id) {
                            temp.push(obj);
                        }
                    }
                });
                this.$store.commit("setExtraCatItemMoldProperty", temp);
                temp = [];
                this.CatItemUnitBusiness.find(obj => {
                    for (
                        var i = 0, iLen = item.CatItemUnitBusiness.length;
                        i < iLen;
                        i++
                    ) {
                        if (item.CatItemUnitBusiness[i] === obj.id) {
                            temp.push(obj);
                        }
                    }
                });
                this.$store.commit("setExtraCatItemUnitBusiness", temp);
                temp = [];
                this.CatItemStatus.find(obj => {
                    for (
                        var i = 0, iLen = item.CatItemStatus.length;
                        i < iLen;
                        i++
                    ) {
                        if (item.CatItemStatus[i] === obj.id) {
                            temp.push(obj);
                        }
                    }
                });
                this.$store.commit("setExtraCatItemStatus", temp);
                temp = [];
                this.CatItemPackageMeasurement.find(obj => {
                    for (
                        var i = 0, iLen = item.CatItemPackageMeasurement.length;
                        i < iLen;
                        i++
                    ) {
                        if (item.CatItemPackageMeasurement[i] === obj.id) {
                            temp.push(obj);
                        }
                    }
                });
                this.$store.commit("setExtraCatItemPackageMeasurement", temp);
                temp = [];
                this.CatItemMoldCavity.find(obj => {
                    for (
                        var i = 0, iLen = item.CatItemMoldCavity.length;
                        i < iLen;
                        i++
                    ) {
                        if (item.CatItemMoldCavity[i] === obj.id) {
                            temp.push(obj);
                        }
                    }
                });
                this.$store.commit("setExtraCatItemMoldCavity", temp);
                temp = [];
                this.CatItemProductFamily.find(obj => {
                    for (
                        var i = 0, iLen = item.CatItemProductFamily.length;
                        i < iLen;
                        i++
                    ) {
                        if (item.CatItemProductFamily[i] === obj.id) {
                            temp.push(obj);
                        }
                    }
                });
                this.$store.commit("setExtraCatItemProductFamily", temp);
                temp = [];
                this.CatItemSize.find(obj => {
                    for (
                        var i = 0, iLen = item.CatItemSize.length;
                        i < iLen;
                        i++
                    ) {
                        if (item.CatItemSize[i] === obj.id) {
                            temp.push(obj);
                        }
                    }
                });
                this.$store.commit("setExtraCatItemSize", temp);
                temp = [];
                this.CatItemMoldProperty.find(obj => {
                    for (
                        var i = 0, iLen = item.CatItemMoldProperty.length;
                        i < iLen;
                        i++
                    ) {
                        if (item.CatItemMoldProperty[i] === obj.id) {
                            temp.push(obj);
                        }
                    }
                });
                this.$store.commit("setExtraCatItemMoldProperty", temp);
                if (this.extra_temp !== undefined) {
                    this.form.item.extra = this.extra_temp;
                }
            }
        },
        checkKey(e) {
            let code = e.event.code;
            if (code === "Escape") {
                this.close();
            }
        },
        async getLastPriceItem() {
            this.itemLastPrice = null;
            this.value_item_last_price = 0;

            let show_last_price_sale = _.has(
                this.configuration,
                "show_last_price_sale"
            )
                ? this.configuration.show_last_price_sale
                : false;
            if (show_last_price_sale) {
                if (this.customerId && this.form.item_id) {
                    const params = {
                        type_document: "CPE",
                        customer_id: this.customerId,
                        item_id: this.form.item_id
                    };
                    await this.$http
                        .get(`/items/last-sale`, { params })
                        .then(response => {
                            if (response.data.unit_price) {
                                this.itemLastPrice = `Último precio de venta: ${
                                    response.data.unit_price
                                }`;
                                this.value_item_last_price =
                                    response.data.unit_price;
                            }
                        });
                }
            }
        },
        clickHistorySales() {
            if (!this.form.item_id) {
                return this.$message.error("Seleccione un item");
            }

            let item = _.find(this.items, { id: this.form.item_id });
            this.history_item_id = item.id;
            this.showDialogHistorySales = true;
            // console.log(item)
        },
        async setVariousItem() {
            if (this.various_item) {
                let original_value = this.search_item_by_barcode;
                this.search_item_by_barcode = true;

                await this.searchRemoteItems(this.various_item_barcode);

                this.search_item_by_barcode = original_value;

                if (
                    this.form.item == null ||
                    this.form.item.barcode !== this.various_item_barcode
                ) {
                    this.$notify({
                        title: "Producto Manual",
                        message: `Debe registrar un producto con código de barras ${
                            this.various_item_barcode
                        }`,
                        type: "error",
                        duration: 1200
                    });
                    this.various_item = false;
                } else {
                    this.form.item.description = "";
                    this.$refs.inputItemDescription.$el
                        .getElementsByTagName("input")[0]
                        .focus();
                    return;
                }
            }

            this.initForm();
            this.filterItems();
        },
        openNewItemDialog() {
            this.showDialogNewItem = true;
        },
    }
};
</script>

<!-- ######## FIN MIGRACIÓN MONEDA VENEZUELA ######## -->
