<!-- ######## INICIO MIGRACIÓN MONEDA VENEZUELA ######## -->
<template>
    <!-- ######## INICIO CAMBIO GEOPOLITICO VENEZUELA -->
    <div>
        <div class="page-header pe-0">
            <h2><a href="/dispatches">
                <svg  xmlns="http://www.w3.org/2000/svg" style="margin-top: -5px;" width="24"  height="24"  viewBox="0 0 24 24"  fill="none"  stroke="currentColor"  stroke-width="2"  stroke-linecap="round"  stroke-linejoin="round"  class="icon icon-tabler icons-tabler-outline icon-tabler-truck"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M7 17m-2 0a2 2 0 1 0 4 0a2 2 0 1 0 -4 0" /><path d="M17 17m-2 0a2 2 0 1 0 4 0a2 2 0 1 0 -4 0" /><path d="M5 17h-2v-11a1 1 0 0 1 1 -1h9v12m-4 0h6m4 0h2v-6h-8m0 -5h5l3 5" /></svg>
            </a></h2>
            <ol class="breadcrumbs">
                <!-- ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES -->
                <li class="active"><span>Nueva Orden de entrega</span></li>
                <!-- ######### FIN CAMBIO CATÁLOGOS DE NOMBRES -->
            </ol>
        </div>
        <div class="card tab-content tab-content-default row-new mb-0 pt-2 pt-md-0 mt-5">
            <div class="invoice p-3 invoice-dispatch">
                <form autocomplete="off" @submit.prevent="submit">
                    <div class="form-body">
                        <div class="row">
                            <div class="col-lg-2">
                                <div :class="{ 'has-danger': errors.establishment }" class="form-group">
                                    <label class="control-label">Sucursal<span class="text-danger"> *</span></label>
                                    <el-select v-model="form.establishment_id" @change="changeEstablishment">
                                        <el-option v-for="option in establishments" :key="option.id"
                                            :label="option.description" :value="option.id"></el-option>
                                    </el-select>
                                    <small v-if="errors.establishment" class="form-control-feedback"
                                        v-text="errors.establishment[0]"></small>
                                </div>
                            </div>
                            <div v-if="showSeriesSelector || errors.series" class="col-lg-2">
                                <div :class="{ 'has-danger': errors.series }" class="form-group">
                                    <template v-if="showSeriesSelector">
                                        <label class="control-label">Serie<span class="text-danger"> *</span></label>
                                        <el-select v-model="form.series" :disabled="generalDisabledSeries()">
                                            <el-option v-for="option in series" :key="option.number" :label="option.number || '\u00a0'"
                                                :value="option.number"></el-option>
                                        </el-select>
                                    </template>
                                    <small v-if="errors.series" class="form-control-feedback"
                                        v-text="errors.series[0]"></small>
                                </div>
                            </div>
                            <div class="col-lg-2">
                                <div :class="{ 'has-danger': errors.date_of_issue }" class="form-group">
                                    <label class="control-label">Fecha de emisión<span class="text-danger"> *</span></label>
                                    <el-date-picker v-model="form.date_of_issue" :clearable="false" type="date"
                                        value-format="yyyy-MM-dd"></el-date-picker>
                                    <small v-if="errors.date_of_issue" class="form-control-feedback"
                                        v-text="errors.date_of_issue[0]"></small>
                                </div>
                            </div>
                            <div class="col-lg-2">
                                <div :class="{ 'has-danger': errors.date_of_shipping }" class="form-group">
                                    <label class="control-label">Fecha de traslado<span class="text-danger">
                                            *</span></label>
                                    <el-date-picker v-model="form.date_of_shipping" :clearable="false" type="date"
                                        value-format="yyyy-MM-dd"></el-date-picker>
                                    <small v-if="errors.date_of_shipping" class="form-control-feedback"
                                        v-text="errors.date_of_shipping[0]"></small>
                                </div>
                            </div>
                            <div class="col-lg-4">
                                <template v-if="form.transfer_reason_type_id != '04'">
                                    <div :class="{ 'has-danger': errors.customer_id }" class="form-group position-relative">
                                        <label class="control-label">
                                            Cliente<span class="text-danger"> *</span>
                                            <!-- <a href="#" @click.prevent="showDialogNewPerson = true">[+ Nuevo]</a> -->
                                        </label>
                                        <el-select v-model="form.customer_id" :loading="loading_search"
                                            :remote-method="searchRemoteCustomers" filterable
                                            placeholder="Escriba el nombre o número de documento del cliente"
                                            popper-class="el-select-customers" remote @change="changeCustomer"
                                            @keyup.enter.native="keyupCustomer">
                                            <el-option v-for="option in customers" :key="option.id" :label="option.description"
                                                :value="option.id"></el-option>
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
                                        <span class="btn-add-new" @click.prevent="showDialogNewPerson = true" title="Agregar nuevo cliente">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-user-plus"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M8 7a4 4 0 1 0 8 0a4 4 0 0 0 -8 0" /><path d="M16 19h6" /><path d="M19 16v6" /><path d="M6 21v-2a4 4 0 0 1 4 -4h4" /></svg>
                                        </span>
                                        <small v-if="errors.customer_id" class="form-control-feedback"
                                            v-text="errors.customer_id[0]"></small>
                                    </div>
                                </template>
                            </div>
                            <div class="col-lg-2">
                                <div :class="{ 'has-danger': errors.transport_mode_type_id }" class="form-group">
                                    <label class="control-label">Modo de traslado<span class="text-danger"> *</span></label>
                                    <el-select v-model="form.transport_mode_type_id">
                                        <el-option v-for="option in transportModeTypes" :key="option.id"
                                            :label="option.description" :value="option.id"></el-option>
                                    </el-select>
                                    <small v-if="errors.transport_mode_type_id" class="form-control-feedback"
                                        v-text="errors.transport_mode_type_id[0]"></small>
                                </div>
                            </div>
                            <div class="col-lg-4">
                                <div :class="{ 'has-danger': errors.transfer_reason_type_id }" class="form-group">
                                    <label class="control-label">Motivo de traslado<span class="text-danger">
                                            *</span></label>
                                    <el-select v-model="form.transfer_reason_type_id" @change="changeTransferReasonType">
                                        <el-option v-for="option in transferReasonTypes" :key="option.id"
                                            :label="option.description" :value="option.id"></el-option>
                                    </el-select>
                                    <small v-if="errors.transfer_reason_type_id" class="form-control-feedback"
                                        v-text="errors.transfer_reason_type_id[0]"></small>
                                </div>
                            </div>
                            <!-- ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES -->
                            <template v-if="company.fiscal_emission_mode === 'digital' && company.fiscal_environment === 'demo'">
                                <div v-for="field in [{key:'product_type_id',catalog:'product_types',label:'Tipo de producto (cuando aplique)'},{key:'product_origin_id',catalog:'product_origins',label:'Origen del producto'},{key:'taxation_product_id',catalog:'taxation_products',label:'Destino tributario del producto'}]" :key="field.key" class="col-lg-4">
                                    <label class="control-label">{{ field.label }}</label>
                                    <el-select v-model="form.hka_data[field.key]" clearable>
                                        <el-option v-for="option in hkaCatalogs[field.catalog] || []" :key="option.id" :label="option.description" :value="option.id" />
                                    </el-select>
                                </div>
                            </template>
                            <div v-if="form.transfer_reason_type_id === '21'" class="col-lg-6">
                                <label class="control-label">Servicio de reparación o perfeccionamiento <span class="text-danger">*</span></label>
                                <el-input v-model="form.hka_data.service_description" maxlength="255"></el-input>
                                <small v-if="errors['hka_data.service_description']" class="text-danger">{{ errors['hka_data.service_description'][0] }}</small>
                            </div>
                            <div v-if="form.transfer_reason_type_id === '24'" class="col-lg-6">
                                <div :class="{ 'has-danger': errors.transfer_reason_description }" class="form-group">
                                    <label class="control-label">Descripción de motivo de traslado<span
                                        v-if="form.transfer_reason_type_id === '24'" class="text-danger"> *</span></label>
                                    <el-input v-model="form.transfer_reason_description" :rows="3" maxlength="255"
                                        placeholder="Descripción de motivo de traslado..." type="textarea"></el-input>
                                    <small v-if="errors.transfer_reason_description" class="form-control-feedback"
                                        v-text="errors.transfer_reason_description[0]"></small>
                                </div>
                            </div>
                            <!-- ######### FIN CAMBIO CATÁLOGOS DE NOMBRES -->
                        </div>
                        <div class="row">
                            <div class="col-lg-2">
                                <div :class="{ 'has-danger': errors.unit_type_id }" class="form-group">
                                    <label class="control-label">Unidad de medida<span class="text-danger"> *</span></label>
                                    <el-select v-model="form.unit_type_id">
                                        <el-option v-for="option in unitTypes" :key="option.id" :label="option.description"
                                            :value="option.id"></el-option>
                                    </el-select>
                                    <small v-if="errors.unit_type_id" class="form-control-feedback"
                                        v-text="errors.unit_type_id[0]"></small>
                                </div>
                            </div>
                            <div class="col-lg-2">
                                <div :class="{ 'has-danger': errors.total_weight }" class="form-group">
                                    <label class="control-label">Peso total<span class="text-danger"> *</span></label>
                                    <el-input-number v-model="form.total_weight" :max="9999999999" :min="0" :precision="2"
                                        :step="1"></el-input-number>
                                    <small v-if="errors.total_weight" class="form-control-feedback"
                                        v-text="errors.total_weight[0]"></small>
                                </div>
                            </div>
                            <div class="col-lg-2">
                                <div :class="{ 'has-danger': errors.packages_number }" class="form-group">
                                    <label class="control-label">Número de
                                        paquetes
                                        <!-- <span class="text-danger"> *</span> -->
                                    </label>
                                    <el-input-number v-model="form.packages_number" :max="9999999999" :min="0"
                                        :precision="0" :step="1"></el-input-number>
                                    <small v-if="errors.packages_number" class="form-control-feedback"
                                        v-text="errors.packages_number[0]"></small>
                                </div>
                            </div>
                            <div class="col-lg-6">
                                <div :class="{ 'has-danger': errors.observations }" class="form-group">
                                    <label class="control-label">Observaciones</label>
                                    <el-input
                                        v-model="form.observations"
                                        autosize
                                        show-word-limit
                                        maxlength="1500"
                                        placeholder="Observaciones..." type="textarea"></el-input>
                                    <small v-if="errors.observations" class="form-control-feedback"
                                        v-text="errors.observations[0]"></small>
                                </div>
                            </div>
                            <custom-fields-renderer
                                ref="customFieldsRenderer"
                                document-type="dispatches"
                                :form-data.sync="form.custom_fields_data">
                            </custom-fields-renderer>
                            <div class="col-lg-2" v-if="!order_form">
                                <div :class="{ 'has-danger': errors.order_form_external }" class="form-group">
                                    <label class="control-label">Orden de pedido
                                        <el-tooltip class="item" content="Pedidos externos" effect="dark" placement="top">
                                            <i class="fa fa-info-circle"></i>
                                        </el-tooltip>
                                    </label>
                                    <el-input v-model="form.order_form_external"></el-input>
                                    <small v-if="errors.order_form_external" class="form-control-feedback"
                                        v-text="errors.order_form_external[0]"></small>
                                </div>
                            </div>
                            <div class="col-lg-3" v-if="form.transport_mode_type_id === '01'">
                                <div :class="{ 'has-danger': errors.date_delivery_to_transport }" class="form-group">
                                    <label class="control-label">Fecha de entrega al transporte<span class="text-danger">
                                            *</span></label>
                                    <el-date-picker v-model="form.date_delivery_to_transport" :clearable="false" type="date"
                                        value-format="yyyy-MM-dd"></el-date-picker>
                                    <small v-if="errors.date_delivery_to_transport" class="form-control-feedback"
                                        v-text="errors.date_delivery_to_transport[0]"></small>
                                </div>
                            </div>
                        </div>
                        <div class="row">
                        </div>
                        <div class="row">
                        </div>
                        <hr>
                        <div class="row">
                            <div class="col-12">
                                <button class="btn waves-effect waves-light btn-sm btn-primary"
                                    type="button"
                                    @click.prevent="openDialogReferenceDocument()">
                                    Documento relacionado
                                </button>
                            </div>
                            <div class="col-12 mt-2" v-if="form.reference_documents.length > 0">
                                <div class="table-responsive">
                                    <table class="table">
                                        <thead>
                                            <tr>
                                                <th>#</th>
                                                <th class="font-weight-bold">Tipo de Documento</th>
                                                <th class="font-weight-bold">Número</th>
                                                <th class="font-weight-bold">Proveedor</th>
                                                <th class="font-weight-bold">RIF</th>
                                                <th></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr v-for="(row, index) in form.reference_documents" :key="index">
                                                <td>{{ index + 1 }}</td>
                                                <td>{{ row.document_type.description }}</td>
                                                <td>{{ row.number }}</td>
                                                <td>{{ row.name }}</td>
                                                <td>{{ row.customer }}</td>
                                                <td class="text-end">
                                                    <button class="btn waves-effect waves-light btn-xs btn-danger"
                                                        type="button"
                                                        @click.prevent="clickRemoveReferenceDocument(index)">x
                                                    </button>
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                        <hr>
                        <template v-if="showBuyer">
                            <h4>Datos del comprador</h4>
                            <div class="row" v-if="showBuyer">
                                <div class="col-lg-12">
                                        <div :class="{ 'has-danger': errors.buyer_id }" class="form-group">
                                            <label class="control-label">
                                                Comprador<span class="text-danger"> *</span>
                                                <a href="#" @click.prevent="showDialogBuyerForm = true">[+ Agregar comprador]</a>
                                            </label>
                                            <el-select v-model="form.buyer_id" :loading="loading_search"
                                                popper-class="el-select-customers" remote
                                                >
                                                <el-option v-for="option in buyers" :key="option.id" :label="option.name"
                                                    :value="option.id"></el-option>
                                            </el-select>
                                            <small v-if="errors.buyer_id" class="form-control-feedback"
                                                v-text="errors.buyer_id[0]"></small>
                                        </div>
                                </div>
                            </div>
                            <hr>
                        </template>
                        <h4>Datos envío</h4>
                        <div class="row">
                            <div class="col-lg-12">
                                <div :class="{ 'has-danger': errors.origin_address_id }" class="form-group">
                                    <label class="control-label">
                                        <!-- ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES -->
                                        <span>Punto de partida</span>
                                        <!-- ######### FIN CAMBIO CATÁLOGOS DE NOMBRES -->
                                        <span class="text-danger"> *</span>
                                        <a href="#" @click.prevent="showDialogOriginAddressForm = true">
                                            [+ Nuevo]
                                        </a>
                                    </label>
                                    <el-select v-model="form.origin_address_id" placeholder="Seleccionar punto de partida">
                                        <el-option v-for="option in origin_addresses" :key="option.id"
                                            :label="option.address" :value="option.id"></el-option>
                                    </el-select>
                                    <small v-if="errors.origin_address_id" class="form-control-feedback"
                                        v-text="errors.origin_address_id[0]"></small>
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-lg-12">
                                <div :class="{ 'has-danger': errors.delivery_address_id }" class="form-group">
                                    <label class="control-label">
                                        <!-- ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES -->
                                        <span>Punto de llegada</span>
                                        <!-- ######### FIN CAMBIO CATÁLOGOS DE NOMBRES -->
                                        <span class="text-danger"> *</span>
                                            <a href="#" v-if="form.customer_id"
                                                @click.prevent="showDialogDeliveryAddressForm = true">[+ Nuevo]</a>
                                    </label>
                                    <el-select v-model="form.delivery_address_id"
                                        :loading="loadingDeliveryAddresses"
                                        filterable placeholder="Seleccionar punto de llegada">
                                        <el-option v-for="option in delivery_addresses" :key="option.id"
                                            :label="option.address" :value="option.id"></el-option>
                                    </el-select>
                                    <small v-if="!loadingDeliveryAddresses && !delivery_addresses.length" class="text-muted d-block">
                                        <template v-if="form.transfer_reason_type_id === '04'">
                                            No hay otra sucursal con dirección de destino. Regístrela en Sucursales para trasladar entre locales propios.
                                        </template>
                                        <template v-else-if="!form.customer_id">Seleccione un cliente para cargar sus puntos de llegada.</template>
                                        <template v-else>El cliente no tiene direcciones disponibles. Agregue un punto de llegada.</template>
                                    </small>
                                    <small v-if="errors.delivery_address_id" class="form-control-feedback"
                                        v-text="errors.delivery_address_id[0]"></small>
                                </div>
                            </div>
                        </div>
                        <hr>
                        <!-- ########## INICIO RETIRO TRASLADO M1/L1 -->
                        <div class="row" v-if="form.transport_mode_type_id === '01'">
                            <div class="col-lg-4">
                                <div class="form-comtrol">
                                    <el-checkbox v-model="form.has_transport_driver_01">
                                        Registrar vehículos y conductores del transportista
                                    </el-checkbox>
                                </div>
                            </div>
                        </div>
                        <div class="row align-items-center">
                            <div class="col-lg-3">
                                <h4 class="mb-0" >Datos modo de traslado</h4>
                            </div>
                        </div>
                        <div class="row">
                            <template v-if="form.transport_mode_type_id === '01'">
                                <div class="col-lg-6">
                                    <div :class="{ 'has-danger': errors.dispatcher_id }" class="form-group">
                                        <label class="control-label font-bold">
                                            Datos del transportista
                                            <a v-if="can_add_new_product" href="#"
                                                @click.prevent="showDialogDispatcherForm = true">[+ Nuevo]</a>
                                        </label>
                                        <span class="text-danger"> *</span>
                                        <el-select v-model="form.dispatcher_id" :loading="loading_search_dispatcher"
                                            :remote-method="searchRemoteDispatchers" filterable
                                            placeholder="Escriba el nombre o número de documento del transportista"
                                            popper-class="el-select-customers" remote>
                                            <el-option v-for="option in dispatchers" :key="option.id"
                                                :label="option.number + ' - ' + option.name + ' - ' + option.number_mtc"
                                                :value="option.id"></el-option>
                                        </el-select>
                                        <small v-if="errors.dispatcher_id" class="form-control-feedback"
                                            v-text="errors.dispatcher_id[0]"></small>
                                    </div>
                                </div>
                            </template>
                            <template v-if="form.transport_mode_type_id === '02'|| form.has_transport_driver_01">
                                <div class="col-lg-7 form-modern">
                                    <label class="control-label">
                                        Datos del conductor
                                        <a v-if="can_add_new_product" href="#"
                                            @click.prevent="showDialogDriverForm = true">[+ Nuevo]</a>
                                        <span class="text-danger"> *</span>
                                    </label>
                                    <div :class="{ 'has-danger': errors.driver_id }" class="form-group">

                                        <div v-if="selectedDrivers.length">
                                            <div class="table-responsive transfer-data-table pt-3 mb-1">
                                                <table class="table">
                                                    <thead>
                                                        <tr>
                                                            <th>Conductor</th>
                                                            <th>Número</th>
                                                            <th>Nombre</th>
                                                            <th class="text-center">Licencia</th>
                                                            <th></th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        <tr v-for="(row, index) in selectedDrivers" :key="row.id">
                                                            <td>{{ (index === 0) ? 'Principal' : 'Secundario' }}</td>
                                                            <td>{{ row.number }}</td>
                                                            <td>{{ row.name }}</td>
                                                            <td class="text-center">{{ row.license }}</td>
                                                            <td class="series-table-actions text-end">
                                                                <button class="btn waves-effect waves-light btn-xs btn-danger"
                                                                    type="button" @click="removeDriver(index)">x
                                                                </button>
                                                            </td>
                                                        </tr>
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                        <el-select class="w-100" v-model="selectedDriver" clearable
                                            placeholder="Seleccionar conductor" @change="addDriver"
                                            :disabled="selectedDrivers.length >= 3" :remote-method="searchRemoteDrivers"
                                            :loading="loading_search_driver" filterable remote>
                                            <el-option v-for="option in drivers" :key="option.id"
                                                :label="option.number + ' - ' + option.name + ' - ' + option.license"
                                                :value="option"></el-option>
                                        </el-select>
                                        <small v-if="errors.dispacher" class="form-control-feedback"
                                            v-text="errors.dispacher[0]"></small>
                                    </div>
                                </div>
                                <div class="col-lg-5">
                                    <div :class="{ 'has-danger': errors.transport_id }" class="form-group">
                                        <label class="control-label">Datos del vehículo
                                            <a v-if="can_add_new_product" href="#"
                                                @click.prevent="showDialogTransportForm = true">[+ Nuevo]</a>
                                        </label>
                                        <div v-if="selectedTransports.length">
                                            <div class="table-responsive transfer-data-table pt-3 mb-1">
                                                <table class="table">
                                                    <thead>
                                                        <tr>
                                                            <th>Vehículo</th>
                                                            <th>Placa</th>
                                                            <th>Modelo</th>
                                                            <th class="text-center">Marca</th>
                                                            <th></th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        <tr v-for="(row, index) in selectedTransports" :key="row.id">
                                                            <td>{{ (index === 0) ? 'Principal' : 'Secundario' }}</td>
                                                            <td>{{ row.plate_number }}</td>
                                                            <td>{{ row.model }}</td>
                                                            <td class="text-center">{{ row.brand }}</td>
                                                            <td class="series-table-actions text-end">
                                                                <button class="btn waves-effect waves-light btn-xs btn-danger"
                                                                    type="button" @click="removeVehicle(index)">x
                                                                </button>
                                                            </td>
                                                        </tr>
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                        <el-select class="w-100" v-model="selectedTransport" clearable
                                            placeholder="Seleccionar vehículo" @change="addVehicle"
                                            :disabled="selectedTransports.length >= 3"
                                            :remote-method="searchRemoteTransports" :loading="loading_search_transport"
                                            filterable remote>
                                            <el-option v-for="option in transports" :key="option.id"
                                                :label="option.plate_number + ' - ' + option.model + ' - ' + option.brand"
                                                :value="option"></el-option>
                                        </el-select>
                                        <small v-if="errors.transport_id" class="form-control-feedback"
                                            v-text="errors.transport_id[0]"></small>
                                    </div>
                                </div>
                            </template>
                        </div>
                        <!-- ######### FIN RETIRO TRASLADO M1/L1 -->
                        <hr>
                        <div class="col-md-12">
                            <div class="table-responsive">
                                <table class="table">
                                    <thead>
                                        <template v-if="config.enabled_price_items_dispatch">
                                            <tr>
                                                <th style="min-width: 70px;">#</th>
                                                <th class="font-weight-bold">Unidad</th>
                                                <th class="font-weight-bold" style="min-width: 200px;">Descripción</th>
                                                <th class="text-end font-weight-bold">Cantidad</th>
                                                <th class="text-end font-weight-bold">Precio</th>
                                                <th class="text-end font-weight-bold" style="min-width: 100px;">Total</th>
                                                <th></th>
                                            </tr>
                                        </template>
                                        <template v-else>
                                            <tr>
                                                <th style="min-width: 70px;">#</th>
                                                <th class="font-weight-bold">Unidad</th>
                                                <th class="font-weight-bold" style="min-width: 200px;">Descripción</th>
                                                <th class="text-end font-weight-bold" style="min-width: 100px;">Cantidad</th>
                                                <th v-if="config.enable_weight_in_dispatches" class="text-end font-weight-bold" style="min-width: 100px;">Peso</th>
                                                <th style="min-width: 100px;"></th>
                                            </tr>
                                        </template>
                                    </thead>
                                    <tbody>
                                        <template v-if="config.enabled_price_items_dispatch">
                                            <tr v-for="(row, index) in form.items" :key="index">
                                                <td>{{ index + 1 }}</td>
                                                <td>{{ row.unit_type_id }}</td>
                                                <td v-html="setDescriptionOfItem(row)"></td>
                                                <td class="text-end">{{ getFormatQuantity(row.quantity) }}
                                                    <a v-if="row.IdLoteSelected!=''" class="text-center font-weight-bold text-info"
                                                        href="#" @click.prevent="listLotGroupSelected(row.IdLoteSelected)">
                                                        [Lotes]
                                                    </a>
                                                </td>
                                                <td class="text-end">Bs.{{ displayUnitPrice(row.unit_price != null ? row : (row.item || { unit_price: 0 }), 'unit_price') }}</td>
                                                <td class="text-end">Bs.{{ getFormatQuantity(row.total || row.item?.total || 0) }}</td>
                                                <td class="text-end">
                                                    <button class="btn waves-effect waves-light btn-xs btn-danger"
                                                        type="button" @click.prevent="clickRemoveItem(index)">x
                                                    </button>
                                                </td>
                                            </tr>
                                        </template>
                                        <template v-else>
                                            <tr v-for="(row, index) in form.items" :key="index">
                                                <td>{{ index + 1 }}</td>
                                                <td>{{ row.unit_type_id }}</td>
                                                <td v-html="setDescriptionOfItem(row)"></td>
                                                <td class="text-end">{{ getFormatQuantity(row.quantity) }}
                                                    <a v-if="row.IdLoteSelected!=''" class="text-center font-weight-bold text-info"
                                                        href="#" @click.prevent="listLotGroupSelected(row.IdLoteSelected)">
                                                        [Lotes]
                                                    </a>
                                                </td>
                                                <td class="text-end" v-if="config.enable_weight_in_dispatches && parentId">
                                                    <el-input-number v-if="parentId" style="width: 170px;" v-model="row.weight" :max="99999999"
                                                                        :min="min_qty" :precision="3" :step="1"
                                                                        placeholder="Cantidad"
                                                                        ></el-input-number>
                                                </td>
                                                <td class="text-end" v-else-if="config.enable_weight_in_dispatches">
                                                    {{ getFormatWeight(row.weight) }}
                                                </td>
                                                <td class="text-end">
                                                    <button class="btn waves-effect waves-light btn-xs btn-danger"
                                                        type="button" @click.prevent="clickRemoveItem(index)">x
                                                    </button>
                                                </td>
                                            </tr>
                                        </template>
                                    </tbody>
                                    <tfoot>
                                        <template v-if="config.enabled_price_items_dispatch">
                                            <tr>
                                                <td class="text-end hidden-sm-down" colspan="2">
                                                    <label class="control-label">
                                                        Producto
                                                        <a v-if="can_add_new_product" href="#"
                                                            @click.prevent="showDialogNewItem = true">[+ Nuevo]</a>
                                                    </label>
                                                </td>
                                                <td class="hidden-sm-down" colspan="2">
                                                    <div class="row">
                                                        <template v-if="showLotsGroup||showSeries">
                                                            <div class="col-10">
                                                                <div :class="{ 'has-danger': errors.items }" class="form-group"
                                                                    id="custom-select">

                                                                    <div class="d-flex align-items-stretch gap-1">
                                                                    <el-input id="custom-input" class="flex-grow-1">

                                                                        <el-select class="w-100" v-model="current_item"
                                                                            id="select-width" :loading="loading_search"
                                                                            :remote-method="searchRemoteItems"
                                                                            popper-class="el-select-items" filterable remote
                                                                            ref="selectItem" slot="prepend"
                                                                            @change="onChangeItem">

                                                                            <el-option v-for="option in items" :key="option.id"
                                                                                :label="option.full_description"
                                                                                :value="option.id"></el-option>
                                                                        </el-select>

                                                                        <el-tooltip slot="append" class="item"
                                                                            content="Ver Stock del Producto" effect="dark"
                                                                            placement="bottom">
                                                                            <el-button @click.prevent="clickWarehouseDetail()">
                                                                                <i class="ri-search-line"></i>
                                                                            </el-button>
                                                                        </el-tooltip>

                                                                    </el-input>
                                                                    <replace-name-pencil
                                                                        v-if="canEditNameProduct"
                                                                        v-model="draft_name_product_pdf"
                                                                        :disabled="!current_item"
                                                                        :label="replaceNameLabel"
                                                                    ></replace-name-pencil>
                                                                    </div>

                                                                    <small v-if="errors.items" class="invalid-feedback"
                                                                        v-text="errors.items[0]"></small>
                                                                </div>
                                                                <template v-if="item">
                                                                    <div v-if="showLotsGroup"
                                                                        class="col-12 mt-2">
                                                                        <a class="text-center font-weight-bold text-info"
                                                                            href="#" @click.prevent="clickLotGroup">
                                                                            [&#10004; Seleccionar lote]
                                                                        </a>
                                                                    </div>
                                                                </template>
                                                                <template v-if="item">
                                                                    <div v-if="showSeries"
                                                                        class="col-12 mt-2">
                                                                        <a class="text-center font-weight-bold text-info"
                                                                            href="#" @click.prevent="clickSelectLots">
                                                                            [&#10004; Seleccionar series]
                                                                        </a>
                                                                    </div>
                                                                </template>
                                                            </div>
                                                        </template>
                                                        <template v-else>
                                                            <div class="col-7">
                                                                <div :class="{ 'has-danger': errors.items }" class="form-group"
                                                                    id="custom-select">

                                                                    <div class="d-flex align-items-stretch gap-1">
                                                                    <el-input id="custom-input" class="flex-grow-1">

                                                                        <el-select class="w-100" v-model="current_item"
                                                                            id="select-width" :loading="loading_search"
                                                                            :remote-method="searchRemoteItems"
                                                                            popper-class="el-select-items" filterable remote
                                                                            ref="selectItem" slot="prepend"
                                                                            @change="onChangeItem">

                                                                            <el-option v-for="option in items" :key="option.id"
                                                                                :label="option.full_description"
                                                                                :value="option.id"></el-option>
                                                                        </el-select>

                                                                        <el-tooltip slot="append" class="item"
                                                                            content="Ver Stock del Producto" effect="dark"
                                                                            placement="bottom">
                                                                            <el-button @click.prevent="clickWarehouseDetail()">
                                                                                <i class="fa fa-search"></i>
                                                                            </el-button>
                                                                        </el-tooltip>

                                                                    </el-input>
                                                                    <replace-name-pencil
                                                                        v-if="canEditNameProduct"
                                                                        v-model="draft_name_product_pdf"
                                                                        :disabled="!current_item"
                                                                        :label="replaceNameLabel"
                                                                    ></replace-name-pencil>
                                                                    </div>

                                                                    <small v-if="errors.items" class="invalid-feedback"
                                                                        v-text="errors.items[0]"></small>
                                                                </div>
                                                                <!-- Selector para item -->
                                                            </div>
                                                            <div class="col-4">
                                                                <div :class="{ 'has-danger': errors.quantity }"
                                                                    class="form-group">
                                                                    <el-input-number v-model="quantity" :max="99999999"
                                                                        :min="min_qty" :precision="4" :step="1"
                                                                        placeholder="Cantidad"
                                                                        @input="calculateTotal(false)"></el-input-number>
                                                                    <small v-if="errors.quantity" class="invalid-feedback"
                                                                        v-text="errors.quantity[0]"></small>
                                                                </div>
                                                            </div>
                                                        </template>
                                                    </div>
                                                </td>
                                                <td class="text-end">
                                                    <div class="col-6">
                                                        <div :class="{ 'has-danger': errors.price }" class="form-group">
                                                            <el-input v-model="price" placeholder="Precio"
                                                                @input="calculateTotal(false)">
                                                            </el-input>
                                                            <small v-if="errors.price" class="invalid-feedback"
                                                                v-text="errors.price[0]"></small>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td class="text-end">
                                                    <div class="col-6">
                                                        <div :class="{ 'has-danger': errors.total }" class="form-group">
                                                            <el-input v-model="total" placeholder="Total"
                                                                @input="calculateTotal(true)">
                                                            </el-input>
                                                            <small v-if="errors.total" class="invalid-feedback"
                                                                v-text="errors.total[0]"></small>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td class="text-end hidden-sm-down">
                                                    <el-button style="width:100%" type="primary"
                                                        @click="addAItemInRow">Agregar
                                                    </el-button>
                                                </td>
                                            </tr>
                                        </template>
                                        <template v-else>
                                            <tr>
                                                <td class="text-end hidden-sm-down" colspan="2">
                                                    <label class="control-label">
                                                        Producto
                                                        <a v-if="can_add_new_product" href="#"
                                                            @click.prevent="showDialogNewItem = true">[+ Nuevo]</a>
                                                    </label>
                                                </td>
                                                <td class="hidden-sm-down" colspan="2">
                                                    <div class="row">
                                                        <div class="col-7">
                                                            <div :class="{ 'has-danger': errors.items }" class="form-group"
                                                                id="custom-select">

                                                                <div class="d-flex align-items-stretch gap-1">
                                                                <el-input id="custom-input" class="flex-grow-1">

                                                                    <el-select v-model="current_item" id="select-width"
                                                                        :loading="loading_search"
                                                                        :remote-method="searchRemoteItems"
                                                                        popper-class="el-select-items" filterable remote
                                                                        ref="selectItem" slot="prepend"
                                                                        @change="onChangeItem">

                                                                        <el-option v-for="option in items" :key="option.id"
                                                                            :label="option.full_description"
                                                                            :value="option.id"></el-option>
                                                                    </el-select>

                                                                    <el-tooltip slot="append" class="item"
                                                                        content="Ver Stock del Producto" effect="dark"
                                                                        placement="bottom">
                                                                        <el-button @click.prevent="clickWarehouseDetail()">
                                                                            <i class="fa fa-search"></i>
                                                                        </el-button>
                                                                    </el-tooltip>

                                                                </el-input>
                                                                <replace-name-pencil
                                                                    v-if="canEditNameProduct"
                                                                    v-model="draft_name_product_pdf"
                                                                    :disabled="!current_item"
                                                                    :label="replaceNameLabel"
                                                                ></replace-name-pencil>
                                                                </div>

                                                                <small v-if="errors.items" class="form-control-feedback"
                                                                    v-text="errors.items[0]"></small>
                                                            </div>
                                                        </div>
                                                        <div class="col-5">
                                                            <template v-if="showSeries">
                                                                <div
                                                                    class="col-12 mt-2">
                                                                    <a class="text-center font-weight-bold text-info"
                                                                        href="#" @click.prevent="clickSelectLots">
                                                                        [&#10004; Seleccionar series]
                                                                    </a>
                                                                </div>
                                                            </template>
                                                            <template v-else-if="showLotsGroup">
                                                                <div
                                                                    class="col-12 mt-2">
                                                                    <a class="text-center font-weight-bold text-info"
                                                                        href="#" @click.prevent="clickLotGroup">
                                                                        [&#10004; Seleccionar lote]
                                                                    </a>
                                                                </div>
                                                            </template>
                                                            <template v-else>
                                                                <div :class="{ 'has-danger': errors.quantity }"
                                                                    class="form-group">
                                                                    <el-input-number v-model="quantity" :max="99999999"
                                                                        :min="min_qty" :precision="4" :step="1"
                                                                        placeholder="Cantidad"
                                                                        @input="calculateTotal(false)"></el-input-number>
                                                                    <small v-if="errors.quantity" class="form-control-feedback"
                                                                        v-text="errors.quantity[0]"></small>
                                                                </div>
                                                            </template>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td class="text-end hidden-sm-down">
                                                    <el-button style="width:100%" type="primary" class="mt-1"
                                                        @click="addAItemInRow">Agregar
                                                    </el-button>
                                                </td>
                                            </tr>
                                        </template>
                                        <tr>
                                            <td class="text-center hidden-md-up" colspan="5">
                                                <button class="btn waves-effect waves-light btn-primary" type="button"
                                                    @click.prevent="showDialogAddItems = true">+ Agregar Producto
                                                </button>
                                            </td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                        </div>
                        <div class="col-lg-12"></div>
                        <div class="form-actions mt-4 footer-card-default gap-2
                               d-flex flex-column flex-md-row
                               justify-content-center justify-content-md-between
                               align-items-stretch align-items-md-center">
                            <el-button class="second-buton btn btn-default second-buton-default" @click.prevent="close()">Cancelar</el-button>
                            <el-button class="btn btn-primary btn-submit-default" v-if="(form.items.length > 0)" :loading="loading_submit" native-type="submit"
                                type="primary">Generar
                            </el-button>
                        </div>
                    </div>
                </form>
            </div>

            <person-form :external="true" :showDialog.sync="showDialogNewPerson" :input_person="personFormInput"
                :is_dispatch="true" type="customers"></person-form>

            <driver-form :showDialog.sync="showDialogDriverForm" @success="successDriver"></driver-form>

            <dispatcher-form :showDialog.sync="showDialogDispatcherForm" @success="successDispatcher"></dispatcher-form>

            <transport-form :showDialog.sync="showDialogTransportForm" @success="successTransport"></transport-form>

            <origin-address-form :showDialog.sync="showDialogOriginAddressForm"
                                 :establishmentId="form.establishment_id"
                @success="successOriginAddress"></origin-address-form>

            <delivery-address-form :showDialog.sync="showDialogDeliveryAddressForm" title="Nuevo punto de llegada"
                :person-id="form.customer_id" @success="successDeliveryAddress"></delivery-address-form>

            <items :showWeightInput="config.enable_weight_in_dispatches && true" :dialogVisible.sync="showDialogAddItems" @addItem="addItem"></items>

            <dispatch-finish :recordId="recordId" :showClose="false"
                :showDialog.sync="showDialogFinish"></dispatch-finish>
            <item-form :external="true" :showDialog.sync="showDialogNewItem"></item-form>
            <lots-group v-if="item"
                :lotsGroup="item.lots_group"
                :quantity="quantity"
                :showDialog.sync="showDialogLots"
                @addRowLotGroup="addRowLotGroup">
            </lots-group>

            <warehouses-detail :showDialog.sync="showWarehousesDetail" :warehouses="warehousesDetail">
            </warehouses-detail>

            <select-lots-form
                :showDialog.sync="showDialogSelectLots"
                :documentItemId="null"
                :itemId="item.id"
                :lots="lots"
                :quantity="quantity"
                @addRowSelectLot="addRowSelectLot"
                >
            </select-lots-form>

            <list-lots-group
                :showDialog.sync="showDialogLotsGroupSelected"
                :lotsGroupSelected="lotsGroupSelected"
            >
            </list-lots-group>

            <DialogReferenceDocument
            dispatch_type_id="09"
            :document_data="parentId ? document.document_data : {}"
            :showDialog.sync="showDialogReferenceDocumentForm"
            @addReferenceDocument="addReferenceDocument"
            :supplierData="supplier_data"></DialogReferenceDocument>

            <BuyerComp :identity_document_types="identityDocumentTypes" :showDialog.sync="showDialogBuyerForm" @addBuyer="addBuyer">
            </BuyerComp>
        </div>
    </div>
</template>

    <!-- ######## FIN CAMBIO GEOPOLITICO VENEZUELA -->
<script>
import { hasNamedSeries } from '@helpers/document-series';
// ######## INICIO SCRIPT GEOPOLITICO VENEZUELA
import PersonForm from '../persons/form.vue';
import Items from './items.vue';
import itemForm from '../items/form.vue';
import LotsGroup from './partials/lots_group.vue';
import ListLotsGroup from './partials/listLotsGroupSelected.vue';
import SelectLotsForm from './partials/lots.vue'
import DriverForm from './drivers/form.vue';
import DispatcherForm from './dispatchers/form.vue';
import TransportForm from './transports/form.vue';
import OriginAddressForm from './OriginAddress/Form.vue';
import DeliveryAddressForm from './partials/DispatchAddressForm.vue';
import DialogReferenceDocument from './Carrier/partials/DialogReferenceDocument.vue'
import CustomFieldsRenderer from '@viewsModuleCustomField/custom_fields/custom_field_renderer.vue';

import DispatchFinish from './partials/finish.vue'
import { noteRequestId } from '@helpers/fiscal-note';
import { mapActions, mapState } from "vuex/dist/vuex.mjs";
import WarehousesDetail from '@components/WarehousesDetail.vue'
import { setDefaultSeriesByMultipleDocumentTypes } from '@mixins/functions'
import BuyerComp from './partials/buyer.vue'
import ReplaceNamePencil from './partials/ReplaceNamePencil.vue'

export default {
    props: [
        'parentTable',
        'parentId',
        'document',
        'documentItems',
        'order_form',
        'configuration',
        'authUser',
    ],
    components: {
        itemForm,
        LotsGroup,
        PersonForm,
        Items,
        DispatchFinish,
        WarehousesDetail,
        DriverForm,
        DispatcherForm,
        TransportForm,
        OriginAddressForm,
        DeliveryAddressForm,
        SelectLotsForm,
        ListLotsGroup,
        DialogReferenceDocument,
        CustomFieldsRenderer,
        BuyerComp,
        ReplaceNamePencil
    },
    mixins: [setDefaultSeriesByMultipleDocumentTypes],
    computed: {
        showSeriesSelector() {
            return hasNamedSeries(this.series);
        },
        ...mapState([
            'config',
            'item',
            'items',
            'all_items',
        ]),
        canEditNameProduct() {
            return !!(this.config && this.config.edit_name_product)
        },
        replaceNameLabel() {
            if (this.config && this.config.add_description_to_document_item) {
                return 'Reemplazar nombre'
            }
            return 'Nombre producto en PDF'
        },
        showSeries() {
            if (this.item.id && this.item.series_enabled) {
                return true
            }
            return false;
        },
        showLotsGroup(){
            if(this.item && this.item.lots_enabled && this.item.lots_group.length){
                return true
            }
            return false;
        },
        showBuyer() {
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
    },
    data() {
        return {
            showDialogReferenceDocumentForm: false,
            can_add_new_product: false,
            showDialogNewItem: false,
            showDialogAddItems: false,
            showDialogFinish: false,
            showDialogNewPerson: false,
            showDialogDriverForm: false,
            showDialogTransportForm: false,
            showDialogDispatcherForm: false,
            showDialogOriginAddressForm: false,
            showDialogDeliveryAddressForm: false,
            IdLoteSelected: false,
            showDialogLots: false,
            min_qty: 0.0001,
            input_person: {},
            buyers: [],
            identityDocumentTypes: [],
            transferReasonTypes: [],
            showDialogBuyerForm: false,
            related_document_types: [
                {
                    id: 50,
                    description: 'Declaración Aduanera de Mercancías'
                },
                {
                    id: 52,
                    description: 'Declaración Simplificada (DS)'
                }
            ],
            transportModeTypes: [],
            resource: 'dispatches',
            loading_submit: false,
            establishments: [],
            drivers: [],
            loading_search_driver: false,
            driver: null,
            dispatchers: [],
            dispatcher: null,
            countries: [],
            seriesAll: [],
            unitTypes: [],
            all_customers: [],
            loading_search: false,
            loading_search_dispatcher: false,
            search_item_by_barcode: false,
            customers: [],
            code: null,
            locations: [],
            series: [],
            current_item: null,
            quantity: 1,
            draft_name_product_pdf: '',
            price: 0,
            total: 0,
            errors: {},
            form: {},
            recordId: null,
            company: {},
            hkaCatalogs: {},
            customerAddresses: [],
            showWarehousesDetail: false,
            warehousesDetail: [],
            transports: [],
            loading_search_transport: false,
            origin: null,
            delivery: null,
            delivery_addresses: [],
            loadingDeliveryAddresses: false,
            deliveryAddressesRequest: 0,
            origin_addresses: [],
            selectedTransport: null,
            selectedTransports: [],
            selectedDriver: null,
            selectedDrivers: [],
            showDialogSelectLots: false,
            lots: [],
            showDialogLotsGroupSelected:false,
            lotsGroupSelected:[],
            supplier_data: {},
            customerSearchTerm: ''
        }
    },
    created() {
        this.initForm();
        this.loadConfiguration()
        this.$store.commit('setConfiguration', this.configuration)
        this.canCreateProduct();
        this.$eventHub.$on("reloadDataPersons", customer_id => {
            this.reloadDataCustomers(customer_id);
            this.customerSearchTerm = ''
        });
    },
    async mounted() {
        const itemsFromSummary = localStorage.getItem('items');
        const payload = {}
        if (itemsFromSummary) {
            const items = JSON.parse(itemsFromSummary);
            payload.itemIds = items.map(i => i.id);
        }
        await this.$http.post(`/${this.resource}/tables`, payload).then(response => {
            this.company = response.data.company;
            this.hkaCatalogs = response.data.hkaCatalogs || {};
            this.identityDocumentTypes = response.data.identityDocumentTypes;
            this.transferReasonTypes = response.data.transferReasonTypes;
            // this.related_document_types = response.data.related_document_types
            this.transportModeTypes = response.data.transportModeTypes;
            this.establishments = response.data.establishments;
            this.unitTypes = response.data.unitTypes;
            this.all_customers = [];
            this.countries = response.data.countries;
            this.locations = response.data.locations;
            this.seriesAll = response.data.series;
            this.drivers = response.data.drivers;
            this.dispatchers = response.data.dispatchers;
            this.transports = response.data.transports;
            if (itemsFromSummary) {
                this.onLoadItemsFromSummary(response.data.itemsFromSummary, JSON.parse(itemsFromSummary));
            }
        });

        if (this.parentId) {
            this.form = Object.assign({}, this.form, this.document);
            this.form.creation_key = this.form.creation_key || noteRequestId();
            this.form.hka_data = Object.assign({service_description:''}, this.form.hka_data || {});
            this.selectedDrivers = [this.form.driver_id,...(this.form.secondary_drivers || []).map(extra=>extra.id)].map(id=>this.drivers.find(d=>d.id===id)).filter(Boolean);
            this.selectedTransports = [this.form.transport_id,...(this.form.secondary_transports || []).map(extra=>extra.id)].map(id=>this.transports.find(t=>t.id===id)).filter(Boolean);
            this.form.items = this.form.items.map(row => ({
                ...row,
                unit_price: row.unit_price || row.item?.unit_price || 0,
                total: row.total || row.item?.total || 0,
            }));
            this.calculatePackagesFromItems();
            if (this.form.customer_id) { await this.reloadDataCustomers(this.form.customer_id); await this.getDeliveryAddresses(this.form.customer_id); }
            await this.changeEstablishment()
            if (this.parentTable !== 'dispatch') {
                this.setDefaults();
            }
        } else {
            this.searchRemoteCustomers('')
            if (this.establishments.length > 0) {

                if (this.config.establishment && this.config.establishment.id) {
                    this.form.establishment_id = this.config.establishment.id;
                } else {
                    this.form.establishment_id = _.head(this.establishments).id;
                }
            }
            await this.changeEstablishment()
            this.setSeriesByDefault();
            this.setDefaults();
        }
        if (this.order_form) {
            const orderOriginSnapshot = this.order_form.origin;
            const orderDeliverySnapshot = this.order_form.delivery;
            this.form = Object.assign({}, this.form, this.order_form);
            const orderDriver = this.drivers.find(row => String(row.id) === String(this.form.driver_id));
            const orderTransport = this.transports.find(row => String(row.id) === String(this.form.transport_id));
            if (orderDriver) this.selectedDrivers = [orderDriver];
            if (orderTransport) this.selectedTransports = [orderTransport];
            if (this.form.customer_id) { await this.reloadDataCustomers(this.form.customer_id); await this.getDeliveryAddresses(this.form.customer_id); }
            await this.changeEstablishment()
            this.form.origin_address_id = this.resolveOrderFormAddress(this.origin_addresses, orderOriginSnapshot);
            this.form.delivery_address_id = this.resolveOrderFormAddress(this.delivery_addresses, orderDeliverySnapshot);
        }

        this.$eventHub.$on('reloadDataPersons', (customer_id) => {
            this.reloadDataCustomers(customer_id)
        })
        this.$eventHub.$on('initInputPerson', () => {
            this.initInputPerson()
        });

        this.$eventHub.$on('reloadDataBuyers', () => {
            this.getBuyers()
        });

        this.supplier_data = {
            name: this.company.name,
            number: this.company.number,
            identity_document_type_id: this.company.identity_document_type_id
        }

    },
    methods: {
        addReferenceDocument(row) {
            this.form.reference_documents.push(JSON.parse(JSON.stringify(row)))
        },
        clickRemoveReferenceDocument(index) {
            this.form.reference_documents.splice(index, 1)
        },
        openDialogReferenceDocument() {
            this.showDialogReferenceDocumentForm = true
        },
        ...mapActions([
            'loadItems',
            'loadConfiguration',
        ]),
        generalDisabledSeries() {

            return (
                this.configuration &&
                this.configuration.restrict_series_selection_seller &&
                this.config.typeUser !== "admin"
            );
        },
        initForm() {
            this.errors = {}
            let customer_id = parseInt(this.config.establishment.customer_id);
            let establishment_id = parseInt(this.config.establishment.id);
            if (isNaN(customer_id)) customer_id = null;
            if (isNaN(establishment_id)) establishment_id = null;
            this.form = {
                id: null,
                creation_key: noteRequestId(),
                hka_data: {service_description: '', product_type_id: null, product_origin_id: null, taxation_product_id: null},
                establishment_id: establishment_id,
                document_type_id: '09',
                series: null,
                number: '#',
                date_of_issue: moment().format('YYYY-MM-DD'),
                time_of_issue: moment().format('HH:mm:ss'),
                date_of_shipping: moment().format('YYYY-MM-DD'),
                customer_id: customer_id,
                observations: '',
                transport_mode_type_id: '02',
                // ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES
                transfer_reason_type_id: null,
                // ######### FIN CAMBIO CATÁLOGOS DE NOMBRES
                transfer_reason_description: null,
                transshipment_indicator: false,
                port_code: null,
                // ######## INICIO CONTRATO UNIDADES DE MEDIDA VENEZUELA ########
                unit_type_id: 'KG',
                // ######## FIN CONTRATO UNIDADES DE MEDIDA VENEZUELA ########
                total_weight: 0,
                packages_number: 0,
                container_number: null,
                dispatcher_id: null,
                dispatcher: {},
                driver_id: null,
                driver: null,
                transport_id: null,
                transport: null,
                items: [],
                reference_order_form_id: null,
                // license_plate: null,
                related: {},
                order_form_external: null,
                terms_condition: null,
                origin_address_id: null,
                delivery_address_id: null,
                date_delivery_to_transport: null,
                secondary_transports: null,
                reference_documents: [],
                secondary_drivers: null,
                has_transport_driver_01: false,
                custom_fields_data: {}
            };
            if (this.series && this.series.length > 0) {
                this.setSeriesByDefault();
            }
        },
        setDescriptionOfItem(item) {
            let description = "";
            if (item.item && item.item.name_product_pdf) {
                if (item.item.name_product_pdf !== '' && !_.isNull(item.item.name_product_pdf)) {
                    description = item.item.name_product_pdf;
                }
            } else if (item.name_product_pdf) {
                if (item.name_product_pdf !== '' && !_.isNull(item.name_product_pdf)) {
                    description = item.name_product_pdf;
                }
            }

            if (description === "") {
                description = item.description;
            }

            if (item && item.lots && item.lots.length > 0) {
                const series = item.lots.map((lot) => lot.series).join(", ");
                description += `<br/><strong>Series:</strong> ${series}`;
            }

            return description;
        },
        setDefaults() {
            if (this.origin_addresses.length > 0) {
                this.form.origin_address_id = _.head(this.origin_addresses).id;
            }
            if (this.drivers.length > 0) {
                let driver = _.find(this.drivers, { 'is_default': true });
                this.selectedDriver = (driver) ? driver : _.head(this.drivers);
                this.addDriver(this.selectedDriver);
                //this.form.driver_id = (driver) ? driver.id : _.head(this.drivers).id;
            }
            if (this.transports.length > 0) {
                let transport = _.find(this.transports, { 'is_default': true });
                this.selectedTransport = (transport) ? transport : _.head(this.transports);
                this.addVehicle(this.selectedTransport);
                //this.form.transport_id = (transport) ? transport.id : _.head(this.transports).id;
            }
            if (this.dispatchers.length > 0) {
                let dispatcher = _.find(this.dispatchers, { 'is_default': true });
                this.form.dispatcher_id = (dispatcher) ? dispatcher.id : _.head(this.dispatchers).id;
            }
        },
        clickWarehouseDetail() {
            if (!this.current_item) {
                return this.$message.error('Seleccione un producto');
            }
            const item = _.find(this.items, { 'id': this.current_item });
            this.warehousesDetail = item.warehouses
            this.showWarehousesDetail = true
        },
        async changeTransferReasonType() {
            if (this.form.transfer_reason_type_id === '04') this.form.customer_id = null;
            if (this.form.transfer_reason_type_id !== '24') this.form.transfer_reason_description = null;
            this.form.delivery_address_id = null;
            await this.loadDeliveryAddresses();
            if (this.form.transfer_reason_type_id !== '04') this.searchRemoteCustomers('');
            if (this.showBuyer) this.getBuyers();
        },
        getFormatQuantity(quantity) {
            return _.round(quantity, 4)
        },
        getFormatWeight(quantity) {
            return _.round(quantity, 2)
        },
        canCreateProduct() {
            if (this.config.typeUser === 'admin') {
                this.can_add_new_product = true
            } else if (this.config.typeUser === 'seller' && this.config.seller_can_create_product !== undefined) {
                this.can_add_new_product = this.config.seller_can_create_product;
            }
            return this.can_add_new_product;
        },
        getAllItems() {
            this.$http.post(`/${this.resource}/tables`).then(response => {
                this.all_items = this.items
                this.$store.commit('setItems', response.data.items)
                this.$store.commit('setAllItems', response.data.items)
            });
        },
        addRowLotGroup(id,quantity) {
            this.IdLoteSelected = id;
            this.quantity = quantity;
            this.calculateTotal(false)
        },
        clickLotGroup() {
            this.showDialogLots = true
        },
        listLotGroupSelected(lotsGroupSelected) {
            this.showDialogLotsGroupSelected = true
            this.lotsGroupSelected = lotsGroupSelected;
        },
        async searchRemoteItems(input) {
            this.customerSearchTerm = input;

            if (input.length > 2) {
                this.loading_search = true
                const params = {
                    'input': input,
                    'search_by_barcode': this.search_item_by_barcode ? 1 : 0
                }
                await this.$http.get(`/documents/search-items`, { params })
                    .then(response => {
                        // this.items = response.data.items
                        this.$store.commit('setItems', response.data.items)
                        this.loading_search = false
                        // this.enabledSearchItemsBarcode()
                        if (this.items.length == 0) {
                            this.filterItems()
                        }
                    })
            } else {
                await this.filterItems()
            }
        },
        onChangeItem() {
            this.IdLoteSelected = null;
            let item = this.items.find(it => it.id == this.current_item);
            this.price = item.sale_unit_price;
            this.total = this.price * this.quantity;
            this.$store.commit('setItem', item)
            this.prefillDraftNameProductPdf(item)
        },
        prefillDraftNameProductPdf(item) {
            if (!this.canEditNameProduct || !item) {
                this.draft_name_product_pdf = ''
                return
            }

            if (this.config && this.config.add_description_to_document_item) {
                const name = item.description || ''
                const extra = item.name || ''
                this.draft_name_product_pdf = [name, extra].filter(Boolean).join('\n')
                return
            }

            if (this.config && this.config.item_name_pdf_description && item.name_product_pdf) {
                this.draft_name_product_pdf = item.name_product_pdf
                return
            }

            this.draft_name_product_pdf = ''
        },
        formatNameProductPdf(value) {
            if (!value || !String(value).trim()) return ''

            return String(value)
                .trim()
                .split(/\r?\n/)
                .map(line => line.trim())
                .filter(Boolean)
                .map(line => `<p>${line}</p>`)
                .join('')
        },
        filterItems() {
            this.$store.commit('setItems', this.all_items)
        },
        addAItemInRow() {
            this.errors = {};
            if (this.item.lots_enabled) {
                if (!this.IdLoteSelected)
                    return this.$message.error('Debe seleccionar un lote.');
            }

            if (this.item.series_enabled) {
                if (this.lots.length < 1)
                    return this.$message.error('Debe seleccionar series.');
            }

            if ((this.current_item != null) && (this.quantity != null)) {
                this.quantity = Math.abs(this.quantity)
                if (isNaN(this.quantity)) {
                    this.quantity = 1;
                }
                const item = this.items.find((item) => item.id == this.current_item)
                item.IdLoteSelected = this.IdLoteSelected;
                this.IdLoteSelected = null;
                item.lots = this.lots;
                this.lots = [];
                item.unit_price = this.price;
                item.total = this.total;

                this.addItem({
                    item: item,
                    quantity: this.quantity,
                    name_product_pdf: this.formatNameProductPdf(this.draft_name_product_pdf),
                })
                this.$store.commit('setItem', item)
                this.quantity = 1
                this.draft_name_product_pdf = ''
                this.focusDescription()
                return null;
            }

            if (this.current_item == null) {
                this.$set(this.errors, 'items', ['Seleccione el producto']);
            }

            if (this.quantity == null) {
                this.$set(this.errors, 'quantity', ['Digite la cantidad']);
            }

            this.IdLoteSelected = null;
        },
        async reloadDataCustomers(customer_id) {
            await this.$http.get(`/documents/search/customer/${customer_id}`).then((response) => {
                this.customers = response.data.customers
                // this.form.customer_id = customer_id
            })
        },
        async changeCustomer() {
            this.form.delivery_address_id = null;
            await this.loadDeliveryAddresses();
        },
        onLoadItemsFromSummary(items, itemsFromStorage) {
            items.map(it => {
                const quantityByItems = _.sumBy(itemsFromStorage.filter(i => i.id == it.id), function (row) {
                    return parseFloat(row.quantity)
                })
                if (quantityByItems) {
                    this.addItem({
                        item: it,
                        quantity: quantityByItems
                    });
                }
            });
            localStorage.removeItem('items');
        },
        searchRemoteCustomers(input) {
            this.customerSearchTerm = input
            this.loading_search = true
            let identity_document_type_id = ['0', '1', '6', '7', 'E', 'C', 'G', 'R'];
            this.$http.post(`/store/get_customers`, {
                'identity_document_type_id': identity_document_type_id,
                'input': input,
            })
                .then(response => {
                    this.customers = response.data.customers
                    this.loading_search = false
                    this.input_person.number = (this.customers.length == 0) ? input : null
                })
        },
        searchRemoteDispatchers(input) {
            this.loading_search_dispatcher = true
            let identity_document_type_id = ['0', '1', '6', '7', 'E', 'C', 'G', 'R'];
            this.$http.post(`/dispatchers/search`, {
                'input': input,
            })
                .then(response => {
                    console.log(response.data);
                    this.dispatchers = response.data.filter(dispatcher => dispatcher.is_active === true);
                    this.loading_search_dispatcher = false;
                })
                .catch(error => {
                    console.error(error);
                    this.loading_search_dispatcher = false;
                });
        },
        searchRemoteDrivers(input) {
            this.loading_search_driver = true;
            this.$http.post(`/drivers/search`, { 'input': input })
                .then(response => {
                    this.drivers = response.data.filter(driver => driver.is_active === true);
                    this.loading_search_driver = false;
                })
                .catch(error => {
                    console.error(error);
                    this.loading_search_driver = false;
                });
        },
        searchRemoteTransports(input) {
            this.loading_search_transport = true;
            this.$http.post(`/transports/search`, { 'input': input })
                .then(response => {
                    this.transports = response.data.filter(transport => transport.is_active === true);
                    this.loading_search_transport = false;
                })
                .catch(error => {
                    console.error(error);
                    this.loading_search_transport = false;
                });
        },
        filterCustomers() {
            if (this.form.document_type_id === '01') {
                this.customers = _.filter(this.all_customers, { 'identity_document_type_id': '6' })
            } else {
                if (this.document_type_03_filter) {
                    this.customers = _.filter(this.all_customers, (c) => {
                        return c.identity_document_type_id !== '6'
                    })
                } else {
                    this.customers = this.all_customers
                }
            }
        },
        setDefaultCustomer() {
            if (this.config.establishment.customer_id) {
                let temp_customers = this.customers;
                let customer_id = this.config.establishment.customer_id;
                let custom = temp_customers.find(l => l.id == customer_id);
                if (custom === undefined) {
                    this.$http.get(`/${this.resource}/search/customer/${customer_id}`).then((response) => {
                        let data_customer = response.data.customers
                        temp_customers = temp_customers.push(...data_customer)
                    })
                    temp_customers = this.customers.filter((item, index, self) =>
                        index === self.findIndex((t) => (
                            t.id === item.id
                        ))
                    )
                    this.customers = temp_customers;
                }
                let alt = _.find(this.customers, { 'id': customer_id });
                if (alt !== undefined) {
                    this.form.customer_id = customer_id
                    this.changeCustomer();
                }
            }
        },
        async changeEstablishment(changedEstablishment = null) {
            if (this.form.establishment_id) {
                this.series = _.filter(this.seriesAll, {
                    'establishment_id': this.form.establishment_id,
                    'document_type_id': this.form.document_type_id
                });

                const serieExists = this.series.find(s => s.number === this.form.series);

                if (!serieExists) {
                    this.setSeriesByDefault();
                }

                await this.getOriginAddresses(this.form.establishment_id)
                if(this.form.transfer_reason_type_id==='04'){
                    if (changedEstablishment !== null) this.form.delivery_address_id = null;
                    await this.getAddressesOtherEstablishment(this.form.establishment_id)
                }
            }
        },
        setSeriesByDefault() {
            this.form.series = null;
            if (this.config && this.config.user && this.config.user.document_id == this.form.document_type_id) {
                const existSerie = this.series.find(s => s.id == this.config.user.serie || s.number == this.config.user.serie);
                if (existSerie) {
                    this.form.series = existSerie.number;
                    return;
                }
            }
            this.setDefaultSeries();
        },
        setDefaultSeries() {
            if (this.form.series) return;
            if (this.series.length > 0) {
                const defaultSeries = this.series.find(s => s.is_default === true);
                this.form.series = defaultSeries ? defaultSeries.number : this.series[0].number;
            } else {
                this.form.series = null;
            }
        },
        addItem(form) {
            let it = form.item;
            let qty = form.quantity;
            let total_weight = 0
            const name_product_pdf = (form.name_product_pdf || it.name_product_pdf || '').trim();

            if (it.attributes && it.attributes.length > 0 ) {
                it.attributes.forEach(attr => {
                    if (attr.attribute_type_id === '5031') {
                        total_weight += parseFloat(attr.value) * qty
                    }
                });
            }

            this.form.total_weight += total_weight
            // No fusionar si el nombre PDF difiere (mismo producto genérico, descripciones distintas).
            let exist = this.form.items.find((item) =>
                item.id == it.id && (item.name_product_pdf || '').trim() === name_product_pdf
            );
            let attributes = null
            if (exist) {
                exist.quantity = (it.lots_enabled || it.series_enabled)? form.quantity : exist.quantity + form.quantity;

                if (it.lots_enabled) {
                    Object.assign(exist, {
                        IdLoteSelected: it.IdLoteSelected,
                        unit_price: it.unit_price,
                        total: it.total
                    });
                } else if (it.series_enabled) {
                    Object.assign(exist, {
                        lots: it.lots,
                        unit_price: it.unit_price,
                        total: it.total
                    });
                }
                return;
            }
            let lot_group = null;
            // if (it.IdLoteSelected) {
            //     lot_group = it.lots_group.find(l => l.id == it.IdLoteSelected);
            // }
            this.form.items.push({
                attributes: attributes,
                description: it.description,
                internal_id: it.internal_id,
                quantity: form.quantity,
                item_id: it.id,
                unit_type_id: it.unit_type_id,
                id: it.id,
                IdLoteSelected: it.IdLoteSelected || '',
                lot_group: lot_group || null,
                lots: it.lots || null,
                unit_price: it.unit_price,
                total: it.total,
                weight: it.weight || 0,
                name_product_pdf: name_product_pdf,
            });

            if (this.config.enable_weight_in_dispatches) {
                this.form.total_weight += (it.weight ? it.weight  : 0);
            }

        },
        keyupCustomer() {
            if (this.input_person.number) {
                if (!isNaN(parseInt(this.input_person.number))) {
                    switch (this.input_person.number.length) {
                        case 8:
                            this.input_person.identity_document_type_id = '1'
                            this.showDialogNewPerson = true
                            break;
                        case 11:
                            this.input_person.identity_document_type_id = '6'
                            this.showDialogNewPerson = true
                            break;
                        default:
                            this.input_person.identity_document_type_id = '6'
                            this.showDialogNewPerson = true
                            break;
                    }
                }
            }
        },
        decrementValueAttr(form) {
            let it = form
            let attrib = it.attributes
            let qty = parseFloat(it.quantity)
            this.form.packages_number -= qty
            let total_weight = 0
            if (attrib) {
                for (const [key, value] of Object.entries(attrib)) {
                    if (key === 'attributes' && value !== null) {
                        let attr = JSON.parse(value)
                        if (attr !== null) {
                            attr.forEach(attr => {
                                if (attr.attribute_type_id === '5032') {
                                    total_weight -= parseFloat(attr.value) * qty
                                }
                            });
                        }
                    }
                }
            }
            this.form.total_weight += total_weight
        },
        incrementValueAttr(form) {
            let qty = parseFloat(form.quantity)
            let it = form.item
            let attrib = it.attributes
            this.form.packages_number += qty
            let total_weight = 0
            if (attrib) {
                for (const [key, value] of Object.entries(attrib)) {
                    if (key === 'attributes' && value !== null) {
                        let attr = JSON.parse(value)
                        if (attr !== null) {
                            attr.forEach(attr => {
                                if (attr.attribute_type_id === '5032') {
                                    total_weight += parseFloat(attr.value) * qty
                                }
                            });
                        }
                    }
                }
            }
            this.form.total_weight += total_weight
        },
        clickRemoveItem(index) {
            this.decrementValueAttr(this.form.items[index])
            this.form.items.splice(index, 1);
            this.calculatePackagesFromItems();
        },
        async submit() {
            if (this.loading_submit) return;
            if (this.form.establishment_id && !this.series.length) {
                this.$message.error('Configure una serie de Orden de entrega en Sucursales y Series para la sucursal seleccionada.')
                return
            }
            if (this.config.affect_all_documents) {
                this.form.terms_condition = this.config.terms_condition_sale;
            }
            if (this.$refs.customFieldsRenderer) {
                const validation = this.$refs.customFieldsRenderer.validateRequiredFields()
                if (!validation.valid) {
                    this.$message.error('Campos personalizados incompletos: ' + validation.errors.join(', '))
                    return false
                }
            }
            if (this.form.transport_mode_type_id === '02') {
                this.form.dispatcher_id = null;
                this.form.dispatcher = null;
                if (this.selectedDrivers.length > 0) {
                    this.form.driver_id = _.head(this.selectedDrivers).id;
                }
                if (this.selectedTransports.length > 0) {
                    this.form.transport_id = _.head(this.selectedTransports).id;

                }


                if (!this.form.driver_id) {
                    return this.$message.error('El conductor es requerido')
                }
                if (!this.form.transport_id) {
                    return this.$message.error('El vehículo es requerido')
                }
                this.form.driver = _.find(this.drivers, { 'id': this.form.driver_id });
                this.form.transport = _.find(this.transports, { 'id': this.form.transport_id });
                if (this.form.driver.identity_document_type_id === '' || _.isNull(this.form.driver.identity_document_type_id)) {
                    return this.$message.error('El tipo de documento del conductor es requerido')
                }
                if (this.form.driver.number === '' || _.isNull(this.form.driver.number)) {
                    return this.$message.error('El número del conductor es requerido')
                }
                if (this.form.driver.name === '' || _.isNull(this.form.driver.name)) {
                    return this.$message.error('El nombre del conductor es requerido')
                }
                if (this.form.driver.license === '' || _.isNull(this.form.driver.license)) {
                    return this.$message.error('La licencia del conductor es requerido')
                }

                if (this.selectedDrivers.length > 1) {
                    this.form.secondary_drivers = this.selectedDrivers.slice(1);
                }
                if (this.selectedTransports.length > 1) {
                    this.form.secondary_transports = this.selectedTransports.slice(1);
                }

            }
            if (this.form.transport_mode_type_id === '01') {
                this.form.driver_id = null;
                this.form.driver = null;
                this.form.selectedDrivers = null;
                this.form.selectedTransports = null;
                if (!this.form.dispatcher_id) {
                    return this.$message.error('El transportista es requerido')
                }
                let v = _.find(this.dispatchers, { 'id': this.form.dispatcher_id })
                this.form.dispatcher.identity_document_type_id = v.identity_document_type_id;
                this.form.dispatcher.number = v.number;
                this.form.dispatcher.name = v.name;
                this.form.dispatcher.number_mtc = v.number_mtc;

                if (this.form.dispatcher.identity_document_type_id !== '6') {
                    return this.$message.error('El transportista debe tener RIF')
                }
                if (this.form.dispatcher.number === '' || _.isNull(this.form.dispatcher.number)) {
                    return this.$message.error('El número del transportista es requerido')
                }
                if (this.form.dispatcher.name === '' || _.isNull(this.form.dispatcher.name)) {
                    return this.$message.error('El nombre del transportista es requerido')
                }

                if(this.form.has_transport_driver_01){
                    if (this.selectedDrivers.length > 0) {
                        this.form.driver_id = _.head(this.selectedDrivers).id;
                    }
                    if (this.selectedTransports.length > 0) {
                        this.form.transport_id = _.head(this.selectedTransports).id;
                    }
                    if (!this.form.driver_id) {
                        return this.$message.error('El conductor es requerido')
                    }
                    if (!this.form.transport_id) {
                        return this.$message.error('El vehículo es requerido')
                    }
                    this.form.driver = _.find(this.drivers, { 'id': this.form.driver_id });
                    this.form.transport = _.find(this.transports, { 'id': this.form.transport_id });

                    if (this.form.driver.identity_document_type_id === '' || _.isNull(this.form.driver.identity_document_type_id)) {
                        return this.$message.error('El tipo de documento del conductor es requerido')
                    }
                    if (this.form.driver.number === '' || _.isNull(this.form.driver.number)) {
                        return this.$message.error('El número del conductor es requerido')
                    }
                    if (this.form.driver.name === '' || _.isNull(this.form.driver.name)) {
                        return this.$message.error('El nombre del conductor es requerido')
                    }
                    if (this.form.driver.license === '' || _.isNull(this.form.driver.license)) {
                        return this.$message.error('La licencia del conductor es requerido')
                    }

                    if (this.selectedDrivers.length > 1) {
                        this.form.secondary_drivers = this.selectedDrivers.slice(1);
                    }
                    if (this.selectedTransports.length > 1) {
                        this.form.secondary_transports = this.selectedTransports.slice(1);
                    }
                }

            }

            if(this.showBuyer){
                if(!this.form.buyer_id){
                    return this.$message.error('El comprador es requerido')
                }

                let buyer = _.find(this.buyers, { 'id': this.form.buyer_id });
                this.form.buyer = buyer
            }
            const validateQuantity = await this.verifyQuantityItems()
            if (!validateQuantity.validate) {
                return this.$message.error('Los productos no pueden tener cantidad 0.')
            }

            if (this.loadingDeliveryAddresses) return this.$message.error('Espere a que se carguen los puntos de llegada.');
            if (!this.delivery_addresses.some(row => this.form.delivery_address_id !== null && String(row.id) === String(this.form.delivery_address_id))) {
                this.$set(this.errors, 'delivery_address_id', ['Seleccione un punto de llegada disponible.']);
                return this.$message.error('Seleccione un punto de llegada disponible.');
            }
            this.form.origin = this.origin_addresses.find(row => String(row.id) === String(this.form.origin_address_id));
            this.form.delivery = this.delivery_addresses.find(row => String(row.id) === String(this.form.delivery_address_id));
            if (!(Number(this.form.total_weight)>0)) return this.$message.error('Indique un peso total mayor que cero.');
            this.form.total_weight = _.round(this.form.total_weight, 2);
            // this.form.origin = this.origin;

            // if (this.form.origin.location_id.length !== 3 || this.form.delivery.location_id.length !== 3) {
            //     return this.$message.error('El campo ubigeo es obligatorio')
            // }
            this.loading_submit = true;
            this.$http.post(`/${this.resource}`, this.form).then(response => {
                if (response.data.success) {
                    this.initForm();
                    this.recordId = response.data.data.id
                    this.showDialogFinish = true
                } else {
                    this.$message.error(response.data.message);
                }
            }).catch(error => {
                this.loading_submit = false;

                // ######## INICIO NUMERACIÓN FISCAL VENEZUELA ########
                const data = error.response && error.response.data;
                this.errors = (data && data.errors) || (error.response && error.response.status === 422 && data) || {};
                const firstError = Object.values(this.errors).find(messages => Array.isArray(messages) && messages.length);
                this.$message.error((data && data.message) || (firstError && firstError[0]) || 'No se pudo registrar la orden. Puede reintentar la misma operación.');
                // ######## FIN NUMERACIÓN FISCAL VENEZUELA ########
            }).then(() => {
                this.setDefaultCustomer();
                this.loading_submit = false;
            });
        },
        close() {
            location.href = '/dispatches';
        },
        verifyQuantityItems() {
            let validate = true
            let v = 0;
            this.form.items.forEach((element) => {
                v = parseFloat(element.quantity);
                if (isNaN(v)) {
                    validate = false
                } else if (v < this.min_qty) {
                    validate = false
                }
            })
            return { validate }
        },
        focusDescription() {
            this.$refs.selectItem.$el.getElementsByTagName('input')[0].focus()
        },
        initInputPerson() {
            this.input_person = {
                number: null,
                identity_document_type_id: null
            }
        },
        async successDriver(id) {
            this.form.driver_id = id;
            await this.$http.get(`/drivers/get_options`)
                .then(response => {
                    this.drivers = response.data;
                });
        },
        async successDispatcher(id) {
            this.form.dispatcher_id = id;
            await this.$http.get(`/dispatchers/get_options`)
                .then(response => {
                    this.dispatchers = response.data;
                });
        },
        async successTransport(id) {
            this.form.transport_id = id;
            await this.$http.get(`/transports/get_options`)
                .then(response => {
                    this.transports = response.data;
                });
        },
        async successOriginAddress(id) {
            this.form.origin_address_id = id;
            await this.getOriginAddresses(this.form.establishment_id);
        },
        async successDeliveryAddress(id) {
            this.form.delivery_address_id = id;
            await this.getDeliveryAddresses(this.form.customer_id);
        },
        async getOriginAddresses(establishment_id) {
            await this.$http.get(`/${this.resource}/get_origin_addresses/${establishment_id}`)
                .then(response => {
                    this.origin_addresses = response.data;
                });
        },
        async getDeliveryAddresses() {
            await this.loadDeliveryAddresses();
        },
        async getAddressesOtherEstablishment() {
            await this.loadDeliveryAddresses();
        },
        async loadDeliveryAddresses() {
            const request = ++this.deliveryAddressesRequest;
            const selected = this.form.delivery_address_id;
            const ownTransfer = this.form.transfer_reason_type_id === '04';
            const url = ownTransfer
                ? (this.form.establishment_id ? `/${this.resource}/get_addresses_other_establishments/${this.form.establishment_id}` : null)
                : (this.form.customer_id ? `/${this.resource}/get_delivery_addresses/${this.form.customer_id}` : null);
            this.delivery_addresses = [];
            this.form.delivery_address_id = null;
            this.form.delivery = null;
            this.$delete(this.errors, 'delivery_address_id');
            this.loadingDeliveryAddresses = !!url;
            if (!url) return;
            try {
                const response = await this.$http.get(url);
                if (request !== this.deliveryAddressesRequest) return;
                this.delivery_addresses = response.data || [];
                const previous = this.delivery_addresses.find(row => selected !== null && selected !== undefined && String(row.id) === String(selected));
                this.form.delivery_address_id = previous ? previous.id : (this.delivery_addresses.length ? this.delivery_addresses[0].id : null);
            } catch (error) {
                if (request === this.deliveryAddressesRequest) this.$message.error('No se pudieron cargar los puntos de llegada. Vuelva a seleccionar el cliente o la sucursal.');
            } finally {
                if (request === this.deliveryAddressesRequest) this.loadingDeliveryAddresses = false;
            }
        },
        resolveOrderFormAddress(options, snapshot) {
            if (!snapshot || !Array.isArray(options)) return null;
            const snapshotId = snapshot.id;
            if (snapshotId !== null && snapshotId !== undefined) {
                const byId = options.find(row => String(row.id) === String(snapshotId));
                if (byId) return byId.id;
            }

            const address = String(snapshot.address || '').trim();
            if (!address) return null;
            const snapshotLocation = snapshot.location_id;
            const sameLocation = row => {
                if (snapshotLocation === null || snapshotLocation === undefined) return true;
                return JSON.stringify(row.location_id || null) === JSON.stringify(snapshotLocation);
            };
            const matches = options.filter(row => String(row.address || '').trim() === address && sameLocation(row));
            return matches.length === 1 ? matches[0].id : null;
        },
        addVehicle() {
            if (this.selectedTransport && !this.selectedTransports.includes(this.selectedTransport)) {
                this.selectedTransports.push(this.selectedTransport);
                this.selectedTransport = null;
            }
        },
        removeVehicle(index) {
            this.selectedTransports.splice(index, 1);
            this.form.transport_id = null;
        },
        addDriver() {
            if (this.selectedDriver && !this.selectedDrivers.includes(this.selectedDriver)) {
                this.selectedDrivers.push(this.selectedDriver);
                this.selectedDriver = null;
            }
        },
        removeDriver(index) {
            this.selectedDrivers.splice(index, 1);
            this.form.driver_id = null;
        },
        calculateTotal(isTotal) {
            if (isTotal) {
                this.price = this.total / this.quantity;
            } else {
                this.total = this.price * this.quantity;
            }
        },
        async clickSelectLots() {
            this.showDialogSelectLots = true
        },
        addRowSelectLot(lots) {
            this.lots = lots
            this.quantity = lots.length;
            this.calculateTotal(false)
        },
        calculatePackagesFromItems() {
            if (!this.form.items || this.form.items.length === 0) {
              return;
            }
            let totalPackages = 0;
            this.form.items.forEach(item => {
                const quantity = parseFloat(item.quantity || 0);
                totalPackages += quantity;
            });
            this.form.packages_number = totalPackages;
        },
        addBuyer(buyer) {
            this.form.buery_id = buyer.id;
            this.showDialogBuyerForm = false;
        },
        getBuyers() {
            this.$http.get(`/dispatch_persons/buyers`)
                .then(response => {
                    console.log(response.data);

                    this.buyers = response.data;
                });
        },
        openNewPersonDialog() {
            this.showDialogNewPerson = true
        },
    },
    watch: {
        showDialogNewPerson(newVal) {
            if (!newVal) {
                this.customerSearchTerm = ''
            }
        },
        'config.establishment.id': {
            handler: function(newVal, oldVal) {
                if (newVal && newVal !== oldVal) {
                    this.form.establishment_id = newVal;
                    this.changeEstablishment(newVal);
                }
            },
            deep: true
        }
    },
}
// ######## FIN SCRIPT GEOPOLITICO VENEZUELA
</script>

<!-- ######## FIN MIGRACIÓN MONEDA VENEZUELA ######## -->
