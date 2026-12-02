<template>
    <div
        class="card mb-0 pt-2 pt-md-0"
        :class="{ 'content-opacity': isVisible }"
        @click.self="toggleInformation"
    >
    <span class="module-title-marker" data-page-title="Nuevo Contrato"></span>
        <!-- <div class="card-header bg-info">
            <h3 class="my-0">Nuevo Comprobante</h3>
        </div> -->
        <div
            class="tab-content tab-content-default row-new"
            v-if="loading_form"
        >
            <div class="invoice p-0">
                <header class="clearfix clearfix-default py-2 px-0 px-md-2">
                    <div class="row mx-1 my-1 mx-md-1 my-md-0">
                        <div
                            class="col-sm-2 text-center mt-3 mb-0 d-none d-md-block"
                        >
                            <logo
                                url="/"
                                :path_logo="getCurrentLogo"
                            ></logo>
                        </div>
                        <div class="col-sm-5 text-start mt-3 mb-0 d-none d-md-block">
                            <address class="ib me-2">
                                <span class="font-weight-bold d-block"
                                    >CONTRATO</span
                                >
                                <!-- <span class="font-weight-bold d-block">CNT-XXX</span> -->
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
                                <span v-if="establishment.telephone != '-'">{{
                                    establishment.telephone
                                }}</span>
                            </address>
                        </div>
                        <!-- <div class="col-sm-4"> -->
                        <!-- <el-checkbox class="mt-3" v-model="form.active_terms_condition" @change="changeTermsCondition">Términos y condiciones del contrato</el-checkbox> -->
                        <!-- </div> -->

                        <div
                            class="row p-0 m-0 col-md-5"
                        >
                            <div class="p-1 col-4 col-md-6 col-lg-4">
                                <div
                                    class="form-group"
                                    :class="{
                                        'has-danger': errors.date_of_issue
                                    }"
                                >
                                    <!--<label class="control-label">Fecha de emisión</label>-->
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
                                    ></el-date-picker>
                                    <small
                                        class="form-control-feedback"
                                        v-if="errors.date_of_issue"
                                        v-text="errors.date_of_issue[0]"
                                    ></small>
                                </div>
                            </div>
                            <div
                                class="p-1 col-4 col-md-6 col-lg-4"
                            >
                                <div
                                    class="form-group"
                                    :class="{
                                        'has-danger': errors.date_of_due
                                    }"
                                >
                                    <label class="control-label"
                                        >Fec. Vencimiento</label
                                    >
                                    <el-date-picker
                                        v-model="form.date_of_due"
                                        type="date"
                                        :format="dpDateFormat"
                                        value-format="yyyy-MM-dd"
                                        :clearable="true"
                                    ></el-date-picker>
                                    <small
                                        class="form-control-feedback"
                                        v-if="errors.date_of_due"
                                        v-text="errors.date_of_due[0]"
                                    ></small>
                                </div>
                            </div>
                            <div class="p-1 col-4 col-md-12 col-lg-4">
                                <div
                                    class="form-group"
                                    :class="{
                                        'has-danger': errors.delivery_date
                                    }"
                                >
                                    <label class="control-label"
                                        >Fec. Entrega
                                        <el-tooltip
                                            class="item"
                                            effect="dark"
                                            content="Fecha de entrega de proyecto"
                                            placement="top-end"
                                        >
                                            <i class="fa fa-info-circle"></i>
                                        </el-tooltip>
                                    </label>
                                    <el-date-picker
                                        v-model="form.delivery_date"
                                        type="date"
                                        :format="dpDateFormat"
                                        value-format="yyyy-MM-dd"
                                        :clearable="true"
                                    ></el-date-picker>
                                    <small
                                        class="form-control-feedback"
                                        v-if="errors.delivery_date"
                                        v-text="errors.delivery_date[0]"
                                    ></small>
                                </div>
                            </div>
                        </div>
                    </div>
                </header>
                <form autocomplete="off" @submit.prevent="submit">
                    <div class="form-body m-3 m-md-4">
                        <div class="row mt-1">
                            <div class="pb-2" :class="{'col-lg-6': currency_types.length > 1, 'col-lg-8': currency_types.length <= 1}">
                                <div
                                    class="form-group position-relative"
                                    :class="{
                                        'has-danger': errors.customer_id
                                    }"
                                >
                                    <label
                                        class="control-label font-weight-bold"
                                    >
                                        Cliente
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
                                        <span class="btn-add-new btn-edit-person" @click.prevent="personRecordId = form.customer_id; showDialogNewPerson = true" title="Editar cliente">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-user-edit"><path stroke="none" d="M0 0h24v24H0z" fill="none" /><path d="M8 7a4 4 0 1 0 8 0a4 4 0 0 0 -8 0" /><path d="M6 21v-2a4 4 0 0 1 4 -4h3.5" /><path d="M18.42 15.61a2.1 2.1 0 0 1 2.97 2.97l-3.39 3.42h-3v-3l3.42 -3.39" /></svg>
                                        </span>
                                    </template>
                                    <span class="btn-add-new" @click.prevent="personRecordId = null; showDialogNewPerson = true" title="Agregar nuevo cliente">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-user-plus"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M8 7a4 4 0 1 0 8 0a4 4 0 0 0 -8 0" /><path d="M16 19h6" /><path d="M19 16v6" /><path d="M6 21v-2a4 4 0 0 1 4 -4h4" /></svg>
                                    </span>
                                    <small
                                        class="form-control-feedback"
                                        v-if="errors.customer_id"
                                        v-text="errors.customer_id[0]"
                                    ></small>
                                </div>
                            </div>

                            <div class="col-4" :class="{'col-lg-2': currency_types.length > 1, 'col-lg-4': currency_types.length <= 1}">
                                <div
                                    class="form-group"
                                    :class="{
                                        'has-danger':
                                            errors.payment_method_type_id
                                    }"
                                >
                                    <label class="control-label">
                                        Término de pago
                                    </label>
                                    <el-select
                                        v-model="form.payment_method_type_id"
                                        filterable
                                        @change="changePaymentMethodType"
                                    >
                                        <el-option
                                            v-for="option in payment_method_types"
                                            :key="option.id"
                                            :value="option.id"
                                            :label="option.description"
                                        ></el-option>
                                    </el-select>
                                    <small
                                        class="form-control-feedback"
                                        v-if="errors.payment_method_type_id"
                                        v-text="
                                            errors.payment_method_type_id[0]
                                        "
                                    ></small>
                                </div>
                            </div>
                            <div v-if="currency_types.length > 1" class="col-4 col-lg-2">
                                <div
                                    class="form-group"
                                    :class="{
                                        'has-danger': errors.currency_type_id
                                    }"
                                >
                                    <label class="control-label">Moneda</label>
                                    <el-select
                                        v-model="form.currency_type_id"
                                        :disabled="form.payments.some(row => row.id)"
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
                            <div class="col-12">
                                <div class="row g-2">
                                    <div class="col-12 col-sm-6">
                                <div class="form-group">
                                    <label class="control-label"
                                        >Dirección de envío
                                    </label>
                                    <el-input
                                        v-model="form.shipping_address"
                                    ></el-input>
                                    <small
                                        class="form-control-feedback"
                                        v-if="errors.shipping_address"
                                        v-text="errors.shipping_address[0]"
                                    ></small>
                                </div>
                                    </div>
                            <div v-if="currency_types.length > 1" class="col-12 col-sm-4">
                                <div
                                    class="form-group"
                                    :class="{
                                        'has-danger': errors.exchange_rate_sale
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
                                            <i class="fa fa-info-circle"></i>
                                        </el-tooltip>
                                        <!-- ######### FIN CAMBIO NELSON: RETIRO PALABRA SUNAT -->
                                    </label>
                                    <el-input
                                        v-model="form.exchange_rate_sale"
                                    ></el-input>
                                    <small
                                        class="form-control-feedback"
                                        v-if="errors.exchange_rate_sale"
                                        v-text="errors.exchange_rate_sale[0]"
                                    ></small>
                                </div>
                            </div>
                                </div>
                            </div>

                        </div>

                        <!-- Información Adicional -->
                        <div>
                            <!-- Botón para mostrar/ocultar el componente -->
                            <span
                                class="toggle-button toggle-button-orders"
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
                                class="additional-information"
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

                                <div class="form-group">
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

                                <div class="">
                                    <div
                                        class="form-group"
                                        :class="{
                                            'has-danger':
                                                errors.exchange_rate_sale
                                        }"
                                    >
                                        <label class="control-label"
                                            >Descripcion</label
                                        >
                                        <el-input
                                            type="textarea"
                                            :rows="3"
                                            v-model="form.description"
                                        ></el-input>
                                        <small
                                            class="form-control-feedback"
                                            v-if="errors.description"
                                            v-text="errors.description[0]"
                                        ></small>
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label class="control-label"
                                        >Número de cuenta
                                    </label>
                                    <el-input
                                        v-model="form.account_number"
                                    ></el-input>
                                    <small
                                        class="form-control-feedback"
                                        v-if="errors.account_number"
                                        v-text="errors.account_number[0]"
                                    ></small>
                                </div>


                            </div>
                        </div>
                        <!-- Fin informacion adicional -->

                        <div class="row mt-3">
                            <div class="col-md-12">
                                <div class="table-responsive">
                                    <table class="table mb-1">
                                        <thead>
                                            <tr class="table-titles-default">
                                                <th width="0.5%"><!--#--></th>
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
                                                <!--<th class="text-right font-weight-bold">Cargo</th>-->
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
                                                <td><!--{{ index + 1 }}--></td>
                                                <td>
                                                    {{
                                                        setDescriptionOfItem(
                                                            row.item
                                                        )
                                                    }}
                                                    {{
                                                        row.item.presentation.hasOwnProperty(
                                                            "description"
                                                        )
                                                            ? row.item
                                                                  .presentation
                                                                  .description
                                                            : ""
                                                    }}<br /><small>{{
                                                        row.affectation_igv_type
                                                            .description
                                                    }}</small>
                                                </td>
                                                <!-- <td>{{row.item.description}} {{row.item.presentation.hasOwnProperty('description') ? row.item.presentation.description : ''}}<br/><small>{{row.affectation_igv_type.description}}</small></td> -->
                                                <td class="text-center">
                                                    {{ row.item.unit_type_id }}
                                                </td>
                                                <td class="text-center">
                                                    {{ row.quantity }}
                                                </td>
                                                <!-- <td class="text-right">{{currency_type.symbol}} {{row.unit_price}}</td> -->
                                                <td class="text-center">
                                                    {{ currency_type.symbol }}
                                                    {{
                                                        getFormatUnitPriceRow(
                                                            row.unit_value
                                                        )
                                                    }}
                                                </td>
                                                <td class="text-center">
                                                    {{ currency_type.symbol }}
                                                    {{
                                                        getFormatUnitPriceRow(
                                                            row.unit_price
                                                        )
                                                    }}
                                                </td>

                                                <td class="text-center">
                                                    {{ currency_type.symbol }}
                                                    {{ row.total_value }}
                                                </td>
                                                <!--<td class="text-right">{{ currency_type.symbol }} {{ row.total_charge }}</td>-->
                                                <td class="text-center">
                                                    {{ currency_type.symbol }}
                                                    {{ row.total }}
                                                </td>
                                                <td class="text-center">
                                                    <button
                                                        class="btn waves-effect waves-light btn-xs btn-info"
                                                        type="button"
                                                        @click="
                                                            clickEditItem(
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
                                            <!-- <tr>
                                            <td colspan="9"></td>
                                        </tr> -->
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <div
                                class="col-lg-12 col-md-6 d-flex flex-column align-items-start mt-1"
                            >
                                <div class="pb-2">
                                    <button
                                        type="button"
                                        class="btn waves-effect waves-light btn-primary"
                                        @click.prevent="clickAddItem"
                                    >
                                        + Agregar Producto
                                    </button>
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

                            <div class="col-md-4">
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
                                    {{ form.total_taxed }}
                                </p>
                                <p class="text-end" v-if="form.total_igv > 0">
                                    <!-- ########## INICIO CAMBIO IGV A IVA -->
                                    IVA: {{ currency_type.symbol }}
                                    <!-- ######### FIN CAMBIO IGV A IVA -->
                                    {{ form.total_igv }}
                                </p>
                                <h3 class="text-end" v-if="form.total > 0">
                                    <b>TOTAL A PAGAR: </b
                                    >{{ currency_type.symbol }} {{ form.total }}
                                </h3>
                            </div>

                            <!-- pago -->
                            <div class="col-12">
                                <div
                                    class="commercial-payment-section col-12 col-lg-7 ms-auto"
                                    v-if="showPayments && (id || !form.quotation_id || form.payments.some(row => row.id))"
                                >
                                    <div class="d-flex align-items-center justify-content-between mb-2">
                                        <h4 class="mb-0">Pagos</h4>
                                        <button type="button" class="btn btn-link" @click="clickAddPayment">+ Agregar pago</button>
                                    </div>
                                    <div class="table-responsive">
                                    <table v-if="form.payments.length" class="table table-sm commercial-payment-table" aria-label="Pagos">

                                        <thead>
                                            <tr width="100%">
                                                <th
                                                    v-if="
                                                        form.payments.length > 0
                                                    "
                                                    class="pb-2"
                                                >
                                                    Método de pago
                                                </th>
                                                <th
                                                    v-if="
                                                        form.payments.length > 0
                                                    "
                                                    class="pb-2"
                                                >
                                                    Destino
                                                </th>
                                                <th
                                                    v-if="
                                                        form.payments.length > 0
                                                    "
                                                    class="pb-2"
                                                >
                                                    Referencia
                                                </th>
                                                <th
                                                    v-if="
                                                        form.payments.length > 0
                                                    "
                                                    class="pb-2"
                                                >
                                                    Total entregado
                                                </th>
                                                <th scope="col"><span class="visually-hidden">Acciones</span></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr
                                                v-for="(row,
                                                index) in form.payments"
                                                :key="row.draftKey || row.id || index"
                                            >
                                                <td>
                                                    <div
                                                        class="form-group mb-2 me-2"
                                                    >
                                                        <span v-if="row.id">{{ row.payment_method_snapshot?.description || row.payment_method_type?.description || row.payment_method_type_id }}</span>
                                                        <el-select v-else
                                                            v-model="
                                                                row.payment_method_type_id
                                                            "
                                                            @change="changeDraftPaymentMethod(row)" :disabled="!!row.id"
                                                        >
                                                            <el-option
                                                                v-for="option in receiptPaymentMethods"
                                                                :key="option.id"
                                                                :value="
                                                                    option.id
                                                                "
                                                                :label="
                                                                    option.description
                                                                "
                                                            ></el-option>
                                                        </el-select>
                                                <small v-if="!row.payment_method_type_id" class="text-muted">No hay efectivo activo para la moneda del documento; seleccione un método.</small>

                                                        <small v-if="row.id && row.currency_type_id" class="d-block">Recibido: {{ row.original_amount }} {{ row.currency_type_id }} · Tasa: {{ row.exchange_rate }}</small>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div
                                                        class="form-group mb-2 me-2"
                                                    >
                                                        <span v-if="row.id">{{ row.payment_destination_description || (row.payment_destination_id === 'cash' ? 'Caja' : row.payment_destination_id) }}</span>
                                                        <el-select v-else
                                                            v-model="
                                                                row.payment_destination_id
                                                            "
                                                            :disabled="!!row.id"
                                                            filterable
                                                        >
                                                            <el-option
                                                                v-for="option in classifiedPaymentDestinations(payment_destinations, row)"
                                                                :key="option.id"
                                                                :value="
                                                                    option.id
                                                                "
                                                                :label="
                                                                    option.description
                                                                "
                                                            ></el-option>
                                                        </el-select>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div
                                                        class="form-group mb-2 me-2"
                                                    >
                                                        <el-input
                                                            v-model="
                                                                row.reference
                                                            "
                                                            :disabled="!!row.id"
                                                        ></el-input>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div
                                                        class="form-group mb-2 me-2"
                                                    >
                                                        <span v-if="row.id">{{ row.payment }} {{ form.currency_type_id }}</span>
<receipt-currency-fields :row="row" :methods="payment_method_types" :document-currency="form.currency_type_id" :document-rate="form.exchange_rate_sale" direct-receipt @received-edited="markDraftPaymentEdited" />
                                                    </div>
                                                </td>
                                                <td
                                                    class="series-table-actions text-center"
                                                >
                                                    <button v-if="row.draftKey"
                                                        type="button"
                                                        class="btn waves-effect waves-light btn-xs btn-danger"
                                                        @click.prevent="
                                                            clickCancel(index)
                                                        "
                                                    >
                                                        <i
                                                            class="fa fa-trash"
                                                        ></i>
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
                            <!-- final pago -->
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
                        <el-button
                            class="submit btn btn-primary btn-submit-default"
                            type="primary"
                            native-type="submit"
                            :loading="loading_submit"
                            v-if="form.items.length > 0"
                            >Generar
                        </el-button>
                    </div>
                </form>
            </div>
        </div>

        <contract-form-item
            :showDialog.sync="showDialogAddItem"
            :currency-type-id-active="form.currency_type_id"
            :exchange-rate-sale="form.exchange_rate_sale"
            :percentage-igv="percentage_igv"
            :permissionEditItemPrices="authUser.permission_edit_item_prices"
            :recordItem="recordItem"
            @add="addRow"
        ></contract-form-item>

        <person-form
            :showDialog.sync="showDialogNewPerson"
            type="customers"
            :external="true"
            :recordId="personRecordId"
            :input_person="personFormInput"
            :document_type_id="form.document_type_id"
        ></person-form>

        <contract-options-pdf
            :showDialog.sync="showDialogOptionsPdf"
            :contractNewId="contractNewId"
            :showClose="true"
        ></contract-options-pdf>

        <terms-condition
            :showDialog.sync="showDialogTermsCondition"
            :form="form"
            :showClose="false"
        ></terms-condition>
    </div>
</template>
<style>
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
    width: 230px !important;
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
    right: 300px !important;
    background-color: rgba(0, 123, 255, 0.8);
    z-index: 1023;
}
.additional-information {
    position: fixed;
    display: flex;
    flex-direction: column;
    padding-left: 20px;
    padding-right: 20px;
    top: 0;
    right: -100%;
    height: 100%;
    width: 400px;
    background-color: #f9f9f9;
    box-shadow: -2px 0 5px rgba(0, 0, 0, 0.1);
    transition: right 0.3s ease-in-out;
    overflow-y: auto;
    z-index: 1022;
}
.additional-information.show {
    right: 0;
}
.content-opacity {
    position: relative;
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
@media only screen and (max-width: 920px) {
    .head-notes .dates {
        display: flex;
        flex-direction: column;
    }
    .head-notes .dates .issue-date,
    .head-notes .dates .expiration-date,
    .head-notes .dates .delivery-date {
        width: 90% !important;
    }
}
@media only screen and (max-width: 768px) {
    header .head-notes {
        display: flex;
        flex-direction: column;
        justify-content: start;
    }
    .head-notes .dates {
        margin-left: 0px !important;
    }
    .head-notes .dates .issue-date,
    .head-notes .dates .expiration-date,
    .head-notes .dates .delivery-date {
        width: 100% !important;
    }
}
@media only screen and (max-width: 460px) {
    .additional-information {
        width: 80%;
    }
    .toggle-button.shift {
        right: 58% !important;
    }
}
</style>
<script>
import TermsCondition from "./partials/terms_condition.vue";
import ContractFormItem from "./partials/item.vue";
import PersonForm from "@views/persons/form.vue";
import ContractOptionsPdf from "./partials/options_pdf.vue";
import { functions, exchangeRate } from "@mixins/functions";
import { calculateRowItem, showNamePdfOfDescription } from "@helpers/functions";
import Logo from "@views/companies/logo.vue";
import ReceiptCurrencyFields from "@components/ReceiptCurrencyFields.vue";
import {defaultCashForCurrency, paymentValidationMessage} from '@helpers/payment-classification';

// ######## INICIO SECCION COMPARTIDA DE PAGOS ########
import {validateQuotationPayments} from '@helpers/quotation-exact'
import commercialDraftPayments from '@mixins/commercial-draft-payments'

// ######## FIN SECCION COMPARTIDA DE PAGOS ########
export default {
    props: ["typeUser", "quotationId", "id", "showPayments", "authUser"],
    components: {
        ContractFormItem,
        ReceiptCurrencyFields,
        PersonForm,
        ContractOptionsPdf,
        Logo,
        TermsCondition
    },
    computed: {
        // ######## INICIO MONEDA DOCUMENTAL DE VENTAS ########
        documentCurrencies() {
            return this.currency_types.filter(currency => !window.salesDocumentsVes || currency.id === 'VES');
        },
        // ######## FIN MONEDA DOCUMENTAL DE VENTAS ########
        // ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
        receiptPaymentMethods() {
            return this.payment_method_types.filter(method => [true, 1, '1'].includes(method.is_active)
                && ['cash', 'account'].includes(method.collection_kind));
        },
        // ######## FIN CLASIFICACION DE COBROS Y CAJA ########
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
    },
    mixins: [commercialDraftPayments, functions, exchangeRate],
    data() {
        return {
            isVisible: false,
            sellers: [],
            resource: "contracts",
            input_person: {},
            showDialogTermsCondition: false,
            showDialogAddItem: false,
            showDialogNewPerson: false,
            personRecordId: null,
            showDialogOptionsPdf: false,
            recordItem: null,
            loading_submit: false,
            loading_form: false,
            errors: {},
            form: {},

            currency_types: [],
            discount_types: [],
            charges_types: [],
            all_customers: [],
            payment_method_types: [],
            customers: [],
            recordId: null,
            company: null,
            establishments: [],
            establishment: null,
            quotation: {},
            currency_type: {},
            contractNewId: null,
            payment_destinations: [],
            configuration: {},
            activePanel: 0,
            loading_search: false,
            customerSearchTerm: ''
        };
    },
    watch: {
        showDialogNewPerson(newVal) {
            if (!newVal) {
                this.customerSearchTerm = ''
            }
        }
    },
    async created() {
        // console.log(this.showPayments)
        await this.initForm();
        await this.$http.get(`/${this.resource}/tables`).then(response => {
            const data = response.data;
            this.currency_types = data.currency_types;
            this.establishments = data.establishments;
            this.all_customers = data.customers;
            this.discount_types = data.discount_types;
            this.charges_types = data.charges_types;
            this.company = data.company;
            this.form.currency_type_id =
                window.salesDocumentsVes ? 'VES' : this.currency_types.length > 0
                    ? this.currency_types[0].id
                    : null;
            this.form.establishment_id =
                this.establishments.length > 0
                    ? this.establishments[0].id
                    : null;
            this.payment_method_types = data.payment_method_types;
            this.payment_destinations = data.payment_destinations;
            const method = defaultCashForCurrency(this.payment_method_types, this.form.currency_type_id);
            this.form.payment_method_type_id = method?.id || null;
            this.form.payments.forEach(row => { if (!row.id && !row.payment_method_type_id) row.payment_method_type_id = method?.id || null; });
            this.configuration = data.configuration;
            this.sellers = data.sellers;

            this.changeEstablishment();
            this.changeDateOfIssue();
            this.changeCurrencyType();
            this.allCustomers();
            this.selectDestinationSale();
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

        await this.isUpdate();
        await this.generateFromQuotation();
    },
    methods: {
        toggleInformation() {
            this.isVisible = !this.isVisible;
        },
        setDescriptionOfItem(item) {
            return showNamePdfOfDescription(
                item,
                this.configuration.show_pdf_name
            );
        },
        selectDestinationSale() {
            if (
                this.configuration.destination_sale &&
                this.payment_destinations.length > 0 &&
                this.showPayments && this.form.payments[0] && !this.form.payments[0].id &&
                this.form.payments[0].payment_destination_id == null
            ) {
                const available = this.classifiedPaymentDestinations(this.payment_destinations, this.form.payments[0]);
                const cash = available.find(destination => destination.id === 'cash');
                this.form.payments[0].payment_destination_id = cash
                    ? cash.id
                    : (available[0] || {}).id ?? null;
            }
        },
        getPaymentDestinationId() {
            if (
                this.configuration.destination_sale &&
                this.payment_destinations.length > 0
            ) {
                let cash = _.find(this.payment_destinations, { id: "cash" });

                return cash ? cash.id : this.payment_destinations[0].id;
            }

            return null;
        },
        async generateFromQuotation() {
            if (this.quotationId) {
                await this.$http
                    .get(`/quotations/record/${this.quotationId}`)
                    .then(response => {
                        this.quotation = response.data.data.quotation;
                    });

                this.reloadDataCustomers(this.quotation.customer_id);
                this.form.establishment_id = this.quotation.establishment_id;
                this.form.customer_id = this.quotation.customer_id;
                this.form.currency_type_id = window.salesDocumentsVes ? 'VES' : this.quotation.currency_type_id;
                this.form.items = this.quotation.items;
                // this.form.payments = this.quotation.payments
                this.form.total_exportation = this.quotation.total_exportation;
                this.form.total_free = this.quotation.total_free;
                this.form.total_taxed = this.quotation.total_taxed;
                this.form.total_unaffected = this.quotation.total_unaffected;
                this.form.total_exonerated = this.quotation.total_exonerated;
                this.form.total_igv = this.quotation.total_igv;
                this.form.total_taxes = this.quotation.total_taxes;
                this.form.total_value = this.quotation.total_value;
                this.form.total = this.quotation.total;
                this.form.quotation_id = this.quotation.id;
                // console.log(this.form)
                this.form.account_number = this.quotation.account_number;
                this.form.description = this.quotation.description;
                this.form.payment_method_type_id = this.quotation.payment_method_type_id;
                this.form.shipping_address = this.quotation.shipping_address;
            }
        },
        async isUpdate() {
            if (this.id) {
                await this.$http
                    .get(`/${this.resource}/record/${this.id}`)
                    .then(response => {
                        this.form = response.data.data.contract;
                        // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
                        this.showPayments = (this.form.items || []).length > 0 || (this.form.payments || []).length > 0;
                        // ######## FIN MONEDA DEL MEDIO DE COBRO ########
                        this.reloadDataCustomers(this.form.customer_id);
                    });
            }
        },
        changeTermsCondition() {
            if (this.form.active_terms_condition) {
                this.showDialogTermsCondition = true;
            } else {
                this.form.terms_condition = null;
            }
        },
        clickAddPayment() {
            const method = defaultCashForCurrency(this.payment_method_types, this.form.currency_type_id);
            this.form.payments.push({
                id: null,
                contract_id: null,
                date_of_payment: moment().format("YYYY-MM-DD"),
                payment_method_type_id: method?.id || null,
                reference: null,
                payment_destination_id: method && this.payment_destinations.some(destination => destination.id === 'cash') ? 'cash' : null,
                payment: 0
            });
            this.registerDraftPayment?.(this.form.payments[this.form.payments.length - 1]);
            this.showPayments = true; // Asegurar que la tabla se muestre
        },
        clickCancel(index) {
            if (!this.form.payments[index]?.draftKey) return;
            this.form.payments.splice(index, 1);
        },
        getFormatUnitPriceRow(unit_price) {
            return _.round(unit_price, 6);
            // return unit_price.toFixed(6)
        },
        async changePaymentMethodType(flag_submit = true) {
            let payment_method_type = await _.find(this.payment_method_types, {
                id: this.form.payment_method_type_id
            });
            if (payment_method_type) {
                if (payment_method_type.number_days) {
                    this.form.date_of_issue = moment()
                        .add(payment_method_type.number_days, "days")
                        .format("YYYY-MM-DD");
                    this.changeDateOfIssue();
                }
                // else{
                //     if(flag_submit){
                //         this.form.date_of_issue = moment().format('YYYY-MM-DD')
                //         this.changeDateOfIssue()
                //     }
                // }
            }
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
            }
        },
        initForm() {
            this.errors = {};
            this.form = {
                description: "",
                prefix: "CNT",
                establishment_id: null,
                date_of_issue: moment().format("YYYY-MM-DD"),
                time_of_issue: moment().format("HH:mm:ss"),
                customer_id: null,
                currency_type_id: null,
                purchase_order: null,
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
                total: 0,
                operation_type_id: null,
                date_of_due: null,
                delivery_date: null,
                items: [],
                charges: [],
                discounts: [],
                attributes: [],
                guides: [],
                payment_method_type_id: null,
                additional_information: null,
                shipping_address: null,
                account_number: null,
                terms_condition: null,
                active_terms_condition: false,
                actions: {
                    format_pdf: "a4"
                },
                payments: [],
                quotation_id: null
            };

            if (this.showPayments) {
                this.clickAddPayment();
            }
        },
        resetForm() {
            this.activePanel = 0;
            this.initForm();
            this.form.currency_type_id =
                window.salesDocumentsVes ? 'VES' : this.currency_types.length > 0
                    ? this.currency_types[0].id
                    : null;
            this.form.payment_method_type_id = defaultCashForCurrency(this.payment_method_types, this.form.currency_type_id)?.id || null;
            this.form.establishment_id =
                this.establishments.length > 0
                    ? this.establishments[0].id
                    : null;
            this.changeEstablishment();
            this.changeDateOfIssue();
            this.changeCurrencyType();
            this.allCustomers();
        },
        changeEstablishment() {
            this.establishment = _.find(this.establishments, {
                id: this.form.establishment_id
            });
        },
        cleanCustomer() {
            this.form.customer_id = null;
        },
        async changeDateOfIssue() {
            // this.form.date_of_due = this.form.date_of_issue > this.form.date_of_due ? this.form.date_of_issue:null
            await this.searchExchangeRateByDate(this.form.date_of_issue).then(
                response => {
                    this.form.exchange_rate_sale = response;
                }
            );
            await this.getPercentageIgv();
            this.changeCurrencyType();
        },
        allCustomers() {
            this.customers = this.all_customers;
        },
        addRow(row) {
            if (this.recordItem) {
                this.form.items[this.recordItem.aux_index] = row;
                this.recordItem = null;
            } else {
                this.form.items.push(JSON.parse(JSON.stringify(row)));
            }

            this.calculateTotal();
        },
        clickEditItem(row, index) {
            row.aux_index = index;
            this.recordItem = row;
            this.showDialogAddItem = true;
        },
        clickAddItem() {
            this.recordItem = null;
            this.showDialogAddItem = true;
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
            this.calculateTotal();
        },
        calculateTotal() {
            let total_discount = 0;
            let total_charge = 0;
            let total_exportation = 0;
            let total_taxed = 0;
            let total_exonerated = 0;
            let total_unaffected = 0;
            let total_free = 0;
            let total_igv = 0;
            let total_value = 0;
            let total = 0;
            this.form.items.forEach(row => {
                total_discount += parseFloat(row.total_discount);
                total_charge += parseFloat(row.total_charge);

                if (row.affectation_igv_type_id === "10") {
                    total_taxed += parseFloat(row.total_value);
                }
                if (row.affectation_igv_type_id === "20") {
                    total_exonerated += parseFloat(row.total_value);
                }
                if (row.affectation_igv_type_id === "30") {
                    total_unaffected += parseFloat(row.total_value);
                }
                if (row.affectation_igv_type_id === "40") {
                    total_exportation += parseFloat(row.total_value);
                }
                if (
                    ["10", "20", "30", "40"].indexOf(
                        row.affectation_igv_type_id
                    ) < 0
                ) {
                    total_free += parseFloat(row.total_value);
                }
                if (
                    ["10", "20", "30", "40"].indexOf(
                        row.affectation_igv_type_id
                    ) > -1
                ) {
                    total_igv += parseFloat(row.total_igv);
                    total += parseFloat(row.total);
                }
                total_value += parseFloat(row.total_value);
            });

            this.form.total_exportation = _.round(total_exportation, 2);
            this.form.total_taxed = _.round(total_taxed, 2);
            this.form.total_exonerated = _.round(total_exonerated, 2);
            this.form.total_unaffected = _.round(total_unaffected, 2);
            this.form.total_free = _.round(total_free, 2);
            this.form.total_igv = _.round(total_igv, 2);
            this.form.total_value = _.round(total_value, 2);
            this.form.total_taxes = _.round(total_igv, 2);
            this.form.total = _.round(total, 2);

            this.showPayments = this.form.items.length > 0;
        },
        async submit() {
            const payments = this.validatedDraftPaymentPayload();
            if (!payments) return;
            const validate = validateQuotationPayments(payments, this.form);
            if (validate.exceeds_total || validate.error_by_item > 0) {
                return this.$message.error(
                    "Los montos ingresados superan al monto a pagar o son incorrectos"
                );
            }

            if (this.form.date_of_issue > this.form.date_of_due)
                return this.$message.error(
                    "La fecha de emisión no puede ser posterior a la de vencimiento"
                );

            if (this.form.date_of_issue > this.form.delivery_date)
                return this.$message.error(
                    "La fecha de emisión no puede ser posterior a la de entrega"
                );

            this.loading_submit = true;
            // await this.changePaymentMethodType(false)
            await this.$http
                .post(`/${this.resource}`, {...this.form, payments, preserve_existing_payments: Boolean(this.form.id)})
                .then(response => {
                    if (response.data.success) {
                        this.resetForm();
                        this.contractNewId = response.data.data.id;

                        // console.log(this.quotationId, this.id)

                        if (this.quotationId) {
                            if (this.showPayments) {
                                this.$http
                                    .get(
                                        `/quotations/changed/${
                                            this.quotationId
                                        }`
                                    )
                                    .then(() => {
                                        this.$eventHub.$emit("reloadData");
                                    });
                            }

                            this.$message.success(
                                `El contrato ${
                                    response.data.data.number_full
                                } fue generado`
                            );
                            this.close();
                        } else {
                            this.showDialogOptionsPdf = true;
                            this.isUpdate();
                        }
                    } else {
                        this.$message.error(response.data.message);
                    }
                })
                .catch(error => {
                    if (error.response && error.response.status === 422) {
                        this.errors = error.response.data?.errors || error.response.data || {};
                        const message = paymentValidationMessage(error.response.data);
                        if (message) this.$message.error(message);
                    } else {
                        this.$message.error(error.response?.data?.message || 'No se pudo guardar el contrato.');
                    }
                })
                .then(() => {
                    this.loading_submit = false;
                });
        },
        close() {
            location.href = "/" + this.resource;
        },
        reloadDataCustomers(customer_id) {
            this.$http
                .get(`/${this.resource}/search/customer/${customer_id}`)
                .then(response => {
                    this.customers = response.data.customers;
                    this.form.customer_id = customer_id;
                });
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
        openNewPersonDialog() {
            this.personRecordId = null
            this.showDialogNewPerson = true
        },
    }
};
</script>

<style scoped src="@components/commercial-payment-section.css"></style>
