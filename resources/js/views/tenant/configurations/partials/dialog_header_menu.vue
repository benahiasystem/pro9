<template>
    <div class="d-none ms-1 d-lg-block">
        <nav v-if="canEdit || shortcuts.length || menu.menu_extra_1?.link || menu.menu_extra_2?.link" class="header-shortcuts" aria-label="Accesos directos">
            <a v-for="shortcut in shortcuts" :key="shortcut.slot"
                class="header-shortcut" :href="shortcut.route_path"
                :title="shortcut.description" :aria-label="shortcut.description"
                data-placement="bottom" data-toggle="tooltip">
                <svg v-if="shortcut.iconPath" aria-hidden="true" width="18" height="18"
                    viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"
                    stroke-linecap="round" stroke-linejoin="round">
                    <path :d="shortcut.iconPath" />
                </svg>
                <span v-else class="shortcut-icon" aria-hidden="true" v-html="getIcon(shortcut.icon_id)"></span>
                <span>{{ shortcut.label }}</span>
            </a>
            <a
              v-if="menu.menu_extra_1 && menu.menu_extra_1.link && menu.menu_extra_1.link !== ''"
              :href="menu.menu_extra_1.link"
              :title="getDomain(menu.menu_extra_1.link)"
              class="header-shortcut"
              data-placement="bottom"
              data-toggle="tooltip"
              target="_blank"
              rel="noopener noreferrer"
            >
              <span class="favicon-wrap">
                <img
                  v-if="faviconOk.extra1 && currentFavicon('extra1')"
                  :src="currentFavicon('extra1')"
                  width="18" height="18" alt="favicon" referrerpolicy="no-referrer"
                  @load="onFaviconLoad('extra1')"
                  @error="onFaviconError('extra1')"
                />
                <span v-else v-html="defaultLinkSvg"></span>
              </span>
              <span>{{ menu.menu_extra_1.initials || 'LK1' }}</span>
            </a>

            <a
              v-if="menu.menu_extra_2 && menu.menu_extra_2.link && menu.menu_extra_2.link !== ''"
              :href="menu.menu_extra_2.link"
              :title="getDomain(menu.menu_extra_2.link)"
              class="header-shortcut"
              data-placement="bottom"
              data-toggle="tooltip"
              target="_blank"
              rel="noopener noreferrer"
            >
              <span class="favicon-wrap">
                <img
                  v-if="faviconOk.extra2 && currentFavicon('extra2')"
                  :src="currentFavicon('extra2')"
                  width="18" height="18" alt="favicon" referrerpolicy="no-referrer"
                  @load="onFaviconLoad('extra2')"
                  @error="onFaviconError('extra2')"
                />
                <span v-else v-html="defaultLinkSvg"></span>
              </span>
              <span>{{ menu.menu_extra_2.initials || 'LK2' }}</span>
            </a>
            <button v-if="canEdit" type="button" class="header-shortcut" title="Editar accesos directos"
                aria-label="Editar accesos directos" data-placement="bottom" data-toggle="tooltip"
                @click="showDialog = true">
                <svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none"
                    stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
                    <path d="m4 16-.8 4.8L8 20 20 8a2.8 2.8 0 0 0-4-4L4 16Zm10.5-10.5 4 4" />
                </svg>
            </button>
        </nav>
        <el-dialog
            :visible="showDialog"
            title="Accesos Directos"
            top="20vh"
            width="40%"
            @close="close"
        >
            <el-form :model="form">
                <el-form-item class="d-flex" :label-width="formLabelWidth" label="Menu 1">
                    <el-select v-model="form.menu_a" placeholder="Acceso no seleccionado">
                        <el-option
                            v-for="option in modules"
                            :key="option.id"
                            :label="
                                routeNames[option.route_path] ||
                                    option.route_path
                            "
                            :value="option.id"
                        ></el-option>
                    </el-select>
                    <el-button v-if="form.menu_a" type="danger" class="btn btn-sm ms-2" @click="clearMenu('menu_a')">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-trash"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M4 7l16 0" /><path d="M10 11l0 6" /><path d="M14 11l0 6" /><path d="M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2 -2l1 -12" /><path d="M9 7v-3a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v3" /></svg>
                    </el-button>
                </el-form-item>
                <el-form-item class="d-flex" :label-width="formLabelWidth" label="Menu 2">
                    <el-select
                        v-model="form.menu_b"
                        placeholder="Acceso no seleccionado"
                        required
                    >
                        <el-option
                            v-for="option in modules"
                            :key="option.id"
                            :label="
                                routeNames[option.route_path] ||
                                    option.route_path
                            "
                            :value="option.id"
                        ></el-option>
                    </el-select>
                    <el-button v-if="form.menu_b" type="danger" class="btn btn-sm ms-2" @click="clearMenu('menu_b')">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-trash"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M4 7l16 0" /><path d="M10 11l0 6" /><path d="M14 11l0 6" /><path d="M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2 -2l1 -12" /><path d="M9 7v-3a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v3" /></svg>
                    </el-button>
                </el-form-item>
                <el-form-item class="d-flex" :label-width="formLabelWidth" label="Menu 3">
                    <el-select
                        v-model="form.menu_c"
                        placeholder="Acceso no seleccionado"
                        required
                    >
                        <el-option
                            v-for="option in modules"
                            :key="option.id"
                            :label="
                                routeNames[option.route_path] ||
                                    option.route_path
                            "
                            :value="option.id"
                        ></el-option>
                    </el-select>
                    <el-button v-if="form.menu_c" type="danger" class="btn btn-sm ms-2" @click="clearMenu('menu_c')">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-trash"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M4 7l16 0" /><path d="M10 11l0 6" /><path d="M14 11l0 6" /><path d="M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2 -2l1 -12" /><path d="M9 7v-3a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v3" /></svg>
                    </el-button>
                </el-form-item>
                <el-form-item class="d-flex mb-4" :label-width="formLabelWidth" label="Menu 4">
                    <el-select
                        v-model="form.menu_d"
                        placeholder="Acceso no seleccionado"
                        required
                    >
                        <el-option
                            v-for="option in modules"
                            :key="option.id"
                            :label="
                                routeNames[option.route_path] ||
                                    option.route_path
                            "
                            :value="option.id"
                        ></el-option>
                    </el-select>
                    <el-button v-if="form.menu_d" type="danger" class="btn btn-sm ms-2" @click="clearMenu('menu_d')">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-trash"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M4 7l16 0" /><path d="M10 11l0 6" /><path d="M14 11l0 6" /><path d="M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2 -2l1 -12" /><path d="M9 7v-3a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v3" /></svg>
                    </el-button>
                </el-form-item>

                <span class="el-dialog__title">Accesos Personalizados</span>

                <p class="text-muted information-text-access mb-3 mt-2">Puede agregar hasta 2 enlaces personalizados que se abriran en una nueva pestaña. Ideal para accesos rápidos a herramientas o páginas frecuentes.</p>

                <el-form-item class="d-flex mt-2" :label-width="formLabelWidth" label="Menu 1">                     
                    <el-input v-model="form.menu_extra_1.link" placeholder="Ej: https://ejemplo.com"></el-input>
                    <el-input 
                        v-model="form.menu_extra_1.initials" 
                        class="ms-2" 
                        style="width: 25%;" 
                        placeholder="Iniciales"
                        maxlength="3"
                        @input="form.menu_extra_1.initials = form.menu_extra_1.initials.toUpperCase()"
                    ></el-input>
                    <el-button v-if="form.menu_extra_1.link" type="danger" class="btn btn-sm ms-2" @click="clearMenu('menu_extra_1')">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-trash"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M4 7l16 0" /><path d="M10 11l0 6" /><path d="M14 11l0 6" /><path d="M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2 -2l1 -12" /><path d="M9 7v-3a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v3" /></svg>
                    </el-button>
                </el-form-item><el-form-item class="d-flex" :label-width="formLabelWidth" label="Menu 2">                    
                    <el-input v-model="form.menu_extra_2.link" placeholder="Ej: https://ejemplo.com"></el-input>
                    <el-input 
                        v-model="form.menu_extra_2.initials" 
                        class="ms-2" 
                        style="width: 25%;" 
                        placeholder="Iniciales"
                        maxlength="3"
                        @input="form.menu_extra_2.initials = form.menu_extra_2.initials.toUpperCase()"
                    ></el-input>
                    <el-button v-if="form.menu_extra_2.link" type="danger" class="btn btn-sm ms-2" @click="clearMenu('menu_extra_2')">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-trash"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M4 7l16 0" /><path d="M10 11l0 6" /><path d="M14 11l0 6" /><path d="M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2 -2l1 -12" /><path d="M9 7v-3a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v3" /></svg>
                    </el-button>
                </el-form-item>
            </el-form>
            <span slot="footer" class="dialog-footer">
                <el-button class="second-buton" @click.prevent="close()"
                    >Cancelar</el-button
                >
                <el-button type="primary" @click.prevent="clickSubmit"
                    >Guardar</el-button
                >
            </span>
        </el-dialog>
    </div>
</template>

<script>
// Se identifican por destino para que conserven el icono al reordenar los accesos.
const shortcutIcons = {
    "/documents/create": "M13 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h6M13 3v6h6l-6-6Zm6 6v3m-2 5h6m-3-3v6",
    "/pos": "M5 3h11a2 2 0 0 1 2 2v15a1 1 0 0 1-1 1H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Zm13 0h2a2 2 0 0 1 2 2v7h-4M7 7h7m-7 4h3m2 0h2m-7 4h7m-4 3h4",
    "/companies/create": "M2 21h20M5 21V6l10-3v18m0-13 5 2v11M8 9v1m3-2v1m-3 4v1m3-2v1m6 0v1m0 3v1m-9 3v-4h3v4",
};

export default {
    data() {
        return {
            form: {
                menu_a: null,
                menu_b: null,
                menu_c: null,
                menu_d: null,
                menu_extra_1: {
                    link: '',
                    initials: ''
                },
                menu_extra_2: {
                    link: '',
                    initials: ''
                }
            },
            formLabelWidth: "120px",
            canEdit: false,
            modules: [],
            icons: {},
            showDialog: false,
            menu: {
                menu_extra_1: {
                    link: '',
                    initials: ''
                },
                menu_extra_2: {
                    link: '',
                    initials: ''
                }
            },
            routeNames: {
                "/documents/create": "Nuevo Comprobante",
                "/sale-notes": "Notas de Venta",
                "/order-notes": "Pedidos",
                "/pos": "Punto de Venta",
                "/items": "Productos",
                "/purchases/create": "Nueva Compra",
                "/inventory": "Inventario",
                "/users": "Usuarios",
                "/establishments": "Sucursales",
                "/companies/create": "Empresa"
            },
            faviconOk: { extra1: true, extra2: true },
            faviconIdx: { extra1: 0, extra2: 0 },
            faviconSources: { extra1: [], extra2: [] },
            faviconCache: {},
            defaultLinkSvg: `
              <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-external-link mb-1"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M12 6h-6a2 2 0 0 0 -2 2v10a2 2 0 0 0 2 2h10a2 2 0 0 0 2 -2v-6" /><path d="M11 13l9 -9" /><path d="M15 4h5v5" /></svg>
            `
        };
    },
    computed: {
        shortcuts() {
            return ['menu_a', 'menu_b', 'menu_c', 'menu_d']
                .filter(slot => this.menu[slot] && this.menu[slot].route_path)
                .map(slot => {
                    const item = this.menu[slot];
                    return {
                        ...item,
                        slot,
                        iconPath: shortcutIcons[item.route_path],
                        label: item.route_path === '/companies/create' ? 'EMP' : item.label_menu,
                    };
                });
        },
    },
    created() {
        this.getRecords();
        this.loadIcons();
        this.loadFaviconCache();
        this.$eventHub.$on('open-header-menu-dialog', () => { this.showDialog = true; });
    },
    watch: {
      'menu.menu_extra_1.link': {
        immediate: true,
        handler(val) {
          this.prepareFavicon('extra1', val);
        }
      },
      'menu.menu_extra_2.link': {
        immediate: true,
        handler(val) {
          this.prepareFavicon('extra2', val);
        }
      }
    },
    methods: {
        loadFaviconCache() {
          try {
            const cached = localStorage.getItem('faviconCache');
            if (cached) {
              this.faviconCache = JSON.parse(cached);
            }
          } catch (error) {
            console.error('Error al cargar cache de favicons:', error);
            this.faviconCache = {};
          }
        },
        saveFaviconCache() {
          try {
            localStorage.setItem('faviconCache', JSON.stringify(this.faviconCache));
          } catch (error) {
            console.error('Error al guardar cache de favicons:', error);
          }
        },
        prepareFavicon(which, url) {
          this.faviconOk[which] = true;
          this.faviconIdx[which] = 0;

          try {
            const u = new URL(url);
            const protoHost = `${u.protocol}//${u.hostname}`;

            // Verificar si ya tenemos el favicon en cache
            if (this.faviconCache[protoHost]) {
              this.faviconSources[which] = [this.faviconCache[protoHost]];
              return;
            }

            // Solo rutas locales comunes
            const candidates = [
              `${protoHost}/favicon.ico`,
              `${protoHost}/favicon.svg`,
              `${protoHost}/apple-touch-icon.png`,
              `${protoHost}/android-chrome-192x192.png`,
              `${protoHost}/favicon-32x32.png`,
              `${protoHost}/favicon-16x16.png`,
            ];

            this.faviconSources[which] = candidates;
          } catch {
            this.faviconSources[which] = [];
            this.faviconOk[which] = false;
          }
        },
        currentFavicon(which) {
          const list = this.faviconSources[which] || [];
          const idx = this.faviconIdx[which] ?? 0;
          return list[idx] || null;
        },
        async loadIcons() {
            try {
                const cachedIcons = localStorage.getItem("icons");
                if (cachedIcons) {
                    this.icons = JSON.parse(cachedIcons);
                    return;
                }
    
                const response = await fetch("/json/icons/icons.json");
                this.icons = await response.json();
                localStorage.setItem("icons", JSON.stringify(this.icons));
            } catch (error) {
                console.error("Error al cargar los íconos:", error);
            }
        },
        getIcon(icon_id) {
            if (!this.icons || !this.icons[icon_id]) {
                return '<span style="color: red;">⚠️ Icono no disponible</span>';
            }
            return this.icons[icon_id];
        },
        getRecords() {
            this.$http.get(`/configurations/visual/get_menu`).then(response => {
                if (response.data !== "") {
                    this.canEdit = response.data.can_edit;
                    this.modules = response.data.modules;
                    
                    // Parse menu_extra si viene como string JSON
                    const menuExtra1 = typeof response.data.menu.top_menu_extra_one === 'string' 
                        ? JSON.parse(response.data.menu.top_menu_extra_one || '{"link":"","initials":""}')
                        : (response.data.menu.top_menu_extra_one || {link: '', initials: ''});
                    
                    const menuExtra2 = typeof response.data.menu.top_menu_extra_two === 'string'
                        ? JSON.parse(response.data.menu.top_menu_extra_two || '{"link":"","initials":""}')
                        : (response.data.menu.top_menu_extra_two || {link: '', initials: ''});
                    
                    this.menu = {
                        menu_a: response.data.menu.top_menu_a,
                        menu_b: response.data.menu.top_menu_b,
                        menu_c: response.data.menu.top_menu_c,
                        menu_d: response.data.menu.top_menu_d,
                        menu_extra_1: menuExtra1,
                        menu_extra_2: menuExtra2
                    };
                    this.form = {
                        menu_a: response.data.menu.top_menu_a.id,
                        menu_b: response.data.menu.top_menu_b.id,
                        menu_c: response.data.menu.top_menu_c.id,
                        menu_d: response.data.menu.top_menu_d.id,
                        menu_extra_1: menuExtra1,
                        menu_extra_2: menuExtra2
                    };
                }
            });
        },
        clickSubmit() {
            this.$http
                .post(`/configurations/visual/set_menu`, this.form)
                .then(response => {
                    if (response.data.success) {
                        this.$message.success(response.data.message);
                        this.$eventHub.$emit('header-menu-updated');
                        
                        // Parse menu_extra si viene como string JSON
                        const menuExtra1 = typeof response.data.menu.top_menu_extra_one === 'string' 
                            ? JSON.parse(response.data.menu.top_menu_extra_one || '{"link":"","initials":""}')
                            : (response.data.menu.top_menu_extra_one || {link: '', initials: ''});
                        
                        const menuExtra2 = typeof response.data.menu.top_menu_extra_two === 'string'
                            ? JSON.parse(response.data.menu.top_menu_extra_two || '{"link":"","initials":""}')
                            : (response.data.menu.top_menu_extra_two || {link: '', initials: ''});
                        
                        this.menu = {
                            menu_a: response.data.menu.top_menu_a,
                            menu_b: response.data.menu.top_menu_b,
                            menu_c: response.data.menu.top_menu_c,
                            menu_d: response.data.menu.top_menu_d,
                            menu_extra_1: menuExtra1,
                            menu_extra_2: menuExtra2
                        };
                    } else {
                        this.$message.error(response.data.message);
                    }
                })
                .catch(error => {
                    if (error.response.status === 422) {
                        this.errors = error.response.data.errors;
                    } else {
                        console.log(error);
                    }
                })
                .then(() => {
                    this.loading_submit = false;
                });
            this.close();
        },
        close() {
            this.showDialog = false;
        },
        clearMenu(menuName) {
            if (menuName === 'menu_extra_1' || menuName === 'menu_extra_2') {
                this.form[menuName] = {
                    link: '',
                    initials: ''
                };
            } else {
                this.form[menuName] = null;
            }
        },
        getFavicon(url) {
          try {
            const { hostname } = new URL(url);
            if (!hostname) return null;
            return `https://www.google.com/s2/favicons?domain=${hostname}&sz=64`;
          } catch {
            return null;
          }
        },
        onFaviconError(which) {
          const next = (this.faviconIdx[which] || 0) + 1;
          if (next < (this.faviconSources[which]?.length || 0)) {
            this.faviconIdx[which] = next;
          } else {
            this.faviconOk[which] = false;
          }
        },
        onFaviconLoad(which) {
          // Guardar el favicon exitoso en cache
          const currentUrl = this.currentFavicon(which);
          if (currentUrl) {
            try {
              const u = new URL(currentUrl);
              const protoHost = `${u.protocol}//${u.hostname}`;
              this.faviconCache[protoHost] = currentUrl;
              this.saveFaviconCache();
            } catch (error) {
              console.error('Error al guardar favicon en cache:', error);
            }
          }
        },
        getDomain(url) {
          try { return new URL(url).hostname; } catch { return url; }
        },
    }
};
</script>

<style>
.v-modal {
    display: none !important;
}
.el-dialog {
    z-index: 2002 !important;
}
.sidebar-left {
    z-index: 1020 !important;
}
.el-form-item__label {
    width: auto !important;
    max-width: 100px !important;
    text-align: left;
    text-wrap: nowrap;
}
.el-form-item__label span{
    text-wrap: nowrap;
}
.el-form-item__content {
    margin-left: 70px !important;
    display: flex;
    width: 100%;
}
.information-text-access{
    line-height: 1.4;
    word-break: keep-all;
}
</style>

<style scoped>
.header-shortcuts {
    display: inline-flex;
    align-items: center;
    gap: 2px;
    padding: 3px;
    border: 1px solid var(--border-color, #d5dbe8);
    border-radius: 8px;
    background: #fff;
    color: var(--dark-color, #31435c);
}
.header-shortcut {
    position: relative;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    min-height: 32px;
    padding: 0 10px;
    border: 0;
    border-radius: 5px;
    background: transparent;
    color: inherit;
    font: inherit;
    font-size: 13px;
    font-weight: 600;
    line-height: 1;
    text-decoration: none;
    cursor: pointer;
}
.header-shortcut + .header-shortcut::before {
    position: absolute;
    inset-inline-start: -2px;
    height: 18px;
    width: 1px;
    background: var(--border-color, #d5dbe8);
    content: "";
}
.header-shortcut:hover,
.header-shortcut:focus-visible {
    background: var(--accent-color, #e4ebf6);
    color: var(--primary-color, #2d5bb9);
    text-decoration: none;
}
.header-shortcut:focus-visible {
    outline: 2px solid currentColor;
    outline-offset: -2px;
}
html.dark .header-shortcuts {
    background: var(--contents-dark, #16223a);
    color: #e4ebf6;
    border-color: var(--borders-dark, #2d394c);
}
.shortcut-icon, .favicon-wrap {
    display: inline-flex;
    align-items: center;
}
.shortcut-icon ::v-deep svg, .favicon-wrap ::v-deep svg {
    width: 18px;
    height: 18px;
    margin: 0 !important;
}
</style>
