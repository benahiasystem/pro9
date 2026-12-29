<template>
    <section class="summary-board">
        <p v-if="busy" role="status">Consultando…</p>
        <template v-else-if="seller">
            <p v-if="data.open !== null">Mi caja está {{ data.open ? 'abierta' : 'cerrada' }}.</p>
            <div class="shortcuts">
                <button v-for="id in data.actions" :key="id" @click="$emit('open', id)">{{ titles[id] }}</button>
            </div>
            <p v-if="!data.actions || !data.actions.length">No hay accesos disponibles para tu perfil.</p>
        </template>
        <template v-else-if="data.sales != null">
            <h2>Resultados de mi sucursal</h2>
            <div class="summary-values">
                <article><span>Ventas totales</span><strong>VES {{ data.sales }}</strong></article>
                <article><span>Compras</span><strong>VES {{ data.purchases }}</strong></article>
                <article><span>Ventas acumuladas · {{ data.year }}</span><strong>VES {{ data.annual }}</strong></article>
            </div>
            <div class="summary-tables">
                <div>
                    <h3>Desglose de ventas</h3>
                    <table><tbody>
                        <tr><td>Facturas y ajustes</td><td>VES {{ data.invoices }}</td></tr>
                        <tr><td>Notas de venta</td><td>VES {{ data.notes }}</td></tr>
                    </tbody></table>
                    <h3>Variación frente al período anterior</h3>
                    <table><tbody>
                        <tr><td>Ventas</td><td>{{ data.salesChange }} %</td></tr>
                        <tr><td>Compras</td><td>{{ data.purchaseChange }} %</td></tr>
                    </tbody></table>
                </div>
                <div>
                    <h3>Medios de cobro</h3>
                    <table v-if="data.payments.length"><tbody>
                        <tr v-for="method in data.payments" :key="method.name"><td>{{ method.name }}</td><td>VES {{ method.amount }}</td></tr>
                    </tbody></table>
                    <p v-else>Sin cobros en el período.</p>
                </div>
            </div>
            <h3>Existencias bajas actuales · {{ data.stockCount }}</h3>
            <p v-if="data.stockCount > data.stock.length">Se muestran los diez productos con menor existencia.</p>
            <table v-if="data.stock.length">
                <thead><tr><th>Producto</th><th>Mínimo</th><th>Existencia</th></tr></thead>
                <tbody><tr v-for="(item, index) in data.stock" :key="index">
                    <td>{{ item.name }}</td><td>{{ item.minimum }}</td><td>{{ item.stock }}</td>
                </tr></tbody>
            </table>
        </template>
    </section>
</template>
<script>
export default {
    props: ['data', 'titles', 'seller', 'busy'],
}
</script>
