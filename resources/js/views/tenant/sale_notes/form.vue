<!-- ######## INICIO MIGRACIÓN MONEDA VENEZUELA ######## -->
<template>
    <div :class="{ 'content-opacity': isVisible }" class="" @click.self="toggleInformation">
        <span class="module-title-marker" data-page-title="Nueva Nota de Venta"></span>
        <Keypress key-event="keyup" @success="checkKey" />
        <Keypress
            key-event="keyup"
            :multiple-keys="multiple"
            @success="checkKeyWithAlt"
        />

        <div
            class="tab-content tab-content-default row-new"
            v-if="company && establishment"
        >
            <div class="invoice p-0">
                <header class="clearfix clearfix-default py-2 px-0 px-md-2">
                    <div class="row mx-1 my-1 mx-md-1 my-md-0">
                        <div class="col-sm-2 text-center mt-3 mb-0 d-none d-md-block">
                            <logo
                                url="/"
                                :path_logo="getCurrentLogo"
                            ></logo>
                        </div>
                        <div
                            class="col-sm-5 text-start mt-3 mb-0 d-none d-md-block"
                        >
                            <address class="ib mr-2">
                                <span class="font-weight-bold d-block"
                                    >NOTA DE VENTA</span
                                >
                                <!-- <span class="font-weight-bold  d-block">NV-XXX</span> -->
                                <span class="font-weight-bold">{{
                                    company.name
                                }}</span>
                                <br />
                                <div v-if="establishment.address != '-'">
                                    {{ establishment.address }},
                                </div>
                                {{ establishment.district.description }},
                                {{ establishment.province.description }},
                                {{ establishment.department.description }} -
                                {{ establishment.country.description }}
                                <br />
                                {{ establishment.email }} -
                                <span
                                    v-if="establishment.telephone != '-'"
                                    >{{ establishment.telephone }}</span
                                >
                            </address>
                        </div>
                        <div
                            class="row p-0 m-0 col-md-5"
                        >
                            <div class="col-6">
                                <div
                                    class="form-group"
                                    :class="{
                                        'has-danger': errors.date_of_issue
                                    }"
                                >
                                    <label class="control-label"
                                        >Fec. Emisión</label
                                    >
                                    <el-date-picker
                                        v-model="form.date_of_issue"
                                        type="date"
                                        :format="dpDateFormat"
                                        value-format="yyyy-MM-dd"
                                        :clearable="false"
                                        @change="changeDateOfIssue"
                                    >
                                    </el-date-picker>
                                    <small
                                        class="form-control-feedback"
                                        v-if="errors.date_of_issue"
                                        v-text="errors.date_of_issue[0]"
                                    ></small>
                                </div>
                            </div>
                            <div
                                class="col-6"
                            >
                                <div
                                    class="form-group"
                                    :class="{ 'has-danger': errors.due_date }"
                                >
                                    <label class="control-label"
                                        >Fec. Vencimiento</label
                                    >
                                    <el-date-picker
                                        v-model="form.due_date"
                                        type="date"
                                        :format="dpDateFormat"
                                        value-format="yyyy-MM-dd"
                                        :clearable="true"
                                        :picker-options="pickerOptions"
                                    >
                                    </el-date-picker>
                                    <small
                                        class="form-control-feedback"
                                        v-if="errors.due_date"
                                        v-text="errors.due_date[0]"
                                    ></small>
                                </div>
                            </div>
                        </div>
                    </div>
                </header>
                <form autocomplete="off" @submit.prevent="submit" class="">
                    <div class="form-body m-3 m-md-4">
                        <div class="row mt-1">
                            <div class="col-sm-7" :class="{'col-lg-4': currency_types.length > 1, 'col-lg-6': currency_types.length <= 1}">
                                <div
                                    class="form-group position-relative"
                                    :class="{
                                        'has-danger': errors.customer_id
                                    }"
                                >
                                    <label
                                        class="control-label font-weight-bold"
                                    >
                                        <el-badge type="success" :value="getCustomer.person_type" class="item">
                                            <span>
                                                Cliente
                                            </span>
                                        </el-badge>
                                        <!-- <a
                                            href="#"
                                            @click.prevent="
                                                showDialogNewPerson = true
                                            "
                                            >[+ Nuevo]</a
                                        > -->
                                    </label>
                                    <el-select
                                        v-model="form.customer_id"
                                        filterable
                                        remote
                                        class="border-left rounded-left border-info"
                                        popper-class="el-select-customers"
                                        dusk="customer_id"
                                        placeholder="Escriba el nombre o número de documento del cliente"
                                        :remote-method="searchRemoteCustomers"
                                        @change="changeCustomer"
                                        @focus="focus_on_client = true"
                                        @blur="focus_on_client = false"
                                        :loading="loading_search"
                                        @keyup.enter.native="keyupCustomer"
                                    >
                                        <el-option
                                            v-for="option in customers"
                                            :key="option.id"
                                            :value="option.id"
                                            :label="option.description"
                                        ></el-option>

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
                                                @click.stop="openNewPersonDialog"
                                            >
                                                <span>{{ customerSearchTerm ? `Crear cliente "${customerSearchTerm}"` : 'Crear cliente' }}</span>
                                            </div>
                                        </template>
                                    </el-select>
                                    <template v-if="form.customer_id">
                                        <span class="btn-add-new btn-edit-person btn-add-new-invoice" @click.prevent="showDialogNewPerson = true; editPerson = true" title="Editar cliente">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-user-edit"><path stroke="none" d="M0 0h24v24H0z" fill="none" /><path d="M8 7a4 4 0 1 0 8 0a4 4 0 0 0 -8 0" /><path d="M6 21v-2a4 4 0 0 1 4 -4h3.5" /><path d="M18.42 15.61a2.1 2.1 0 0 1 2.97 2.97l-3.39 3.42h-3v-3l3.42 -3.39" /></svg>
                                        </span>
                                    </template>
                                    <template>
                                        <span class="btn-add-new btn-add-new-invoice" @click.prevent="showDialogNewPerson = true; editPerson = false" title="Agregar nuevo cliente">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-user-plus"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M8 7a4 4 0 1 0 8 0a4 4 0 0 0 -8 0" /><path d="M16 19h6" /><path d="M19 16v6" /><path d="M6 21v-2a4 4 0 0 1 4 -4h4" /></svg>
                                        </span>
                                    </template>

                                </div>
                            </div>

                            <div class="col-sm-5" :class="{'col-lg-2': currency_types.length > 1, 'col-lg-3': currency_types.length <= 1}">
                                <div
                                    class="form-group"
                                    :class="{
                                        'has-danger':
                                            errors.establishment_id
                                    }"
                                >
                                    <label class="control-label"
                                        >Sucursal</label
                                    >
                                    <el-select
                                        v-model="form.establishment_id"
                                        @change="changeEstablishment"
                                    >
                                        <el-option
                                            v-for="option in establishments"
                                            :key="option.id"
                                            :value="option.id"
                                            :label="option.description"
                                        ></el-option>
                                    </el-select>
                                    <small
                                        class="form-control-feedback"
                                        v-if="errors.establishment_id"
                                        v-text="errors.establishment_id[0]"
                                    ></small>
                                </div>
                            </div>
                            <div v-if="showSeriesSelector || errors.series_id" class="col-4" :class="{'col-lg-2': currency_types.length > 1, 'col-lg-3': currency_types.length <= 1}">
                                <div
                                    class="form-group"
                                    :class="{
                                        'has-danger': errors.series_id
                                    }"
                                >
                                    <template v-if="showSeriesSelector">
                                        <label class="control-label"
                                            >Serie</label
                                        >
                                        <el-select
                                            v-model="form.series_id"
                                            :disabled="disabledSeries()"
                                        >
                                            <el-option
                                                v-for="option in series"
                                                :key="option.id"
                                                :value="option.id"
                                                :label="option.number || '\u00a0'"
                                            ></el-option>
                                        </el-select>
                                    </template>
                                    <small
                                        class="form-control-feedback"
                                        v-if="errors.series_id"
                                        v-text="errors.series_id[0]"
                                    ></small>
                                </div>
                            </div>
                            <div class="col-lg-2 col-4" v-if="currency_types.length > 1">
                                <div
                                    class="form-group"
                                    :class="{
                                        'has-danger':
                                            errors.currency_type_id
                                    }"
                                >
                                    <label class="control-label"
                                        >Moneda</label
                                    >
                                    <el-select
                                        v-model="form.currency_type_id"
                                        :disabled="form.payments.some(isRecordedReceipt)"
                                        @change="changeCurrencyType"
                                    >
                                        <el-option
                                            v-for="option in documentCurrencies"
                                            :key="option.id"
                                            :value="option.id"
                                            :label="option.description"
                                        ></el-option>
                                    </el-select>
                                    <small
                                        class="form-control-feedback"
                                        v-if="errors.currency_type_id"
                                        v-text="errors.currency_type_id[0]"
                                    ></small>
                                </div>
                            </div>
                            <div class="col-lg-2 col-4" v-if="currency_types.length > 1 && !consigneds.length">
                                <div
                                    class="form-group"
                                    :class="{
                                        'has-danger':
                                            errors.exchange_rate_sale
                                    }"
                                >
                                    <label class="control-label"
                                        >Tasa VES por USD
                                        <!-- ########## INICIO CAMBIO NELSON: RETIRO PALABRA SUNAT -->
                                        <el-tooltip
                                            class="item"
                                            effect="dark"
                                            content="Tipo de cambio del día"
                                            placement="top-end"
                                        >
                                            <i
                                                class="fa fa-info-circle"
                                            ></i>
                                        </el-tooltip>
                                        <!-- ######### FIN CAMBIO NELSON: RETIRO PALABRA SUNAT -->
                                    </label>
                                    <el-input
                                        v-model="form.exchange_rate_sale" readonly
                                    ></el-input>
                                    <small
                                        class="form-control-feedback"
                                        v-if="errors.exchange_rate_sale"
                                        v-text="
                                            errors.exchange_rate_sale[0]
                                        "
                                    ></small>
                                </div>
                            </div>

                            <!-- Informacion Adicional -->
                            <div>
                                <!-- Botón para mostrar/ocultar el componente -->
                                <span
                                    class="toggle-button toggle-button-sales"
                                    :class="{ shift: isVisible }"
                                    @click="toggleInformation"
                                    :title="isVisible ? 'Cerrar Información Adicional' : 'Abrir Información Adicional'"
                                >
                                    <span class="toggle-button-text">
                                        {{
                                            isVisible
                                                ? "Cerrar Información Adicional"
                                                : "Abrir Información Adicional"
                                        }}
                                    </span>
                                </span>
                                <div
                                    class="column pt-2 ps-5 pe-5 additional-information"
                                    :class="{ show: isVisible }"
                                >
                                    <h3 class="text-center">
                                        Información Adicional
                                    </h3>

                                    <div class="close-container">
                                        <i class="el-icon el-icon-close"
                                            @click="toggleInformation">
                                        </i>
                                    </div>

                                    <div class="">
                                        <div class="form-group form-seller">
                                            <label class="control-label"
                                                >Vendedor</label
                                            >
                                            <el-select
                                                v-model="form.seller_id"
                                                clearable
                                            >
                                                <el-option
                                                    v-for="sel in sellers"
                                                    :key="sel.id"
                                                    :value="sel.id"
                                                    :label="sel.name"
                                                    >{{ sel.name }}
                                                </el-option>
                                            </el-select>
                                        </div>
                                    </div>

                                    <div class="">
                                        <div class="form-group">
                                            <label class="control-label">
                                                Tipo periodo
                                                <el-tooltip
                                                    class="item"
                                                    effect="dark"
                                                    content="Creación recurrente de N. Venta de forma automática, por periodo."
                                                    placement="top-start"
                                                >
                                                    <i
                                                        class="fa fa-info-circle"
                                                    ></i>
                                                </el-tooltip>
                                            </label>
                                            <el-select
                                                v-model="form.type_period"
                                                clearable
                                            >
                                                <el-option
                                                    v-for="option in type_periods"
                                                    :key="option.id"
                                                    :value="option.id"
                                                    :label="option.description"
                                                ></el-option>
                                            </el-select>
                                            <small
                                                class="form-control-feedback"
                                                v-if="errors.type_period"
                                                v-text="errors.type_period[0]"
                                            ></small>
                                        </div>
                                    </div>
                                    <div class="">
                                        <div class="form-group">
                                            <label class="control-label"
                                                >Cant. Periodos</label
                                            >
                                            <el-input-number
                                                v-model="form.quantity_period"
                                                :min="0"
                                            ></el-input-number>
                                            <small
                                                class="form-control-feedback"
                                                v-show="sms_periodo.length > 1"
                                                v-text="sms_periodo"
                                            ></small>
                                        </div>
                                    </div>

                                    <div
                                        v-if="
                                            config.active_allowance_charge &&
                                                form.total > 0
                                        "
                                        class="col-lg-2 col-md-2"
                                    >
                                        <div class="form-group">
                                            <label class="control-label"
                                                >Porcentaje otros cargos</label
                                            >

                                            <el-input-number
                                                v-model="
                                                    config.percentage_allowance_charge
                                                "
                                                :min="0"
                                                controls-position="right"
                                                size="mini"
                                                @change="calculateTotal"
                                            >
                                            </el-input-number>
                                        </div>
                                    </div>

                                    <div class="">
                                        <div class="form-group">
                                            <label class="control-label"
                                                >Placa</label
                                            >
                                            <el-input
                                                v-model="form.license_plate"
                                                :maxlength="200"
                                            ></el-input>
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label class="control-label"
                                            >Orden de compra</label
                                        >
                                        <el-input
                                            v-model="form.purchase_order"
                                            :maxlength="50"
                                        ></el-input>
                                    </div>

                                    <div class="">
                                        <div class="form-group">
                                            <label class="control-label"
                                                >Observación
                                            </label>
                                            <el-input
                                                type="textarea"
                                                v-model="form.observation"
                                            ></el-input>
                                            <small
                                                class="form-control-feedback"
                                                v-if="errors.observation"
                                                v-text="errors.observation[0]"
                                            ></small>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <custom-fields-renderer
                                ref="customFieldsRenderer"
                                document-type="sale_notes"
                                :form-data.sync="form.custom_fields_data">
                            </custom-fields-renderer>
                            <!-- fin de informacion adicional -->
                        </div>
                    <div v-if="consigneds.length" class="card-body border-top">
                    <div class="row">
                        <div class="col-12" :class="{'col-md-5': currency_types.length > 1, 'col-md-6': currency_types.length <= 1}">
                            <div :class="{'has-danger': errors.consigned_id}"
                                class="form-group">
                                <label class="control-label fw-bold text-info">
                                Consignado
                                <a
                                href="#"
                                @click.prevent="showDialogConsignedForm = true">[+ Nuevo]</a>
                                </label>
                                <el-select class="w-100"
                                        v-model="form.consigned_id"
                                        @change="getConsignedAddresses"
                                        filterable
                                        placeholder="Seleccionar consignado">
                                    <el-option v-for="option in consigneds"
                                            :key="option.id"
                                            :label="option.name"
                                            :value="option.id"></el-option>
                                </el-select>
                                <small v-if="errors.consigned_id"
                                    class="invalid-feedback"
                                    v-text="errors.consigned_id[0]"></small>
                            </div>
                        </div>
                        <div class="form-group col-sm-6 mb-0" :class="{'col-md-4': currency_types.length > 1}">
                            <label class="control-label fw-bold text-info">Dirección</label>
                            <el-select v-model="form.consigned_address_id"
                                @change="changeConsignedAddresses"
                                >
                                <el-option v-for="option in consigned_addresses"
                                            :key="option.id"
                                            :label="option.address"
                                            :value="option.id"></el-option>
                            </el-select>
                        </div>
                            <div class="col-12 col-md-3" v-if="currency_types.length > 1">
                                <div
                                    class="form-group"
                                    :class="{
                                        'has-danger':
                                            errors.exchange_rate_sale
                                    }"
                                >
                                    <label class="control-label"
                                        >Tasa VES por USD
                                        <!-- ########## INICIO CAMBIO NELSON: RETIRO PALABRA SUNAT -->
                                        <el-tooltip
                                            class="item"
                                            effect="dark"
                                            content="Tipo de cambio del día"
                                            placement="top-end"
                                        >
                                            <i
                                                class="fa fa-info-circle"
                                            ></i>
                                        </el-tooltip>
                                        <!-- ######### FIN CAMBIO NELSON: RETIRO PALABRA SUNAT -->
                                    </label>
                                    <el-input
                                        v-model="form.exchange_rate_sale" readonly
                                    ></el-input>
                                    <small
                                        class="form-control-feedback"
                                        v-if="errors.exchange_rate_sale"
                                        v-text="
                                            errors.exchange_rate_sale[0]
                                        "
                                    ></small>
                                </div>
                            </div>
                    </div>
                </div>


                        <div class="row mt-4" v-loading="loading_items">
                            <div
                                class="col-md-8 mb-3"
                                v-if="showSearchItemsMainForm"
                            >
                                <item-search-quick-sale
                                    @changeItem="changeItemQuickSale"
                                    :resource="resource"
                                    :showDetailButton="
                                        configuration.show_all_item_details
                                    "
                                    :selectedOptionPrice="selected_option_price"
                                    :configuration="configuration"
                                    ref="item_search_quick_sale"
                                ></item-search-quick-sale>
                            </div>
                            <div class="col-md-4">
                                <el-select
                                    v-if="!configuration.enable_list_product"
                                    v-model="selected_option_price"
                                    filterable
                                    style="width:100%;"
                                >
                                    <el-option
                                        v-for="option in price_options"
                                        :key="option.id"
                                        :label="option.description"
                                        :value="option.id"
                                    ></el-option>
                                </el-select>
                            </div>

                            <div class="col-md-12">
                                <div class="table-responsive">
                                    <table class="table mb-1">
                                        <template v-if="showEditableItems">
                                            <thead>
                                                <tr>
                                                    <!-- <th width="3%">#</th> -->
                                                    <th
                                                        class="font-weight-bold"
                                                        width="16%"
                                                    >
                                                        Descripción
                                                    </th>
                                                    <th
                                                        width="8%"
                                                        class="text-center font-weight-bold"
                                                    >
                                                        Unidad
                                                    </th>
                                                    <th
                                                        width="12%"
                                                        class="text-end font-weight-bold"
                                                    >
                                                        Cantidad
                                                    </th>
                                                    <th
                                                        width="14%"
                                                        class="text-end font-weight-bold"
                                                    >
                                                        Valor Unitario
                                                    </th>
                                                    <th
                                                        width="14%"
                                                        class="text-end font-weight-bold"
                                                    >
                                                        Precio Unitario
                                                    </th>
                                                    <th
                                                        width="14%"
                                                        class="text-end font-weight-bold"
                                                    >
                                                        Subtotal
                                                    </th>
                                                    <th
                                                        width="14%"
                                                        class="text-end font-weight-bold"
                                                    >
                                                        Total
                                                    </th>
                                                    <th width="5%"></th>
                                                </tr>
                                            </thead>
                                            <tbody v-if="form.items.length > 0">
                                                <tr
                                                    v-for="(row,
                                                    index) in form.items"
                                                    :key="index"
                                                >
                                                    <!-- <td>{{ index + 1 }}</td> -->
                                                    <td>
                                                        <template
                                                            v-if="
                                                                canAddDescriptionToDocumentItem
                                                            "
                                                        >
                                                            <template
                                                                v-if="
                                                                    row.name_product_pdf &&
                                                                        row.name_product_pdf !=
                                                                            ''
                                                                "
                                                            >
                                                                <label
                                                                    v-html="
                                                                        row.name_product_pdf
                                                                    "
                                                                ></label>
                                                            </template>
                                                            <template v-else>
                                                                <label
                                                                    ><p
                                                                        v-text="
                                                                            setDescriptionOfItem(
                                                                                row.item
                                                                            )
                                                                        "
                                                                    ></p
                                                                ></label>
                                                            </template>
                                                        </template>
                                                        <template v-else>
                                                            {{
                                                                setDescriptionOfItem(
                                                                    row.item
                                                                )
                                                            }}
                                                        </template>

                                                        <pack-item-description
                                                            v-if="
                                                                row.item
                                                                    .is_set &&
                                                                    configuration.show_item_description_pack
                                                            "
                                                            :item-id="
                                                                row.item_id
                                                            "
                                                        >
                                                        </pack-item-description>

                                                        <template
                                                            v-if="
                                                                row.item
                                                                    .presentation
                                                            "
                                                        >
                                                            {{
                                                                row.item.presentation.hasOwnProperty(
                                                                    "description"
                                                                )
                                                                    ? row.item
                                                                          .presentation
                                                                          .description
                                                                    : ""
                                                            }}
                                                        </template>
                                                        <br />
                                                        <small>{{
                                                            row
                                                                .affectation_igv_type
                                                                .description
                                                        }}</small>

                                                        <p
                                                            class="control-label font-weight-bold text-info"
                                                            v-if="
                                                                configuration.show_all_item_details
                                                            "
                                                        >
                                                            <a
                                                                href="#"
                                                                @click.prevent="
                                                                    clickShowItemDetail(
                                                                        row.item_id
                                                                    )
                                                                "
                                                                >[Ver
                                                                detalle]</a
                                                            >
                                                        </p>
                                                    </td>
                                                    <td class="text-center">
                                                        {{
                                                            row.item
                                                                .unit_type_id
                                                        }}
                                                    </td>

                                                    <td class="text-end">
                                                        <div
                                                            @keydown.enter="
                                                                handleEnterKey(
                                                                    $event
                                                                )
                                                            "
                                                        >
                                                            <el-input-number
                                                                v-model="
                                                                    row.quantity
                                                                "
                                                                :min="0.01"
                                                                class="input-custom"
                                                                controls-position="right"
                                                                style="min-width: 70px !important"
                                                                :disabled="
                                                                    hasRowAdvancedOption(
                                                                        row
                                                                    )
                                                                "
                                                                @change="
                                                                    changeRowQuantity(
                                                                        row
                                                                    )
                                                                "
                                                                @focus="
                                                                    valueInputSelect(
                                                                        $event
                                                                    )
                                                                "
                                                            >
                                                            </el-input-number>
                                                        </div>
                                                    </td>

                                                    <td class="text-end">
                                                        <div
                                                            @keydown.enter="
                                                                handleEnterKey(
                                                                    $event
                                                                )
                                                            "
                                                            class="input-with-currency"
                                                        >
                                                            <span
                                                                class="currency-symbol"
                                                                >{{
                                                                    currency_type.symbol
                                                                }}</span
                                                            >

                                                            <el-input-number
                                                                v-model="
                                                                    row.unit_value
                                                                "
                                                                :min="0"
                                                                class="input-custom"
                                                                controls-position="right"
                                                                style="min-width: 115px !important"
                                                                :disabled="
                                                                    hasRowAdvancedOption(
                                                                        row
                                                                    ) ||
                                                                        !hasPermissionEditItemPrices(
                                                                            authUser.permission_edit_item_prices
                                                                        )
                                                                "
                                                                @change="
                                                                    changeRowUnitValue(
                                                                        row
                                                                    )
                                                                "
                                                                @focus="
                                                                    valueInputSelect(
                                                                        $event
                                                                    )
                                                                "
                                                            >
                                                            </el-input-number>
                                                        </div>
                                                    </td>

                                                    <td class="text-end">
                                                        <div
                                                            @keydown.enter="
                                                                handleEnterKey(
                                                                    $event
                                                                )
                                                            "
                                                            class="input-with-currency"
                                                        >
                                                            <span
                                                                class="currency-symbol"
                                                                >{{
                                                                    currency_type.symbol
                                                                }}</span
                                                            >

                                                            <el-input-number
                                                                v-model="
                                                                    row.unit_price
                                                                "
                                                                :min="0.01"
                                                                class="input-custom"
                                                                controls-position="right"
                                                                style="min-width: 115px !important"
                                                                :disabled="
                                                                    hasRowAdvancedOption(
                                                                        row
                                                                    ) ||
                                                                        !hasPermissionEditItemPrices(
                                                                            authUser.permission_edit_item_prices
                                                                        )
                                                                "
                                                                @change="
                                                                    changeRowUnitPrice(
                                                                        row
                                                                    )
                                                                "
                                                                @focus="
                                                                    valueInputSelect(
                                                                        $event
                                                                    )
                                                                "
                                                            >
                                                            </el-input-number>
                                                        </div>
                                                    </td>

                                                    <td class="text-end">
                                                        <div
                                                            @keydown.enter="
                                                                handleEnterKey(
                                                                    $event
                                                                )
                                                            "
                                                            class="input-with-currency"
                                                        >
                                                            <span
                                                                class="currency-symbol"
                                                                >{{
                                                                    currency_type.symbol
                                                                }}</span
                                                            >

                                                            <el-input-number
                                                                v-model="
                                                                    row.total_value
                                                                "
                                                                :min="0.01"
                                                                class="input-custom"
                                                                controls-position="right"
                                                                style="min-width: 115px !important"
                                                                :disabled="
                                                                    hasRowAdvancedOption(
                                                                        row
                                                                    ) ||
                                                                        !hasPermissionEditItemPrices(
                                                                            authUser.permission_edit_item_prices
                                                                        )
                                                                "
                                                                @change="
                                                                    changeRowTotalValue(
                                                                        row
                                                                    )
                                                                "
                                                                @focus="
                                                                    valueInputSelect(
                                                                        $event
                                                                    )
                                                                "
                                                            >
                                                            </el-input-number>
                                                        </div>
                                                    </td>

                                                    <td class="text-end">
                                                        <div
                                                            @keydown.enter="
                                                                handleEnterKey(
                                                                    $event
                                                                )
                                                            "
                                                            class="input-with-currency"
                                                        >
                                                            <span
                                                                class="currency-symbol"
                                                                >{{
                                                                    currency_type.symbol
                                                                }}</span
                                                            >

                                                            <el-input-number
                                                                v-model="
                                                                    row.total
                                                                "
                                                                :min="0"
                                                                class="input-custom"
                                                                controls-position="right"
                                                                style="min-width: 115px !important"
                                                                :disabled="
                                                                    hasRowAdvancedOption(
                                                                        row
                                                                    ) ||
                                                                        !hasPermissionEditItemPrices(
                                                                            authUser.permission_edit_item_prices
                                                                        )
                                                                "
                                                                @change="
                                                                    changeRowTotal(
                                                                        row
                                                                    )
                                                                "
                                                                @focus="
                                                                    valueInputSelect(
                                                                        $event
                                                                    )
                                                                "
                                                            >
                                                            </el-input-number>
                                                        </div>
                                                    </td>

                                                    <td class="text-center">
                                                        <button
                                                            class="btn waves-effect waves-light btn-xs btn-info"
                                                            type="button"
                                                            @click="
                                                                clickEdiItem(
                                                                    row,
                                                                    index
                                                                )
                                                            "
                                                        >
                                                            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-edit"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M7 7h-1a2 2 0 0 0 -2 2v9a2 2 0 0 0 2 2h9a2 2 0 0 0 2 -2v-1" /><path d="M20.385 6.585a2.1 2.1 0 0 0 -2.97 -2.97l-8.415 8.385v3h3l8.385 -8.415" /><path d="M16 5l3 3" /></svg>
                                                        </button>

                                                        <button
                                                            type="button"
                                                            class="btn waves-effect waves-light btn-xs btn-danger ms-1"
                                                            @click.prevent="
                                                                clickRemoveItem(
                                                                    index
                                                                )
                                                            "
                                                        >
                                                            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-trash"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M4 7l16 0" /><path d="M10 11l0 6" /><path d="M14 11l0 6" /><path d="M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2 -2l1 -12" /><path d="M9 7v-3a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v3" /></svg>
                                                        </button>
                                                    </td>
                                                </tr>
                                                <tr>
                                                    <td colspan="9"></td>
                                                </tr>
                                            </tbody>
                                        </template>

                                        <template v-else>
                                            <thead>
                                                <tr
                                                    class="table-titles-default"
                                                >
                                                    <th width="0.5%">
                                                        <!--#-->
                                                    </th>
                                                    <th
                                                        class="font-weight-bold"
                                                        width="30%"
                                                    >
                                                        Descripción
                                                    </th>
                                                    <th
                                                        width="8%"
                                                        class="text-center font-weight-bold"
                                                    >
                                                        Unidad
                                                    </th>
                                                    <th
                                                        width="8%"
                                                        class="text-center font-weight-bold"
                                                    >
                                                        Cantidad
                                                    </th>
                                                    <th
                                                        class="text-center font-weight-bold"
                                                    >
                                                        Valor Unitario
                                                    </th>
                                                    <th
                                                        class="text-center font-weight-bold"
                                                    >
                                                        Precio Unitario
                                                    </th>
                                                    <th
                                                        class="text-center font-weight-bold"
                                                    >
                                                        Subtotal
                                                    </th>
                                                    <th
                                                        class="text-center font-weight-bold"
                                                    >
                                                        Total
                                                    </th>
                                                    <th width="8%"></th>
                                                </tr>
                                            </thead>
                                            <tbody v-if="form.items.length > 0">
                                                <tr
                                                    v-for="(row,
                                                    index) in form.items"
                                                    :key="index"
                                                >
                                                    <td>
                                                        <!--{{ index + 1 }}-->
                                                    </td>
                                                    <td>
                                                        <template
                                                            v-if="
                                                                canAddDescriptionToDocumentItem
                                                            "
                                                        >
                                                            <template
                                                                v-if="
                                                                    row.name_product_pdf &&
                                                                        row.name_product_pdf !=
                                                                            ''
                                                                "
                                                            >
                                                                <label
                                                                    v-html="
                                                                        row.name_product_pdf
                                                                    "
                                                                ></label>
                                                            </template>
                                                            <template v-else>
                                                                <label
                                                                    ><p
                                                                        v-text="
                                                                            setDescriptionOfItem(
                                                                                row.item
                                                                            )
                                                                        "
                                                                    ></p
                                                                ></label>
                                                            </template>
                                                        </template>
                                                        <template v-else>
                                                            {{
                                                                setDescriptionOfItem(
                                                                    row.item
                                                                )
                                                            }}
                                                        </template>

                                                        <pack-item-description
                                                            v-if="
                                                                row.item
                                                                    .is_set &&
                                                                    configuration.show_item_description_pack
                                                            "
                                                            :item-id="
                                                                row.item_id
                                                            "
                                                        >
                                                        </pack-item-description>

                                                        <template
                                                            v-if="
                                                                row.item
                                                                    .presentation
                                                            "
                                                        >
                                                            {{
                                                                row.item.presentation.hasOwnProperty(
                                                                    "description"
                                                                )
                                                                    ? row.item
                                                                          .presentation
                                                                          .description
                                                                    : ""
                                                            }}
                                                        </template>
                                                        <br /><small>{{
                                                            row
                                                                .affectation_igv_type
                                                                .description
                                                        }}</small>

                                                        <p
                                                            class="control-label font-weight-bold text-info"
                                                            v-if="
                                                                configuration.show_all_item_details
                                                            "
                                                        >
                                                            <a
                                                                href="#"
                                                                @click.prevent="
                                                                    clickShowItemDetail(
                                                                        row.item_id
                                                                    )
                                                                "
                                                                >[Ver
                                                                detalle]</a
                                                            >
                                                        </p>
                                                    </td>
                                                    <td class="text-center">
                                                        {{
                                                            row.item
                                                                .unit_type_id
                                                        }}
                                                    </td>
                                                    <td class="text-center">
                                                        {{ row.quantity }}
                                                    </td>
                                                    <td class="text-center">
                                                        {{
                                                            currency_type.symbol
                                                        }}
                                                        {{
                                                            displayUnitPrice(row, 'unit_value')
                                                        }}
                                                    </td>
                                                    <td class="text-center">
                                                        {{
                                                            currency_type.symbol
                                                        }}
                                                        {{
                                                            displayUnitPrice(row, 'unit_price')
                                                        }}
                                                    </td>

                                                    <td class="text-center">
                                                        {{
                                                            currency_type.symbol
                                                        }}
                                                        {{ row.total_value }}
                                                    </td>
                                                    <td class="text-center">
                                                        {{
                                                            currency_type.symbol
                                                        }}
                                                        {{ row.total }}
                                                    </td>
                                                    <td class="text-center">
                                                        <button
                                                            class="btn waves-effect waves-light btn-xs btn-info"
                                                            type="button"
                                                            @click="
                                                                clickEdiItem(
                                                                    row,
                                                                    index
                                                                )
                                                            "
                                                        >
                                                            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-edit"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M7 7h-1a2 2 0 0 0 -2 2v9a2 2 0 0 0 2 2h9a2 2 0 0 0 2 -2v-1" /><path d="M20.385 6.585a2.1 2.1 0 0 0 -2.97 -2.97l-8.415 8.385v3h3l8.385 -8.415" /><path d="M16 5l3 3" /></svg>
                                                        </button>

                                                        <button
                                                            type="button"
                                                            class="btn waves-effect waves-light btn-xs btn-danger ms-1"
                                                            @click.prevent="
                                                                clickRemoveItem(
                                                                    index
                                                                )
                                                            "
                                                        >
                                                            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-trash"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M4 7l16 0" /><path d="M10 11l0 6" /><path d="M14 11l0 6" /><path d="M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2 -2l1 -12" /><path d="M9 7v-3a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v3" /></svg>
                                                        </button>
                                                    </td>
                                                </tr>
                                                <tr>
                                                    <td colspan="9"></td>
                                                </tr>
                                            </tbody>
                                        </template>
                                    </table>
                                </div>
                            </div>

                            <div
                                class="col-lg-12 col-md-6 d-flex flex-column align-items-start mt-0"
                            >
                                <div class="pb-2">
                                    <el-popover
                                        placement="top-start"
                                        :open-delay="1000"
                                        width="145"
                                        trigger="hover"
                                        content="Presiona F2"
                                    >
                                        <button
                                            slot="reference"
                                            type="button"
                                            class="btn waves-effect waves-light btn-primary"
                                            @click.prevent="clickAddItem"
                                        >
                                            Agregar Producto <kbd>F2</kbd>
                                        </button>
                                    </el-popover>
                                </div>
                                <div
                                    v-if="form.items.length > 0"
                                    class="total-rows"
                                >
                                    <span
                                        >Total de ítems:
                                        {{ form.items.length }}</span
                                    >
                                </div>
                            </div>

                            <div class="col-md-8 mt-3"></div>

                            <div class="col-md-12">
                                <!-- descuentos -->
                                <div
                                    class="row mt-1 mb-2"
                                    v-if="form.total > 0"
                                >
                                    <div class="col-8 col-md-10 float-end">
                                        <label
                                            class="float-end control-label"
                                        >
                                            <el-tooltip
                                                class="item"
                                                :content="
                                                    global_discount_type.description
                                                "
                                                effect="dark"
                                                placement="top"
                                            >
                                                <i
                                                    class="fa fa-info-circle"
                                                ></i>
                                            </el-tooltip>

                                            DESCUENTO
                                            {{ is_amount ? "MONTO" : "%" }}
                                            <el-checkbox
                                                v-model="is_amount"
                                                class="ml-1 mr-1"
                                                @change="changeTypeDiscount"
                                            ></el-checkbox>
                                            :
                                        </label>
                                    </div>

                                    <div class="col-4 col-md-2 text-end">
                                        <el-input-number
                                            v-model="total_global_discount"
                                            :min="0"
                                            class="input-custom"
                                            controls-position="right"
                                            @change="changeTotalGlobalDiscount"
                                        ></el-input-number>
                                    </div>
                                </div>
                                <!-- descuentos -->

                                <template v-if="!creatingNote">
                                    <p
                                        class="text-end"
                                        v-if="form.total_exportation > 0"
                                    >
                                        OP.EXPORTACIÓN: {{ currency_type.symbol }}
                                        {{ form.total_exportation }}
                                    </p>
                                    <p
                                        class="text-end"
                                        v-if="form.total_free > 0"
                                    >
                                        OP.GRATUITAS: {{ currency_type.symbol }}
                                        {{ form.total_free }}
                                    </p>
                                    <p
                                        class="text-end"
                                        v-if="form.total_unaffected > 0"
                                    >
                                        Total no sujeto: {{ currency_type.symbol }}
                                        {{ form.total_unaffected }}
                                    </p>
                                    <p
                                        class="text-end"
                                        v-if="form.total_exonerated > 0"
                                    >
                                        Total exento: {{ currency_type.symbol }}
                                        {{ form.total_exonerated }}
                                    </p>
                                    <p
                                        class="text-end"
                                        v-if="form.total_taxed > 0"
                                    >
                                        Base imponible: {{ currency_type.symbol }}
                                        {{ displayUnitPrice(form, 'total_taxed') }}
                                    </p>
                                    <p class="text-end" v-if="form.total_igv > 0">
                                        <!-- ########## INICIO CAMBIO IGV A IVA -->
                                        IVA: {{ currency_type.symbol }}
                                        <!-- ######### FIN CAMBIO IGV A IVA -->
                                        {{ displayUnitPrice(form, 'total_igv') }}
                                    </p>
                                    <p
                                        class="text-end"
                                        v-if="form.total_discount > 0"
                                    >
                                        DESCUENTOS TOTALES:
                                        {{ currency_type.symbol }}
                                        {{ form.total_discount }}
                                    </p>

                                    <div class="row mt-1" v-if="form.total > 0">
                                        <div class="col-8 col-md-10 float-end mt-1">
                                            <label class="float-end control-label"
                                                >OTROS CARGOS:
                                            </label>
                                        </div>
                                        <div class="col-4 col-md-2 float-end">
                                            <div class="form-group">
                                                <table>
                                                    <tr>
                                                        <td>
                                                            {{
                                                                currency_type.symbol
                                                            }}
                                                        </td>
                                                        <td>
                                                            <el-input-number
                                                                v-model="
                                                                    total_global_charge
                                                                "
                                                                :disabled="
                                                                    config.active_allowance_charge ==
                                                                    true
                                                                        ? true
                                                                        : false
                                                                "
                                                                :min="0"
                                                                class="input-custom ml-2"
                                                                controls-position="right"
                                                                @change="
                                                                    calculateTotal
                                                                "
                                                            >
                                                            </el-input-number>
                                                        </td>
                                                    </tr>
                                                </table>
                                            </div>
                                        </div>
                                    </div>

                                    <h3 class="text-end" v-if="form.total > 0">
                                        <b>TOTAL A PAGAR: </b
                                        >{{ currency_type.symbol }} {{ form.total }}
                                    </h3>
                                </template>
                            </div>
                            <div :class="creatingNote ? 'col-lg-7 col-12 ms-auto' : 'col-md-12'">
                                <table v-if="creatingNote && form.total > 0" class="table table-sm text-end note-totals" aria-label="Totales de la nota de venta">
                                    <tbody>
                                        <tr v-if="form.total_exportation > 0">
                                            <td>Exportación (IVA 0 %):</td>
                                            <td>{{ currency_type.symbol }} {{ form.total_exportation }}</td>
                                        </tr>
                                        <tr v-if="form.total_free > 0">
                                            <td>Op. gratuitas:</td>
                                            <td>{{ currency_type.symbol }} {{ form.total_free }}</td>
                                        </tr>
                                        <tr v-if="form.total_unaffected > 0">
                                            <td>Total no sujeto:</td>
                                            <td>{{ currency_type.symbol }} {{ form.total_unaffected }}</td>
                                        </tr>
                                        <tr v-if="form.total_exonerated > 0">
                                            <td>Total exento:</td>
                                            <td>{{ currency_type.symbol }} {{ form.total_exonerated }}</td>
                                        </tr>
                                        <tr v-if="form.total_taxed > 0">
                                            <td>Base imponible:</td>
                                            <td>{{ currency_type.symbol }} {{ displayUnitPrice(form, 'total_taxed') }}</td>
                                        </tr>
                                        <tr v-if="form.total_igv > 0">
                                            <td>IVA:</td>
                                            <td>{{ currency_type.symbol }} {{ displayUnitPrice(form, 'total_igv') }}</td>
                                        </tr>
                                        <tr v-if="form.total_discount > 0">
                                            <td>Descuentos totales:</td>
                                            <td>{{ currency_type.symbol }} {{ form.total_discount }}</td>
                                        </tr>
                                        <tr>
                                            <td>Otros cargos:</td>
                                            <td>
                                                {{ currency_type.symbol }}
                                                <el-input-number v-model="total_global_charge" style="width: 173px; max-width: 100%" :disabled="config.active_allowance_charge == true"
                                                    :min="0" class="input-custom" controls-position="right" @change="calculateTotal" />
                                            </td>
                                        </tr>
                                        <tr>
                                            <td><strong>Total de la venta:</strong></td>
                                            <td>{{ currency_type.symbol }} {{ form.total }}</td>
                                        </tr>
                                        <tr>
                                            <td><strong>IGTF:</strong></td>
                                            <td><template v-if="noteTotals">{{ currency_type.symbol }} {{ noteTotals.igtf }}</template><template v-else>—</template></td>
                                        </tr>
                                        <tr class="note-total-due">
                                            <td><strong>Total a pagar:</strong></td>
                                            <td><template v-if="noteTotals">{{ currency_type.symbol }} {{ noteTotals.payable }}</template><template v-else>—</template></td>
                                        </tr>
                                        <tr>
                                            <td><strong>Vuelto:</strong></td>
                                            <td>
                                                <span v-if="noteTotals">{{ noteTotals.change }} {{ form.currency_type_id }} ⇄ {{ noteTotals.equivalent }}</span>
                                                <span v-else>—</span>
                                            <span v-for="entry in noteChangeReceipts" :key="entry.row.draftKey || entry.index"
                                                      :class="{ 'd-block': noteChangeReceipts.length > 1 }">
                                                    <small v-if="noteChangeReceipts.length > 1">Pago {{ entry.index + 1 }}: {{ entry.payment.change }} {{ entry.payment.currency_type_id }}</small>
                                                    <change-disbursement-selector
                                                        :receipt="entry.payment" :lines="entry.row.change_disbursements || null"
                                                        :methods="payment_method_types" :destinations="payment_destinations"
                                                        :establishment-id="form.establishment_id" :disabled="loading_submit"
                                                        @apply="$set(entry.row, 'change_disbursements', $event)"
                                                        @clear="$delete(entry.row, 'change_disbursements')" />
                                                </span>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                                <h5 v-if="form.total > 0" :class="creatingNote ? 'note-payment-condition mb-0' : 'text-end'">
                                    <span>CONDICIÓN DE PAGO:</span>
                                    <el-select
                                        v-model="
                                            form.payment_condition_id
                                        "
                                        dusk="document_type_id"
                                        popper-class="el-select-document_type"
                                        style="max-width: 200px;"
                                        @change="
                                            changePaymentCondition"
                                    >
                                        <el-option
                                            label="Crédito con cuotas"
                                            value="03"
                                            :disabled="customer_has_expired"
                                        ></el-option>
                                        <el-option
                                            label="Crédito"
                                            value="02"
                                            :disabled="customer_has_expired"
                                        ></el-option>
                                        <el-option
                                            label="Contado"
                                            value="01"
                                        ></el-option>
                                    </el-select>
                                </h5>
                                <div v-if="form.total > 0 && customer_has_expired" class="alert float-end alert-danger mt-2 mb-0 text-center">
                                    El cliente excede los {{ config.finances.max_expired_days }} días de vencimiento de crédito. Solo puede emitir comprobantes al contado.
                                </div>
                            </div>
                            <div class="col-lg-7 col-12 ms-auto">
                            <!-- ######## INICIO CONTENEDOR DE PAGOS DE NOTA DE VENTA ######## -->
                            <div v-if="form.total > 0">
                                        <!-- Crédito con cuotas -->
                                        <div
                                            v-if="
                                                form.payment_condition_id ===
                                                    '03'
                                            "
                                            class="table-responsive"
                                        >
                                            <table
                                                class="text-start table"
                                                style="table-layout: auto;"
                                                width="100%"
                                            >
                                                <thead>
                                                    <tr
                                                        v-if="
                                                            form
                                                                .fee
                                                                .length >
                                                                0
                                                        "
                                                    >
                                                        <th
                                                            class="text-start"
                                                            style="width: 100px"
                                                        >
                                                            Fecha
                                                        </th>
                                                        <th
                                                            class="text-start"
                                                            style="width: 100px"
                                                        >
                                                            Monto
                                                        </th>
                                                        <th
                                                            style="width: 30px"
                                                        ></th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <tr
                                                        v-for="(row,
                                                        index) in form.fee"
                                                        :key="
                                                            index
                                                        "
                                                    >
                                                        <td>
                                                            <el-date-picker
                                                                v-model="
                                                                    row.date
                                                                "
                                                                :clearable="
                                                                    false
                                                                "
                                                                :format="dpDateFormat"
                                                                type="date"
                                                                @change="
                                                                    changeCreditFeeDate(
                                                                        index
                                                                    )
                                                                "
                                                                value-format="yyyy-MM-dd"
                                                            ></el-date-picker>
                                                        </td>
                                                        <td>
                                                            <el-input
                                                                v-model="
                                                                    row.amount
                                                                "
                                                            ></el-input>
                                                        </td>
                                                        <td
                                                            class="text-center"
                                                        >
                                                            <button
                                                                v-if="
                                                                    index >
                                                                        0
                                                                "
                                                                class="btn waves-effect waves-light btn-xs btn-danger"
                                                                type="button"
                                                                @click.prevent="
                                                                    clickRemoveFee(
                                                                        index
                                                                    )
                                                                "
                                                            >
                                                                <i
                                                                    class="fa fa-trash"
                                                                ></i>
                                                            </button>
                                                        </td>
                                                    </tr>
                                                    <tr>
                                                        <td
                                                            colspan="5"
                                                        >
                                                            <label
                                                                class="control-label"
                                                            >
                                                                <a
                                                                    class=""
                                                                    href="#"
                                                                    @click.prevent="
                                                                        clickAddFee
                                                                    "
                                                                    ><i
                                                                        class="fa fa-plus font-weight-bold text-info"
                                                                    ></i>
                                                                    <span
                                                                        style="color: #777777"
                                                                        >Agregar
                                                                        cuota</span
                                                                    ></a
                                                                >
                                                            </label>
                                                        </td>
                                                    </tr>
                                                </tbody>
                                            </table>
                                        </div>
                                        <!-- Credito -->
                                        <div
                                            v-if="
                                                form.payment_condition_id ===
                                                    '02'
                                            "
                                            class="table-responsive"
                                        >
                                            <table
                                                v-if="
                                                    form.fee
                                                        .length >
                                                        0
                                                "
                                                class="text-start table"
                                                width="100%"
                                            >
                                                <thead>
                                                    <tr>
                                                        <th
                                                            v-if="
                                                                form
                                                                    .fee
                                                                    .length >
                                                                    0
                                                            "
                                                            style="min-width: 130px"
                                                        >
                                                            Método
                                                            de
                                                            pago
                                                        </th>
                                                        <th
                                                            class="text-start"
                                                            style="min-width: 100px"
                                                        >
                                                            Fecha
                                                        </th>
                                                        <th
                                                            class="text-start"
                                                            style="min-width: 100px"
                                                        >
                                                            Monto
                                                        </th>
                                                        <th
                                                            style="min-width: 30px"
                                                        ></th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <tr
                                                        v-for="(row,
                                                        index) in form.fee"
                                                        :key="
                                                            index
                                                        "
                                                    >
                                                        <td>
                                                            <el-select
                                                                v-model="
                                                                    row.payment_method_type_id
                                                                "
                                                                @change="
                                                                    changePaymentMethodType(
                                                                        index, true
                                                                    )
                                                                "
                                                            >
                                                                <el-option
                                                                    v-for="option in credit_payment_metod"
                                                                    :key="
                                                                        option.id
                                                                    "
                                                                    :label="
                                                                        option.description
                                                                    "
                                                                    :value="
                                                                        option.id
                                                                    "
                                                                ></el-option>
                                                            </el-select>
                                                        <small v-if="!row.payment_method_type_id" class="text-muted">{{ credit_payment_metod.length ? 'Seleccione un método de crédito.' : 'No hay un método de crédito activo disponible.' }}</small>
                                                        </td>
                                                        <td>
                                                            <el-date-picker
                                                                v-model="
                                                                    row.date
                                                                "
                                                                :clearable="
                                                                    false
                                                                "
                                                                :format="dpDateFormat"
                                                                type="date"
                                                                value-format="yyyy-MM-dd"
                                                                :readonly="isCreditFeeDateReadonly(row)"
                                                            >
                                                            </el-date-picker>
                                                        </td>
                                                        <td>
                                                            <el-input
                                                                v-model="
                                                                    row.amount
                                                                "
                                                                :readonly="
                                                                    true
                                                                "
                                                            ></el-input>
                                                        </td>
                                                    </tr>
                                                </tbody>
                                            </table>
                                        </div>
                                        <!-- Contado -->
                                        <div
                                            v-if="
                                                !is_receivable
                                            "
                                            class="mt-4"
                                            :class="creatingNote ? 'note-payment' : 'commercial-payment-section'"
                                        >
                                            <h4 v-if="!creatingNote">Pagos</h4>
                                            <div class="table-responsive" :class="{ payment: creatingNote }">
<table
                                                class="text-start table commercial-payment-table" :class="{ 'payment-method': creatingNote }" aria-label="Pagos de la nota de venta"
                                            >
                                                <colgroup v-if="creatingNote">
                                                    <col v-if="showLoadVoucher" style="width: 55px">
                                                    <col style="width: 180px">
                                                    <col v-if="enabled_payments">
                                                    <col v-if="enabled_payments">
                                                    <col v-if="enabled_payments">
                                                    <col v-if="enabled_payments" style="width: 40px">
                                                </colgroup>
                                                <thead>
                                                    <tr>
                                                        <template
                                                            v-if="
                                                                showLoadVoucher &&
                                                                    form
                                                                        .payments
                                                                        .length >
                                                                        0
                                                            "
                                                        >
                                                            <th
                                                                style="width:50px"
                                                            >
                                                                Voucher
                                                            </th>
                                                        </template>

                                                        <th
                                                            v-if="
                                                                form
                                                                    .payments
                                                                    .length >
                                                                    0
                                                            "
                                                            style="min-width: 130px"
                                                        >
                                                            Método
                                                            de
                                                            pago
                                                        </th>
                                                        <template
                                                            v-if="
                                                                enabled_payments
                                                            "
                                                        >
                                                            <th
                                                                v-if="
                                                                    form
                                                                        .payments
                                                                        .length >
                                                                        0
                                                                "
                                                                style="min-width: 130px"
                                                            >
                                                                Destino
                                                                <el-tooltip
                                                                    class="item"
                                                                    content="Aperture caja o cuentas bancarias"
                                                                    effect="dark"
                                                                    placement="top-start"
                                                                >
                                                                    <i
                                                                        class="fa fa-info-circle"
                                                                    ></i>
                                                                </el-tooltip>
                                                            </th>
                                                            <th
                                                                v-if="
                                                                    form
                                                                        .payments
                                                                        .length >
                                                                        0
                                                                "
                                                                style="min-width: 130px"
                                                            >
                                                                Referencia
                                                            </th>
                                                            <th
                                                                v-if="
                                                                    form
                                                                        .payments
                                                                        .length >
                                                                        0
                                                                "
                                                                style="min-width: 90px"
                                                            >
                                                                Total entregado
                                                            </th>
                                                            <th
                                                                style="min-width: 30px"
                                                            ></th>
                                                        </template>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <tr
                                                        v-for="(row,
                                                        index) in form.payments"
                                                        :key="row.draftKey || row.id || index"
                                                    >
                                                        <template
                                                            v-if="
                                                                showLoadVoucher
                                                            "
                                                        >
                                                            <td
                                                                class=""
                                                                style="width: 50px"
                                                            >
                                                                <!-- <el-tooltip class="item" content="Cargar voucher" effect="dark" placement="top-start"> -->
                                                                <el-upload
                                                                    :data="{
                                                                        index: index
                                                                    }"
                                                                    :headers="
                                                                        headers_token
                                                                    "
                                                                    :multiple="
                                                                        false
                                                                    "
                                                                    :on-remove="
                                                                        (
                                                                            file,
                                                                            fileList
                                                                        ) =>
                                                                            handleRemoveUploadVoucher(
                                                                                file,
                                                                                fileList,
                                                                                index
                                                                            )
                                                                    "
                                                                    :action="
                                                                        `/finances/payment-file/upload`
                                                                    "
                                                                    :show-file-list="
                                                                        true
                                                                    "
                                                                    :file-list="
                                                                        row.file_list
                                                                    "
                                                                    :on-success="
                                                                        (
                                                                            response,
                                                                            file,
                                                                            fileList
                                                                        ) =>
                                                                            onSuccessUploadVoucher(
                                                                                response,
                                                                                file,
                                                                                fileList,
                                                                                index
                                                                            )
                                                                    "
                                                                    :limit="
                                                                        1
                                                                    "
                                                                >
                                                                    <button
                                                                        type="button"
                                                                        class="btn btn-sm btn-primary"
                                                                        slot="trigger"
                                                                    >
                                                                        <i
                                                                            class="fasa fa-fw fa-upload"
                                                                        ></i>
                                                                    </button>
                                                                </el-upload>
                                                                <!-- </el-tooltip> -->
                                                            </td>
                                                        </template>

                                                        <td>
                                                            <el-select
                                                                v-if="!isRecordedReceipt(row)"
                                                                v-model="
                                                                    row.payment_method_type_id
                                                                "
                                                                :disabled="isRecordedReceipt(row)"
                                                                @change="
                                                                    changePaymentMethodType(
                                                                        index
                                                                    )
                                                                "
                                                            >
                                                                <el-option
                                                                    v-for="option in cash_payment_metod"
                                                                    :key="
                                                                        option.id
                                                                    "
                                                                    :label="
                                                                        option.description
                                                                    "
                                                                    :value="
                                                                        option.id
                                                                    "
                                                                ></el-option>
                                                            </el-select>
                                                            <span v-else>{{ (row.payment_method_snapshot && row.payment_method_snapshot.description) || (row.payment_method_type && row.payment_method_type.description) || row.payment_method_type_id }}</span>
                                                        <small v-if="!row.payment_method_type_id" class="text-muted">No hay efectivo activo para la moneda del documento; seleccione un método.</small>

                                                            <small v-if="isRecordedReceipt(row) && row.currency_type_id" class="d-block">{{ row.tendered_original_amount != null ? 'Recibido' : 'Neto' }}: {{ row.tendered_original_amount != null ? row.tendered_original_amount : row.original_amount }} {{ row.currency_type_id }} · Tasa: {{ row.exchange_rate }}<template v-if="row.received_change != null && Number(row.received_change) > 0"> · Vuelto: {{ row.received_change }} {{ row.currency_type_id }}</template></small>
                                                        </td>
                                                        <template
                                                            v-if="
                                                                enabled_payments
                                                            "
                                                        >
                                                            <td>
                                                                <el-select
                                                                    v-if="!isRecordedReceipt(row)"
                                                                    v-model="
                                                                        row.payment_destination_id
                                                                    "
                                                                    :disabled="isRecordedReceipt(row)"
                                                                    filterable
                                                                >
                                                                    <el-option
                                                                        v-for="option in classifiedPaymentDestinations(payment_destinations, row)"
                                                                        :key="
                                                                            option.id
                                                                        "
                                                                        :label="
                                                                            option.description
                                                                        "
                                                                        :value="
                                                                            option.id
                                                                        "
                                                                    ></el-option>
                                                                </el-select>
                                                                <span v-else>{{ row.payment_destination_description || 'Destino no disponible' }}</span>
                                                            </td>
                                                            <td>
                                                                <el-input
                                                                    v-model="
                                                                        row.reference
                                                                    "
                                                                    :disabled="isRecordedReceipt(row)"
                                                                ></el-input>
                                                            </td>
                                                            <td>
                                                                <span v-if="isRecordedReceipt(row)">{{ row.payment }} {{ form.currency_type_id }}</span>
                                                                <el-popover v-if="creatingNote && !isRecordedReceipt(row)" placement="top" trigger="hover"
                                                                            :disabled="!noteTender || !noteTender.rows || !noteTender.rows[index]">
                                                                    <div v-if="noteTender && noteTender.rows && noteTender.rows[index]" class="text-start">
                                                                        <div>Aplicado {{ form.currency_type_id }} {{ noteTender.rows[index].payment }}</div>
                                                                        <div>IGTF {{ row.currency_type_id }} {{ noteTender.rows[index].tax_amount }}</div>
                                                                        <div>Vuelto {{ row.currency_type_id }} {{ noteTender.rows[index].change }}</div>
                                                                        <div v-if="noteTender.adjustment !== '0.00'">
                                                                            Ajuste de liquidación {{ form.currency_type_id }} {{ noteTender.adjustment }}
                                                                        </div>
                                                                        <div>Total con IGTF <strong>{{ form.currency_type_id }} {{ noteTender.totalToCollect }}</strong></div>
                                                                        <div v-for="(amount, currency) in noteTender.quote.received_by_currency" :key="currency">
                                                                            Total a cobrar <strong>{{ currency }} {{ amount }}</strong>
                                                                        </div>
                                                                    </div>
                                                                    <div slot="reference">
                                                                        <receipt-currency-fields compact hide-applied-amount :row="row" :methods="payment_method_types" :document-currency="form.currency_type_id" :document-rate="form.exchange_rate_sale" direct-receipt @received-edited="markDraftPaymentEdited" />
                                                                    </div>
                                                                </el-popover>
                                                                <receipt-currency-fields v-else principal-input :row="row" :methods="payment_method_types" :document-currency="form.currency_type_id" :document-rate="form.exchange_rate_sale" direct-receipt @received-edited="markDraftPaymentEdited" />
                                                                <sale-note-igtf v-if="!creatingNote" :row="row" :methods="payment_method_types" :rows="form.payments" :currency="form.currency_type_id" :rate="form.exchange_rate_sale" :due="form.total_payable || form.total" />
                                                            </td>

                                                            <td
                                                                class="text-center"
                                                            >
                                                                <button
                                                                    v-if="!isRecordedReceipt(row)"
                                                                    class="btn waves-effect waves-light btn-xs btn-danger"
                                                                    type="button"
                                                                    @click.prevent="
                                                                        clickCancel(
                                                                            index
                                                                        )
                                                                    "
                                                                >
                                                                    <i
                                                                        class="fa fa-trash"
                                                                    ></i>
                                                                </button>
                                                            </td>
                                                        </template>
                                                    </tr>
                                                    <tr>
                                                        <td
                                                            :colspan="(showLoadVoucher ? 1 : 0) + (enabled_payments ? 5 : 1)"
                                                        >
                                                            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                                                                <label class="control-label">
                                                                    <a href="#" @click.prevent="clickAddPayment">
                                                                        <i class="fa fa-plus font-weight-bold text-info"></i>
                                                                        <span>Agregar pago</span>
                                                                    </a>
                                                                </label>
                                                                <div v-if="creatingNote" class="note-payment-progress" aria-live="polite">
                                                                    <span>Pagado <strong>{{ paymentDisplay(draftPaymentSummary.paid) }}</strong></span>
                                                                    <span aria-hidden="true">·</span>
                                                                    <span class="text-danger">Falta <strong>{{ paymentDisplay(draftPaymentSummary.missing) }}</strong></span>
                                                                </div>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                </tbody>
                                            </table>
                                            </div>
                                            <div class="text-end" aria-live="polite">
                                                <div v-if="noteTender && noteTender.error" class="text-danger" role="alert">
                                                    {{ noteTender.error }}
                                                    <button v-if="tenderError" type="button" class="btn btn-link" @click="refreshTenderContext">Reintentar</button>
                                                </div>
                                                <template v-if="!creatingNote">
                                                    <span>Pagado <strong>{{ draftPaymentSummary.paid }}</strong></span>
                                                    <span class="ms-2 text-danger">Falta <strong>{{ draftPaymentSummary.missing }}</strong></span>
                                                </template>
                                            </div>
                                        </div>
                            </div>
                            <!-- ######## FIN CONTENEDOR DE PAGOS DE NOTA DE VENTA ######## -->
                            <!-- Fin Pagos -->
                             </div>
                        </div>
                    </div>

                    <div
                        class="form-actions footer-card-default mt-4 px-4 py-3"
                    >
                        <el-button
                            class="second-buton btn btn-default second-buton-default"
                            @click.prevent="close()"
                            >Cancelar</el-button
                        >

                        <el-popover
                            placement="top-start"
                            width="145"
                            trigger="hover"
                            content="Presiona ALT + G"
                        >
                            <el-button
                                slot="reference"
                                class="submit btn btn-primary btn-submit-default"
                                type="primary"
                                native-type="submit"
                                :loading="loading_submit"
                                v-if="form.items.length > 0"
                            >
                                Generar <kbd>ALT</kbd>+<kbd>G</kbd>
                            </el-button>
                        </el-popover>
                    </div>
                </form>
            </div>
        </div>

        <sale-notes-form-item
            :typeUser="typeUser"
            :showDialog.sync="showDialogAddItem"
            :currency-type-id-active="form.currency_type_id"
            :exchange-rate-sale="form.exchange_rate_sale"
            :configuration="config"
            :recordItem="recordItem"
            :percentage-igv="percentage_igv"
            :currency-types="currency_types"
            :show-option-change-currency="true"
            :permissionEditItemPrices="authUser.permission_edit_item_prices"
            ref="form_add_item"
            :selectedOptionPrice="selected_option_price"
            :customer-id="form.customer_id"
            @add="addRow"
        ></sale-notes-form-item>

        <person-form
            :showDialog.sync="showDialogNewPerson"
            type="customers"
            :external="true"
            :input_person="personFormInput"
            :document_type_id="form.document_type_id"
            :recordId="editPerson ? form.customer_id : null"
        ></person-form>

        <sale-notes-options
            :showDialog.sync="showDialogOptions"
            :recordId="saleNotesNewId"
            :showClose="false"
            :configuration="config"
        ></sale-notes-options>
        <consigned-form
            :personId="form.customer_id"
            :showDialog.sync="showDialogConsignedForm">
        </consigned-form>
    </div>
</template>

<style>
.el-upload-list__item {
    max-width: 150px;
}
header .head-notes {
    justify-content: space-between;
}
header .head-notes > div {
    flex: 1;
}
.toggle-button {
    position: fixed;
    top: 35%;
    right: -105px;
    transform: translateY(-50%) rotate(-90deg);
    transform-origin: center;
    background-color: rgba(115, 183, 255, 0.6);
    color: white;
    padding: 5px 10px;
    cursor: pointer;
    border-radius: 5px;
    z-index: 2;
    transition: all 0.3s ease-in-out;
    font-weight: 400;
    font-size: 16px;
    line-height: 1;
    display: block;
    height: auto;
    border: none;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    text-align: center;
}
.toggle-button:hover {
    background-color: rgba(0, 123, 255, 0.8);
    box-shadow: 0 4px 10px rgba(0, 0, 0, 0.2);
}
.toggle-button.shift {
    right: 400px;
    background-color: rgba(0, 123, 255, 0.8);
    z-index: 1023;
}
.toggle-button.shift:hover {
    box-shadow: none;
}
.additional-information {
    position: fixed;
    top: 0;
    right: -100%;
    height: 100%;
    width: 500px;
    background-color: #f9f9f9;
    box-shadow: -2px 0 5px rgba(0, 0, 0, 0.1);
    transition: right 0.3s ease-in-out;
    overflow-y: auto;
    z-index: 1022;
}
.additional-information::-webkit-scrollbar {
    width: 8px;
}
.additional-information::-webkit-scrollbar-thumb {
    background-color: #d3dbf3;
    border-radius: 4px;
}
.additional-information::-webkit-scrollbar-thumb:hover {
    background-color: #cacfe1;
}
.additional-information::-webkit-scrollbar-track {
    background-color: transparent;
}
.additional-information.show {
    right: 0;
}
.content-opacity {
    position: relative;
}
.el-input-number__decrease, .el-input-number__increase{
    top: 1px;
}
.content-opacity::after {
    content: "";
    position: fixed;
    top: 0;
    left: 0;
    width: 100%;
    height: 100%;
    background-color: rgba(0, 0, 0, 0.5);
    z-index: 1021;
}
@media only screen and (max-width: 995px) {
    .head-notes .dates {
        display: flex;
        flex-direction: column;
    }
    .head-notes .dates .issue-date,
    .head-notes .dates .expiration-date {
        width: 90% !important;
    }
}
@media only screen and (max-width: 770px) {
    .payment-container {
        width: 100% !important;
    }
}
@media only screen and (max-width: 767px) {
    .branch-input,
    .change-type {
        width: 60%;
    }
    .money-input,
    .serie-input {
        width: 40%;
    }
    .change-type,
    .serie-input {
        padding-right: 0px;
    }
}
@media only screen and (max-width: 576px) {
    header .head-notes {
        display: flex;
        flex-direction: column;
    }
    .head-notes .dates {
        margin-left: 0px !important;
    }
    .head-notes .dates .issue-date,
    .head-notes .dates .expiration-date {
        width: 100% !important;
    }
}
</style>

<script>
import { hasNamedSeries } from '@helpers/document-series';
import {suggestInstallments, paymentConditionPayload} from '@helpers/document-creation'
import {exactAmount, exactValue} from '../../../helpers/exchange-rate-math'

import {applyCommercialTotals, prepareCommercialPayments} from '../../../helpers/exact-commercial'

import SaleNotesFormItem from "./partials/item.vue";
import deferredDialog from "@components/deferredDialog";
import SaleNotesOptions from "./partials/options.vue";
import CustomFieldsRenderer from '@viewsModuleCustomField/custom_fields/custom_field_renderer.vue';
import {
    functions,
    exchangeRate,
    fnItemSearchQuickSale
} from "../../../mixins/functions";
import {
    calculateRowItem,
    canMergeRowQuantity,
    canMergeRowPrice,
    sumAmountDiscountsNoBaseByItem,
    showNamePdfOfDescription
} from "../../../helpers/functions";
import Logo from "../companies/logo.vue";
import { mapActions, mapState } from "vuex/dist/vuex.mjs";
import Keypress from "vue-keypress";
import { editableRowItems } from "@mixins/editable-row-items";
import ItemSearchQuickSale from "@components/items/ItemSearchQuickSale.vue";
import PackItemDescription from "@components/items/PackItemDescription.vue";
import ConsignedForm from './partials/consigned.vue';
import ChangeDisbursementSelector from '../documents/partials/change_disbursement.vue';
import SaleNoteIgtf from '@components/SaleNoteIgtf.vue';
import ReceiptCurrencyFields from '@components/ReceiptCurrencyFields.vue';
import {paymentValidationMessage, defaultCashForCurrency, isRecordedReceipt} from '@helpers/payment-classification';

// ######## INICIO SECCION COMPARTIDA DE PAGOS ########
import saleNoteTender from '../../../mixins/sale-note-tender'
import commercialDraftPayments from '@mixins/commercial-draft-payments'

// ######## FIN SECCION COMPARTIDA DE PAGOS ########
import {salesRate} from '../../../mixins/sales-rate'
const PersonForm = deferredDialog(() => import("../persons/form.vue"));

export default {
    props: ["id", "typeUser", "configuration", "authUser"],
    components: {
        SaleNotesFormItem,
        ChangeDisbursementSelector, SaleNoteIgtf, ReceiptCurrencyFields,
        PersonForm,
        SaleNotesOptions,
        CustomFieldsRenderer,
        Logo,
        Keypress,
        ItemSearchQuickSale,
        PackItemDescription,
        ConsignedForm
    },
    draftPaymentTarget: "total_payable",
    mixins: [commercialDraftPayments, saleNoteTender, functions, exchangeRate, salesRate, editableRowItems, fnItemSearchQuickSale],
    computed: {
        // ######## INICIO MONEDA DOCUMENTAL DE VENTAS ########
        documentCurrencies() {
            return this.currency_types.filter(currency => !window.salesDocumentsVes || currency.id === 'VES');
        },
        // ######## FIN MONEDA DOCUMENTAL DE VENTAS ########
        showSeriesSelector() {
            return hasNamedSeries(this.series);
        },
        receiptAppliedAmounts() {
            if (this.noteTender) return this.noteTender.quote?.balance
            return JSON.stringify((this.form?.payments || []).map(row => row.payment));
        },
        getCurrentLogo() {
            const isDarkMode = document.documentElement.classList.contains('dark');

            if (isDarkMode && this.company.logo_dark) {
                // ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
                return `/media/images/logos/${this.company.logo_dark}`;
                // ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
            }
            if (this.company.logo) {
                // ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
                return `/media/images/logos/${this.company.logo}`;
                // ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
            }
            return '';
        },
        credit_payment_metod: function() {
            return this.payment_method_types.filter(method => method.collection_kind === 'credit' && [true, 1, '1'].includes(method.is_active));
        },
        cash_payment_metod: function() {
            return this.payment_method_types.filter(method => ['cash', 'account'].includes(method.collection_kind) && [true, 1, '1'].includes(method.is_active));
        },
        ...mapState(["config"]),
        sms_periodo: function() {
            let text = "";
            let type = this.form.type_period;
            let time = this.form.quantity_period;
            if (time > 0 && (type === "year" || type === "month")) {
                text = "Se duplicará cada " + time;
                if (type === "year") {
                    text = time > 1 ? text + " años" : text + " año";
                } else if (type === "month") {
                    text = time > 1 ? text + " meses" : text + " mes";
                } else {
                    text = "";
                }
                return text;
            }
            return text;
        },
        showLoadVoucher() {
            return (
                this.configuration.show_load_voucher && !this.isUpdateDocument
            );
        },
        isUpdateDocument() {
            return !_.isEmpty(this.id);
        },
        isGlobalDiscountBase() {
            return this.config.global_discount_type_id === "02";
        },
        canAddDescriptionToDocumentItem() {
            if (this.configuration)
                return this.configuration.add_description_to_document_item;

            return false;
        },
        personFormInput() {
            const term = (this.customerSearchTerm || '').trim()

            if (!term) return ''

            if (/^\d+$/.test(term)) {
                let identity_document_type_id = null
                if (term.length === 8) identity_document_type_id = '1'
                if (term.length === 11) identity_document_type_id = '6'

                return {
                    number: term,
                    ...(identity_document_type_id ? { identity_document_type_id } : {})
                }
            }

            return term
        },
        getCustomer(){
            const customer = this.customers.find(
                c => String(c.id) === String(this.form.customer_id)
            );
            console.log('getCustomer', {
                customer_id: this.form.customer_id,
                customers: this.customers,
                customer
            });
            return customer || {};
        },
    },
    watch: {
        'form.customer_id': 'checkCustomerExpiredDebt',
        'form.payment_condition_id': 'checkCustomerExpiredDebt',
    },
    data() {
        return {
            input_person: {},
            pickerOptions: {
                disabledDate: date => {
                    let now = new Date();
                    return date.getTime() < now.getTime();
                }
            },
            multiple: [
                {
                    keyCode: 78, // N
                    modifiers: ["altKey"],
                    preventDefault: true
                },
                {
                    keyCode: 71, // g
                    modifiers: ["altKey"],
                    preventDefault: true
                }
            ],
            editPerson: false,
            isVisible: false,
            focus_on_client: false,
            sellers: [],
            resource: "sale-notes",
            showDialogConsignedForm: false,
            showDialogAddItem: false,
            showDialogNewPerson: false,
            showDialogOptions: false,
            loading_submit: false,
            loading_form: false,
            errors: {},
            form: {},
            currency_types: [],
            discount_types: [],
            charges_types: [],
            all_customers: [],
            customers: [],
            company: null,
            establishments: [],
            establishment: null,
            currency_type: {},
            saleNotesNewId: null,
            form_payment: {},
            payment_method_types: [],
            activePanel: 0,
            loading_search: false,
            type_periods: [],
            series: [],
            all_series: [],
            is_contingency: false,
            enabled_payments: true,
            payment_destinations: [],
            total_discount_no_base: 0,
            total_global_charge: 0,
            global_charge_types: [],
            is_receivable: false,
            recordItem: null,
            headers_token: headers_token,
            global_discount_types: [],
            global_discount_type: {},
            is_amount: true,
            total_global_discount: 0,
            selected_option_price: null,
            price_options: [
                {
                    id: 1,
                    description: "Precio principal"
                }
            ],
            recordDiscountsGlobal: null,
            customer_expired_days: 0,
            customer_has_expired: false,
            consigneds:[],
            consigned_addresses:[],
            customerSearchTerm: ''
        };
    },
    watch: {
        receiptAppliedAmounts() {
            if (['02', '03'].includes(this.form?.payment_condition_id) && this.form?.fee?.length) this.calculateFee();
        },
        showDialogNewPerson(newVal) {
            if (!newVal) {
                this.customerSearchTerm = ''
            }
        }
    },
    async created() {
        this.selected_option_price = this.price_options[0].id;
        this.loadConfiguration();
        this.$store.commit("setConfiguration", this.configuration);

        console.log('Configuration in created hook:', this.configuration);

        // Cargar price_options desde la API de price labels activos
        await this.loadPriceOptions();

        await this.initForm();
        const initialPayment = this.form.payments[0];
        await this.$http.get(`/${this.resource}/tables`).then(response => {
            this.currency_types = response.data.currency_types;
            this.establishments = response.data.establishments;
            this.all_customers = response.data.customers;
            this.discount_types = response.data.discount_types;
            this.charges_types = response.data.charges_types;
            this.global_charge_types = response.data.global_charge_types;

            this.payment_method_types = response.data.payment_method_types;
            this.company = response.data.company;
            const configCurrencyAvailable = this.currency_types.some(c => c.id === this.config.currency_type_id);
            this.form.currency_type_id = window.salesDocumentsVes ? 'VES' : (this.config.currency_type_id && configCurrencyAvailable)
                ? this.config.currency_type_id
                : (this.currency_types.length > 0 ? this.currency_types[0].id : null);
            this.form.establishment_id =
                this.establishments.length > 0
                    ? this.establishments[0].id
                    : null;
            this.type_periods = [
                { id: "month", description: "Mensual" },
                { id: "year", description: "Anual" }
            ];
            this.all_series = response.data.series;
            this.payment_destinations = response.data.payment_destinations;
            this.applyInitialCashMethod(initialPayment);
            // this.configuration = response.data.configuration
            this.sellers = response.data.sellers;
            this.global_discount_types = response.data.global_discount_types;

            this.changeEstablishment();
            this.changeDateOfIssue();
            this.changeCurrencyType();
            this.allCustomers();
            this.selectDestinationSale();
            this.setDefaultSerieByDocument();
            this.setConfigGlobalDiscountType();
        });
        await this.getPercentageIgv();
        this.loading_form = true;
        this.$eventHub.$on("reloadDataPersons", customer_id => {
            this.reloadDataCustomers(customer_id);
            this.customerSearchTerm = ''
        });
        this.$eventHub.$on("initInputPerson", () => {
            this.initInputPerson();
        });
        this.$eventHub.$on("reloadDataConsigned", () => {
            this.getConsigneds();
        });
        this.isUpdate();
        this.changeCurrencyType();
    },
    methods: {
        /**
         * Carga las opciones de precio desde la API de price labels
         */
        async loadPriceOptions() {
            try {
                const response = await this.$http.get('/price-labels/active');
                const labels = response.data.data || [];

                // Inicializar la primera opción usando configuración price1_label
                const mainLabel = (this.config && this.config.price1_label) ? this.config.price1_label : 'Precio principal';
                this.price_options = [
                    { id: 1, description: mainLabel }
                ];

                // Agregar labels activos después de la opción principal
                labels.forEach(label => {
                    this.price_options.push({
                        id: `price_label_${label.id}`,
                        description: label.label,
                        price_label_id: label.id
                    });
                });

                // Seleccionar el label marcado como default; si no hay, queda con el ya asignado (Precio Principal)
                const defaultLabel = labels.find(l => l.is_default);
                if (defaultLabel) {
                    this.selected_option_price = `price_label_${defaultLabel.id}`;
                }
            } catch (error) {
                console.error('Error al cargar price labels:', error);
            }
        },

        paymentDisplay(value) {
            return value.replace(/\B(?=(\d{3})+\.)/g, ',');
        },
        changePaymentCondition() {
            if (!Array.isArray(this.form.fee)) this.form.fee = [];
            if (this.form.payment_condition_id === "01") {
                if (!this.form.payments.length) this.clickAddPayment();
                this.initDataPaymentCondition01();
            }
            if (this.form.payment_condition_id === "02") {
                if (!this.form.fee.length) this.clickAddFeeNew();
                // this.readonly_date_of_due = true;
            }
            if (this.form.payment_condition_id === "03") {
                if (!this.form.fee.length) this.clickAddFee();
            }
        },
        initDataPaymentCondition01() {
            // this.readonly_date_of_due = false;
            this.enabled_payments = true;
            this.form.due_date = this.form.date_of_issue;
            this.form.payment_method_type_id = null;
        },
        clickAddFeeNew() {
            let first = {
                id: null,
                number_days: 0
            };
            if (this.credit_payment_metod[0] !== undefined) {
                first = this.credit_payment_metod[0];
            }

            // let date = moment()
            //     .add(first.number_days, 'days')
            //     .format('YYYY-MM-DD')

            let date = moment(this.form.date_of_issue)
                .add(first.number_days, "days")
                .format("YYYY-MM-DD");

            this.form.due_date = date;
            this.form.fee.push({
                id: null,
                document_id: null,
                payment_method_type_id: first.id,
                // reference: null,
                // payment_destination_id: this.getPaymentDestinationId(),
                // payment: 0,

                date: date,
                currency_type_id: this.form.currency_type_id,
                amount: 0
            });
            this.calculateFee();
        },
        changeCreditFeeDate(index) {
            const last_index = this.getLastIndexFee();

            if (last_index === index) {
                this.setDateOfDue(this.getLastDateFee(last_index));
            }
        },
        getLastDateFee(input_last_index = null) {
            const last_index = input_last_index || this.getLastIndexFee();
            return this.form.fee[last_index].date;
        },
        clickRemoveFee(index) {
            this.form.fee.splice(index, 1);
            this.calculateFee();
            this.setDateOfDue(this.getLastDateFee());
        },
        setDateOfDue(date_of_due) {
            this.form.due_date = date_of_due;
        },
        getLastIndexFee() {
            return this.form.fee.length - 1;
        },
        toggleInformation() {
            this.isVisible = !this.isVisible;
        },
        handleEnterKey(event) {
            event.preventDefault();
            event.target.blur();
        },
        valueInputSelect(event) {
            event.target.select();
        },
        clickShowItemDetail(id) {
            window.open(`/items/show-item-detail/${id}`);
        },
        setDescriptionOfItem(item) {
            return showNamePdfOfDescription(item, this.config.show_pdf_name);
        },
        onSuccessUploadVoucher(response, file, fileList, index) {
            if (response.success) {
                this.form.payments[index].filename = response.data.filename;
                this.form.payments[index].temp_path = response.data.temp_path;
                this.form.payments[index].file_list = fileList;
            } else {
                this.cleanFileListUploadVoucher(index);
                this.$message.error(response.message);
            }
        },
        cleanFileListUploadVoucher(index) {
            this.form.payments[index].file_list = [];
        },
        handleRemoveUploadVoucher(file, fileList, index) {
            this.form.payments[index].filename = null;
            this.form.payments[index].temp_path = null;
            this.cleanFileListUploadVoucher(index);
        },
        disabledSeries() {
            return (
                this.configuration.restrict_series_selection_seller &&
                this.typeUser !== "admin"
            );
        },
        setDefaultSerieByDocument() {
            if (this.authUser.multiple_default_document_types) {
                const default_document_type_serie = _.find(
                    this.authUser.default_document_types,
                    { document_type_id: "80" }
                );

                if (default_document_type_serie) {
                    const exist_serie = _.find(this.series, {
                        id: default_document_type_serie.series_id
                    });
                    if (exist_serie)
                        this.form.series_id =
                            default_document_type_serie.series_id;
                }
            }
        },
        ...mapActions(["loadConfiguration"]),
        clickEdiItem(row, index) {
            // console.log(row.item_id)
            row.aux_index = index;
            this.recordItem = row;
            this.showDialogAddItem = true;
        },
        clickAddItem() {
            this.recordItem = null;
            this.showDialogAddItem = true;
        },
        // ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
        isCreditFeeDateReadonly(row) {
            const method = (this.payment_method_types || []).find(item =>
                item && String(item.id) === String(row?.payment_method_type_id));
            if (!method || method.collection_kind !== 'credit') return true;
            const days = method.number_days == null || method.number_days === '' ? 0 : Number(method.number_days);
            return !Number.isFinite(days) || days !== 0;
        },
        // ######## FIN CLASIFICACION DE COBROS Y CAJA ########
        changePaymentMethodType(index, isFee = false) {
            if (!isFee) {
                const payment = this.form.payments[index];
                if (payment) this.changeDraftPaymentMethod(payment);
                return;
            }
            const row = (isFee ? this.form.fee : this.form.payments)[index];
            const id = row?.payment_method_type_id;
            let payment_method_type = _.find(this.payment_method_types, {
                id: id
            });

            if (!payment_method_type) return;
            if (payment_method_type.collection_kind === 'credit' && Number(payment_method_type.number_days) > 0) {
                this.form.due_date = moment(this.form.date_of_issue)
                    .add(payment_method_type.number_days, "days")
                    .format("YYYY-MM-DD");
                // this.form.payments = []
                this.enabled_payments = true;
                // this.readonly_date_of_due = true;
                this.form.payment_method_type_id = payment_method_type.id;

                let date = moment(this.form.date_of_issue)
                    .add(payment_method_type.number_days, "days")
                    .format("YYYY-MM-DD");

                // let date = moment()
                //     .add(payment_method_type.number_days, 'days')
                //     .format('YYYY-MM-DD')

                row.date = date;
            } else if (
                payment_method_type.collection_kind === 'credit'
            ) {
                this.form.payment_method_type_id = payment_method_type.id;
                this.form.due_date = this.form.date_of_issue;
                // this.form.payments = []
                this.enabled_payments = true;
            } else {
                this.form.due_date = this.form.date_of_issue;
                // this.readonly_date_of_due = false;
                this.form.payment_method_type_id = null;
                this.enabled_payments = true;
            }
        },
        selectDestinationSale() {
            const row = this.form.payments[0];
            if (
                this.config.destination_sale &&
                row && !row.id && row.payment_destination_id == null
            ) {
                const available = this.classifiedPaymentDestinations(this.payment_destinations, row);
                const cash = available.find(destination => destination.id === 'cash');
                row.payment_destination_id = (cash || available[0] || {}).id ?? null;
            }
        },
        getPaymentDestinationId() {
            if (
                this.config.destination_sale &&
                this.payment_destinations.length > 0
            ) {
                let cash = _.find(this.payment_destinations, { id: "cash" });

                return cash ? cash.id : this.payment_destinations[0].id;
            }

            return null;
        },
        filterSeries() {
            this.form.series_id = null;
            this.series = _.filter(this.all_series, {
                establishment_id: this.form.establishment_id,
                document_type_id: "80",
                contingency: this.is_contingency
            });
            this.form.series_id =
                this.series.length > 0 ? this.series[0].id : null;
        },
        // async clickDeleteSNItem(id, index){

        //     this.$confirm('¿Desea eliminar el item?', 'Eliminar', {
        //         confirmButtonText: 'Eliminar',
        //         cancelButtonText: 'Cancelar',
        //         type: 'warning'
        //     }).then(() => {

        //         this.$http.delete(`/${this.resource}/destroy_sale_note_item/${id}`)
        //             .then(res => {

        //                 this.clickRemoveItem(index)
        //                 this.$eventHub.$emit('reloadDataItems', null)

        //                 this.$http.post(`/${this.resource}`, this.form).then(response => {
        //                     if (response.data.success) {
        //                         this.isUpdate()
        //                     }
        //                     else {
        //                         this.$message.error(response.data.message);
        //                     }
        //                 }).catch(error => {
        //                     if (error.response.status === 422) {
        //                         this.errors = error.response.data;
        //                     }
        //                     else {
        //                         this.$message.error(error.response.data.message);
        //                     }
        //                 })

        //             })
        //             .catch(error => {
        //                 if (error.response.status === 500) {
        //                     this.$message.error('Error al intentar eliminar');
        //                 } else {
        //                     console.log(error.response.data.message)
        //                 }
        //             })

        //     }).catch(error => {
        //         console.log(error)
        //     });

        // },
        getFormatUnitPriceRow(unit_price) {
            return exactAmount(unit_price).decimal();
        },
        async isUpdate() {
            if (this.id) {
                // console.log(this.id);
                await this.$http
                    .get(`/${this.resource}/record2/${this.id}`)
                    .then(response => {
                        this.form = response.data.data;
                        this.setDataUpdate();
                        this.changeCurrencyType();
                    });
            }
        },
        setDataUpdate() {
            if (this.form.total_charge > 0)
                this.total_global_charge = this.form.total_charge;

            this.form.charges = this.form.charges
                ? Object.values(this.form.charges)
                : [];

            this.form.discounts = this.getDataGlobalDiscount();
            this.form.fee = this.form.fee || [];
            this.form.payments = this.form.payments || [];

            // Crédito por cuotas (03) se guarda como 02; en UI se detecta por fee sin método de pago.
            const is_credit_installments = _.find(this.form.fee, {
                payment_method_type_id: null
            });
            if (is_credit_installments) {
                this.form.payment_condition_id = "03";
            } else if (!this.form.payment_condition_id) {
                this.form.payment_condition_id = "01";
            }

            this.enabled_payments = true;
        },
        getDataGlobalDiscount() {
            const discounts = this.form.discounts
                ? Object.values(this.form.discounts)
                : [];

            if (discounts.length === 1) {
                if (
                    discounts[0].is_amount !== undefined &&
                    discounts[0].is_amount !== null
                )
                    this.is_amount = discounts[0].is_amount;
                this.total_global_discount = this.is_amount
                    ? discounts[0].amount
                    : discounts[0].factor * 100;
            }

            return discounts;
        },
        clickAddPayment() {
            const method = defaultCashForCurrency(this.payment_method_types || [], this.form.currency_type_id);
            const id = method?.id || null;
            this.form.due_date = moment().format("YYYY-MM-DD");

            this.form.payments.push({
                id: null,
                document_id: null,
                date_of_payment: moment().format("YYYY-MM-DD"),
                payment_method_type_id: id,
                reference: null,
                payment_destination_id: id && this.getPaymentDestinationId() === 'cash' ? 'cash' : null,
                payment: '0',

                payment_received: true,
                filename: null,
                temp_path: null,
                file_list: []
            });
            this.registerDraftPayment?.(this.form.payments[this.form.payments.length - 1]);


        },
        // The initial row is created before the payment catalog arrives.
        // Do not replace a selected method, a restored receipt, or a different draft.
        applyInitialCashMethod(row) {
            if (this.id || !row || this.form.payments[0] !== row || row.id != null ||
                row.payment_method_type_id != null || isRecordedReceipt(row)) return;
            const method = defaultCashForCurrency(this.payment_method_types || [], this.form.currency_type_id);
            if (!method) return;
            row.payment_method_type_id = method.id;
            if (row.payment_destination_id == null && this.getPaymentDestinationId() === 'cash') {
                row.payment_destination_id = 'cash';
            }
        },
        clickAddFee() {

            this.form.due_date = moment().format("YYYY-MM-DD");
            this.form.fee.push({
                id: null,
                date: moment().format("YYYY-MM-DD"),
                currency_type_id: this.form.currency_type_id,
                amount: 0
            });
            this.calculateFee();
        },
        calculateFee() {
            if (this.noteTender) {
                if (this.noteTender.quote) suggestInstallments({...this.form, payments: []}, this.noteTender.quote.balance_exact);
                return;
            }
            suggestInstallments(this.form);
        },
        clickCancel(index) {
            if (isRecordedReceipt(this.form.payments[index])) return;
            this.form.payments.splice(index, 1);
        },
        changeCustomer() {
            this.checkCustomerExpiredDebt();
            let customer = _.find(this.customers, {
                id: this.form.customer_id
            });
            let seller = this.sellers.find(
                element => element.id == customer.seller_id
            );
            if (seller !== undefined) {
                this.form.seller_id = seller.id;
            }

            if (customer.price_label_id) {
                this.selected_option_price = `price_label_${customer.price_label_id}`;
            }


            this.getConsigneds();
        },
        searchRemoteCustomers(input) {
            this.customerSearchTerm = input;

            if (input.length > 0) {
                this.loading_search = true;
                let parameters = `input=${input}`;

                this.$http
                    .get(`/${this.resource}/search/customers?${parameters}`)
                    .then(response => {
                        this.customers = response.data.customers;
                        this.loading_search = false;
                        /* if(this.customers.length == 0){this.allCustomers()} */
                        this.input_person.number =
                            this.customers.length == 0 ? input : null;
                    });
            } else {
                this.allCustomers();
                this.input_person.number = null;
                if (this.form.customer_id) {
                    this.form.customer_id = null;
                    this.customer_addresses = [];
                }
            }
        },
        initForm() {
            this.errors = {};
            this.form = {
                id: null,
                series_id: null,
                prefix: "NV",
                establishment_id: null,
                due_date: moment().format("YYYY-MM-DD"),
                date_of_issue: moment().format("YYYY-MM-DD"),
                time_of_issue: moment().format("HH:mm:ss"),
                customer_id: null,
                currency_type_id: window.salesDocumentsVes ? 'VES' : this.config.currency_type_id,
                purchase_order: null,
                payment_condition_id: '01',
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
                total_payable: 0,
                // Vue 2 must observe replacement of the exact totals after each recalculation.
                calculation_snapshot: null,
                settlement_adjustment: 0,
                operation_type_id: null,
                items: [],
                charges: [],
                discounts: [],
                attributes: [],
                guides: [],
                payments: [],
                additional_information: null,
                actions: {
                    format_pdf: "a4"
                },
                apply_concurrency: false,
                type_period: null,
                quantity_period: 0,
                automatic_date_of_issue: null,
                enabled_concurrency: false,
                license_plate: null,
                payment_method_type_id: null,
                paid: false,
                fee: [],
                observation: null,
                terms_condition: null,
                consigned_id: null,
                consigned_address_id: null,
                consigned_address: null,
                consigned_ubigeo: null,
                custom_fields_data: {},
                source_module: "WEB",
            };

            this.total_discount_no_base = 0;

            this.clickAddPayment();
            this.enabled_payments = true;
            this.total_global_charge = 0;
            this.initInputPerson();

            this.total_global_discount = 0;
            this.is_amount = true;
        },
        resetForm() {
            this.activePanel = 0;
            this.initForm();
            const configCurrencyAvailable = this.currency_types.some(c => c.id === this.config.currency_type_id);
            this.form.currency_type_id = window.salesDocumentsVes ? 'VES' : (this.config.currency_type_id && configCurrencyAvailable)
                ? this.config.currency_type_id
                : (this.currency_types.length > 0 ? this.currency_types[0].id : null);
            this.form.establishment_id =
                this.establishments.length > 0
                    ? this.establishments[0].id
                    : null;
            this.changeEstablishment();
            this.changeDateOfIssue();
            this.changeCurrencyType();
            this.allCustomers();
            this.setDefaultSerieByDocument();
        },
        changeEstablishment() {
            this.establishment = _.find(this.establishments, {
                id: this.form.establishment_id
            });
            this.filterSeries();
            this.selectDefaultCustomer();
        },
        cleanCustomer() {
            this.form.customer_id = null;
        },
        async changeDateOfIssue() {
            await this.searchExchangeRateByDate(this.form.date_of_issue).then(
                response => {
                    this.form.exchange_rate_sale = response;
                }
            );
            await this.getPercentageIgv();
            this.changeCurrencyType();
        },
        assignmentDateOfPayment() {
            this.form.payments.forEach(payment => {
                if (!payment.id) payment.date_of_payment = this.form.date_of_issue;
            });
        },
        allCustomers() {
            this.customers = this.all_customers;
        },
        addRow(row) {
            // this.form.items.push(row)

            if (this.recordItem) {
                this.form.items[this.recordItem.aux_index] = row;
                this.recordItem = null;
            } else if (this.shouldUnifyAmountItems(row)) {
                const index = this.getUnifiedItemIndex(row);

                if (index !== -1) {
                    const newItem = JSON.parse(
                        JSON.stringify(this.form.items[index])
                    );

                    newItem.quantity = exactAmount(newItem.quantity).plus(row.quantity).decimal();

                    const unifiedRow = calculateRowItem(
                        newItem,
                        this.form.currency_type_id,
                        this.form.exchange_rate_sale,
                        this.percentage_igv
                    );

                    this.form.items[index] = unifiedRow;
                } else {
                    this.form.items.push(JSON.parse(JSON.stringify(row)));
                }
            } else {
                this.form.items.push(JSON.parse(JSON.stringify(row)));
            }

            this.calculateTotal();
        },
        shouldUnifyAmountItems(row) {
            return (
                this.configuration &&
                this.configuration.show_unify_amount_items &&
                canMergeRowQuantity(row) &&
                row.item &&
                !row.item.series_enabled &&
                !row.item.lots_enabled
            );
        },
        getUnifiedItemIndex(row) {
            const presentationId = _.get(row, 'item.presentation.id', null);

            return this.form.items.findIndex(item => {
                const itemPresentationId = _.get(
                    item,
                    'item.presentation.id',
                    null
                );

                return (
                    canMergeRowQuantity(item) &&
                    canMergeRowPrice(item, row) &&
                    String(item.item_id) === String(row.item_id) &&
                    String(itemPresentationId || '') === String(presentationId || '') &&
                    String(item.affectation_igv_type_id || '') === String(row.affectation_igv_type_id || '') &&
                    String(item.unit_price || '') === String(row.unit_price || '') &&
                    String(item.warehouse_id || '') === String(row.warehouse_id || '')
                );
            });
        },
        clickRemoveItem(index) {
            this.form.items.splice(index, 1);
            this.calculateTotal();
        },
        changeCurrencyType() {
            this.currency_type = _.find(this.currency_types, {
                id: this.form.currency_type_id
            });
            let items = [];
            this.form.items.forEach(row => {
                items.push(
                    calculateRowItem(
                        row,
                        this.form.currency_type_id,
                        this.form.exchange_rate_sale,
                        this.percentage_igv
                    )
                );
            });
            this.form.items = items;

            /*
            if (this.form.currency_type_id === 'VES') {
                this.total_global_discount = _.round(this.total_global_discount * this.form.exchange_rate_sale, 2)
            } else {
                this.total_global_discount = _.round(this.total_global_discount / this.form.exchange_rate_sale, 2)
            }*/

            this.calculateTotal();
        },
        calculateTotal() {
            applyCommercialTotals(this);
        },
        deleteDiscountGlobal() {
            let discount = _.find(this.form.discounts, {
                discount_type_id: this.config.global_discount_type_id
            });
            let index = this.form.discounts.indexOf(discount);

            if (index > -1) {
                this.form.discounts.splice(index, 1);
                this.form.total_discount = 0;
            }
        },
        discountGlobal() {
            applyCommercialTotals(this);
        },
        changeTypeDiscount() {
            this.calculateTotal();
        },
        changeTotalGlobalDiscount() {
            this.calculateTotal();
        },
        setConfigGlobalDiscountType() {
            this.global_discount_type = _.find(this.global_discount_types, {
                id: this.config.global_discount_type_id
            });
        },
        setGlobalDiscount(factor, amount, base) {
            this.form.discounts.push({
                discount_type_id: this.global_discount_type.id,
                description: this.global_discount_type.description,
                factor: factor,
                amount: amount,
                base: base,
                is_amount: this.is_amount
            });
        },
        getGlobalCharge(id) {
            return _.find(this.global_charge_types, { id: id });
        },
        chargeGlobal() {
            applyCommercialTotals(this);
        },
        deleteChargeGlobal() {
            let charge = _.find(this.form.charges, { charge_type_id: "50" });
            let index = this.form.charges.indexOf(charge);

            if (index > -1) {
                this.form.charges.splice(index, 1);
                this.form.total_charge = 0;
            }
        },
        async saveCashDocument(sale_note_id) {
            if (!this.id) {
                await this.$http
                    .post(`/cash/cash_document`, {
                        document_id: null,
                        sale_note_id: sale_note_id
                    })
                    .then(response => {
                        if (response.data.success) {
                            // console.log(response)
                        } else {
                            this.$message.error(response.data.message);
                        }
                    })
                    .catch(error => {
                        console.log(error);
                    });
            }
        },
        validatePaymentDestination(payments = this.form.payments) {
            let error_by_item = 0;

            payments.forEach(item => {
                // ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
                const method = (this.payment_method_types || []).find(value => String(value.id) === String(item.payment_method_type_id));
                const credit = method?.collection_kind === 'credit';
                if (!item.id && !credit && item.payment_destination_id == null) error_by_item++;
                // ######## FIN CLASIFICACION DE COBROS Y CAJA ########
            });

            return {
                error_by_item: error_by_item
            };
        },
        async autoSendPdfMail(customer = null) {
            if (!this.config.auto_send_pdf_email) return;

            const c = customer || this.getCustomer;
            if (!c || !c.email) {
                this.$message.warning('El cliente no tiene correo registrado. No se pudo enviar el comprobante.');
                return;
            }

            this.$http.post(`/${this.resource}/email`, {
                customer_email: c.email,
                id: this.saleNotesNewId
            }).then(response => {
                if (response.data.success) {
                    this.$message.success('El correo fue enviado satisfactoriamente');
                } else {
                    this.$message.error('Error al enviar el correo');
                }
            }).catch(() => {
                this.$message.error('Error al enviar el correo');
            });
        },
        async submit() {
            if (this.ensureSalesRateForSubmit && !await this.ensureSalesRateForSubmit()) return
            if (this.loading_submit) return;
            if (this.config.affect_all_documents) {
                this.form.terms_condition = this.config.terms_condition_sale;
            }

            if (!this.form.customer_id) {
                this.$message.error('El campo cliente es obligatorio.');
                return false;
            }

            if (this.$refs.customFieldsRenderer) {
                const validation = this.$refs.customFieldsRenderer.validateRequiredFields()
                if (!validation.valid) {
                    this.$message.error('Campos personalizados incompletos: ' + validation.errors.join(', '))
                    return false
                }
            }

            const tender = this.noteTender;
            let validate = await this.validate_payments();
            if (validate.message) return this.$message.error(validate.message);
            if (
                validate.error_by_item > 0
            ) {
                return this.$message.error(
                    "Los montos ingresados superan al monto a pagar o son incorrectos"
                );
            }

            if (this.form.type_period) {
                if (this.form.quantity_period == 0) {
                    return this.$message.error(
                        "La cantidad de periodos debe ser mayor a 0"
                    );
                }

                this.form.enabled_concurrency =
                    this.form.quantity_period > 0 ? true : false;
            }

            // ######## INICIO CALCULOS EXACTOS SAB ########
            this.form.paid = validate.acum_total.compare(exactValue(this.form, 'total_payable')) >= 0;
            // ######## FIN CALCULOS EXACTOS SAB ########

            let validate_payment_destination = await this.validatePaymentDestination(validate.inputs);

            if (validate_payment_destination.error_by_item > 0) {
                return this.$message.error(
                    "El destino del pago es obligatorio"
                );
            }

            if (this.loading_submit || this._isDestroyed) return;
            if (tender !== this.noteTender) return this.$message.error('El cobro cambió. Revise los importes.');
            this.loading_submit = true;
            return this.$http
                .post(`/${this.resource}`, paymentConditionPayload({...this.form, payments: validate.inputs, preserve_existing_payments: Boolean(this.form.id)}))
                .then(async response => {
                    if (response.data.success) {
                        this.form_payment.sale_note_id = response.data.data.id;
                        this.$eventHub.$emit("reloadDataItems", null);
                        // if(!this.id) this.sale_note_payment()
                        this.saleNotesNewId = response.data.data.id;
                        const customerForMail = this.getCustomer;
                        await this.autoSendPdfMail(customerForMail);
                        this.resetForm();
                        //this.saleNotesNewId = response.data.data.id;
                        this.showDialogOptions = true;
                        this.saveCashDocument(response.data.data.id);

                        this.isUpdate();
                    } else {
                        this.$message.error(response.data.message);
                        if (this.noteTender) this.refreshTenderContext();
                    }
                })
                .catch(error => {
                    if (error.response && error.response.status === 422) {
                        this.errors = error.response.data?.errors || error.response.data || {};
                        const message = paymentValidationMessage(error.response.data);
                        if (message) this.$message.error(message);
                        if (this.noteTender) this.refreshTenderContext();
                        if (this.errors.customer_id) {
                            this.$message.error(this.errors.customer_id[0]);
                            delete this.errors.customer_id;
                        }
                    } else {
                        this.$message.error(error.response?.data?.message || 'No se pudo guardar la nota de venta.');
                    }
                })
                .then(() => {
                    // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
                    // resetForm selects the default after success; failures keep the draft currency.
                    // ######## FIN MONEDA DEL MEDIO DE COBRO ########
                    this.loading_submit = false;
                });
        },
        // ######## INICIO COBROS Y VUELTO DE NOTA DE VENTA ########
        prepareDraftSaleNotePayments(payments) {
            const rows = payments.map(row => {
                const savedKind = row.payment_method_snapshot?.collection_kind;
                const method = this.payment_method_types.find(item => String(item.id) === String(row.payment_method_type_id));
                return {...row, collection_kind: isRecordedReceipt(row) ? (savedKind || row.collection_kind) : method?.collection_kind};
            });
            return prepareCommercialPayments(exactValue(this.form, 'total_payable'), rows);
        },
        draftSummaryRows() {
            if (this.noteTender) return [{payment: this.noteTender.paid?.fraction() ?? null}];
            const rows = this.form.payments.filter(row => !row.draftKey || row.original_amount !== '');
            try {
                return this.prepareDraftSaleNotePayments(rows).payments.map(row =>
                    ({payment: row.payment}));
            } catch (_) {
                return [{payment: null}];
            }
        },
        validate_payments() {
            const tender = this.noteTender;
            if (tender) {
                if (tender.error) return {error_by_item: 1, message: tender.error};
                if (this.form.payment_condition_id === '01' && exactAmount(tender.quote.balance_exact).compare(0) > 0) {
                    return {error_by_item: 1, message: 'El total entregado no cubre la venta y el IGTF.'};
                }
                try {
                    return {error_by_item: 0, acum_total: tender.paid, inputs: this.noteChangeInputs(tender)};
                } catch (error) {
                    return {error_by_item: 1, message: error.message};
                }
            }
            try {
                const prepared = this.prepareDraftSaleNotePayments(this.draftPaymentPayload());
                return {error_by_item: 0, acum_total: prepared.total, inputs: prepared.inputs};
            } catch (_) {
                return {error_by_item: 1, acum_total: exactAmount('0')};
            }
        },
        // ######## FIN COBROS Y VUELTO DE NOTA DE VENTA ########
        close() {
            location.href = "/sale-notes";
        },
        reloadDataCustomers(customer_id) {
            this.$http
                .get(`/${this.resource}/search/customer/${customer_id}`)
                .then(response => {
                    this.customers = response.data.customers;
                    this.form.customer_id = customer_id;

                    let customer = _.find(this.customers, { id: customer_id });
                    this.selected_option_price = customer?.price_label_id
                        ? `price_label_${customer.price_label_id}`
                        : 1;
                });
        },
        async selectDefaultCustomer() {
            if (this.config.establishment.customer_id) {
                let temp_all_customers = this.all_customers;
                let temp_customers = this.customers;
                await this.$http
                    .get(
                        `/${this.resource}/search/customer/${
                            this.config.establishment.customer_id
                        }`
                    )
                    .then(response => {
                        let data_customer = response.data.customers;
                        temp_all_customers = temp_all_customers.push(
                            ...data_customer
                        );
                        temp_customers = temp_customers.push(...data_customer);
                    });
                temp_all_customers = this.all_customers.filter(
                    (item, index, self) =>
                        index === self.findIndex(t => t.id === item.id)
                );
                temp_customers = this.customers.filter(
                    (item, index, self) =>
                        index === self.findIndex(t => t.id === item.id)
                );
                this.all_customers = temp_all_customers;
                this.customers = temp_customers;
                let alt = _.find(this.customers, {
                    id: this.config.establishment.customer_id
                });

                if (alt !== undefined) {
                    this.form.customer_id = this.config.establishment.customer_id;
                    this.selected_option_price = alt.price_label_id
                    ? `price_label_${alt.price_label_id}`
                    : 1;

                    let seller = this.sellers.find(
                        element => element.id == alt.seller_id
                    );
                    if (seller !== undefined) {
                        this.form.seller_id = seller.id;
                    }
                }
            }
        },
        checkKeyWithAlt(e) {
            let code = e.event.code;
            if (this.showDialogOptions === true && code === "KeyN") {
                this.showDialogOptions = false;
            }

            if (
                code === "KeyG" && // key G
                !this.showDialogAddItem && // Modal hidden
                this.form.items.length > 0 && // with items
                this.focus_on_client === false // not client search
            ) {
                this.submit();
            }
        },
        checkKey(e) {
            let code = e.event.code;
            if (code === "F2") {
                //abrir el modal de agergar producto
                if (!this.showDialogAddItem) this.showDialogAddItem = true;
            }
            if (code === "Escape") {
                if (this.showDialogAddItem) {
                    this.showDialogAddItem = false;
                }
            }
        },
        keyupCustomer() {
            if (this.input_person.number) {
                if (!isNaN(parseInt(this.input_person.number))) {
                    switch (this.input_person.number.length) {
                        case 8:
                            this.input_person.identity_document_type_id = "1";
                            this.showDialogNewPerson = true;
                            break;

                        case 11:
                            this.input_person.identity_document_type_id = "6";
                            this.showDialogNewPerson = true;
                            break;
                        default:
                            this.input_person.identity_document_type_id = "6";
                            this.showDialogNewPerson = true;
                            break;
                    }
                }
            }
        },
        initInputPerson() {
            this.input_person = {
                number: null,
                identity_document_type_id: null
            };
        },
        async checkCustomerExpiredDebt() {
            this.customer_expired_days = 0;
            this.customer_has_expired = false;

            if (
                this.config.finances &&
                this.config.finances.restriction_expired_debt &&
                this.form.customer_id
            ) {
                try {
                    const response = await this.$http.get(`/finances/unpaid/customer-expired-days/${this.form.customer_id}?model=sale_note`);
                    this.customer_expired_days = response.data.max_expired_days || 0;

                    this.customer_has_expired =
                        this.customer_expired_days > Number(this.config.finances.max_expired_days);

                    if (this.customer_has_expired) {
                        this.form.payment_condition_id = "01";
                    }
                } catch (e) {
                    this.customer_expired_days = 0;
                    this.customer_has_expired = false;
                }
            }
        },
        async getConsigneds() {
            this.consigneds = [];
            this.form.consigned_id = null;
            this.consigned_addresses = [];
            this.form.consigned_address_id = null;
            this.form.consigned_address = null;

            if (this.form.customer_id) {
                this.consigneds = []
                this.consigned_addresses = []
                await this.$http.get(`/consigneds/search_by_customer/${this.form.customer_id}`).then((response) => {
                    this.consigneds = response.data.consigneds
                })
            }
        },
        async getConsignedAddresses() {
            this.consigned_addresses = [];
            this.form.consigned_address_id = null;
            let parameters = `?consigned_id=${this.form.consigned_id}&person_id=${this.form.customer_id}`;
            await this.$http.get(`/consigneds/addresses/${parameters}`).then((response) => {
                    this.consigned_addresses = response.data.consigned_addresses
                })
        },
        changeConsignedAddresses() {
            this.form.consigned_address = null;
            let consigned_address = _.find(this.consigned_addresses, {'id': this.form.consigned_address_id});
            this.form.consigned_address = consigned_address.address;
            this.form.consigned_ubigeo = consigned_address.district_id;
        },
        openNewPersonDialog() {
            this.showDialogNewPerson = true
        },
    }
};
</script>

<!-- ######## FIN MIGRACIÓN MONEDA VENEZUELA ######## -->

<style scoped src="@components/commercial-payment-section.css"></style>

<style scoped>
.invoice table.note-totals {
    width: 55%;
    margin-left: auto;
    table-layout: auto;
}
.note-totals td:first-child {
    text-align: left;
}
.invoice table.note-totals .note-total-due > td {
    border-top: 1px solid #e5e5e5 !important;
    font-size: 20px;
    font-weight: 700;
}
.note-total-due td:first-child {
    white-space: nowrap;
}
@media (max-width: 767px) {
    .invoice table.note-totals { width: 100%; }
}
.note-payment-condition {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding-bottom: 16px;
    border-bottom: 1px solid #e5e5e5;
    font-size: inherit;
    font-weight: normal;
}
.note-payment .commercial-payment-table {
    width: 100%;
    table-layout: fixed !important;
}
.note-payment th {
    border-bottom: none !important;
}
.note-payment .control-label span {
    color: #777;
}
.note-payment-progress {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    gap: 4px;
}
</style>
