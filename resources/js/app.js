import './bootstrap';
import './mobile-app-behavior';

import Vue from 'vue'
import { catalogImage } from './tenant/catalog-images';
Vue.directive('catalog-image', catalogImage);
// ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
import { installPrivateMedia } from './tenant/private-media.mjs';
installPrivateMedia(Vue, Vue.prototype.$http);
// ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
import store from './store'
import DisplayPriceInput from './components/DisplayPriceInput.vue'
import { formatDisplayPrice, priceDisplayDecimals } from './helpers/price-display'
import { posPriceAmount } from './helpers/pos-invoice-line'

import ElementUI from 'element-ui'

import lang from 'element-ui/lib/locale/lang/es'
import locale from 'element-ui/lib/locale'

// Agrega remote-search (input con debounce) a el-input, antes de Vue.use(ElementUI)
import './vendor/element-input-remote-search'

// Cargar Bootstrap PRIMERO
import 'bootstrap/dist/css/bootstrap.min.css';
import 'bootstrap/dist/js/bootstrap.bundle.js'; // Incluye Popper

// Luego Element UI
import '../sass/element-ui.scss';
import 'element-ui/lib/theme-chalk/index.css';
import '../sass/tenant-controls.scss';
import { MessageBox } from 'element-ui'
import Swal from 'sweetalert2'

// Personalizar textos del idioma español
lang.el.select.noData = 'No se encontraron resultados'
lang.el.cascader.noData = 'No se encontraron resultados'
lang.el.transfer.noData = 'No se encontraron resultados'
lang.el.table.emptyText = 'No se encontraron resultados'
lang.el.tree.emptyText = 'No se encontraron resultados'
lang.el.empty.description = 'No se encontraron resultados'

locale.use(lang)

ElementUI.Select.computed.readonly = function () {
    const isIE = !this.$isServer && !Number.isNaN(Number(document.documentMode));
    return !(this.filterable || this.multiple || !isIE) && !this.visible;
};

ElementUI.Tooltip.props.transition.default = '';
ElementUI.Tooltip.methods.hide = function () {
    this.setExpectedState(false);
    this.handleClosePopper();
};

export default ElementUI;

Vue.use(ElementUI, { size: 'small' })
// Interceptor global: sesión vencida por inactividad (419)
let sessionExpiredShown = false;
Vue.prototype.$eventHub = new Vue()
window.$eventHub = Vue.prototype.$eventHub

// Tenant app: only tenant components here
import './tenant-components'
import { syncOutstanding } from './helpers/outstanding-sync'
if (Vue.prototype.$http) {
    syncOutstanding(Vue.prototype.$http, window.$eventHub, document.querySelector('meta[name="sab-outstanding-user"]')?.content)
    Vue.prototype.$http.interceptors.response.use(
        response => response,
        error => {
            if (error.response && error.response.status === 419 && !sessionExpiredShown) {
                sessionExpiredShown = true;
                Swal.fire({
                    title: 'Sesión cerrada por inactividad',
                    text: 'Por seguridad tu sesión expiró. Pulsa Continuar para recargar y seguir trabajando.',
                    icon: 'warning',
                    confirmButtonText: 'Continuar',
                    confirmButtonColor: '#5b21b6', // morado tipo botón Guardar
                    allowOutsideClick: false,
                    allowEscapeKey: false
                }).then(() => window.location.reload());
                return new Promise(() => {});
            }
            return Promise.reject(error);
        }
    );
}

// Importar scripts migrados desde dom-fixes.js
import { applyThemeAndShowContent, setupHeaderDomEvents, setupEcommerceAuthHandlers, updateTenantPageTitle } from './tenant/dom-fixes';

// Inicializar lógica DOM migrada
if (window && window.vc_visual) {
    applyThemeAndShowContent(window.vc_visual.sidebar_theme, window.vc_visual.black_theme);
} else {
    applyThemeAndShowContent();
}
setupHeaderDomEvents();
setupEcommerceAuthHandlers();
updateTenantPageTitle();

// System reports moved to system.js


import VueClipboard from 'vue-clipboard2'
Vue.use(VueClipboard)


Vue.component('apexchart', async () => {
    const { default: charts } = await import('vue-apexcharts')
    Vue.use(charts)
    return charts
})

// Nunca recargar automáticamente una venta o un formulario en curso.
let loadWarning
window.addEventListener('vite:preloadError', () => {
    if (loadWarning) return
    loadWarning = ElementUI.Message({
        type: 'error',
        message: 'No se pudo cargar parte de la pantalla. Verifica la conexión y recarga cuando hayas protegido tus datos pendientes.',
        duration: 0,
        showClose: true,
        onClose: () => { loadWarning = null }
    })
})


import moment from 'moment';

// Formato de fecha/hora configurable por el usuario (Configuración general > formato).
// El valor vive en store.state.config (hidratado desde el backend vía getCollectionData)
// y se almacena como token de moment.js. Si todavía no está disponible se usa el
// formato histórico para no alterar la vista en instalaciones existentes.
const DATE_PARSE_FORMATS = ['YYYY-MM-DD HH:mm:ss', moment.ISO_8601, 'YYYY-MM-DD', 'DD-MM-YYYY', 'DD/MM/YYYY'];
const TIME_PARSE_FORMATS = ['HH:mm:ss', 'HH:mm', moment.ISO_8601];

function configDateFormat() {
    return (store.state.config && store.state.config.date_format) || 'DD-MM-YYYY';
}

function configTimeFormat() {
    return (store.state.config && store.state.config.time_format) || 'HH:mm:ss';
}

// Las fechas llegan en formatos mixtos según la vista (ISO desde unas, DD-MM-YYYY desde
// otras), por eso se intenta primero un parseo estricto multi-formato y, si falla, se cae
// al parseo permisivo de moment (comportamiento previo del filtro).
function parseFlexible(value, formats) {
    const m = moment(value, formats, true);
    return m.isValid() ? m : moment(value);
}

// El resto (MM, HH, hh, mm, ss) coincide. Esta función traduce el token guardado
// (moment) al token que entiende el prop `format` de el-date-picker.
// IMPORTANTE: solo afecta el display del input; el `value-format` (lo que va al backend)
// se mantiene en ISO en cada componente que lo usa, así la request al backend no cambia.
function momentToElementUIFormat(token) {
    if (!token) return '';
    return String(token).replace(/YYYY/g, 'yyyy').replace(/DD/g, 'dd').replace(/\bA\b/g, 'a');
}

Vue.component('display-price-input', DisplayPriceInput)
Vue.mixin({
    methods: {
        displayPosUnitPrice(item) {
            try {
                return this.displayUnitPrice(posPriceAmount(item).fraction())
            } catch (_) {
                return this.displayUnitPrice(item?.sale_unit_price)
            }
        },
        displayUnitPrice(record, field, options = {}) {
            return formatDisplayPrice(record, field, {
                decimals: this.$store?.state.config?.price_display_decimals ?? priceDisplayDecimals(),
                ...options,
            })
        },
    },
})

Vue.mixin({
    computed: {
        dpDateFormat() {
            return momentToElementUIFormat(configDateFormat());
        },
        dpTimeFormat() {
            return momentToElementUIFormat(configTimeFormat());
        }
    }
});

Vue.mixin({
    filters: {
        toDecimals(number, decimal = 2) {
            return Number(number).toFixed(decimal);
        },
        DecimalText: function (number, decimal = 2) {
            return isNaN(parseFloat(number)) ? number : Number(number).toFixed(decimal);
        },
        toDate(date) {
            if (date) {
                return parseFlexible(date, DATE_PARSE_FORMATS).format(configDateFormat());
            }
            return '';
        },
        toTime(time) {
            if (time) {
                const fmt = configTimeFormat();
                if (typeof time === 'string' && time.length === 5) {
                    return moment(time + ':00', 'HH:mm:ss').format(fmt);
                }
                return parseFlexible(time, TIME_PARSE_FORMATS).format(fmt);
            }
            return '';
        },
        pad(value, fill = '', length = 3) {
            if (value) {
                return String(value).padStart(length, fill);
            }
            return value;
        }
    },
    methods: {
        axiosError(error) {
            const response = error.response;
            const status = response.status;
            if (status === 422) {
                this.errors = response.data
            }
            if (status === 500) {
                this.$message({
                    type: 'info',
                    message: response.data.message
                  });
            }
        },
        getResponseValidations(success = true, message = null)
        {
            return {
                success: success,
                message: message
            }
        },
        generalSleep(ms) {
            return new Promise(resolve => setTimeout(resolve, ms))
        }
    }
})
const mainWrapper = document.getElementById('main-wrapper');
if (mainWrapper) {
    new Vue({
        store: store,
        el: '#main-wrapper'
    });
}

const sidebarMultiUserRoots = document.querySelectorAll('.sidebar-multi-user-selector-container');
if (sidebarMultiUserRoots && sidebarMultiUserRoots.length) {
    sidebarMultiUserRoots.forEach((el) => {
        new Vue({
            store: store,
            el: el
        });
    });
}

const sidebarSearchRoot = document.getElementById('sidebar-search-root');
if (sidebarSearchRoot) {
    new Vue({
        store: store,
        el: '#sidebar-search-root',
        template: '<tenant-sidebar-search />',
    });
}

const sidebarMenuConfigRoot = document.getElementById('sidebar-menu-config-root');
if (sidebarMenuConfigRoot) {
    new Vue({
        store: store,
        el: '#sidebar-menu-config-root',
        template: '<tenant-sidebar-menu-config />',
    });
}

const mozoAccessModalRoot = document.getElementById('mozo-access-modal-root');
if (mozoAccessModalRoot) {
    new Vue({
        store: store,
        el: '#mozo-access-modal-root',
        data() {
            return {
                showMozoAccessDialog: false,
            };
        },
        created() {
            this.$eventHub.$on('openMozoAccessModal', () => {
                this.showMozoAccessDialog = true;
            });
            this.$eventHub.$on('closeMozoAccessModal', () => {
                this.showMozoAccessDialog = false;
            });
        },
        template: '<tenant-restaurant-mozo-access-modal :show-dialog.sync="showMozoAccessDialog" />',
    });
}
// Mantener viva la sesión mientras la pestaña esté abierta
setInterval(() => {
    if (Vue.prototype.$http) {
        Vue.prototype.$http.get('/keep-alive').catch(() => {});
    }
}, 5 * 60 * 1000);