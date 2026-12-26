<template>
    <el-dialog :title="titleDialog" :visible="showDialog"   @close="close"   append-to-body destroy-on-close top="7vh">
        <form autocomplete="off" @submit.prevent="submit">
            <div class="form-body">
                <div class="row">
                    <div class="col-md-12" >
                        <div class="form-group" >
                            <deferred-classic-editor v-if="showDialog" v-model="form.terms_condition" />
                        </div>
                    </div>
                </div>
            </div>
            <div class="form-actions text-end pt-2 mt-2">
                <el-button class="second-buton" @click.prevent="close()">Cerrar</el-button>
                <el-button type="primary" @click.prevent="clickSubmit">Guardar</el-button>
            </div>
        </form>
    </el-dialog>
</template>

<script>

    import DeferredClassicEditor from '@components/DeferredClassicEditor.vue'

    export default {
        components: { DeferredClassicEditor },
        props: ['showDialog', 'form'],
        data() {
            return { titleDialog: 'Términos y condiciones' }
        },
        methods: {
            clickSubmit(){
                this.$eventHub.$emit('submitFormConfigurations', this.form)
                this.close()
            },
            close() {
                this.$emit('update:showDialog', false)
            },
        }
    }
</script>
