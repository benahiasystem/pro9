<!-- ######## INICIO MIGRACIÓN MONEDA VENEZUELA ######## -->
<template>
<div class="documents">
    <div class="page-header pe-0">
        <h2>
            <a href="/documents">
                <svg
                    xmlns="http://www.w3.org/2000/svg"
                    width="24"
                    height="24"
                    viewBox="0 0 24 24"
                    fill="none"
                    style="margin-top: -5px;"
                    stroke="currentColor"
                    stroke-width="2"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    class="feather feather-file-text"
                >
                    <path
                        d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"
                    ></path>
                    <polyline points="14 2 14 8 20 8"></polyline>
                    <line x1="16" y1="13" x2="8" y2="13"></line>
                    <line x1="16" y1="17" x2="8" y2="17"></line>
                    <polyline points="10 9 9 9 8 9"></polyline>
                </svg>
            </a>
        </h2>
        <ol class="breadcrumbs">
            <li class="active"><span>Listado de comprobantes</span></li>
            <!-- ########## INICIO CAMBIO QUITAR BOLETA -->
            <!-- <li><span class="text-muted">Facturas - Notas <small>(crédito y débito)</small> - Anulaciones</span></li> -->
            <!-- ######### FIN CAMBIO QUITAR BOLETA -->
        </ol>
        <div
            class="right-wrapper pull-right"
            v-if="typeUser != 'integrator'"
        >
            <span v-if="import_documents == true">
                <button
                    type="button"
                    class="btn btn-custom btn-sm  mt-2 me-2"
                    @click.prevent="clickImport()"
                >
                    <i class="fa fa-upload"></i> Importar Formato 1
                </button>
            </span>
            <span v-if="import_documents_second == true">
                <button
                    type="button"
                    class="btn btn-custom btn-sm  mt-2 me-2"
                    @click.prevent="clickImportSecond()"
                >
                    <i class="fa fa-upload"></i> Importar Formato 2
                </button>
            </span>
            <span v-if="document_import_excel">
                <button
                    type="button"
                    class="btn btn-custom btn-sm  mt-2 me-2"
                    @click.prevent="clickImportExcel"
                >
                    <i class="fa fa-upload"></i> Importar Formato
                </button>
            </span>
            <a
                :href="`/${resource}/create`"
                class="btn btn-custom btn-sm  mt-2 me-2"
                ><i class="fa fa-plus-circle"></i> Nuevo</a
            >
            <div class="btn-group flex-wrap dropdown">
                <button
                    type="button"
                    class="btn btn-custom btn-sm  mt-2 me-2 dropdown-toggle"
                    data-bs-toggle="dropdown"
                    aria-expanded="false"
                >
                    <i class="fa fa-money-bill-wave-alt"></i> Reporte de
                    Pagos <span class="caret"></span>
                </button>
                <!-- ########## INICIO CAMBIO SIN XML CDR SUNAT -->
                <!-- La operación local no ofrece validación CPE individual ni masiva. -->
                <!-- ######### FIN CAMBIO SIN XML CDR SUNAT -->

                <div
                    class="dropdown-menu"
                    role="menu"
                    x-placement="bottom-start"
                    style="position: absolute; will-change: transform; top: 0px; left: 0px; transform: translate3d(0px, 42px, 0px);"
                >
                    <a
                        class="dropdown-item text-1"
                        href="#"
                        @click.prevent="clickReportPayments()"
                        >Generar Reporte</a
                    >
                    <a
                        class="dropdown-item text-1"
                        href="#"
                        @click.prevent="clickDownloadReportPagos()"
                        >Descargar Excel</a
                    >
                </div>
            </div>
        </div>
    </div>
    <div class="card tab-content-default row-new mb-0 bg-transparent">
        <!--
        <div class="data-table-visible-columns">

            <el-dropdown :hide-on-click="false">
                <el-button type="primary">
                    Mostrar columnas<i class="el-icon-arrow-down el-icon--right"></i>
                </el-button>
                <el-dropdown-menu slot="dropdown">
                    <el-dropdown-item v-for="(column, index) in columns"
                                      :key="index">
                        <el-checkbox v-model="column.visible">{{ column.title }}</el-checkbox>
                    </el-dropdown-item>
                </el-dropdown-menu>
            </el-dropdown>
        </div>
        -->

        <div class="card-body card-body-invoice">
            <data-table :resource="resource">
                <div slot="showhide">
                    <el-dropdown :hide-on-click="false">
                        <el-button type="secondary">
                            Mostrar columnas<i
                                class="el-icon-arrow-down el-icon--right"
                            ></i>
                        </el-button>
                        <el-dropdown-menu slot="dropdown" style="min-width: 220px;">
                            <div style="max-height: 520px; overflow-y: auto;">
                                <el-dropdown-item divided disabled v-if=" customFieldColumns.length > 0 ">
                                    <strong>Campos personalizados</strong>
                                </el-dropdown-item>
                                <el-dropdown-item
                                    v-for="field in customFieldColumns"
                                    :key="`custom-field-${field.id}`"

                                >
                                    <el-checkbox
                                        @change="updateCustomFieldColumns()"
                                        v-model="field.visible"
                                        >{{ field.name }}</el-checkbox
                                    >
                                </el-dropdown-item>
                                <el-dropdown-item divided v-if=" customFieldColumns.length > 0 "></el-dropdown-item>
                                <el-dropdown-item disabled>
                                    <strong>Seleccionar columnas</strong>
                                </el-dropdown-item>
                                <el-dropdown-item v-for="col in tenantSelectableColumns" :key="col.key">
                                    <el-checkbox :disabled="col.key === 'total'" @change="getColumnsToShow(1)" v-model="columns[col.key].visible">{{ col.title }}</el-checkbox>
                                </el-dropdown-item>
                            </div>
                        </el-dropdown-menu>
                    </el-dropdown>
                </div>
                <tr slot="heading">
                    <template v-for="col in orderedColumns">
                        <th v-if="col.visible && col.key === 'fiscal_environment_type'" :key="col.key">Ambiente</th>
                        <th v-if="col.visible && col.key === 'date_of_issue'" :key="col.key" class="text-start" style="min-width: 95px;">Emisión</th>
                        <th v-if="col.visible && col.key === 'date_payment'" :key="col.key" class="text-center" style="min-width: 95px;">Fecha de pago</th>
                        <th v-if="col.visible && col.key === 'date_of_due'" :key="col.key" class="text-center">Fecha Vencimiento</th>
                        <th v-if="col.visible && col.key === 'customer'" :key="col.key">Cliente</th>
                        <th v-if="col.visible && col.key === 'document_type'" :key="col.key" class="document-column-compact document-column-type">Tipo de documento</th>
                        <th v-if="col.visible && col.key === 'number'" :key="col.key" class="document-column-compact document-column-number">Número</th>
                        <th v-if="col.visible && col.key === 'notes'" :key="col.key">Notas C/D</th>
                        <!-- ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES -->
                        <th v-if="col.visible && col.key === 'dispatch'" :key="col.key">Orden de entrega</th>
                        <!-- ######### FIN CAMBIO CATÁLOGOS DE NOMBRES -->
                        <th v-if="col.visible && col.key === 'sales_note'" :key="col.key">Nota de venta</th>
                        <th v-if="col.visible && col.key === 'order_note'" :key="col.key">Pedidos</th>
                        <th v-if="col.visible && col.key === 'send_it'" :key="col.key">Email Enviado</th>
                        <th v-if="col.visible && col.key === 'state_type'" :key="col.key" class="document-column-compact">Estado</th>
                        <!-- Campos personalizados: posición configurable vía columna virtual `personalized` (visibilidad la dicta cada field) -->
                        <template v-if="col.key === 'personalized'">
                            <template v-for="field in customFieldColumns">
                                <th v-if="field.visible" :key="`cf-head-${field.id}`" class="text-start" style="min-width: 120px;">{{ field.name }}</th>
                            </template>
                        </template>
                        <th v-if="col.visible && col.key === 'user_name'" :key="col.key">Usuario</th>
                        <th v-if="col.visible && col.key === 'source_module'" :key="col.key" class="text-center">Origen</th>
                        <th v-if="col.visible && col.key === 'exchange_rate_sale'" :key="col.key" class="text-end">T.C.</th>
                        <th v-if="col.visible && col.key === 'currency_type_id'" :key="col.key" class="text-center">Moneda</th>
                        <th v-if="col.visible && col.key === 'plate_numbers'" :key="col.key" class="text-center">Placa</th>
                        <th v-if="col.visible && col.key === 'total_exportation'" :key="col.key" class="text-end">T.Exportación</th>


                        <th v-if="col.visible && col.key === 'total_exonerated'" :key="col.key" class="text-end">Total exento</th>
                        <th v-if="col.visible && col.key === 'total_charge'" :key="col.key" class="text-end">{{ columns.total_charge.title }}</th>
                        <th v-if="col.visible && col.key === 'total_taxed'" :key="col.key" class="text-end">Base imponible</th>
                        <!-- ########## INICIO CAMBIO IGV A IVA -->
                        <!-- <th v-if="col.visible && col.key === 'total_igv'" :key="col.key" class="text-end">T.IVA</th> -->
                        <!-- ######### FIN CAMBIO IGV A IVA -->
                        <th v-if="col.visible && col.key === 'total'" :key="col.key" class="text-end">Total</th>
                        <th v-if="col.visible && col.key === 'balance'" :key="col.key" class="text-end">Saldo</th>
                        <th v-if="col.visible && col.key === 'purchase_order'" :key="col.key" class="text-center" style="min-width: 95px;">Orden de compra</th>
                        <th v-if="col.visible && col.key === 'actions' && typeUser != 'integrator'" :key="col.key" class="text-end"></th>
                    </template>
                </tr>
                <tr
                    slot-scope="{ index, row }"
                    :class="{
                        'anulate_color': row.state_type_id === '11',
                        'text-warning': row.state_type_id === '13',
                        'border-light': row.state_type_id === '01',
                        'border-left border-info': row.state_type_id === '03',
                        'border-left border-success': row.state_type_id === '05',
                        'border-left border-secondary': row.state_type_id === '07',
                        'border-left border-dark': row.state_type_id === '09',
                        'border-left border-danger': row.state_type_id === '11',
                        'border-left border-warning': row.state_type_id === '13'
                    }"
                >
                    <template v-for="col in orderedColumns">
                        <td v-if="col.visible && col.key === 'fiscal_environment_type'" :key="col.key">{{ row.fiscal_environment_description }}</td>
                        <td v-if="col.visible && col.key === 'date_of_issue'" :key="col.key" class="text-start">
                            {{ formatDateLong(row.date_of_issue) }}
                        </td>
                        <td v-if="col.visible && col.key === 'date_payment'" :key="col.key" class="text-center">{{ row.date_of_payment | toDate }}</td>
                        <td v-if="col.visible && col.key === 'date_of_due'" :key="col.key" class="text-center" :class="{ 'text-danger': hasOpenBalance(row) && isDateWarning(row.date_of_due) }">{{ row.date_of_due | toDate }}</td>
                        <td v-if="col.visible && col.key === 'customer'" :key="col.key">
                            <feSpecularLighting
                                role="button"
                                tabindex="0"
                                @keyup.enter.prevent="clickDetail(row)"
                            >{{ row.customer_name }}</feSpecularLighting>
                            <br /><small class="text-muted"><template v-if="row.customer_identity_document_type_description">{{ row.customer_identity_document_type_description }}: </template>{{ row.customer_number }}</small>
                        </td>
                        <td v-if="col.visible && col.key === 'document_type'" :key="col.key" class="document-column-compact document-column-type">{{ row.document_type_description }}<template v-if="row.special_tax_regime_description"><br><small>{{ row.special_tax_regime_description }}</small></template><template v-if="row.is_third_party_invoice"><br><small>Venta por cuenta de terceros</small><br><small>{{ row.third_party.rif }} · {{ row.third_party.name }}</small></template></td>
                        <td v-if="col.visible && col.key === 'number'" :key="col.key" class="document-column-compact document-column-number">
                            <span class="badge" :class="{ 'bg-invoices': row.document_type_id === '01', 'bg-credit-notes': row.document_type_id === '07', 'bg-debit-notes': row.document_type_id === '08' }" style="font-size: 11px; cursor: pointer;" @click="clickDetail(row)">
                                <svg data-v-e4dd5c75="" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-list-details" style="margin-top: -4px;"><path data-v-e4dd5c75="" stroke="none" d="M0 0h24v24H0z" fill="none"></path><path data-v-e4dd5c75="" d="M13 5h8"></path><path data-v-e4dd5c75="" d="M13 9h5"></path><path data-v-e4dd5c75="" d="M13 15h8"></path><path data-v-e4dd5c75="" d="M13 19h5"></path><path data-v-e4dd5c75="" d="M3 5a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v4a1 1 0 0 1 -1 1h-4a1 1 0 0 1 -1 -1l0 -4"></path><path data-v-e4dd5c75="" d="M3 15a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v4a1 1 0 0 1 -1 1h-4a1 1 0 0 1 -1 -1l0 -4"></path></svg>
                                {{ row.number }}
                            </span>
                        </td>
                        <td v-if="col.visible && col.key === 'notes'" :key="col.key">
                            <template v-for="(note, i) in row.notes">
                                <label :key="i" class="d-block">{{ note.note_type_description }}: {{ note.description }}</label>
                            </template>
                        </td>
                        <td v-if="col.visible && col.key === 'dispatch'" :key="col.key">
                            <template v-for="(dispatch, i) in row.dispatches">
                                <label :key="i" class="d-block">{{ dispatch.description }}</label>
                            </template>
                        </td>
                        <td v-if="col.visible && col.key === 'sales_note'" :key="col.key">
                            <template v-for="(salesNote, i) in row.sales_note">
                                <label :key="i" class="d-block">{{ salesNote.number_full }} ({{ salesNote.state_type_description }})</label>
                            </template>
                        </td>
                        <td v-if="col.visible && col.key === 'order_note'" :key="col.key">
                            <template v-if="row.order_note && row.order_note.identifier">{{ row.order_note.identifier }}</template>
                        </td>
                        <td v-if="col.visible && col.key === 'send_it'" :key="col.key">
                            <span class="badge" :class="{ 'text-muted': row.email_send_it === false, 'text-success': row.email_send_it === true }">
                                <i class="fas fa-lg" :class="{ 'fa-minus': row.email_send_it === false, 'fa-check': row.email_send_it === true }"></i>
                            </span>
                        </td>
                        <td v-if="col.visible && col.key === 'state_type'" :key="col.key" class="document-column-compact">
                            <el-popover placement="top" trigger="hover">
                                <div>N° de control: {{ documentStatus(row).controlNumber }}</div>
                                <!-- ######## INICIO CONFLICTO NUMERACION NC HKA ######## -->
                                <div v-if="documentStatus(row).numberingConflict" class="document-status-reason">{{ row.fiscal_emission.diagnostic }}</div>
                                <div v-else-if="documentStatus(row).rejected" class="document-status-reason">Motivo de rechazo: {{ documentStatus(row).rejectionReason }}</div>
                                <!-- ######## FIN CONFLICTO NUMERACION NC HKA ######## -->
                                <div v-else>Estado: {{ documentStatus(row).label }}</div>
                                <span slot="reference" class="badge" :class="documentStatus(row).badgeClass" tabindex="0">{{ documentStatus(row).label }}</span>
                            </el-popover>
                            <a v-if="row.state_type_id === '13' && !(row.fiscal_emission && row.fiscal_emission.annulment && row.fiscal_emission.annulment.status)" href="voided" class="small"><br />Ir a anulaciones</a>
                            <a v-else-if="row.state_type_id === '13'" href="#" @click.prevent="clickOptions(row.id)" class="small"><br />Ver anulación</a>
                        </td>
                        <!-- Campos personalizados: posición configurable vía columna virtual `personalized` (visibilidad la dicta cada field) -->
                        <template v-if="col.key === 'personalized'">
                            <template v-for="field in customFieldColumns">
                                <td v-if="field.visible" :key="`cf-data-${field.id}`" class="text-start" @click.stop>
                                    <template v-if="isEditableCustomField(field)">
                                        <template v-if="field.type === 'text'"><el-input v-model="row.custom_fields_data[field.slug]" @blur="saveCustomFieldValue(row, field)" size="small" :placeholder="field.name"></el-input></template>
                                        <template v-else-if="field.type === 'number'"><el-input v-model.number="row.custom_fields_data[field.slug]" type="number" @blur="saveCustomFieldValue(row, field)" size="small" :placeholder="field.name"></el-input></template>
                                        <template v-else-if="field.type === 'textarea'"><el-input v-model="row.custom_fields_data[field.slug]" type="textarea" :rows="2" @blur="saveCustomFieldValue(row, field)" size="small" :placeholder="field.name"></el-input></template>
                                        <template v-else-if="field.type === 'select'">
                                            <el-select v-model="row.custom_fields_data[field.slug]" @change="saveCustomFieldValue(row, field)" size="small" clearable :placeholder="field.name">
                                                <el-option v-for="option in normalizeOptions(field.options)" :key="option" :label="option" :value="option"></el-option>
                                            </el-select>
                                        </template>
                                        <template v-else-if="field.type === 'checkbox'">
                                            <el-checkbox-group v-model="row.custom_fields_data[field.slug]" @change="saveCustomFieldValue(row, field)">
                                                <el-checkbox v-for="option in normalizeOptions(field.options)" :key="option" :label="option" :value="option">{{ option }}</el-checkbox>
                                            </el-checkbox-group>
                                        </template>
                                        <template v-else-if="field.type === 'date'"><el-date-picker v-model="row.custom_fields_data[field.slug]" type="date" format="yyyy-MM-dd" value-format="yyyy-MM-dd" @change="saveCustomFieldValue(row, field)" size="small" :placeholder="field.name"></el-date-picker></template>
                                        <template v-else>{{ formatCustomFieldValue(row.custom_fields_data[field.slug]) }}</template>
                                    </template>
                                    <template v-else>{{ formatCustomFieldValue(row.custom_fields_data[field.slug]) }}</template>
                                </td>
                            </template>
                        </template>
                        <td v-if="col.visible && col.key === 'user_name'" :key="col.key">{{ row.user_name }}<br /><small v-text="row.user_email"></small></td>
                        <td v-if="col.visible && col.key === 'source_module'" :key="col.key" class="text-center">{{ row.source_module_description }}</td>
                        <td v-if="col.visible && col.key === 'exchange_rate_sale'" :key="col.key">{{ row.exchange_rate_sale }}</td>
                        <td v-if="col.visible && col.key === 'currency_type_id'" :key="col.key" class="text-center">{{ row.currency_type_id }}</td>
                        <td v-if="col.visible && col.key === 'plate_numbers'" :key="col.key" class="text-center">
                            <span v-for="(item, i) in row.plate_numbers" :key="i">{{ item.description }} <br /></span>
                        </td>
                        <td v-if="col.visible && col.key === 'total_exportation'" :key="col.key" class="text-end">{{ row.currency_type_symbol }} {{ formatDecimal(row.total_exportation) }}</td>


                        <td v-if="col.visible && col.key === 'total_exonerated'" :key="col.key" class="text-end">{{ row.currency_type_symbol }} {{ formatDecimal(row.total_exonerated) }}</td>
                        <td v-if="col.visible && col.key === 'total_charge'" :key="col.key" class="text-end">{{ row.currency_type_symbol }} {{ formatDecimal(row.total_charge) }}</td>
                        <td v-if="col.visible && col.key === 'total_taxed'" :key="col.key" class="text-end">{{ row.currency_type_symbol }} {{ displayUnitPrice(row, 'total_taxed', { group: ',' }) }}</td>
                        <!-- <td v-if="col.visible && col.key === 'total_igv'" :key="col.key" class="text-end">{{ row.currency_type_symbol }} {{ formatDecimal(row.total_igv) }}</td> -->
                        <!-- ########## INICIO CAMBIO IGV A IVA -->
                        <td v-if="col.visible && col.key === 'total'" :key="col.key" class="text-end">{{ row.currency_type_symbol }} {{ formatDecimal(row.total) }} <template v-if="columns.total_igv && columns.total_igv.visible"><br> <small class="text-muted">IVA {{ row.currency_type_symbol }} {{ displayUnitPrice(row, 'total_igv', { group: ',' }) }}</small></template></td>
                        <!-- ######### FIN CAMBIO IGV A IVA -->
                        <td v-if="col.visible && col.key === 'balance'" :key="col.key" class="text-end" :class="{ 'text-warning': hasOpenBalance(row), 'text-success': !hasOpenBalance(row) && row.balance == 0 }">{{ row.currency_type_symbol }} {{ formatDecimal(row.balance) }}
                            <template v-if="row.credit_settlement">
                                <small v-if="row.credit_settlement.refund_pending !== '0.00'" class="d-block">A favor · devolución pendiente {{ row.currency_type_symbol }} {{ formatDecimal(row.credit_settlement.refund_pending) }}</small>
                                <small v-if="row.credit_settlement.refund_recorded !== '0.00'" class="d-block">Devolución registrada {{ row.currency_type_symbol }} {{ formatDecimal(row.credit_settlement.refund_recorded) }}</small>
                            </template>
                        </td>
                        <td v-if="col.visible && col.key === 'purchase_order'" :key="col.key">{{ row.purchase_order }}</td>
                        <td v-if="col.visible && col.key === 'actions' && typeUser != 'integrator'" :key="col.key" class="text-end" @click.stop>
                        <el-dropdown trigger="click" size="small">
                            <el-button class="btn-dropdown">
                                <i class="fas fa-ellipsis-v"></i>
                                <i class="fas fa-ellipsis-h" style="display: none;"></i>
                            </el-button>
                            <el-dropdown-menu slot="dropdown">
                              <!-- ######## INICIO ENVIO HKA DESDE ACCIONES DEL LISTADO ######## -->
                              <el-dropdown-item v-if="row.fiscal_emission && (row.fiscal_emission.show_send || row.fiscal_emission.can_send)"
                                                :disabled="sendingDocumentId !== null || !row.fiscal_emission.can_send"
                                                @click.native="clickSendDocument(row.id)">
                                <i class="el-icon-upload2 me-2"></i>Enviar comprobante
                              </el-dropdown-item>
                              <!-- ######## FIN ENVIO HKA DESDE ACCIONES DEL LISTADO ######## -->
                              <el-dropdown-item @click.native="clickDetail(row)">
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-eye me-2"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M10 12a2 2 0 1 0 4 0a2 2 0 0 0 -4 0" /><path d="M21 12c-2.4 4 -5.4 6 -9 6c-3.6 0 -6.6 -2 -9 -6c2.4 -4 5.4 -6 9 -6c3.6 0 6.6 2 9 6" /></svg>
                                Ver detalle
                              </el-dropdown-item>

                              <el-dropdown-item divided />
                              <!-- La descarga PDF móvil permanece en el menú de la fila. -->
                              <!-- ########## INICIO CAMBIO SIN XML CDR SUNAT -->
                              <!-- El menú móvil tampoco ofrece XML ni CDR. -->
                              <!-- ######### FIN CAMBIO SIN XML CDR SUNAT -->

                              <el-dropdown-item
                                v-if="row.has_pdf"
                                class="mobile-item-only"
                                @click.native="clickDownload(row.download_pdf)"
                              >
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-file-type-pdf me-2"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M14 3v4a1 1 0 0 0 1 1h4" /><path d="M5 12v-7a2 2 0 0 1 2 -2h7l5 5v4" /><path d="M5 18h1.5a1.5 1.5 0 0 0 0 -3h-1.5v6" /><path d="M17 18h2" /><path d="M20 15h-3v6" /><path d="M11 15v6h1a2 2 0 0 0 2 -2v-2a2 2 0 0 0 -2 -2h-1z" /></svg>
                                Descargar PDF
                              </el-dropdown-item>


                              <el-dropdown-item
                                v-if="configuration.permission_to_edit_cpe && row.state_type_id === '01' && userPermissionEditCpe && row.can_edit"
                                @click.native="go(`/documents/${row.id}/edit`)"
                              >
                                  <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-edit me-2"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M7 7h-1a2 2 0 0 0 -2 2v9a2 2 0 0 0 2 2h9a2 2 0 0 0 2 -2v-1" /><path d="M20.385 6.585a2.1 2.1 0 0 0 -2.97 -2.97l-8.415 8.385v3h3l8.385 -8.415z" /><path d="M16 5l3 3" /></svg>
                                  Editar
                              </el-dropdown-item>

                              <el-dropdown-item
                                v-else-if="row.state_type_id === '01' && userId == row.user_id && row.can_edit"
                                @click.native="go(`/documents/${row.id}/edit`)"
                              >
                                  <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-edit me-2"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M7 7h-1a2 2 0 0 0 -2 2v9a2 2 0 0 0 2 2h9a2 2 0 0 0 2 -2v-1" /><path d="M20.385 6.585a2.1 2.1 0 0 0 -2.97 -2.97l-8.415 8.385v3h3l8.385 -8.415z" /><path d="M16 5l3 3" /></svg>
                                  Editar
                              </el-dropdown-item>

                              <!-- ########## INICIO CAMBIO SIN XML CDR SUNAT -->
                              <!-- El reenvío fiscal no se ofrece en operación local. -->
                              <!-- ######### FIN CAMBIO SIN XML CDR SUNAT -->

                              <el-dropdown-item
                                v-if="row.btn_recreate_document"
                                @click.native="clickReStore(row.id)"
                              >
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-refresh-cw me-2"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M20 11a8.1 8.1 0 0 0 -15.5 -2m-.5 -4v4h4" /><path d="M4 13a8.1 8.1 0 0 0 15.5 2m.5 4v-4h-4" /></svg>
                                Volver a recrear
                              </el-dropdown-item>

                              <el-dropdown-item
                                v-if="row.btn_change_to_registered_status"
                                @click.native="clickChangeToRegisteredStatus(row.id)"
                              >
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-check-circle me-2"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M9 12l2 2l4 -4" /><circle cx="12" cy="12" r="9" /></svg>
                                Cambiar a estado registrado
                              </el-dropdown-item>

                              <el-dropdown-item
                                  divided
                                  v-if="
                                      row.btn_change_to_registered_status ||
                                      row.btn_recreate_document ||
                                      (
                                          configuration.permission_to_edit_cpe &&
                                          row.state_type_id === '01' &&
                                          userPermissionEditCpe &&
                                          row.can_edit
                                      ) ||
                                      (
                                          row.state_type_id === '01' &&
                                          userId == row.user_id &&
                                          row.can_edit
                                      )
                                  "
                              ></el-dropdown-item>
                              <el-dropdown-item
                                v-if="row.btn_note"
                                @click.native="go(`/${resource}/note/${row.id}`)"
                              >
                                  <svg xmlns="http://www.w3.org/2000/svg" class="me-2" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><path d="M5 4v17l2 -2l2 2l2 -2l2 2l2 -2l2 2l2 -2v-17z"></path><path d="M14 8h-4"></path><path d="M14 12h-4"></path><path d="M14 16h-4"></path></svg>
                                  Nota de crédito / débito
                              </el-dropdown-item>
                              <el-dropdown-item
                                v-if="row.btn_guide"
                                @click.native="go(`/dispatches/create_new/document/${row.id}`)"
                              >
                                  <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-truck me-2">
                                    <path stroke="none" d="M0 0h24v24H0z" fill="none"></path>
                                    <path d="M7 17m-2 0a2 2 0 1 0 4 0a2 2 0 1 0 -4 0"></path>
                                    <path d="M17 17m-2 0a2 2 0 1 0 4 0a2 2 0 1 0 -4 0"></path>
                                    <path d="M5 17h-2v-11a1 1 0 0 1 1 -1h9v12m-4 0h6m4 0h2v-6h-8m0 -5h5l3 5"></path>
                                  </svg>
                                  Orden de entrega
                              </el-dropdown-item>

                              <!-- ########## INICIO SIN DETRACCIONES E ISC -->
                              <!-- ######### FIN SIN DETRACCIONES E ISC -->

                              <!-- ######## INICIO ACCESO DIRECTO DEVOLUCIONES NC ######## -->
                              <el-dropdown-item v-if="row.btn_note_operations" @click.native="clickNoteOperations(row.id)">Devoluciones y ajustes de NC</el-dropdown-item>
                              <el-dropdown-item v-if="row.can_register_free_form_control && row.document_type_id !== '01'" @click.native="$refs.freeFormControl.open(row.id)">Registrar control impreso</el-dropdown-item>
                              <!-- ######## FIN ACCESO DIRECTO DEVOLUCIONES NC ######## -->
                              <el-dropdown-item
                                divided
                                v-if="row.btn_note || row.btn_guide"
                              />

                              <el-dropdown-item
                                v-if="row.document_type_id !== '07'"
                                @click.native="clickPayment(row.id)"
                              >
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-cash me-2"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M7 15h-3a1 1 0 0 1 -1 -1v-8a1 1 0 0 1 1 -1h12a1 1 0 0 1 1 1v3" /><path d="M7 9m0 1a1 1 0 0 1 1 -1h12a1 1 0 0 1 1 1v8a1 1 0 0 1 -1 1h-12a1 1 0 0 1 -1 -1z" /><path d="M12 14a2 2 0 1 0 4 0a2 2 0 0 0 -4 0" /></svg>
                                Pagos
                              </el-dropdown-item>

                              <el-dropdown-item
                                v-if="row.btn_retention"
                                @click.native="clickRetention(row.id)"
                              >
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-file-text me-2"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><path d="M14 3v4a1 1 0 0 0 1 1h4"></path><path d="M17 21h-10a2 2 0 0 1 -2 -2v-14a2 2 0 0 1 2 -2h7l5 5v11a2 2 0 0 1 -2 2z"></path><line x1="9" y1="9" x2="10" y2="9"></line><line x1="9" y1="13" x2="15" y2="13"></line><line x1="9" y1="17" x2="15" y2="17"></line></svg>
                                {{ row.can_register_free_form_control ? 'Control impreso y retenciones' : 'Retención' }}
                              </el-dropdown-item>

                              <el-dropdown-item divided />

                              <el-dropdown-item
                                @click.native="clickOptions(row.id)"
                              >
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-settings me-2"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M10.325 4.317c.426 -1.756 2.924 -1.756 3.35 0a1.724 1.724 0 0 0 2.573 1.066c1.543 -.94 3.31 .826 2.37 2.37a1.724 1.724 0 0 0 1.065 2.572c1.756 .426 1.756 2.924 0 3.35a1.724 1.724 0 0 0 -1.066 2.573c.94 1.543 -.826 3.31 -2.37 2.37a1.724 1.724 0 0 0 -2.572 1.065c-.426 1.756 -2.924 1.756 -3.35 0a1.724 1.724 0 0 0 -2.573 -1.066c-1.543 .94 -3.31 -.826 -2.37 -2.37a1.724 1.724 0 0 0 -1.065 -2.572c-1.756 -.426 -1.756 -2.924 0 -3.35a1.724 1.724 0 0 0 1.066 -2.573c-.94 -1.543 .826 -3.31 2.37 -2.37c1 .608 2.296 .07 2.572 -1.065z" /><path d="M9 12a3 3 0 1 0 6 0a3 3 0 0 0 -6 0" /></svg>
                                Opciones
                              </el-dropdown-item>

                              <el-dropdown-item
                                @click.native="clickPaymentLink(row.id)"
                              >
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-link me-2"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M9 15l6 -6" /><path d="M11 6l.463 -.536a5 5 0 0 1 7.071 7.072l-.534 .464" /><path d="M13 18l-.397 .534a5.068 5.068 0 0 1 -7.127 0a4.972 4.972 0 0 1 0 -7.071l.524 -.463" /></svg>
                                Link de pago
                              </el-dropdown-item>

                              <!-- ######## INICIO ANULACION DIRECTA DESDE LISTADO ######## -->
                              <el-dropdown-item v-if="row.fiscal_emission && row.fiscal_emission.annulment && row.fiscal_emission.annulment.available" @click.native="clickNoteAnnulment(row.id)" class="text-danger">Anular</el-dropdown-item>
                              <!-- ######## FIN ANULACION DIRECTA DESDE LISTADO ######## -->
                              <el-dropdown-item
                                v-if="row.btn_voided"
                                @click.native="clickVoided(row.id)"
                                class="text-danger option-delete"
                              >
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-x-circle me-2"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><circle cx="12" cy="12" r="9" /><line x1="15" y1="9" x2="9" y2="15" /><line x1="9" y1="9" x2="15" y2="15" /></svg>
                                Anular
                              </el-dropdown-item>

                              <el-dropdown-item
                                v-if="row.btn_delete_doc_type_03"
                                @click.native="clickDeleteDocument(row.id)"
                                class="text-danger option-delete"
                              >
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-trash me-2"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><line x1="4" y1="7" x2="20" y2="7" /><line x1="10" y1="11" x2="10" y2="17" /><line x1="14" y1="11" x2="14" y2="17" /><path d="M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2 -2l1 -12" /><path d="M9 7v-3a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v3" /></svg>
                                Eliminar
                              </el-dropdown-item>

                              <el-dropdown-item
                                v-if="row.btn_force_send_by_summary && typeUser === 'admin'"
                                @click.native="clickForceSendBySummary(row.id)"
                                class="text-warning"
                              >
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-send me-2"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><line x1="10" y1="14" x2="21" y2="3" /><path d="M21 3l-6.5 18a0.55 .55 0 0 1 -1 0l-3.5 -7l-7 -3.5a0.55 .55 0 0 1 0 -1l18 -6.5" /></svg>
                                Enviar por resumen
                              </el-dropdown-item>
                            </el-dropdown-menu>
                        </el-dropdown>
                        <!-- funciona pero con funciones para cada boton, parametro command -->
                        <!-- <el-dropdown trigger="click" size="small">
                            <el-button size="mini" type="default" class="el-dropdown-selfdefine">
                                <i class="fas fa-ellipsis-v"></i>
                            </el-button>
                            <el-dropdown-menu slot="dropdown">
                                <el-dropdown-item v-if="row.btn_recreate_document">Recrear</el-dropdown-item>
                                <el-dropdown-item>Action 2</el-dropdown-item>
                                <el-dropdown-item>Action 3</el-dropdown-item>
                                <el-dropdown-item>Action 4</el-dropdown-item>
                                <el-dropdown-item>Action 5</el-dropdown-item>
                            </el-dropdown-menu>
                        </el-dropdown> -->

                    </td>
                    </template>
                </tr>
            </data-table>
        </div>

        <documents-voided
            :showDialog.sync="showDialogVoided"
            :recordId="recordId"
        ></documents-voided>

        <items-import :showDialog.sync="showImportDialog"></items-import>

        <document-import-second
            :showDialog.sync="showImportSecondDialog"
        ></document-import-second>

        <document-options
            :showDialog.sync="showDialogOptions"
            :recordId="recordId"
            :showClose="true"
            :configuration="configuration"
            :allow-retention-management="true"
            @fiscal-updated="onFiscalUpdated"
        ></document-options>
        <!-- ######## INICIO ENVIO HKA DESDE ACCIONES DEL LISTADO ######## -->
        <document-send-action ref="documentSendAction" @fiscal-updated="onFiscalUpdated" />
        <free-form-control ref="freeFormControl" @saved="$eventHub.$emit('reloadData')" />
        <!-- ######## FIN ENVIO HKA DESDE ACCIONES DEL LISTADO ######## -->
        <!-- ######## INICIO ANULACION DIRECTA DESDE LISTADO ######## -->
        <note-annulment-action ref="noteAnnulmentAction" @fiscal-updated="onFiscalUpdated" />
        <!-- ######## FIN ANULACION DIRECTA DESDE LISTADO ######## -->

        <!-- ######## INICIO ACCESO DIRECTO DEVOLUCIONES NC ######## -->
        <note-operations
            :showDialog.sync="showDialogNoteOperations"
            :documentId="noteOperationsDocumentId"
            :allow-retention-management="true"
        ></note-operations>
        <!-- ######## FIN ACCESO DIRECTO DEVOLUCIONES NC ######## -->

        <document-payments
            :showDialog.sync="showDialogPayments"
            :documentId="recordId"
            :configuration="configuration"
        ></document-payments>

        <!-- ########## INICIO SIN DETRACCIONES E ISC -->
        <!-- ######### FIN SIN DETRACCIONES E ISC -->
        <report-payment
            :showDialog.sync="showDialogReportPayment"
        ></report-payment>

        <report-payment-complete
            :showDialog.sync="showDialogReportPaymentComplete"
        ></report-payment-complete>

        <!-- ########## INICIO CAMBIO SIN XML CDR SUNAT -->
        <!-- Los validadores CPE no se montan en operación local. -->
        <!-- ######### FIN CAMBIO SIN XML CDR SUNAT -->

        <document-import-excel
            :showDialog.sync="showImportExcelDialog"
        ></document-import-excel>

        <document-retention
            :showDialog.sync="showDialogRetention"
            :documentId="recordId"
        ></document-retention>

        <document-detail-drawer
            :showDrawer.sync="showDetailDrawer"
            :recordId="detailRecordId"
            :initialRow.sync="detailInitialRow"
            :resource="resource"
            @voided="openVoidedFromDrawer"
            @payments="openPaymentsFromDrawer"
            @options="openOptionsFromDrawer"
            @fiscal-updated="onFiscalUpdated"
        ></document-detail-drawer>
    </div>
</div>
</template>
<style>
.dropdown-menu.show {
    display: block;
    max-height: 140px;
    overflow-y: auto;
}
.documents .dot {
    width: 6px;
    height: 6px;
    background-color: #1d57a2;
    border-radius: 50%;
}
.icon-building-bank {
    top: 12px;
    right: 12px;
}
.documents .card-value {
    border-bottom: 1px solid #e0e0e0;
}
.dot.bg-tickets,
.dot.bg-invoices {
    height: 15px;
    width: 15px;
}
.bg-tickets {
    background-color: color-mix(in srgb, var(--success) 10%, #ffffff) !important;
    border: 1px solid var(--success);
    color: var(--success);
}
.bg-invoices {
    background-color: color-mix(in srgb, var(--warning) 10%, #ffffff) !important;
    border: 1px solid var(--warning);
    color: var(--warning);
}
.bg-credit-notes {
    background-color: color-mix(in srgb, var(--info) 10%, #ffffff) !important;
    border: 1px solid var(--info);
    color: var(--info);
}
.documents .bg-debit-notes {
    background-color: color-mix(in srgb, var(--primary) 10%, #ffffff) !important;
    border: 1px solid var(--primary);
    color: var(--primary);
}
.icon-date-issue.dot {
    width: 25px !important;
    height: 25px !important;
}
.icon-date-issue.bg-invoices {
    color: var(--warning);
}
.icon-date-issue.bg-tickets {
    color: var(--success);
}
</style>
<style scoped>
.document-column-compact {
    padding-right: 4px;
}
.document-column-type,
.document-column-number {
    padding-right: 16px;
    width: 1%;
    white-space: nowrap;
}
.document-status-reason {
    max-width: 320px;
    word-break: normal;
    white-space: normal;
    overflow-wrap: anywhere;
}
.document-customer-link {
    color: inherit;
    cursor: pointer;
    text-decoration: underline;
}
.document-customer-link:hover,
.document-customer-link:focus {
    color: inherit;
    text-decoration: underline;
    outline: none;
}
</style>
<script>
import {exactAmount} from "../../../helpers/exchange-rate-math"

import DocumentsVoided from "./partials/voided.vue";
import DocumentOptions from "./partials/options.vue";
// ######## INICIO ACCESO DIRECTO DEVOLUCIONES NC ########
import NoteOperations from "./partials/note-operations.vue";
import NoteAnnulmentAction from "./partials/note-annulment-action.vue";
// ######## INICIO ENVIO HKA DESDE ACCIONES DEL LISTADO ########
import DocumentSendAction from "./partials/document-send-action.vue";
// ######## FIN ENVIO HKA DESDE ACCIONES DEL LISTADO ########
// ######## FIN ACCESO DIRECTO DEVOLUCIONES NC ########
import DocumentPayments from "./partials/payments.vue";
import DocumentImportSecond from "./partials/import_second.vue";
import DocumentImportExcel from "./partials/ImportExcel.vue";
import DataTable from "../../../components/DataTableDocuments.vue";
import ItemsImport from "./import.vue";
import { deletable } from "../../../mixins/deletable";
// ########## INICIO SIN DETRACCIONES E ISC
// ######### FIN SIN DETRACCIONES E ISC
import ReportPayment from "./partials/report_payment.vue";
import ReportPaymentComplete from "./partials/report_payment_complete.vue";
// ########## INICIO CAMBIO SIN XML CDR SUNAT
// Los validadores CPE no forman parte de la operación local.
// ######### FIN CAMBIO SIN XML CDR SUNAT
import { mapActions, mapState } from "vuex/dist/vuex.mjs";
import DocumentRetention from "./partials/retention.vue";
import FreeFormControl from "./partials/free-form-control.vue";
import DocumentDetailDrawer from "./partials/detail-drawer.vue";
import moment from "moment";
import { documentStatus } from "../../../helpers/document-status";
import { mergeDocumentColumns } from "../../../helpers/document-list-columns";

export default {
    mixins: [deletable],
    props: [
        "isClient",
        "typeUser",
        "import_documents",
        "import_documents_second",
        "document_import_excel",
        "userId",
        "configuration",
        "userPermissionEditCpe"
    ],
    computed: {
        ...mapState(["config"]),
        orderedColumns() {
            return Object.entries(this.columns)
                .map(([key, col]) => ({ key, ...col }))
                .sort((a, b) => a.order - b.order);
        },
        tenantSelectableColumns() {
            return this.orderedColumns.filter(col => col.key !== 'personalized');
        },
    },
    components: {
        DocumentsVoided,
        ItemsImport,
        DocumentImportSecond,
        DocumentOptions,
        FreeFormControl,
        // ######## INICIO ACCESO DIRECTO DEVOLUCIONES NC ########
        NoteOperations,
        NoteAnnulmentAction,
        // ######## INICIO ENVIO HKA DESDE ACCIONES DEL LISTADO ########
        DocumentSendAction,
        // ######## FIN ENVIO HKA DESDE ACCIONES DEL LISTADO ########
        // ######## FIN ACCESO DIRECTO DEVOLUCIONES NC ########
        DocumentPayments,
        DataTable,
        // ########## INICIO SIN DETRACCIONES E ISC
        // ######### FIN SIN DETRACCIONES E ISC
        ReportPayment,
        ReportPaymentComplete,
        // ########## INICIO CAMBIO SIN XML CDR SUNAT
        // Los componentes de validación fiscal no se registran.
        // ######### FIN CAMBIO SIN XML CDR SUNAT
        DocumentImportExcel,
        DocumentRetention,
        DocumentDetailDrawer
    },
    data() {
        return {
            // ########## INICIO CAMBIO SIN XML CDR SUNAT
            // No se mantiene estado para diálogos de validación fiscal.
            // ######### FIN CAMBIO SIN XML CDR SUNAT
            showDialogReportPayment: false,
            showDialogReportPaymentComplete: false,
            showDialogVoided: false,
            showImportDialog: false,
            // ########## INICIO SIN DETRACCIONES E ISC
            // ######### FIN SIN DETRACCIONES E ISC
            showImportSecondDialog: false,
            showImportExcelDialog: false,
            showDialogRetention: false,
            showDetailDrawer: false,
            detailRecordId: null,
            detailInitialRow: null,
            resource: "documents",
            recordId: null,
            showDialogOptions: false,
            // ######## INICIO ENVIO HKA DESDE ACCIONES DEL LISTADO ########
            sendingDocumentId: null,
            // ######## FIN ENVIO HKA DESDE ACCIONES DEL LISTADO ########
            // ######## INICIO ACCESO DIRECTO DEVOLUCIONES NC ########
            showDialogNoteOperations: false,
            noteOperationsDocumentId: null,
            // ######## FIN ACCESO DIRECTO DEVOLUCIONES NC ########
            showDialogPayments: false,
            columns: {
                fiscal_environment_type:          { title: "Ambiente",                           visible: false, order: 0  },
                date_of_issue:      { title: "Emisión",                        visible: true,  order: 1  },
                date_payment:       { title: "Fecha de pago",                  visible: false, order: 2  },
                date_of_due:        { title: "F. Vencimiento",                 visible: false, order: 3  },
                customer:           { title: "Cliente",                        visible: true,  order: 4  },
                document_type:      { title: "Tipo de documento",              visible: true,  order: 4.5 },
                number:             { title: "Número",                         visible: true,  order: 5  },
                notes:              { title: "Notas C/D",                      visible: false, order: 6  },
                // ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES
                dispatch:           { title: "Orden de entrega",               visible: false, order: 7  },
                // ######### FIN CAMBIO CATÁLOGOS DE NOMBRES
                sales_note:         { title: "Nota de ventas",                 visible: false, order: 8  },
                order_note:         { title: "Pedidos",                        visible: false, order: 9  },
                send_it:            { title: "Correo enviado al destinatario", visible: false, order: 10 },
                state_type:         { title: "Estado",                         visible: true,  order: 11 },
                personalized:       { title: "Personalizados",                 visible: true,  order: 12 },
                user_name:          { title: "Usuario",                        visible: false, order: 13 },
                source_module:      { title: "Origen",                         visible: false, order: 14 },
                exchange_rate_sale: { title: "Tipo de cambio",                 visible: false, order: 15 },
                currency_type_id:   { title: "Moneda",                         visible: false, order: 16 },
                plate_numbers:      { title: "Placa",                          visible: false, order: 18 },
                total_exportation:  { title: "T.Exportación",                  visible: false, order: 19 },


                total_exonerated:   { title: "Total exento",                    visible: false, order: 22 },
                total_charge:       { title: "T.Cargos",                       visible: false, order: 23 },
                total_taxed:        { title: "Base imponible",                      visible: true,  order: 24 },
                // ########## INICIO CAMBIO IGV A IVA
                total_igv:          { title: "T.IVA",                          visible: true,  order: 25 },
                // ######### FIN CAMBIO IGV A IVA
                total:              { title: "Total",                          visible: true, order: 26 },
                balance:            { title: "Saldo",                          visible: true,  order: 27 },
                purchase_order:     { title: "Orden de Compra",                visible: false, order: 28 },
                actions:            { title: "Acciones",                       visible: true,  order: 30 },
            },
            customFieldColumns: [],
            savedCustomFieldVisibilities: {},
            decimal_quantity: 2,
            kpis: {
                sales: {
                    total: 'Bs. 0.00',
                    facturas: 'Bs. 0.00',

                    variation: '',
                    variation_up: true,
                },
                receivable: {
                    total: 'Bs. 0.00',
                    current: 'Bs. 0.00',
                    overdue: 'Bs. 0.00',
                },
            },
        };
    },
    async created() {
        this.$store.commit("setConfiguration", this.configuration);
        this.loadConfiguration();
        this.loadDecimalQuantity();
        await this.getColumnsToShow();
        this.loadCustomFieldsColumns();
        this.loadKpis();
    },
    methods: {
        loadDecimalQuantity() {
            // Obtener la configuración general para los decimales
            this.$http ? this.$http.get('/configurations/record').then(response => {
                if (response.data && response.data.data && response.data.data.decimal_quantity) {
                    this.decimal_quantity = response.data.data.decimal_quantity;
                }
            }) :
            (window.axios && window.axios.get('/configurations/record').then(response => {
                if (response.data && response.data.data && response.data.data.decimal_quantity) {
                    this.decimal_quantity = response.data.data.decimal_quantity;
                }
            }));
        },
        loadKpis() {
            this.$http.get('/documents/kpis').then(response => {
                if (response.data) {
                    this.kpis = response.data;
                }
            }).catch(() => {});
        },
        documentStatus,
        onFiscalUpdated({ id, fiscal_emission }) {
            if (this.detailInitialRow && String(this.detailInitialRow.id) === String(id)) {
                this.$set(this.detailInitialRow, 'fiscal_emission', fiscal_emission);
            }
            this.$eventHub.$emit('reloadData');
        },
        applyColumnPreferences(saved) {
            this.columns = mergeDocumentColumns(this.columns, saved);
            if (saved.personalized && saved.personalized.fields) {
                this.savedCustomFieldVisibilities = saved.personalized.fields;
            }
        },
        formatDecimal(value) {
            if (value === undefined || value === null || value === '') return '';
            const [integer, fraction] = exactAmount(value).final(this.decimal_quantity).split('.');
            return integer.replace(/\B(?=(\d{3})+(?!\d))/g, ',') + (fraction === undefined ? '' : '.' + fraction);
        },
        formatDate(date) {
            if (!date) return null;
            return moment(date).format("DD-MM-YYYY");
        },
        formatDateLong(date) {
            if (!date) return '';
            const m = moment(date, ["DD-MM-YYYY", "YYYY-MM-DD", moment.ISO_8601], true);
            const d = m.isValid() ? m : moment(date);
            if (!d.isValid()) return '';
            const months = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
            return `${d.format('DD')} ${months[d.month()]}, ${d.format('YYYY')}`;
        },
        ...mapActions(["loadConfiguration"]),

        getColumnsToShow(updated) {
            const columnsPayload = {};
            Object.keys(this.columns).forEach(key => {
                columnsPayload[key] = { title: this.columns[key].title, visible: this.columns[key].visible, order: this.columns[key].order };
            });
            if (updated !== undefined && columnsPayload.personalized) {
                const fields = {};
                this.customFieldColumns.forEach(field => {
                    fields[field.slug] = field.visible;
                });
                columnsPayload.personalized.fields = fields;
            }
            return this.$http
                .post("/validate_columns", {
                    columns: columnsPayload,
                    report: "document_index",
                    updated: updated !== undefined
                })
                .then(response => {
                    if (updated === undefined) {
                        let currentCols = response.data.columns;
                        if (currentCols !== undefined) {
                            this.applyColumnPreferences(currentCols);
                        } else {
                            this.$http.get('/column-visibility/documents').then(res => {
                                if (res.data.success && res.data.data) {
                                    this.applyColumnPreferences(res.data.data);
                                }
                            }).catch(() => {});
                        }
                    }
                })
                .catch(error => {
                    console.error(error);
                });
        },
        clickVoided(recordId = null) {
            this.recordId = recordId;
            this.showDialogVoided = true;
        },
        clickDownload(download) {
            window.open(download, "_blank");
        },
        // ########## INICIO SIN DETRACCIONES E ISC
        // ######### FIN SIN DETRACCIONES E ISC
        clickOptions(recordId = null) {
            this.recordId = recordId;
            this.showDialogOptions = true;
        },
        // ######## INICIO ENVIO HKA DESDE ACCIONES DEL LISTADO ########
        async clickSendDocument(recordId) {
            if (this.sendingDocumentId !== null) return;
            this.sendingDocumentId=recordId;
            try { await this.$refs.documentSendAction.open(recordId); }
            finally { this.sendingDocumentId=null; }
        },
        // ######## FIN ENVIO HKA DESDE ACCIONES DEL LISTADO ########
        // ######## INICIO ANULACION DIRECTA DESDE LISTADO ########
        clickNoteAnnulment(recordId) {
            return this.$refs.noteAnnulmentAction.open(recordId);
        },
        // ######## FIN ANULACION DIRECTA DESDE LISTADO ########
        // ######## INICIO ACCESO DIRECTO DEVOLUCIONES NC ########
        clickNoteOperations(recordId) {
            if (!recordId) return;
            this.noteOperationsDocumentId = recordId;
            this.showDialogNoteOperations = true;
        },
        // ######## FIN ACCESO DIRECTO DEVOLUCIONES NC ########
        clickPaymentLink(document_id) {
            this.$http
                .post(`/payment-links/store-from-document`, { document_id })
                .then(response => {
                    if (response.data.success) {
                        this.showPaymentLink(response.data.data, response.data.message);
                    } else {
                        this.$message.error(response.data.message);
                    }
                })
                .catch(error => {
                    this.$message.error(
                        error.response.data.message ||
                            "No se pudo generar el link de pago"
                    );
                });
        },
        showPaymentLink(data, message) {
            this.$alert(data.user_payment_link, message, {
                confirmButtonText: "Copiar link",
                showCancelButton: true,
                cancelButtonText: "Cerrar"
            })
                .then(() => {
                    this.copyToClipboard(data.user_payment_link);
                })
                .catch(() => {});
        },
        copyToClipboard(text) {
            const input = document.createElement("textarea");

            input.value = text;
            input.setAttribute("readonly", "");
            input.style.position = "absolute";
            input.style.left = "-9999px";

            document.body.appendChild(input);
            input.select();

            const copied = document.execCommand("copy");

            document.body.removeChild(input);

            if (copied) {
                this.$message.success("Link copiado al portapapeles");
            } else {
                this.$message.error("No se pudo copiar el link");
            }
        },
        clickReStore(document_id) {
            this.$http
                .get(`/${this.resource}/re_store/${document_id}`)
                .then(response => {
                    if (response.data.success) {
                        this.$message.success(response.data.message);
                        this.$eventHub.$emit("reloadData");
                    } else {
                        this.$message.error(response.data.message);
                    }
                })
                .catch(error => {
                    this.$message.error(error.response.data.message);
                });
        },
        clickPayment(recordId) {
            this.recordId = recordId;
            this.showDialogPayments = true;
        },
        clickChangeToRegisteredStatus(document_id) {
            this.$http
                .get(
                    `/${
                        this.resource
                    }/change_to_registered_status/${document_id}`
                )
                .then(response => {
                    if (response.data.success) {
                        this.$message.success(response.data.message);
                        this.$eventHub.$emit("reloadData");
                    } else {
                        this.$message.error(response.data.message);
                    }
                })
                .catch(error => {
                    this.$message.error(error.response.data.message);
                });
        },
        clickImport() {
            this.showImportDialog = true;
        },
        clickDownloadReportPagos() {
            this.showDialogReportPaymentComplete = true;
        },
        clickImportSecond() {
            this.showImportSecondDialog = true;
        },
        clickImportExcel() {
            this.showImportExcelDialog = true;
        },
        clickDeleteDocument(document_id) {
            this.destroy(
                `/${this.resource}/delete_document/${document_id}`
            ).then(() => this.$eventHub.$emit("reloadData"));
        },
        clickReportPayments() {
            this.showDialogReportPayment = true;
        },

        clickRetention(recordId) {
            this.recordId = recordId;
            this.showDialogRetention = true;
        },
        clickDetail(row) {
            this.detailRecordId = row.id;
            this.detailInitialRow = { ...row };
            this.showDetailDrawer = true;
        },
        openVoidedFromDrawer(recordId) {
            this.showDetailDrawer = false;
            this.clickVoided(recordId);
        },
        openPaymentsFromDrawer(recordId) {
            this.showDetailDrawer = false;
            this.clickPayment(recordId);
        },
        openOptionsFromDrawer(recordId) {
            this.showDetailDrawer = false;
            this.clickOptions(recordId);
        },
        hasOpenBalance(row) {
            return row.has_open_balance ?? (exactAmount(row.balance ?? '0').compare(0) > 0);
        },
        isDateWarning(date_due) {
            if (!date_due) return false;
            const due = moment(date_due, ["DD-MM-YYYY", "YYYY-MM-DD", "DD/MM/YYYY", moment.ISO_8601], true);
            if (!due.isValid()) return false;
            return due.startOf("day").isBefore(moment().startOf("day"));
        },
        go(url) {
          window.location.href = url;
        },
        async loadCustomFieldsColumns() {
            try {
                const response = await this.$http.get(
                    "/configurations/custom-fields/documents"
                );
                const defaultVisible = this.columns.personalized
                    ? this.columns.personalized.visible
                    : true;
                this.customFieldColumns = (response.data.data || []).map(field => {
                    const savedVisible = this.savedCustomFieldVisibilities[field.slug];
                    return {
                        ...field,
                        visible: savedVisible !== undefined ? savedVisible : defaultVisible
                    };
                });
            } catch (error) {
                console.error("Error cargando columnas de campos personalizados:", error);
                this.customFieldColumns = [];
            }
        },
        updateCustomFieldColumns() {
            this.getColumnsToShow(1);
        },
        isEditableCustomField(field) {
            return [
                'text',
                'number',
                'textarea',
                'select',
                'checkbox',
                'date'
            ].includes(field.type);
        },
        normalizeOptions(options) {
            if (!options) return [];
            if (Array.isArray(options)) {
                if (options.length === 1 && typeof options[0] === 'string' && options[0].includes(',')) {
                    return options[0]
                        .split(',')
                        .map(opt => opt.trim())
                        .filter(opt => opt.length > 0);
                }
                return options;
            }
            if (typeof options === 'string') {
                return options
                    .split(/[,\n]/)
                    .map(opt => opt.trim())
                    .filter(opt => opt.length > 0);
            }
            return [];
        },
        ensureCustomFieldsData(row, field = null) {
            if (!row.custom_fields_data || typeof row.custom_fields_data !== 'object') {
                this.$set(row, 'custom_fields_data', {});
            }
            if (field && field.type === 'checkbox' && row.custom_fields_data[field.slug] === undefined) {
                this.$set(row.custom_fields_data, field.slug, []);
            }
            return row.custom_fields_data;
        },
        saveCustomFieldValue(row, field) {
            this.ensureCustomFieldsData(row, field);
            if (field.type === 'checkbox' && !Array.isArray(row.custom_fields_data[field.slug])) {
                this.$set(row.custom_fields_data, field.slug, []);
            }
            this.$http
                .post('/documents/custom-fields/update', {
                    id: row.id,
                    custom_fields_data: row.custom_fields_data
                })
                .then(response => {
                    if (response.data.success) {
                        if (response.data.data !== undefined) {
                            this.$set(row, 'custom_fields_data', response.data.data);
                        }
                        this.$message.success('Campo personalizado actualizado correctamente.');
                    }
                })
                .catch(error => {
                    console.error('Error guardando campo personalizado:', error);
                    this.$message.error('No se pudo actualizar el campo personalizado.');
                });
        },
        formatCustomFieldValue(value) {
            if (value === null || value === undefined || value === "") {
                return "";
            }
            if (Array.isArray(value)) {
                return value.join(", ");
            }
            if (typeof value === "object") {
                return JSON.stringify(value);
            }
            return value;
        },
    }
};
</script>

<!-- ######## FIN MIGRACIÓN MONEDA VENEZUELA ######## -->
