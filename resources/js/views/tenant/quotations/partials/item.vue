<!-- ######## INICIO MIGRACIÓN MONEDA VENEZUELA ######## -->
<template>
    <el-dialog
        :close-on-click-modal="false"
        :title="titleDialog"
        :visible="showDialog"
        top="7vh"
        :append-to-body="true"
        @close="close"
        @open="create"
    >
        <form autocomplete="off" @submit.prevent="clickAddItem">
            <div class="form-body">
                <div class="row">
                    <div class="col-12">
                        <el-checkbox
                            v-model="various_item"
                            @change="setVariousItem"
                            :disabled="isUpdateItem"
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
                                    :disabled="isEditItemNote || isUpdateItem"
                                    class="item"
                                    content="Ver Stock del Producto"
                                    effect="dark"
                                    placement="bottom"
                                >
                                <el-button
                                        :disabled="isEditItemNote || isUpdateItem"
                                        class="btn-search-default btn-search-quotation d-flex align-items-center"
                                        @click.prevent="clickWarehouseDetail()"
                                    >
                                        <i class="fa fa-search"></i>
                                    </el-button>
                                </el-tooltip>
                                <el-tooltip
                                    slot="append"
                                    :disabled="isUpdateItem || !hasSelectedItem"
                                    class="item"
                                    content="Historial de ventas"
                                    effect="dark"
                                    placement="bottom"
                                >
                                    <el-button
                                        :disabled="isUpdateItem || !hasSelectedItem"
                                        class="btn-search-default btn-search-quotation d-flex align-items-center"
                                        @click.prevent="clickHistorySales()"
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
                                        v-if="can_add_new_product"
                                        class="btn-add-new-product"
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
                                            :disabled="isUpdateItem"
                                            :loading="loading_search"
                                            :remote-method="searchRemoteItems"
                                            filterable
                                            placeholder="Buscar"
                                            popper-class="el-select-items"
                                            remote
                                            @change="changeItem"
                                            @focus="focusSelectItem"
                                            @visible-change="focusTotalItem"
                                        >
                                            <el-tooltip
                                                v-for="option in items"
                                                :key="option.id"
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
                                                ></el-option>
                                            </el-tooltip>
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
                                            :disabled="isUpdateItem"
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
                                            class="item"
                                            :disabled="isEditItemNote || isUpdateItem"
                                            content="Ver Stock del Producto"
                                            effect="dark"
                                            placement="bottom"
                                        >
                                            <el-button
                                                :disabled="isEditItemNote || isUpdateItem"
                                                @click.prevent="
                                                    clickWarehouseDetail()
                                                "
                                            >
                                                <i class="fa fa-search"></i>
                                            </el-button>
                                        </el-tooltip>
                                        <el-tooltip
                                            slot="append"
                                            :disabled="isUpdateItem || !hasSelectedItem"
                                            class="item"
                                            content="Historial de ventas"
                                            effect="dark"
                                            placement="bottom"
                                        >
                                            <el-button
                                                :disabled="isUpdateItem || !hasSelectedItem"
                                                @click.prevent="
                                                    clickHistorySales()
                                                "
                                            >
                                                <i class="fa fa-list"></i>
                                            </el-button>
                                        </el-tooltip>
                                    </el-input>
                                </template>

                                <template v-if="!is_client">
                                    <el-checkbox
                                        v-model="search_item_by_barcode"
                                        :disabled="isUpdateItem"
                                        >Buscar por código de barras
                                    </el-checkbox>
                                    <br />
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
                                :disabled="isUpdateItem"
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

                    <div class="col-md-4 col-4">
                        <div
                            :class="{ 'has-danger': errors.quantity }"
                            class="form-group"
                        >
                            <label class="control-label">Cantidad</label>
                            <el-input-number
                                v-model="form.quantity"
                                @change="calculateTotal"
                                :disabled="form.item.calculate_quantity"
                                :min="0.01"
                            ></el-input-number>
                            <small
                                v-if="errors.quantity"
                                class="form-control-feedback"
                                v-text="errors.quantity[0]"
                            ></small>
                        </div>
                    </div>

                    <div class="col-md-4 col-4">
                        <div
                            :class="{ 'has-danger': errors.unit_price }"
                            class="form-group"
                        >
                            <label class="control-label">
                                Precio Unitario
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
                                v-if="
                                    applyChangeCurrencyItem &&
                                        changeCurrencyFromParent
                                "
                            >
                                <display-price-input
                                    v-model="form.unit_price"
                                    class="currency-container"
                                    :disabled="
                                        !hasPermissionEditItemPrices(
                                            permissionEditItemPrices
                                        )
                                    "
                                    @input="calculateQuantity"
                                >
                                    <el-select
                                        slot="prepend"
                                        v-model="form.item.currency_type_id"
                                        class="custom-change-select-currency"
                                    >
                                        <el-option
                                            v-for="option in currencyTypes"
                                            :key="option.id"
                                            :label="option.symbol"
                                            :value="option.id"
                                        ></el-option>
                                    </el-select>
                                </display-price-input>
                            </template>
                            <template v-else>
                                <display-price-input
                                    v-model="form.unit_price"
                                    class="currency-container"
                                    :disabled="
                                        !hasPermissionEditItemPrices(
                                            permissionEditItemPrices
                                        )
                                    "
                                    @input="calculateQuantity"
                                >
                                    <template
                                        v-if="form.item.currency_type_symbol"
                                        slot="prepend"
                                    >
                                        {{ form.item.currency_type_symbol }}
                                    </template>
                                </display-price-input>
                            </template>

                            <small
                                v-if="errors.unit_price"
                                class="form-control-feedback"
                                v-text="errors.unit_price[0]"
                            ></small>
                        </div>
                    </div>

                    <div class="col-md-4 col-4">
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
                        class="col-md-3 col-sm-3"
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
                        class="col-md-3 col-sm-3"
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
                    <div class="clearfix"></div>
                    <div class="col-md-12 mt-3" v-if="showDiscounts">
                        <label class="control-label"
                            >Atributo extra (visible en PDF)</label
                        >
                    </div>
                    <div class="col-6" v-if="showDiscounts">
                        <div
                            :class="{ 'has-danger': errors.extra_attr_name }"
                            class="form-group"
                        >
                            <el-input v-model="form.extra_attr_name"></el-input>
                            <small
                                v-if="errors.extra_attr_name"
                                class="form-control-feedback"
                                v-text="errors.extra_attr_name[0]"
                            ></small>
                        </div>
                    </div>
                    <div class="col-6" v-if="showDiscounts">
                        <div
                            :class="{ 'has-danger': errors.extra_attr_value }"
                            class="form-group"
                        >
                            <el-input
                                v-model="form.extra_attr_value"
                            ></el-input>
                            <small
                                v-if="errors.extra_attr_value"
                                class="form-control-feedback"
                                v-text="errors.extra_attr_value[0]"
                            ></small>
                        </div>
                    </div>
                    <div
                        v-if="config.edit_name_product && showDiscounts"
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
                            <vue-ckeditor
                                v-model="form.name_product_pdf"
                                :editors="editors"
                                type="classic"
                            ></vue-ckeditor>
                        </div>
                    </div>
                    <template v-if="!is_client">
                        <div v-if="has_list_prices" class="col-md-12">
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
                            </div>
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
                                                        @click.prevent="selectedPrice(row, p)"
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

                        <div class="col-md-12 mt-2" v-if="showDiscounts">
                            <el-collapse v-model="activePanel">
                                <!-- :disabled="recordItem != null" -->
                                <!-- https://gitlab.com/carlomagno83/facturadorpro4/-/issues/818 -->
                                <el-collapse-item
                                    name="1"
                                    title="+ Agregar Descuentos/Cargos/Atributos especiales"
                                >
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
                                                            <el-checkbox
                                                                v-model="
                                                                    row.is_amount
                                                                "
                                                                @change="
                                                                    changeIsDiscountAmount(
                                                                        index
                                                                    )
                                                                "
                                                                >Ingresar monto
                                                                fijo</el-checkbox
                                                            >
                                                            <br />
                                                            <template
                                                                v-if="row.is_amount"
                                                            >
                                                                <el-input
                                                                    v-model="
                                                                        row.amount
                                                                    "
                                                                ></el-input>
                                                            </template>
                                                            <template v-else>
                                                                <el-input
                                                                    v-model="
                                                                        row.percentage
                                                                    "
                                                                ></el-input>
                                                            </template>
                                                            <!--
                                                        <el-checkbox v-model="row.is_amount">Ingresar monto fijo
                                                        </el-checkbox>
                                                        <br>
                                                        <el-input v-model="row.percentage"></el-input>
                                                        --></td>
                                                        <td>
                                                            <button
                                                                class="btn btn-danger"
                                                                type="button"
                                                                @click.prevent="
                                                                    clickRemoveDiscount(
                                                                        index
                                                                    )
                                                                "
                                                            >
                                                                x
                                                            </button>
                                                        </td>
                                                    </tr>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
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
                                                        <th style="min-width: 75px;">Porcentaje</th>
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
                                                                class="btn btn-danger"
                                                                type="button"
                                                                @click.prevent="
                                                                    clickRemoveCharge(
                                                                        index
                                                                    )
                                                                "
                                                            >
                                                                x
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
                                                        <td>
                                                            <button
                                                                class="btn btn-danger"
                                                                type="button"
                                                                @click.prevent="
                                                                    clickRemoveAttribute(
                                                                        index
                                                                    )
                                                                "
                                                            >
                                                                x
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
            :customer_id="customerId"
            :type="true"
        ></history-sales-form>

        <lots-group
            :lotsGroup="form.lots_group"
            :quantity="form.quantity"
            :showDialog.sync="showDialogLots"
            @addRowLotGroup="addRowLotGroup"
        >
        </lots-group>

        <warehouses-detail
            :isUpdateWarehouseId="isUpdateWarehouseId"
            :showDialog.sync="showWarehousesDetail"
            :warehouses="warehousesDetail"
        >
        </warehouses-detail>
    </el-dialog>
</template>
<style>
.el-select-dropdown {
    margin-right: 5% !important;
    max-width: 80% !important;
}

.more-width-input input.el-input__inner {
    margin-left: -1px !important;
}
</style>

<script>
import {exactAmount} from '../../../../helpers/exchange-rate-math'

import itemForm from "../../items/form.vue";
import LotsGroup from "../../documents/partials/lots_group.vue";

import {
    calculateRowItem,
    resolveSelectableAffectationType
} from "../../../../helpers/functions";
import WarehousesDetail from "./warehouses.vue";

import ClassicEditor from "@ckeditor/ckeditor5-build-classic";
import VueCkeditor from "vue-ckeditor5";
import { mapActions, mapState } from "vuex/dist/vuex.mjs";
import {
    ItemOptionDescription,
    ItemSlotTooltip
} from "../../../../helpers/modal_item";
import { checkPermissionEditPrices } from "@mixins/check-permission-edit-prices";
import HistorySalesForm from "../../../../../../modules/Pos/Resources/assets/js/views/history/sales.vue";

export default {
    inject: {prepareSalesRate: {default: null}},
    props: [
        "recordItem",
        "showDialog",
        "currencyTypeIdActive",
        "exchangeRateSale",
        "typeUser",
        "configuration",
        "displayDiscount",
        "customerId",
        "percentageIgv",
        "currencyTypes",
        "showOptionChangeCurrency",
        "permissionEditItemPrices",
        "selectedOptionPrice"
    ],
    components: {
        itemForm,
        WarehousesDetail,
        "vue-ckeditor": VueCkeditor.component,
        LotsGroup,
        HistorySalesForm
    },
    mixins: [checkPermissionEditPrices],
    data() {
        return {
            selected_price_id: null,
            showDiscounts: true,
            extra_temp: undefined,
            operationTypeId: null,
            isEditItemNote: false,
            can_add_new_product: false,
            loading_search: false,
            titleAction: "",
            is_client: false,
            titleDialog: "Agregar Producto o Servicio",
            resource: "quotations",
            showDialogNewItem: false,
            has_list_prices: false,
            errors: {},
            form: {},
            all_items: [],
            items: [],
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
            item_unit_types: [],
            item_unit_type: {},
            showWarehousesDetail: false,
            warehousesDetail: [],
            showListStock: false,
            search_item_by_barcode: false,
            isUpdateWarehouseId: null,
            showDialogLots: false,
            showDialogSelectLots: false,
            lots: [],
            editors: {
                classic: ClassicEditor
            },
            value1: "hello",
            readonly_total: 0,
            itemLastPrice: null,
            various_item: false,
            various_item_barcode: "VARIOUS_ITEM",
            itemSearchTerm: '',
            showDialogHistorySales: false,
            history_item_id: null

            //item_unit_type: {}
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
        if (this.displayDiscount !== undefined) {
            if (this.displayDiscount == true) {
                this.showDiscounts = true;
            } else {
                this.showDiscounts = false;
            }
        }
        this.$eventHub.$on("reloadDataItems", item_id => {
            this.reloadDataItems(item_id);
            this.itemSearchTerm = ''
        });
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
        ...mapState(["config", "item_search_extra_parameters"]),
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
        changeCurrencyFromParent() {
            return (
                this.showOptionChangeCurrency !== undefined &&
                this.showOptionChangeCurrency &&
                this.currencyTypes !== undefined &&
                Array.isArray(this.currencyTypes)
            );
        },
        canAddDescriptionToDocumentItem() {
            if (this.configuration)
                return this.configuration.add_description_to_document_item;

            return false;
        },
        isUpdateItem() {
            return !_.isEmpty(this.recordItem);
        },
        hasSelectedItem() {
            return this.form.item_id && !_.isEmpty(this.form.item);
        }
    },
    methods: {
        async addItemQuickSale(item, operation_type_id) {
            // console.log("addItemQuickSale NV", item.id)
            this.form.item_id = item.id;
            this.items = [{ ...item }];

            await this.changeItem();
            await this.generalSleep(500);
            const add_item = await this.clickAddItem();

            if (add_item == null || add_item == undefined) return add_item;

            throw new Error("No se pudo agregar el producto.");
        },
        ...mapActions(["loadConfiguration"]),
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
        getTables() {
            let params = {};
            if (this.item_search_extra_parameters !== undefined) {
                if (
                    this.item_search_extra_parameters.only_service !== undefined
                ) {
                    params.only_service = 1;
                }
            }

            this.$http
                .get(`/${this.resource}/item/tables`, { params })
                .then(response => {
                    let data = response.data;
                    this.all_items = data.items;
                    this.operation_types = data.operation_types;
                    this.all_affectation_igv_types = data.affectation_igv_types;
                    this.affectation_igv_types = data.affectation_igv_types;

                    this.discount_types = data.discount_types;
                    this.charge_types = data.charge_types;
                    this.attribute_types = data.attribute_types;
                    this.is_client = data.is_client;
                    this.filterItems();
                });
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
        validateQuantity() {
            if (!this.form.quantity) {
                this.setMinQuantity();
            }

            if (isNaN(Number(this.form.quantity))) {
                this.setMinQuantity();
            }

            if (typeof parseFloat(this.form.quantity) !== "number") {
                this.setMinQuantity();
            }

            if (this.form.quantity <= this.getMinQuantity()) {
                this.setMinQuantity();
            }

            this.calculateTotal();
        },
        changeValidateQuantity(event) {
            this.form.quantity_input=null;
            this.calculateTotal();
        },
        getMinQuantity() {
            return 0.01;
        },
        setMinQuantity() {
            this.form.quantity = this.getMinQuantity();
        },
        clickDecrease() {
            this.form.quantity_input=null;
            const quantity=exactAmount(this.form.quantity).minus(1);
            this.form.quantity=quantity.compare(this.getMinQuantity()) < 0 ? String(this.getMinQuantity()) : quantity.decimal();
            this.calculateTotal();
        },
        clickIncrease() {
            this.form.quantity_input=null;
            this.form.quantity=exactAmount(this.form.quantity).plus(1).decimal();
            this.calculateTotal();
        },
        async searchRemoteItems(input) {
            this.itemSearchTerm = input;

            if (input.length > 2) {
                this.loading_search = true;
                let params = {
                    input: input,
                    search_by_barcode: this.search_item_by_barcode ? 1 : 0
                };
                if (this.item_search_extra_parameters !== undefined) {
                    if (
                        this.item_search_extra_parameters.only_service !==
                        undefined
                    ) {
                        params.only_service = 1;
                    }
                }
                await this.$http
                    .get(`/${this.resource}/search-items/`, { params })
                    .then(response => {
                        this.items = response.data.items;
                        this.loading_search = false;
                        this.enabledSearchItemsBarcode();
                        this.enabledSearchItemBySeries();
                        if (this.items.length == 0) {
                            this.filterItems();
                            this.items = [];
                        }
                    });
            } else {
                this.filterItems();
            }
        },
        filterItems() {
            this.items = this.all_items;
        },
        enabledSearchItemsBarcode() {
            if (this.search_item_by_barcode) {
                if (this.$refs.selectBarcode) {
                    this.$refs.selectBarcode.$data.selectedLabel = "";
                }
                if (this.items.length == 1) {
                    this.form.item_id = this.items[0].id;
                    if (this.$refs.selectBarcode) {
                        this.$refs.selectBarcode.blur();
                    }
                    this.changeItem();
                }
            }
        },
        async enabledSearchItemBySeries() {
            if (this.config.search_item_by_series && this.items.length == 1) {
                this.$notify({
                    title: "Serie ubicada",
                    message: "Producto añadido!",
                    type: "success",
                    duration: 1200
                });
                this.form.item_id = this.items[0].id;
                this.$refs.selectSearchNormal.$data.selectedLabel = "";

                await this.changeItem();

                this.lots = await this.form.item.lots.map(lot => {
                    lot.has_sale = true;
                });

                await this.clickAddItem();

                this.$refs.selectSearchNormal.$data.selectedLabel = "";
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

            this.form = {
                // category_id: [1],
                // edit: false,
                item_id: null,
                item: {},
                affectation_igv_type_id: null,
                affectation_igv_type: {},



                suggested_price: 0,
                quantity: 1,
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
                item_unit_type_id: null,
                unit_type_id: null,
                extra_attr_name: "Tiempo de entrega",
                extra_attr_value: "",
                name_product_pdf: ""
            };

            this.activePanel = 0;
            this.total_item = 0;
            this.item_unit_type = {};
            this.lots = [];
            this.has_list_prices = false;
        },
        async create() {
            this.titleDialog = this.recordItem
                ? " Editar Producto o Servicio"
                : " Agregar Producto o Servicio";
            this.titleAction = this.recordItem ? " Editar" : " Agregar";
            if (this.operation_types !== undefined) {
                let operation_type = await _.find(this.operation_types, {
                    id: this.operationTypeId
                });
                if (operation_type !== undefined) {
                    this.affectation_igv_types = await _.filter(
                        this.all_affectation_igv_types,
                        { exportation: operation_type.exportation }
                    );
                }
            }

            if (this.recordItem) {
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

                this.form.quantity = this.recordItem.quantity;
                // Precio de la cotización (no el del catálogo que setea changeItem).
                // input_unit_price_value no siempre viene del API al editar.
                const editUnitPrice = this.resolveEditUnitPrice(this.recordItem);
                this.form.unit_price = editUnitPrice;
                this.form.unit_price_value = editUnitPrice;
                this.form.input_unit_price_value = editUnitPrice;

                this.setHasIgvUpdate();

                this.form.warehouse_id = this.recordItem.warehouse_id;
                this.form.discounts = (this.recordItem.discounts || []).map(discount => {
                    const row = { ...discount };
                    row.discount_type = _.find(this.discount_types, { id: row.discount_type_id }) || row.discount_type || null;
                    row.base = 0;
                    row.amount_exact = 0;
                    delete row.amount_without_rounded;
                    return row;
                });
                this.form.charges = this.recordItem.charges
                    ? [...this.recordItem.charges]
                    : [];
                if (this.recordItem.attributes && this.recordItem.attributes.length) {
                    this.form.attributes = [...this.recordItem.attributes];
                }
                if (this.recordItem.name_product_pdf) {
                    this.form.name_product_pdf = this.recordItem.name_product_pdf;
                } else if (this.recordItem.item && this.recordItem.item.name_product_pdf) {
                    this.form.name_product_pdf = this.recordItem.item.name_product_pdf;
                }
                if (this.recordItem.item.change_free_affectation_igv) {
                    this.form.affectation_igv_type_id = "15";
                    this.form.item.change_free_affectation_igv = true;
                } else {
                    if (this.recordItem.item.original_affectation_igv_type_id) {
                        this.form.affectation_igv_type_id = this.recordItem.item.original_affectation_igv_type_id;
                    }
                }
                this.calculateQuantity();
            } else {
                this.isUpdateWarehouseId = null;

                if (this.various_item) {
                    await this.setFocusSelectItem();
                }
            }
        },
        setHasIgvUpdate() {
            if (this.recordItem.item) {
                this.form.has_igv = this.recordItem.item.has_igv;

                if (this.form.item)
                    this.form.item.has_igv = this.recordItem.item.has_igv;
            }
        },
        /**
         * Precio unitario a mostrar al editar una línea ya guardada.
         * Prioriza el valor ingresado; si no existe, usa unit_price/unit_value de la cotización.
         */
        resolveEditUnitPrice(record) {
            const parsePrice = (value) => {
                if (value === undefined || value === null || value === '') return null;
                try { exactAmount(value); return String(value); }
                catch (_) { return null; }
            };

            const input = parsePrice(record.input_unit_price_value);
            if (input !== null) return input;

            const hasIgv = !(record.item && record.item.has_igv === false);
            const fromRow = parsePrice(hasIgv ? record.unit_price : record.unit_value);
            if (fromRow !== null) return fromRow;

            const fallback = parsePrice(record.unit_price);
            return fallback !== null ? fallback : 0;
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
                        let all_lots = this.form.item.lots;
                        let available_lots = response.data;

                        all_lots.forEach((lot, index) => {
                            let exist_lot = _.find(available_lots, it => {
                                return it.id == lot.id;
                            });

                            if (!exist_lot) {
                                this.form.item.lots.splice(index, 1);
                            }
                        });
                    })
                    .catch(error => {})
                    .then(() => {});
            }
        },
        clickAddDiscount() {
            this.form.discounts.push({
                discount_type_id: null,
                discount_type: null,
                description: null,
                percentage: 0,
                factor: 0,
                amount: 0,
                amount_exact: 0,
                base: 0,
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
        changeIsDiscountAmount(index) {
            this.form.discounts[index].amount = 0;
            this.form.discounts[index].percentage = 0;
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
        async changeItem() {
            this.form.item = _.find(this.items, { id: this.form.item_id });
            this.item_unit_types = this.form.item.item_unit_types;
            this.form.item_unit_types = _.find(this.items, {
                id: this.form.item_id
            }).item_unit_types;

            this.form.unit_price = this.form.item.sale_unit_price;
            this.form.unit_price_value = this.form.item.sale_unit_price;

            // aplicar precio según tipo de cliente
            if (this.selectedOptionPrice !== 1 && this.form.item_unit_types.length) {
                let price_label_id = null;
                if (typeof this.selectedOptionPrice === "string") {
                    if (this.selectedOptionPrice.startsWith("price_label_")) {
                        price_label_id = parseInt(
                            this.selectedOptionPrice.replace("price_label_", "")
                        );
                    } else if (this.selectedOptionPrice.startsWith("price")) {
                        price_label_id = parseInt(
                            this.selectedOptionPrice.replace("price", "")
                        );
                    }
                }

                if (price_label_id) {
                    let first_list = this.form.item_unit_types[0];
                    if (first_list.prices && Array.isArray(first_list.prices)) {
                        const priceObj = first_list.prices.find(
                            p => p.price_label_id === price_label_id
                        );
                        if (priceObj && Number(priceObj.price) > 0) {
                            this.selectedPrice(first_list, priceObj);
                        }
                    }
                }
            }

            this.form.has_igv = this.form.item.has_igv;

            // ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES
            const selectableAffectation = resolveSelectableAffectationType(
                this.form.item.sale_affectation_igv_type_id,
                this.affectation_igv_types
            );
            this.form.affectation_igv_type_id = selectableAffectation
                ? selectableAffectation.id
                : null;
            // ######### FIN CAMBIO CATÁLOGOS DE NOMBRES
            this.form.quantity = 1;
            this.item_unit_types.length > 0
                ? (this.has_list_prices = true)
                : (this.has_list_prices = false);
            this.cleanTotalItem();
            this.showListStock = true;

            this.form.attributes = [];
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

            if (
                this.form.item.name_product_pdf &&
                this.config.item_name_pdf_description
            ) {
                this.form.name_product_pdf = this.form.item.name_product_pdf;
            }

            this.addDescriptionToDocumentItem();
            this.getLastPriceItem();
            this.readonly_total = this.form.unit_price_value;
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
                this.total_item = this.form.unit_price;
            }
        },
        calculateQuantity() {
            if (!this.form.item.calculate_quantity) return false;
            const price=exactAmount(this.form.unit_price);
            if (price.compare(0) <= 0 || this.total_item == null) return false;
            this.form.quantity_input={amount:String(this.total_item),unit_price:String(this.form.unit_price)};
            this.form.quantity=exactAmount(this.total_item).dividedBy(price).decimal();
            this.calculateTotal();
            return true;
        },
        calculateTotal() {
            const quantity=this.form.quantity_input ? exactAmount(this.form.quantity_input.amount).dividedBy(this.form.quantity_input.unit_price) : exactAmount(this.form.quantity);
            this.readonly_total=quantity.times(this.form.unit_price).decimal();
        },
        cleanTotalItem() {
            this.total_item = null;
        },
        async clickAddItem() {
            if (this.prepareSalesRate && !await this.prepareSalesRate()) return false
            if (!resolveSelectableAffectationType(this.form.affectation_igv_type_id, this.affectation_igv_types)) {
                this.$message.error('Seleccione una afectación de IVA vigente: Gravado o Exento.');
                return false;
            }
            if (
                !this.form.item.description ||
                !this.form.item.description.trim().length
            ) {
                return this.$message.error("La descripción es requerida");
            }

            this.validateQuantity();
            /*

                     if (this.form.item.lots_enabled) {
                         if (!this.form.IdLoteSelected)
                             return this.$message.error('Debe seleccionar un lote.');
                     }
                     */

            if (this.validateTotalItem().total_item) return;

            let affectation_igv_type_id = this.form.affectation_igv_type_id;
            // let unit_price = (this.form.has_igv) ? this.form.unit_price : this.form.unit_price_value * 1.18;
            // ######## INICIO CONSERVACION PRECIO ORIGINAL COTIZACION ########
            const original = this.recordItem;
            let unchangedPrice = false, unchangedQuantity = false;
            if (original) {
                try {
                    unchangedPrice = exactAmount(this.form.unit_price).compare(this.resolveEditUnitPrice(original)) === 0
                        && (original.currency_type_id || this.currencyTypeIdActive) === this.currencyTypeIdActive
                        && (original.item?.has_igv !== false) === (this.form.has_igv !== false);
                    unchangedQuantity = exactAmount(this.form.quantity).compare(original.quantity) === 0;
                } catch (_) { /* La validación posterior informará la entrada inválida. */ }
                if (unchangedQuantity && original.calculation_snapshot) {
                    this.form.calculation_snapshot = original.calculation_snapshot;
                    if (!this.form.quantity_input) this.form.quantity_input = original.quantity_input ?? original.calculation_snapshot.inputs?.quantity_input ?? null;
                }
            }
            const originalPrice = original?.price_input ?? original?.calculation_snapshot?.inputs?.price_input;
            if (unchangedPrice && originalPrice) this.form.price_input = {...originalPrice};
            else if (unchangedPrice && original?.calculation_snapshot) {
                this.form.calculation_snapshot = original.calculation_snapshot;
                this.form.currency_type_id = original.currency_type_id || this.currencyTypeIdActive;
                delete this.form.price_input;
            } else this.form.price_input = {amount:String(this.form.unit_price),
                currency_type_id:original ? this.currencyTypeIdActive : (this.form.item.currency_type_id || this.currencyTypeIdActive),
                includes_iva:this.form.has_igv !== false};
            // ######## FIN CONSERVACION PRECIO ORIGINAL COTIZACION ########
            let unit_price = this.form.unit_price;
            if (this.form.has_igv === false) {
                if (
                    affectation_igv_type_id === "20" ||
                    affectation_igv_type_id === "21" ||
                    affectation_igv_type_id === "40"
                ) {
                    // do nothing
                    // exonerado de igv
                } else {
                    unit_price =
                        exactAmount(this.form.unit_price).times(exactAmount(1).plus(this.percentageIgv)).decimal();
                }
            }

            this.form.input_unit_price_value = this.form.unit_price;
            // this.form.input_unit_price_value = this.form.unit_price_value;
            // let unit_price = (this.form.has_igv) ? this.form.unit_price : this.form.unit_price * 1.18;

            // this.form.item.unit_price = this.form.unit_price
            this.form.unit_price = unit_price;
            this.form.item.unit_price = unit_price;
            this.form.unit_price_value = unit_price;

            this.form.item.extra_attr_name = this.form.extra_attr_name;
            this.form.item.extra_attr_value = this.form.extra_attr_value;
            this.form.unit_price_value = this.form.unit_price;
            this.form.item.presentation = this.item_unit_type;
            this.form.affectation_igv_type = _.find(
                this.affectation_igv_types,
                { id: affectation_igv_type_id }
            );

            const igv_factor = 1 + this.percentageIgv;
            const quantity = parseFloat(this.form.quantity);
            const is_taxed = affectation_igv_type_id === "10";
            const unit_value = is_taxed ? unit_price / igv_factor : unit_price;
            const total_value_partial = unit_value * quantity;
            const aux_total_line = unit_price * quantity;
            const item_currency = this.form.item.currency_type_id || this.currencyTypeIdActive;
            let doc_factor = 1;

            if (item_currency !== this.currencyTypeIdActive && this.exchangeRateSale) {
                doc_factor = item_currency === "VES"
                    ? 1 / this.exchangeRateSale
                    : this.exchangeRateSale;
            }

            this.form.discounts.forEach(discount => {
                const affects_base = (discount.discount_type && discount.discount_type.base) || discount.discount_type_id === "00";
                const base = (affects_base ? total_value_partial : aux_total_line) * doc_factor;

                if (discount.is_amount) {
                    const amount = (parseFloat(discount.amount) || 0) * doc_factor;
                    const factor = base > 0 ? amount / base : 0;

                    discount.base = _.round(base, 2);
                    const amount_base = affects_base ? amount / igv_factor : amount;
                    discount.amount = Number(amount_base.toFixed(2));
                    discount.amount_without_rounded = affects_base ? amount / igv_factor : amount;
                    discount.factor = _.round(factor, 5);
                    discount.percentage = _.round(factor * 100, 5);
                } else {
                    const percentage = parseFloat(discount.percentage) || 0;
                    const factor = percentage / 100;
                    const amount_base = Number((affects_base ? base * factor : (discount.amount * doc_factor) / igv_factor).toFixed(2));

                    discount.base = _.round(base, 2);
                    discount.factor = _.round(factor, 5);
                    discount.percentage = percentage;
                    discount.amount = amount_base;
                    discount.amount_without_rounded = affects_base ? base * factor : discount.amount / igv_factor;
                }
            });

            this.row = calculateRowItem(
                this.form,
                this.currencyTypeIdActive,
                this.exchangeRateSale,
                this.percentageIgv
            );

            this.row.item.name_product_pdf = this.row.name_product_pdf || "";
            if (this.recordItem) {
                this.row.indexi = this.recordItem.indexi;
            }
            /*

            let select_lots = await _.filter(this.row.item.lots, {'has_sale': true})
            let un_select_lots = await _.filter(this.row.item.lots, {'has_sale': false})

            if (this.form.item.series_enabled) {
                if (select_lots.length != this.form.quantity)
                    return this.$message.error('La cantidad de series seleccionadas son diferentes a la cantidad a vender');
            }

             */

            // Capturar lote ANTES de initForm (limpia el formulario)
            const IdLoteSelected = this.form.IdLoteSelected;
            this.row.IdLoteSelected = IdLoteSelected;
            if (this.row.item) {
                this.row.item.IdLoteSelected = IdLoteSelected;
            }

            this.initForm();

            if (this.recordItem) {
                this.row.indexi = this.recordItem.indexi;
            }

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

            if (this.form.item.calculate_quantity) {
                if (this.total_item < 0.01)
                    this.$set(this.errors, "total_item", [
                        "total venta item debe ser mayor a 0.01"
                    ]);
            }

            return this.errors;
        },
        async reloadDataItems(item_id) {
            let params = {};
            if (this.item_search_extra_parameters !== undefined) {
                if (
                    this.item_search_extra_parameters.only_service !== undefined
                ) {
                    params.only_service = 1;
                }
            }

            if (!item_id) {
                await this.$http
                    .get(`/${this.resource}/table/items`, { params })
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

            this.form.unit_price = price;
            this.form.unit_price_value = price;
            this.form.item.unit_type_id = this.item_unit_type.unit_type_id;
        },
        selectedPrice(row, price = null) {
            if (this.isSelectedPrice(row) && !price) {
                this.form.item_unit_type_id = null;
                this.item_unit_type = {};
                this.form.unit_price = this.form.item.sale_unit_price;
                this.form.unit_price_value = this.form.item.sale_unit_price;
                this.form.item.unit_type_id = this.form.item.original_unit_type_id;
                this.selected_price_id = null;
            } else {
                let value = null;

                if (price) {
                    value = Number(price.price) > 0 ? Number(price.price) : Number(row.unit_price);
                    this.selected_price_id = price.id;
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
            if (!this.calculateQuantity()) {
                this.calculateTotal();
            }
        },
        isSelectedUnitPrice(row, price) {
            return String(this.form.item_unit_type_id) === String(row.id) &&
                String(this.selected_price_id) === String(price.id);
        },
        addRowLotGroup(id) {
            this.form.IdLoteSelected = id;
        },
        isSelectedPrice(item_unit_type) {
            if (!_.isEmpty(this.item_unit_type)) {
                return this.item_unit_type.id === item_unit_type.id;
            }
            return false;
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
        async getLastPriceItem() {
            this.itemLastPrice = null;
            if (this.config.show_last_price_sale) {
                if (this.customerId && this.form.item_id) {
                    const params = {
                        type_document: "QUOTATION",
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
                            }
                        });
                }
            }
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
        clickHistorySales() {
            if (!this.form.item_id) {
                return this.$message.error("Seleccione un item");
            }

            const item = _.find(this.items, { id: this.form.item_id });

            if (!item) {
                return this.$message.error("Producto no encontrado");
            }

            this.history_item_id = item.id;
            this.showDialogHistorySales = true;
        },
    }
};
</script>

<!-- ######## FIN MIGRACIÓN MONEDA VENEZUELA ######## -->
