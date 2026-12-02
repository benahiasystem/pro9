<template>
    <div class="card card-config">
        <div class="card-header bg-info">
            <h3 class="my-0">Certificado QZ Tray</h3>
        </div>
        <div class="card-body">
            <p>Cargue el certificado X.509 y su clave privada PEM para firmar los tickets de esta empresa.</p>
            <div class="row">
                <div class="col-md-6 mb-3">
                    <label>Certificado público</label>
                    <el-input :value="files.digital_qztray" readonly placeholder="digital-certificate.txt">
                        <el-upload slot="append"
                                   name="digital_qztray"
                                   :headers="headers"
                                   :on-success="uploaded"
                                   :on-error="uploadError"
                                   :show-file-list="false"
                                   action="/certificates-qztray/uploads">
                            <el-button aria-label="Cargar certificado público" icon="el-icon-upload" type="primary" />
                        </el-upload>
                    </el-input>
                </div>
                <div class="col-md-6 mb-3">
                    <label>Clave privada</label>
                    <el-input :value="files.private_qztray" readonly placeholder="private-key.pem">
                        <el-upload slot="append"
                                   name="private_qztray"
                                   :headers="headers"
                                   :on-success="uploaded"
                                   :on-error="uploadError"
                                   :show-file-list="false"
                                   action="/certificates-qztray/uploads">
                            <el-button aria-label="Cargar clave privada" icon="el-icon-upload" type="primary" />
                        </el-upload>
                    </el-input>
                </div>
            </div>
            <el-button v-if="files.digital_qztray || files.private_qztray"
                       size="small" type="danger" @click="removeFiles">
                Eliminar ambos archivos
            </el-button>
        </div>
    </div>
</template>

<script>
import { deletable } from '../../../../mixins/deletable';

export default {
    mixins: [deletable],
    data() {
        return {
            headers: headers_token,
            files: { digital_qztray: null, private_qztray: null },
        };
    },
    created() {
        this.loadFiles();
    },
    methods: {
        async loadFiles() {
            try {
                const { data } = await this.$http.get('/certificates-qztray/record');
                const [certificate] = data.record;
                this.files.digital_qztray = certificate.digital_certificate_qztray;
                this.files.private_qztray = certificate.private_certificate_qztray;
            } catch {
                this.$message.error('No se pudo consultar la configuración de QZ Tray.');
            }
        },
        uploaded(response) {
            this.files[response.type] = response.name;
            this.$message.success(response.message);
        },
        uploadError(error) {
            let message = 'No se pudo cargar el archivo de QZ Tray.';
            try {
                message = JSON.parse(error.message).message || message;
            } catch {
                // El servidor también puede devolver una página de error.
            }
            this.$message.error(message);
        },
        async removeFiles() {
            await this.destroy('/certificates-qztray');
            await this.loadFiles();
        },
    },
};
</script>
