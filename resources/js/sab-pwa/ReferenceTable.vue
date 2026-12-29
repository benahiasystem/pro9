<template>
    <section :aria-label="units ? 'Unidades de medida' : 'Monedas'">
        <label v-if="units">Estado de las unidades
            <select v-model="status" :disabled="busy">
                <option value="all">Todas</option>
                <option value="on">Activas</option>
                <option value="off">Inactivas</option>
            </select>
        </label>
        <form v-if="draft" class="editor" @submit.prevent="$emit('save', draft)">
            <strong>Editar {{ draft.id }}</strong>
            <label>Descripción<input v-model.trim="draft.description" required maxlength="255" :disabled="busy"></label>
            <label>Símbolo<input v-model.trim="draft.symbol" required maxlength="255" :disabled="busy"></label>
            <label><input v-model="draft.active" type="checkbox" :disabled="busy"> Activa</label>
            <div>
                <button :disabled="busy">Guardar</button>
                <button class="light" type="button" :disabled="busy" @click="$emit('edit', null)">Cancelar</button>
            </div>
        </form>
        <p role="status">{{ busy ? 'Consultando…' : notice }}</p>
        <div v-if="!busy" class="panel">
            <p v-if="!visible.length">No se encontraron resultados.</p>
            <table v-else>
                <thead><tr>
                    <th>Código</th><th>Descripción</th><th>Símbolo</th><th v-if="units">Código HKA</th>
                    <th>Activa</th><th>Acción</th>
                </tr></thead>
                <tbody><tr v-for="row in visible" :key="row.id">
                    <td>{{ row.id }}</td><td>{{ row.description }}</td><td>{{ row.symbol }}</td>
                    <td v-if="units">{{ row.hka_code }}</td><td>{{ row.active ? 'Sí' : 'No' }}</td>
                    <td>
                        <button v-if="units" class="light" :disabled="row.reserved"
                            @click="$emit('save', { id: row.id, active: !row.active })">
                            {{ row.reserved ? 'Reservada' : row.active ? 'Desactivar' : 'Activar' }}
                        </button>
                        <button v-else class="light" :disabled="!!draft" @click="$emit('edit', {...row})">Editar</button>
                    </td>
                </tr></tbody>
            </table>
        </div>
    </section>
</template>
<script>
export default {
    props: ['units', 'rows', 'draft', 'busy', 'notice'],
    data: () => ({ status: 'on' }),
    computed: {
        visible() {
            if (!this.units || this.status === 'all') return this.rows
            return this.rows.filter(row => row.active === (this.status === 'on'))
        },
    },
}
</script>
