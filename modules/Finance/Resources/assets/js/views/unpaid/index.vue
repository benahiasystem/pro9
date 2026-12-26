<!-- ######## INICIO MIGRACIÓN MONEDA VENEZUELA ######## -->
<template>
    <div>
        <div class="page-header pe-0">
            <h2>
                <a href="/finances/unpaid">
                    <svg
                        xmlns="http://www.w3.org/2000/svg"
                        style="margin-top: -5px;"
                        width="24"
                        height="24"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        class="icon icon-tabler icons-tabler-outline icon-tabler-calculator"
                    >
                        <path stroke="none" d="M0 0h24v24H0z" fill="none" />
                        <path
                            d="M4 3m0 2a2 2 0 0 1 2 -2h12a2 2 0 0 1 2 2v14a2 2 0 0 1 -2 2h-12a2 2 0 0 1 -2 -2z"
                        />
                        <path
                            d="M8 7m0 1a1 1 0 0 1 1 -1h6a1 1 0 0 1 1 1v1a1 1 0 0 1 -1 1h-6a1 1 0 0 1 -1 -1z"
                        />
                        <path d="M8 14l0 .01" />
                        <path d="M12 14l0 .01" />
                        <path d="M16 14l0 .01" />
                        <path d="M8 17l0 .01" />
                        <path d="M12 17l0 .01" />
                        <path d="M16 17l0 .01" />
                    </svg>
                </a>
            </h2>
            <ol class="breadcrumbs">
                <li class="active"><span> Cuentas por cobrar </span></li>
            </ol>
        </div>
        <div class="card tab-content-default row-new mb-0 pt-2 pt-md-0">
            <div class="card-body">
            <div class="h-auto">
                <!-- <h3 class="my-0">Cuentas por cobrar</h3> -->
                <div class="d-flex justify-content-between pb-0">
                    <div class="btn-filter-content">
                        <el-button
                            type="secondary"
                            class="btn-show-filter"
                            :class="{ shift: isVisible }"
                            @click="toggleInformation"
                        >
                            {{
                                isVisible
                                    ? "Ocultar filtros"
                                    : "Mostrar filtros"
                            }}
                        </el-button>
                    </div>
                    <el-dropdown :hide-on-click="false">
                        <el-button type="secondary">
                            Mostrar columnas<i
                                class="el-icon-arrow-down el-icon--right"
                            ></i>
                        </el-button>
                        <el-dropdown-menu slot="dropdown">
                            <el-dropdown-item
                                v-for="(column, index) in columns"
                                :key="index"
                            >
                                <el-checkbox
                                    v-model="column.visible"
                                    @change="saveColumnVisibility"
                                    >{{ column.title }}</el-checkbox
                                >
                            </el-dropdown-item>
                        </el-dropdown-menu>
                    </el-dropdown>
                </div>
            </div>
            <div class="card mb-0">
                <div>
                    <div class="row">
                        <div class="col-xl-12">
                            <section>
                                <div>
                                    <div class="row" v-if="isVisible">
                                        <div class="col-md-3">
                                            <div class="form-group">
                                                <label class="control-label"
                                                    >Sucursal</label
                                                >
                                                <el-select
                                                    v-model="
                                                        form.establishment_id
                                                    "
                                                    @change="loadUnpaid()"
                                                >
                                                    <el-option
                                                        v-for="option in establishments"
                                                        :key="option.id"
                                                        :value="option.id"
                                                        :label="option.name"
                                                    ></el-option>
                                                </el-select>
                                            </div>
                                        </div>

                                        <div class="col-md-3 form-modern">
                                            <label class="control-label"
                                                >Periodo</label
                                            >
                                            <el-select
                                                v-model="form.period"
                                                @change="changePeriod"
                                            >
                                                <el-option
                                                    key="month"
                                                    value="month"
                                                    label="Por mes"
                                                ></el-option>
                                                <el-option
                                                    key="between_months"
                                                    value="between_months"
                                                    label="Entre meses"
                                                ></el-option>
                                                <el-option
                                                    key="date"
                                                    value="date"
                                                    label="Por fecha"
                                                ></el-option>
                                                <el-option
                                                    key="between_dates"
                                                    value="between_dates"
                                                    label="Entre fechas"
                                                ></el-option>
                                            </el-select>
                                        </div>

                                        <div class="col-md-3 form-modern">
                                            <label class="control-label">Tipo de fecha</label>
                                            <el-select
                                                v-model="form.date_type"
                                                @change="loadUnpaid()"
                                            >
                                                <el-option
                                                    key="emission"
                                                    value="emission"
                                                    label="Fecha de emisión"
                                                    ></el-option>
                                                    <el-option
                                                    key="due"
                                                    value="due"
                                                    label="Fecha de vencimiento"
                                                    ></el-option>
                                                </el-select>
                                        </div>

                                        <template
                                            v-if="
                                                form.period === 'month' ||
                                                    form.period ===
                                                        'between_months'
                                            "
                                        >
                                            <div class="col-md-3">
                                                <label class="control-label"
                                                    >Mes de</label
                                                >
                                                <el-date-picker
                                                    v-model="form.month_start"
                                                    type="month"
                                                    @change="
                                                        changeDisabledMonths
                                                    "
                                                    value-format="yyyy-MM"
                                                    format="MM/yyyy"
                                                    :clearable="false"
                                                ></el-date-picker>
                                            </div>
                                        </template>
                                        <template
                                            v-if="
                                                form.period === 'between_months'
                                            "
                                        >
                                            <div class="col-md-3">
                                                <label class="control-label"
                                                    >Mes al</label
                                                >
                                                <el-date-picker
                                                    v-model="form.month_end"
                                                    type="month"
                                                    @change="loadUnpaid()"
                                                    :picker-options="
                                                        pickerOptionsMonths
                                                    "
                                                    value-format="yyyy-MM"
                                                    format="MM/yyyy"
                                                    :clearable="false"
                                                ></el-date-picker>
                                            </div>
                                        </template>
                                        <template
                                            v-if="
                                                form.period === 'date' ||
                                                    form.period ===
                                                        'between_dates'
                                            "
                                        >
                                            <div class="col-md-3 form-modern">
                                                <label class="control-label"
                                                    >Fecha del</label
                                                >
                                                <el-date-picker
                                                    v-model="form.date_start"
                                                    type="date"
                                                    @change="
                                                        changeDisabledDates
                                                    "
                                                    value-format="yyyy-MM-dd"
                                                    format="dd/MM/yyyy"
                                                    :clearable="false"
                                                ></el-date-picker>
                                            </div>
                                        </template>
                                        <template
                                            v-if="
                                                form.period === 'between_dates'
                                            "
                                        >
                                            <div class="col-md-3 form-modern">
                                                <label class="control-label"
                                                    >Fecha al</label
                                                >
                                                <el-date-picker
                                                    v-model="form.date_end"
                                                    type="date"
                                                    :picker-options="
                                                        pickerOptionsDates
                                                    "
                                                    @change="loadUnpaid()"
                                                    value-format="yyyy-MM-dd"
                                                    format="dd/MM/yyyy"
                                                    :clearable="false"
                                                ></el-date-picker>
                                            </div>
                                        </template>

                                        <div class="col-md-6 form-modern">
                                            <label class="control-label"
                                                >Cliente</label
                                            >
                                            <el-select
                                                @change="changeCustomerUnpaid"
                                                remote
                                                :remote-method="searchCustomers"
                                                :loading="loadingCustomers"
                                                @visible-change="openCustomerSearch"
                                                filterable
                                                clearable
                                                v-model="form.customer_id"
                                                placeholder="Todos · Buscar por nombre o documento"
                                            >
                                                <el-option
                                                    v-for="item in customerOptions"
                                                    :key="item.id"
                                                    :label="item.number ? item.number + ' - ' + item.name : item.name"
                                                    :value="item.id"
                                                ></el-option>
                                            </el-select>
                                        </div>

                                        <div class="col-md-3 form-modern" v-if="columns.estado.visible">
                                            <label class="control-label">Estado</label>
                                            <el-select
                                                v-model="form.estado"
                                                clearable
                                                placeholder="Seleccionar estado"
                                                @change="loadUnpaid()"
                                            >
                                                <el-option label="Vigente" value="vigente"></el-option>
                                                <el-option label="Vencido" value="vencido"></el-option>
                                            </el-select>
                                        </div>

                                        <div
                                            v-if="typeUser == 'admin'"
                                            class="col-md-4 form-modern"
                                        >
                                            <label class="control-label"
                                                >Usuario</label
                                            >
                                            <el-select
                                                @change="changeUser"
                                                filterable
                                                clearable
                                                v-model="form.user_id"
                                                placeholder="Seleccionar usuario"
                                            >
                                                <el-option
                                                    v-for="item in users"
                                                    :key="item.id"
                                                    :label="item.name"
                                                    :value="item.id"
                                                ></el-option>
                                            </el-select>
                                        </div>

                                        <div class="col-lg-3 col-md-3">
                                            <div class="form-group">
                                                <label class="control-label"
                                                    >Plataforma</label
                                                >
                                                <el-select
                                                    v-model="
                                                        form.web_platform_id
                                                    "
                                                    clearable
                                                    @change="changeWebPlatform"
                                                >
                                                    <el-option
                                                        v-for="option in web_platforms"
                                                        :key="option.id"
                                                        :value="option.id"
                                                        :label="option.name"
                                                    ></el-option>
                                                </el-select>
                                            </div>
                                        </div>

                                        <div class="col-lg-3 col-md-3">
                                            <div class="form-group form-modern">
                                                <label class="control-label"
                                                    >Orden de compra</label
                                                >
                                                <el-input
                                                    @change="
                                                        changePurchaseOrder
                                                    "
                                                    v-model="
                                                        form.purchase_order
                                                    "
                                                    clearable
                                                ></el-input>
                                            </div>
                                        </div>

                                        <div class="col-md-2 form-modern">
                                            <label class="control-label"
                                                >Métodos de cobro
                                                <el-tooltip
                                                    class="item"
                                                    effect="dark"
                                                    content="Aplica a CPE"
                                                    placement="top-start"
                                                >
                                                    <i
                                                        class="fa fa-info-circle"
                                                    ></i>
                                                </el-tooltip>
                                            </label>
                                            <el-select
                                                @change="
                                                    changePaymentMethodType
                                                "
                                                filterable
                                                clearable
                                                v-model="
                                                    form.payment_method_type_id
                                                "
                                                placeholder="Seleccionar"
                                            >
                                                <el-option
                                                    v-for="item in payment_method_types"
                                                    :key="item.id"
                                                    :label="item.description"
                                                    :value="item.id"
                                                ></el-option>
                                            </el-select>
                                        </div>
                                    </div>

                                    <div class="row" v-loading="loading">
                                        <div
                                            class="col-md-12"
                                            style="margin-top:29px"
                                        >
                                            <el-button
                                                class="submit"
                                                type="success"
                                                :disabled="!canExportResults"
                                                @click.prevent="clickOpen()"
                                            >
                                                <i class="fa fa-file-excel"></i>
                                                Exportar Todo
                                            </el-button>

                                            <el-button
                                                class="submit"
                                                type="success"
                                                :disabled="!canExportResults"
                                                @click.prevent="
                                                    clickDownload('excel')
                                                "
                                            >
                                                <i class="fa fa-file-excel"></i>
                                                Exportar Excel
                                            </el-button>

                                            <el-tooltip
                                                class="item"
                                                effect="dark"
                                                content="Reporte por formas de pago (Días)"
                                                placement="top-start"
                                            >
                                                <el-button
                                                    class="submit"
                                                    type="primary"
                                                    :disabled="!canExportResults"
                                                    @click.prevent="
                                                        clickDownloadPaymentMethod()
                                                    "
                                                >
                                                    <i
                                                        class="fa fa-file-excel"
                                                    ></i>
                                                    Formas de pago (Días)
                                                </el-button>
                                            </el-tooltip>

                                            <el-button
                                                class="submit"
                                                type="danger"
                                                :disabled="!canExportResults"
                                                @click.prevent="
                                                    clickDownload('pdf')
                                                "
                                            >
                                                <i class="fa fa-file-pdf"></i>
                                                Exportar PDF
                                            </el-button>
                                        </div>
                                        <div
                                            class="col-md-1 mt-5 text-end"
                                        ></div>

                                        <!-- ######## INICIO CALCULOS EXACTOS SAB ######## -->
                                        <div class="col-12 mt-3"><strong>Saldo consolidado (Bs.): {{ summary.consolidated_balance_ves ?? '0' }}</strong>
                                            <span class="ms-3">Total documental equivalente (Bs.): {{ summary.consolidated_total_ves ?? '0' }}</span></div>
                                        <!-- ######## FIN CALCULOS EXACTOS SAB ######## -->
                                        <div class="col-md-2 mt-5 text-end">
                                            <el-badge
                                                :value="getTotalRowsUnpaid"
                                                class="item"
                                            >
                                                <span size="small"
                                                    >Total comprobantes</span
                                                >
                                            </el-badge>
                                        </div>
                                        <div class="col-md-2 mt-5 text-end">
                                            <el-badge
                                                :value="getTotalAmountUnpaid"
                                                class="item"
                                            >
                                                <span size="small"
                                                    >Monto general (VES)</span
                                                >
                                            </el-badge>
                                        </div>
                                        <div class="col-md-2 mt-5 text-end">
                                            <el-badge
                                                :value="getCurrentBalance"
                                                class="item"
                                            >
                                                <span size="small"
                                                    >Saldo corriente (VES)</span
                                                >
                                            </el-badge>
                                        </div>
                                        <div class="col-md-2 mt-5 text-end">
                                            <el-badge
                                                :value="getTotalAmountUnpaidUsd"
                                                class="item"
                                            >
                                                <span size="small"
                                                    >Monto general (USD)</span
                                                >
                                            </el-badge>
                                        </div>
                                        <div class="col-md-2 mt-5 text-end">
                                            <el-badge
                                                :value="getCurrentBalanceUsd"
                                                class="item"
                                            >
                                                <span size="small"
                                                    >Saldo corriente (USD)</span
                                                >
                                            </el-badge>
                                        </div>

                                        <div class="col-md-12 position-relative">
                                        <div class="scroll-shadow shadow-left" v-show="showLeftShadow"></div>
                                        <div class="scroll-shadow shadow-right" v-show="showRightShadow"></div>

                                        <div class="table-responsive" ref="scrollContainer">
                                            <table class="table">
                                                <thead>
                                                    <tr>
                                                        <!-- <th>#</th> -->
                                                        <th>F.Emisión</th>
                                                        <th>F.Vencimiento</th>
                                                        <th>
                                                            F.Límite de Pago
                                                        </th>
                                                        <th>Número</th>
                                                        <th>Cliente</th>
                                                        <th>Usuario</th>
                                                        <th>Días de retraso</th>
                                                        <th v-if="columns.estado.visible">Estado</th>
                                                        <th>Penalidad</th>
                                                        <th>Órdenes de entrega</th>
                                                        <th
                                                            class="text-center"
                                                            v-if="
                                                                columns
                                                                    .web_platforms
                                                                    .visible
                                                            "
                                                        >
                                                            Plataforma
                                                        </th>
                                                        <th
                                                            v-if="
                                                                columns
                                                                    .purchase_order
                                                                    .visible
                                                            "
                                                        >
                                                            Orden de compra
                                                        </th>

                                                        <th>Ver Cartera</th>
                                                        <th>Moneda</th>
                                                        <th class="text-end">
                                                            Por cobrar
                                                        </th>
                                                        <th class="text-end">
                                                            T. Nota Crédito
                                                        </th>
                                                        <th
                                                            class="text-center"
                                                            v-if="
                                                                columns
                                                                    .retention_amount
                                                                    .visible
                                                            "
                                                        >
                                                            Monto retención
                                                        </th>
                                                        <th class="text-end">
                                                            Total
                                                        </th>
                                                        <th></th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <template
                                                        v-for="(row,
                                                        index) in records"
                                                    >
                                                        <tr
                                                            v-if="
                                                                isPositiveBalance(row)
                                                            "
                                                            :key="row.report_key"
                                                        >
                                                            <!-- <td>{{ customIndex(index) }}</td> -->
                                                            <td>
                                                                {{
                                                                    formatDate(
                                                                        row.date_of_issue
                                                                    )
                                                                }}
                                                            </td>
                                                            <td>
                                                                {{
                                                                    row.date_of_due
                                                                        ? formatDate(
                                                                              row.date_of_due
                                                                          )
                                                                        : "No tiene fecha de vencimiento."
                                                                }}
                                                            </td>
                                                            <td>
                                                                {{
                                                                    row.date_of_due
                                                                        ? formatDate(
                                                                              row.date_of_due
                                                                          )
                                                                        : "No tiene fecha límite."
                                                                }}
                                                            </td>
                                                            <td>
                                                                {{
                                                                    row.number_full
                                                                }}
                                                            </td>
                                                            <td>
                                                                {{
                                                                    row.customer_name
                                                                }}
                                                            </td>
                                                            <td>
                                                                {{
                                                                    row.username
                                                                }}
                                                            </td>

                                                            <td>
                                                                {{
                                                                    row.delay_payment
                                                                        ? row.delay_payment
                                                                        : "No tiene días atrasados."
                                                                }}
                                                            </td>

                                                            <td v-if="columns.estado.visible">
                                                                {{ getEstado(row.date_of_due) }}
                                                            </td>

                                                            <td>
                                                                <el-popover
                                                                    placement="right"
                                                                    width="200"
                                                                    trigger="click"
                                                                >
                                                                    <strong
                                                                        >Penalidad:
                                                                        {{
                                                                            row.arrears
                                                                        }}</strong
                                                                    >
                                                                    <el-button
                                                                        slot="reference"
                                                                    >
                                                                        <i
                                                                            class="fa fa-eye"
                                                                        ></i>
                                                                    </el-button>
                                                                </el-popover>
                                                            </td>
                                                            <td>
                                                                <template>
                                                                    <el-popover
                                                                        placement="right"
                                                                        width="400"
                                                                        trigger="click"
                                                                    >
                                                                        <el-table
                                                                            :data="
                                                                                row.guides
                                                                            "
                                                                        >
                                                                            <el-table-column
                                                                                width="120"
                                                                                property="date_of_issue"
                                                                                label="Fecha Emisión"
                                                                            ></el-table-column>
                                                                            <el-table-column
                                                                                width="100"
                                                                                property="number"
                                                                                label="Número"
                                                                            ></el-table-column>
                                                                            <el-table-column
                                                                                width="100"
                                                                                property="date_of_shipping"
                                                                                label="Fecha Envío"
                                                                            ></el-table-column>
                                                                            <el-table-column
                                                                                fixed="right"
                                                                                label="Descargas"
                                                                                width="120"
                                                                            >
                                                                                <template
                                                                                    slot-scope="scope"
                                                                                >
                                                                                    <!-- ########## INICIO CAMBIO SIN XML CDR SUNAT -->
                                                                                    <!-- Las órdenes de entrega asociadas ofrecen únicamente PDF. -->
                                                                                    <!-- ######### FIN CAMBIO SIN XML CDR SUNAT -->
                                                                                    <button
                                                                                        type="button"
                                                                                        class="btn waves-effect waves-light btn-xs btn-info"
                                                                                        @click.prevent="
                                                                                            clickDownloadDispatch(
                                                                                                scope
                                                                                                    .row
                                                                                                    .download_external_pdf
                                                                                            )
                                                                                        "
                                                                                    >
                                                                                        PDF
                                                                                    </button>
                                                                                </template>
                                                                            </el-table-column>
                                                                        </el-table>
                                                                        <el-button
                                                                            slot="reference"
                                                                            icon="el-icon-view"
                                                                        ></el-button>
                                                                    </el-popover>
                                                                </template>
                                                            </td>

                                                            <td
                                                                v-if="
                                                                    columns
                                                                        .web_platforms
                                                                        .visible
                                                                "
                                                            >
                                                                <template
                                                                    v-for="(platform,
                                                                    i) in row.web_platforms"
                                                                    v-if="
                                                                        row.web_platforms !==
                                                                            undefined
                                                                    "
                                                                >
                                                                    <label
                                                                        class="d-block"
                                                                        :key="i"
                                                                        >{{
                                                                            platform.name
                                                                        }}</label
                                                                    >
                                                                </template>
                                                            </td>
                                                            <td
                                                                v-if="
                                                                    columns
                                                                        .purchase_order
                                                                        .visible
                                                                "
                                                            >
                                                                {{
                                                                    row.purchase_order
                                                                }}
                                                            </td>
                                                            <td>
                                                                <el-popover
                                                                    placement="right"
                                                                    width="300"
                                                                    trigger="click"
                                                                >
                                                                    <p>
                                                                        Saldo
                                                                        actual:
                                                                        <span
                                                                            class="custom-badge"
                                                                            >{{
                                                                                row.total_to_pay
                                                                            }}<small v-if="row.currency_type_id === 'USD'" class="d-block">Bs. {{ row.balance_ves_equivalent }}</small></span
                                                                        >
                                                                    </p>
                                                                    <p>
                                                                        Fecha
                                                                        ultimo
                                                                        pago:
                                                                        <span
                                                                            class="custom-badge"
                                                                            >{{
                                                                                row.date_payment_last
                                                                                    ? row.date_payment_last
                                                                                    : "No registra pagos."
                                                                            }}</span
                                                                        >
                                                                    </p>

                                                                    <el-button
                                                                        icon="el-icon-view"
                                                                        slot="reference"
                                                                    ></el-button>
                                                                </el-popover>
                                                            </td>
                                                            <td>
                                                                {{
                                                                    row.currency_type_id
                                                                }}
                                                            </td>
                                                            <td
                                                                class="text-end text-danger"
                                                            >
                                                                {{
                                                                    row.total_to_pay
                                                                }}<small v-if="row.currency_type_id === 'USD'" class="d-block">Bs. {{ row.balance_ves_equivalent }}</small>
                                                            </td>

                                                            <td
                                                                class="text-center"
                                                            >
                                                                <template
                                                                    v-if="
                                                                        row.type ==
                                                                            'document'
                                                                    "
                                                                >
                                                                    {{
                                                                        row.total_credit_notes
                                                                    }}
                                                                </template>
                                                                <template
                                                                    v-else
                                                                >
                                                                    -
                                                                </template>
                                                            </td>

                                                            <td
                                                                class="text-center"
                                                                v-if="
                                                                    columns
                                                                        .retention_amount
                                                                        .visible
                                                                "
                                                            >
                                                                {{
                                                                    row.type ==
                                                                    "document"
                                                                        ? row.retention_amount
                                                                        : "-"
                                                                }}
                                                            </td>

                                                            <td
                                                                class="text-end"
                                                            >
                                                                {{ row.total }}<small v-if="hasSettlementAdjustment(row)" class="d-block">Liquidable: {{ row.total_payable }} · Ajuste: {{ settlementAdjustmentText(row) }}</small><small v-if="row.currency_type_id === 'USD'" class="d-block">Bs. {{ row.total_ves_equivalent }}</small>
                                                            </td>
                                                            <td
                                                                class="text-end"
                                                            >
                                                                <template
                                                                    v-if="
                                                                        row.type ===
                                                                            'document'
                                                                    "
                                                                >
                                                                    <button
                                                                        type="button"
                                                                        style="min-width: 41px"
                                                                        class="btn waves-effect waves-light btn-xs btn-info m-1__2"
                                                                        @click.prevent="
                                                                            clickDocumentPayment(
                                                                                row.id
                                                                            )
                                                                        "
                                                                    >
                                                                        Pagos
                                                                    </button>
                                                                </template>
                                                                <template
                                                                    v-else
                                                                >
                                                                    <button
                                                                        type="button"
                                                                        style="min-width: 41px"
                                                                        class="btn waves-effect waves-light btn-xs btn-info m-1__2"
                                                                        @click.prevent="
                                                                            clickSaleNotePayment(
                                                                                row.id
                                                                            )
                                                                        "
                                                                    >
                                                                        Pagos
                                                                    </button>
                                                                </template>
                                                            </td>
                                                        </tr>
                                                    </template>
                                                </tbody>
                                            </table>
                                            <div>
                                                <el-pagination
                                                    @current-change="loadUnpaid"
                                                    layout="total, prev, pager, next"
                                                    :total="pagination.total"
                                                    :current-page.sync="
                                                        pagination.current_page
                                                    "
                                                    :page-size="
                                                        pagination.per_page
                                                    "
                                                >
                                                </el-pagination>
                                            </div>
                                        </div>
                                        </div>
                                    </div>
                                </div>
                            </section>
                        </div>
                    </div>
                </div>
            </div>
            </div>
            <document-payments
                v-if="mountDocumentPayments"
                :showDialog.sync="showDialogDocumentPayments"
                :documentId="recordId"
                :external="true"
                :configuration="this.configuration"
            ></document-payments>

            <sale-note-payments
                v-if="mountSaleNotePayments"
                :showDialog.sync="showDialogSaleNotePayments"
                :documentId="recordId"
                :external="true"
                :configuration="this.configuration"
            ></sale-note-payments>
        </div>
    </div>
</template>

<script>
// ######## INICIO CALCULOS EXACTOS SAB ########
import {exactValue} from '../../../../../../../resources/js/helpers/exchange-rate-math';
// ######## FIN CALCULOS EXACTOS SAB ########
import DocumentPayments from "@views/documents/partials/payments.vue";
import SaleNotePayments from "@views/sale_notes/partials/payments.vue";
// import DataTable from '../../components/DataTableWithoutPaging.vue'
import queryString from "query-string";

export default {
    props: ["activeEstablishmentId", "typeUser", "configuration", "initialEstablishments"],
    components: { DocumentPayments, SaleNotePayments },
    data() {
        return {
            isVisible: false,
            resource: "finances/unpaid",
            form: {
            },
            customers: [],
            selectedCustomer: null,
            searchingCustomers: false,
            loadingCustomers: false,
            customerSequence: 0,
            recordsSequence: 0,
            filtersLoaded: false,
            filtersLoading: false,
            mountDocumentPayments: false,
            mountSaleNotePayments: false,
            recordId: null,
            records: [],
            summary: {},
            establishments: this.initialEstablishments || [],
            web_platforms: [],
            pickerOptionsDates: {
                disabledDate: time => {
                    time = moment(time).format("YYYY-MM-DD");
                    return this.form.date_start > time;
                }
            },
            pickerOptionsMonths: {
                disabledDate: time => {
                    time = moment(time).format("YYYY-MM");
                    return this.form.month_start > time;
                }
            },
            showDialogDocumentPayments: false,
            showDialogSaleNotePayments: false,
            users: [],
            payment_method_types: [],
            pagination: { current_page: 1, total: 0 },
            loading: false,
            columns: {
                purchase_order: {
                    title: "Orden de compra",
                    visible: false
                },
                web_platforms: {
                    title: "Plataformas web",
                    visible: false
                },
                retention_amount: {
                    title: "Monto Retención",
                    visible: true
                },
                estado: {
                    title: "Estado",
                    visible: false    // o false según lo que quieras por defecto
                }
            },
            showLeftShadow: false,
            showRightShadow: false,
        };
    },
    created() {
        this.loadColumnVisibility();
        this.$eventHub.$on("establishmentChanged", this.updateEstablishment);
        this.$eventHub.$on("outstandingChanged", this.refreshBalances);
        this.$eventHub.$on("reloadDataUnpaid", this.reloadPage);
        this.$eventHub.$on("reloadData", this.onPaymentChange);
        this.initForm();
        this.changePeriod();
    },
    beforeDestroy() {
        this.$eventHub.$off("establishmentChanged", this.updateEstablishment);
        this.$eventHub.$off("outstandingChanged", this.refreshBalances);
        this.$eventHub.$off("reloadDataUnpaid", this.reloadPage);
        this.$eventHub.$off("reloadData", this.onPaymentChange);
        this.recordsSequence++;
        this.customerSequence++;
        this.recordsRequest?.abort();
        this.customerRequest?.abort();
        this.$refs.scrollContainer?.removeEventListener("scroll", this.checkScrollShadows);
    },
    computed: {
        customerOptions() {
            const selected = this.selectedCustomer;
            return !this.searchingCustomers && selected && !this.customers.some(item => item.id === selected.id)
                ? [selected, ...this.customers] : this.customers;
        },
        // ######## INICIO CALCULOS EXACTOS SAB ########
        getCurrentBalance() { return this.summary.VES_balance ?? '0'; },
        getCurrentBalanceUsd() { return this.summary.USD_balance ?? '0'; },
        getTotalRowsUnpaid() { return this.summary.count ?? 0; },
        getTotalAmountUnpaid() { return this.summary.VES_total ?? '0'; },
        getTotalAmountUnpaidUsd() { return this.summary.USD_total ?? '0'; },
        // ######## FIN CALCULOS EXACTOS SAB ########
        canExportResults() {
            return !this.loading && this.getTotalRowsUnpaid > 0;
        }
    },
    async mounted() {
        this.$nextTick(() => {
            const el = this.$refs.scrollContainer;
            if (el) {
                el.addEventListener('scroll', this.checkScrollShadows);
                this.checkScrollShadows();
            }
        });
    },
    methods: {
        hasSettlementAdjustment(row) { return exactValue(row, 'settlement_adjustment').compare('0') !== 0; },
        settlementAdjustmentText(row) {
            const amount = exactValue(row, 'settlement_adjustment');
            const text = amount.decimal();
            if (text !== '0' || amount.compare('0') === 0) return text;
            const fraction = amount.fraction();
            return `${fraction.n}/${fraction.d}`;
        },
        // ######## INICIO CALCULOS EXACTOS SAB ########
        isPositiveBalance(row) { return exactValue(row, 'total_to_pay').compare('0') > 0; },
        // ######## FIN CALCULOS EXACTOS SAB ########

        checkScrollShadows() {
            const el = this.$refs.scrollContainer;
            if (!el) return;

            const scrollLeft = el.scrollLeft;
            const scrollRight = el.scrollWidth - el.clientWidth - scrollLeft;

            this.showLeftShadow = scrollLeft > 1;
            this.showRightShadow = scrollRight > 1;
        },
        getEstado(date_of_due) {
            if (!date_of_due) return "Vigente";
            const hoy = moment().startOf('day');
            const vencimiento = moment(date_of_due, ['YYYY-MM-DD', 'DD/MM/YYYY', 'YYYY/MM/DD', 'DD-MM-YYYY']).startOf('day');
            return vencimiento.isBefore(hoy) ? "Vencido" : "Vigente";
        },
        formatDate(date) {
            if (!date) return null;
            const parsedDate = moment(date, ['YYYY/MM/DD', 'YYYY-MM-DD', 'DD/MM/YYYY', 'DD-MM-YYYY']);
            return parsedDate.isValid()
                ? parsedDate.format("DD-MM-YYYY")
                : null;
        },
        toggleInformation() {
            this.isVisible = !this.isVisible;
            if (this.isVisible && !this.filtersLoaded && !this.filtersLoading) this.filter();
        },
        saveColumnVisibility() {
            localStorage.setItem(
                "columnVisibilityUnpaid",
                JSON.stringify(this.columns)
            );
        },
        loadColumnVisibility() {
            const savedColumns = localStorage.getItem("columnVisibilityUnpaid");
            if (savedColumns) {
                this.columns = JSON.parse(savedColumns);
            }
        },
        changePaymentMethodType() {
            this.loadUnpaid();
        },
        updateEstablishment(id) {
            const branch = Number(id);
            if (!Number.isInteger(branch) || branch <= 0 || branch === this.form.establishment_id) return;
            this.form.establishment_id = branch;
            return this.loadUnpaid();
        },
        initForm() {
            this.form = {
                establishment_id: (this.establishments.find(row => row.id === this.activeEstablishmentId) || this.establishments[0])?.id ?? null,
                period: "between_dates",
                date_start: moment().format("YYYY-MM-DD"),
                date_end: moment().format("YYYY-MM-DD"),
                month_start: moment().format("YYYY-MM"),
                month_end: moment().format("YYYY-MM"),
                customer_id: null,
                user_id: null,
                payment_method_type_id: null,
                date_type: "emission",
            };
        },
        async filter() {
            this.filtersLoading = true;
            try {
                const { data } = await this.$http.get(`/${this.resource}/filter`, { params: { remote_customers: 1 } });
                this.users = data.users;
                this.payment_method_types = data.payment_method_types;
                this.web_platforms = data.web_platforms;
                this.filtersLoaded = true;
            } catch {
                this.$message.error("No se pudieron cargar los filtros. Vuelve a abrirlos para reintentar.");
            } finally {
                this.filtersLoading = false;
            }
        },
        openCustomerSearch(open) {
            this.searchingCustomers = open;
            if (open) return this.searchCustomers("");
            this.customerSequence++;
            this.customerRequest?.abort();
            this.loadingCustomers = false;
        },
        async searchCustomers(search) {
            const sequence = ++this.customerSequence;
            this.customerRequest?.abort();
            this.customerRequest = typeof AbortController === "undefined" ? null : new AbortController();
            this.loadingCustomers = true;
            try {
                const { data } = await this.$http.get(`/${this.resource}/customers`, {
                    params: { search }, signal: this.customerRequest?.signal
                });
                if (sequence === this.customerSequence) this.customers = data;
            } catch {
                if (sequence !== this.customerSequence) return;
                this.customers = [];
                this.$message.error("No se pudieron consultar los clientes.");
            } finally {
                if (sequence === this.customerSequence) this.loadingCustomers = false;
            }
        },
        refreshBalances(register) {
            const ready = register();
            const request = this.loadUnpaid(this.pagination.current_page, ready);
            this.balanceRequest = request;
            request.finally(() => {
                if (this.balanceRequest === request) this.balanceRequest = null;
            });
        },
        reloadPage() {
            if (this.balanceRequest) return this.balanceRequest;
            return this.loadUnpaid(this.pagination.current_page);
        },
        onPaymentChange() {
            if (this.showDialogDocumentPayments || this.showDialogSaleNotePayments) this.reloadPage();
        },
        customIndex(index) {
            return (
                this.pagination.per_page * (this.pagination.current_page - 1) +
                index +
                1
            );
        },
        async loadUnpaid(page = 1, ready = null) {
            const sequence = ++this.recordsSequence;
            this.recordsRequest?.abort();
            this.recordsRequest = typeof AbortController === "undefined" ? null : new AbortController();
            if (!ready) this.loading = true;
            try {
                const { data } = await this.$http.get(`/${this.resource}/records?${this.getQueryParameters(page)}`, {
                    signal: this.recordsRequest?.signal
                });
                if (sequence !== this.recordsSequence) return;
                if (page > 1 && page > data.meta.last_page) return await this.loadUnpaid(Math.max(1, data.meta.last_page), ready);
                if (ready && !await ready()) return;
                if (sequence !== this.recordsSequence) return;
                this.records = data.data;
                this.pagination = { ...data.meta, per_page: Number(data.meta.per_page) };
                this.summary = data.summary;
            } catch {
                if (sequence !== this.recordsSequence) return;
                if (ready) {
                    await ready();
                    if (sequence === this.recordsSequence) this.$message.error("No se pudieron actualizar los saldos.");
                    return;
                }
                this.records = [];
                this.summary = {};
                this.pagination = { current_page: 1, total: 0 };
                this.$message.error("No se pudieron cargar las cuentas por cobrar.");
            } finally {
                if (ready) ready();
                if (sequence === this.recordsSequence) this.loading = false;
            }
        },
        getQueryParameters(page) {
            return queryString.stringify({ page, ...this.form });
        },
        clickDocumentPayment(recordId) {
            this.recordId = recordId;
            this.mountDocumentPayments = true;
            this.$nextTick(() => { this.showDialogDocumentPayments = true; });
        },
        clickSaleNotePayment(recordId) {
            this.recordId = recordId;
            this.mountSaleNotePayments = true;
            this.$nextTick(() => { this.showDialogSaleNotePayments = true; });
        },
        clickDownloadDispatch(download) {
            window.open(download, "_blank");
        },
        clickDownload(type) {
            if (!this.canExportResults) {
                return;
            }

            let query = queryString.stringify({
                ...this.form
            });

            if (type == "pdf") {
                return window.open(
                    `/${this.resource}/${type}/?${query}`,
                    "_blank"
                );
            }

            window.open(`/reports/no_paid/${type}/?${query}`, "_blank");
        },
        clickDownloadPaymentMethod() {
            if (!this.canExportResults) {
                return;
            }

            let query = queryString.stringify({
                ...this.form
            });
            window.open(
                `/${this.resource}/report-payment-method-days?${query}`,
                "_blank"
            );
        },
        clickOpen() {
            if (!this.canExportResults) {
                return;
            }
            window.open(`/${this.resource}/unpaidall`, "_blank");
        },
        changeCustomerUnpaid(id) {
            this.selectedCustomer = this.customers.find(item => item.id === id) || null;
            this.loadUnpaid();
        },
        changeUser() {
            this.loadUnpaid();
        },
        changePurchaseOrder() {
            this.form.purchase_order = this.form.purchase_order || null;
            this.loadUnpaid();
        },
        changeWebPlatform() {
            this.loadUnpaid();
        },
        changeDisabledDates() {
            if (this.form.date_end < this.form.date_start) {
                this.form.date_end = this.form.date_start;
            }
            this.loadUnpaid();
        },
        changeDisabledMonths() {
            if (this.form.month_end < this.form.month_start) {
                this.form.month_end = this.form.month_start;
            }
            this.loadUnpaid();
        },
        changePeriod() {
            if (this.form.period === "month") {
                this.form.month_start = moment().format("YYYY-MM");
                this.form.month_end = moment().format("YYYY-MM");
            }
            if (this.form.period === "between_months") {
                this.form.month_start = moment()
                    .startOf("year")
                    .format("YYYY-MM"); //'2019-01';
                this.form.month_end = moment()
                    .endOf("year")
                    .format("YYYY-MM");
            }
            if (this.form.period === "date") {
                this.form.date_start = moment().format("YYYY-MM-DD");
                this.form.date_end = moment().format("YYYY-MM-DD");
            }
            if (this.form.period === "between_dates") {
                this.form.date_start = moment()
                    .startOf("month")
                    .format("YYYY-MM-DD");
                this.form.date_end = moment()
                    .endOf("month")
                    .format("YYYY-MM-DD");
            }
            this.loadUnpaid();
        }
    }
};
</script>

<!-- ######## FIN MIGRACIÓN MONEDA VENEZUELA ######## -->
