<template>
    <div>
        <div class="page-header pe-0">
            <h2><a href="/list-reports">
                <svg  xmlns="http://www.w3.org/2000/svg" style="margin-top: -5px;" width="24"  height="24"  viewBox="0 0 24 24"  fill="none"  stroke="currentColor"  stroke-width="2"  stroke-linecap="round"  stroke-linejoin="round"  class="icon icon-tabler icons-tabler-outline icon-tabler-file-analytics"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M14 3v4a1 1 0 0 0 1 1h4" /><path d="M17 21h-10a2 2 0 0 1 -2 -2v-14a2 2 0 0 1 2 -2h7l5 5v11a2 2 0 0 1 -2 2z" /><path d="M9 17l0 -5" /><path d="M12 17l0 -1" /><path d="M15 17l0 -3" /></svg>
            </a></h2>
            <ol class="breadcrumbs">
                <li class="active"><span> Consolidado de ventas por producto </span></li>
            </ol>
        </div>
        <div class="card mb-0 pt-2 pt-md-0 tab-content-default row-new">
            <div class="card mb-0">
                <div class="card-body">
                    <h3>Consolidado de ventas por producto</h3>
                    <data-table :resource="resource">
                        <template #heading="{ products }">
                            <tr>
                                <th>Producto</th>
                                <template v-if="!products">
                                    <th>Fecha</th><th>Tipo</th><th>Documento</th><th>Cliente</th><th>Vendedor</th>
                                </template>
                                <th>Código interno</th><th>Unidad</th><th>Categoría</th><th>Marca</th>
                                <th v-if="products" class="text-end">Vendida</th>
                                <th v-if="products" class="text-end">Devuelta</th>
                                <th class="text-end">Cantidad neta</th>
                                <th v-if="products" class="text-end">Precio promedio</th>
                                <th v-for="(label, field) in amounts" :key="field" class="text-end">{{ label }}</th>
                                <th class="text-end">Total (Bs.)</th>
                                <th v-if="products" class="text-end">Participación</th>
                                <th class="text-end">Moneda original</th>
                            </tr>
                        </template>
                        <template #default="{ row, products }">
                            <tr :key="row.report_key">
                                <td>{{ row.item_description }}</td>
                                <template v-if="!products">
                                    <td>{{ row.date_of_issue }}</td><td>{{ row.document_type }}</td>
                                    <td>{{ documentNumberFull(row.series, row.number) }}</td>
                                    <td>{{ row.customer_name || '—' }}</td><td>{{ row.seller_name || '—' }}</td>
                                </template>
                                <td>{{ row.item_internal_id }}</td><td>{{ row.item_unit_type_id }}</td>
                                <td>{{ row.category_name || '—' }}</td><td>{{ row.brand.name || '—' }}</td>
                                <td v-if="products" class="text-end">{{ row.sold_quantity }}</td>
                                <td v-if="products" class="text-end">{{ row.returned_quantity }}</td>
                                <td class="text-end">{{ row.quantity }}</td>
                                <td v-if="products" class="text-end">{{ amount(row, 'average_price') }}</td>
                                <td v-for="(label, field) in amounts" :key="field" class="text-end">{{ amount(row, field) }}</td>
                                <td class="text-end">
                                    <strong>{{ amount(row, 'total_sale') }}</strong>
                                    <details><summary>Desglose en Bs.</summary>
                                        <div v-for="(label, field) in componentLabels" :key="field">{{ label }} {{ row[field] }}</div>
                                    </details>
                                </td>
                                <td v-if="products" class="text-end">{{ row.sales_share === null ? '—' : amount(row, 'sales_share') + ' %' }}</td>
                                <td class="text-end">
                                    <div v-for="(value, currency) in row.currency_totals" :key="currency">
                                        {{ currency }} {{ amount(row, 'total_' + currency.toLowerCase()) }}
                                    </div>
                                </td>
                            </tr>
                        </template>
                    </data-table>
                </div>
            </div>

        </div>
    </div>
</template>

<script>
import { documentNumberFull } from "../../../../../../../resources/js/helpers/document-number";

    import DataTable from '../../components/DataTableSalesConsolidated.vue'

    export default {
        components: {DataTable},
        data() {
            return {
                resource: 'reports/sales-consolidated',
                amounts: {gross_sale: 'Venta bruta', discount: 'Descuentos', charge: 'Cargos',
                    net_sale: 'Venta neta sin IVA', iva: 'IVA', other_adjustments: 'Otros ajustes'},
                // ######## INICIO CALCULOS EXACTOS SAB ########
                componentLabels: {line_total: 'Partidas', header_discount: 'Descuentos de cabecera (restar)',
                    header_charge: 'Cargos de cabecera', header_iva_adjustment: 'Ajuste de IVA',
                    header_other_taxes: 'Otros impuestos de cabecera', header_prepayment: 'Anticipos (restar)'},
                // ######## FIN CALCULOS EXACTOS SAB ########

            }
        },
        methods: {
            documentNumberFull,
            amount(row, field) {
                const value = row.display[field]
                if (value == null) return '—'
                const [whole, fraction] = value.split('.')
                return whole.replace(/\B(?=(\d{3})+(?!\d))/g, '.') + ',' + fraction
            }
        }
    }
</script>
<style>
.sales-table th, .sales-table td { white-space: nowrap; font-variant-numeric: tabular-nums; }
.sales-table th:first-child, .sales-table td:first-child {
    position: sticky;
    left: 0;
    z-index: 1;
    background: var(--bs-body-bg, white);
    color: var(--bs-body-color, #333);
    min-width: 10rem;
    max-width: 16rem;
    white-space: normal;
    overflow-wrap: anywhere;
}
</style>
