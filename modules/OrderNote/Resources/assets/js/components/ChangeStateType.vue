<template>
  <div>
    <template v-if="state != '11'">
      <template v-for="(state_type, index) in state_types">
        <button :key="index" @click="send(state_type.id)"
                type="button"
                class="btn waves-effect waves-light btn-xs"
                :class="state_type.class"
                v-if="state_type.id != state">
          {{ state_type.description }}
        </button>
      </template>
    </template>
  </div>
</template>

<script>
export default {
  props: ['state', 'id'],
  data() {
    return {
      resource: 'order-notes',
      state_types: [
        {id:'01', description: 'Pendiente', class: 'btn-warning'},
        {id:'03', description: 'Por Entregar', class: 'btn-info'},
        {id:'05', description: 'Entregado', class: 'btn-success'}
      ],
    }
  },
  methods: {
    send(id) {
      this.$http.get(`${this.resource}/state-type/${id}/${this.id}`)
        .then(response => {
          if (response.data.success) {
            this.$message.success(response.data.message)
            this.reload()
          } else {
            this.$message.error('No se guardaron los cambios')
          }
        })
        .catch(error => {
          const message = error && error.response && error.response.data && error.response.data.message
          this.$message.error(message || 'No se pudo actualizar el estado del pedido')
        })
    },
    reload(){
      this.$eventHub.$emit('reloadData')
    }
  }
}
</script>
