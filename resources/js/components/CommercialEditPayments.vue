<template>
    <!-- ######## INICIO PAGOS EN EDICION COMERCIAL ######## -->
    <section class="commercial-payment-section col-12 col-lg-7 ms-auto mt-3">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <h4 class="mb-0">{{ title }}</h4>
            <button type="button" class="btn btn-link" @click="$emit('add')">+ Agregar pago</button>
        </div>
        <small v-if="referential" class="d-block mb-2">El movimiento de caja o banco se registra al generar el comprobante.</small>
        <div v-if="rows.length" class="table-responsive">
            <table class="table table-sm commercial-payment-table" :aria-label="title">
                <thead>
                    <tr>
                        <th scope="col">Método de pago</th>
                        <th scope="col">Destino</th>
                        <th scope="col">Referencia</th>
                        <th scope="col">Total entregado</th>
                        <th scope="col"><span class="visually-hidden">Acciones</span></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(row, index) in rows" :key="row.draftKey || index">
                        <template v-if="row.draftKey">
                            <td>
                                <el-select v-model="row.payment_method_type_id" @change="$emit('method-changed', row)">
                                    <el-option v-for="method in availableMethods" :key="method.id" :value="method.id" :label="method.description" />
                                </el-select>
                                <small v-if="!row.payment_method_type_id" class="text-muted">Seleccione un método de pago.</small>
                            </td>
                            <td>
                                <el-select v-model="row.payment_destination_id" filterable>
                                    <el-option v-for="destination in destinationsFor(row)" :key="destination.id" :value="destination.id" :label="destination.description" />
                                </el-select>
                            </td>
                            <td><el-input v-model="row.reference" /></td>
                            <td>
                                <receipt-currency-fields :row="row" :methods="methods" :document-currency="documentCurrency"
                                    :document-rate="documentRate" direct-receipt @received-edited="$emit('received-edited', row)" />
                            </td>
                            <td>
                                <button type="button" class="btn btn-danger btn-xs" aria-label="Quitar pago" @click="$emit('remove', index)">
                                    <i class="fa fa-trash" aria-hidden="true"></i>
                                </button>
                            </td>
                        </template>
                        <template v-else>
                            <td>{{ row.payment_method_snapshot?.description || row.payment_method_type?.description || methodName(row) }}</td>
                            <td>{{ row.payment_destination_description || destinationName(row) }}</td>
                            <td>{{ row.reference }}</td>
                            <td>
                                <span>{{ row.original_amount ?? row.payment }} {{ row.currency_type_id || documentCurrency }}</span>
                                <small v-if="row.currency_type_id && row.currency_type_id !== documentCurrency" class="d-block">
                                    Aplicado {{ row.payment }} {{ documentCurrency }}
                                </small>
                                <small v-if="row.exchange_rate" class="d-block">Tasa {{ row.exchange_rate }}</small>
                            </td>
                            <td></td>
                        </template>
                    </tr>
                </tbody>
            </table>
        </div>
        <div class="text-end" aria-live="polite">
            <span>Pagado <strong>{{ summary.paid }}</strong></span>
            <span class="ms-2 text-danger">Falta <strong>{{ summary.missing }}</strong></span>
        </div>
    </section>
    <!-- ######## FIN PAGOS EN EDICION COMERCIAL ######## -->
</template>

<script>
import ReceiptCurrencyFields from './ReceiptCurrencyFields.vue'
import {classifiedDestinations} from '../helpers/payment-classification'

export default {
    components: {ReceiptCurrencyFields},
    props: {
        rows: {type: Array, required: true},
        methods: {type: Array, required: true},
        destinations: {type: Array, required: true},
        documentCurrency: String,
        documentRate: {},
        summary: {type: Object, required: true},
        referential: Boolean,
    },
    computed: {
        title() { return this.referential ? 'Pagos referenciales' : 'Pagos' },
        availableMethods() {
            return this.methods.filter(method => [true, 1, '1'].includes(method.is_active) && ['cash', 'account'].includes(method.collection_kind))
        },
    },
    methods: {
        destinationsFor(row) {
            return classifiedDestinations(this.destinations, this.methods, row, this.documentCurrency)
        },
        methodName(row) {
            return this.methods.find(method => String(method.id) === String(row.payment_method_type_id))?.description || row.payment_method_type_id
        },
        destinationName(row) {
            return this.destinations.find(destination => String(destination.id) === String(row.payment_destination_id))?.description ||
                (row.payment_destination_id === 'cash' ? 'Caja' : row.payment_destination_id)
        },
    },
}
</script>

<style scoped src="./commercial-payment-section.css"></style>
