<template>
    <div class="shell">
        <header v-if="!grant && !access">
            <strong><img :src="'/sab-pwa/icon-192.png'" alt="">SAB</strong>
            <div class="tools">
                <span :class="{ offline: !online }">{{ online ? 'En línea' : 'Sin conexión' }}</span>
                <button v-if="installer && sameCompany && (ready || grant)" class="light" @click="install">Instalar SAB</button>
            </div>
        </header>
        <main v-if="!grant && !access" class="login">
            <div class="intro">
                <small>GESTIÓN EMPRESARIAL</small>
                <h1>Acceso a SAB</h1>
                <p>Ingresa para consultar los módulos de tu empresa.</p>
            </div>
            <form @submit.prevent="submit" autocomplete="off">
                <label for="company">Empresa</label>
                <div class="domain">
                    <input id="company" v-model="label" required maxlength="63" placeholder="empresa"
                        autocapitalize="none" :spellcheck="false" :disabled="busy" @input="changeCompany">
                    <span>{{ suffix }}</span>
                </div>
                <label class="remember"><input type="checkbox" v-model="remember" @change="saveCompany">Recordar empresa</label>
                <template v-if="sameCompany && !online">
                    <label for="email">Correo electrónico</label>
                    <input id="email" type="email" v-model.trim="email" required maxlength="254"
                        placeholder="nombre@empresa.com" :disabled="!ready || busy" autocomplete="off">
                    <label for="password">Contraseña</label>
                    <input id="password" type="password" v-model="password" required maxlength="1024"
                        :disabled="!ready || busy" autocomplete="off">
                </template>
                <p v-if="notice" role="status">{{ notice }}</p>
                <button v-if="!online || (sameCompany && !ready)" type="button" :disabled="busy" @click="connect">
                    {{ busy ? 'Conectando…' : 'Reintentar' }}
                </button>
                <button v-else type="submit" :disabled="busy">{{ busy ? 'Validando…' : 'Continuar' }}</button>
            </form>
        </main>
        <template v-else>
            <div ref="tenant" class="tenant"></div>
            <div class="sab-transition" role="status">Cargando…</div>
            <div v-if="notice" role="alert" class="warning">
                {{ notice }}
                <button @click="notice = ''">Volver</button>
                <button v-if="grant" @click="logout">Cerrar sesión</button>
                <button v-else @click="connect">Cambiar empresa</button>
            </div>
        </template>
    </div>
</template>

<script>
import { tenant } from './tenant.mjs'
import { company, companySuffix, currentCompany } from './company.mjs'

const hostCompany = currentCompany(location.hostname)
const key = 'sab-pwa-company'
const offline = 'Sin conexión. Conéctate a internet para iniciar sesión y consultar información.'
const messages = {
    401: 'Acceso no válido. Revisa el correo y la contraseña o vuelve a iniciar sesión.',
    403: 'Acceso denegado. Comprueba tu cuenta, sucursal y permisos de acceso.',
    404: 'No se pudo confirmar la empresa.',
    419: 'La sesión venció. Vuelve a conectar.',
    422: 'Revisa los datos ingresados.',
    429: 'Demasiados intentos. Espera unos minutos antes de volver a ingresar.',
}

export default {
    data() {
        let saved = ''
        try { saved = company(localStorage.getItem(key) || '') } catch {}
        return {
            suffix: companySuffix(location.hostname), hostCompany, label: hostCompany || saved, remember: !!saved,
            access: false, email: '', password: '', grant: '', csrf: '', ready: false, busy: false,
            online: navigator.onLine, notice: '', installer: null, installError: false,
        }
    },
    computed: {
        sameCompany() { return !!hostCompany && company(this.label) === hostCompany },
    },
    mounted() {
        window.addEventListener('beforeinstallprompt', event => {
            event.preventDefault()
            this.installer = event
        })
        window.addEventListener('offline', () => this.disconnect())
        window.addEventListener('online', () => this.connect())
        window.addEventListener('pagehide', () => this.lock())
        window.addEventListener('pageshow', event => { if (event.persisted) this.connect() })
        if ('BroadcastChannel' in window) {
            this.channel = new BroadcastChannel('sab-pwa')
            this.channel.onmessage = event => {
                this.lock()
                if (event.data !== 'closing') this.connect()
            }
        }
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.register('/sab-pwa/sw.js', { scope: '/sab-pwa/', updateViaCache: 'none' })
                .then(registration => {
                    const check = () => {
                        const worker = registration.installing
                        worker?.addEventListener('statechange', () => {
                            if (worker.state === 'redundant' && !registration.active) this.installError = true
                        })
                    }
                    check()
                    registration.addEventListener('updatefound', check)
                })
                .catch(() => { this.installError = true })
        } else this.installError = true
        this.connect()
    },
    methods: {
        async install() {
            await this.installer.prompt()
            this.installer = null
        },
        saveCompany() {
            try {
                if (this.remember && company(this.label)) localStorage.setItem(key, company(this.label))
                else localStorage.removeItem(key)
            } catch {}
        },
        changeCompany() {
            this.email = this.password = this.notice = ''
            if (this.sameCompany && !this.ready) this.connect()
        },
        lock(message = '') {
            clearTimeout(this.expiry)
            this.active?.abort()
            this.active = null
            this.workspace?.close()
            this.workspace = null
            this.access = false
            this.grant = this.csrf = this.password = this.email = ''
            this.busy = this.ready = false
            this.notice = message
        },
        disconnect() {
            this.online = false
            this.lock(this.grant ? offline + ' Acceso local cerrado. La sesión remota puede seguir activa.' : offline)
        },
        async request(path, body, task, method = body ? 'POST' : 'GET') {
            const headers = { Accept: 'application/json', 'X-SAB-PWA': '1' }
            if (body) {
                headers['Content-Type'] = 'application/json'
                headers['X-CSRF-TOKEN'] = this.csrf
            }
            if (this.grant) headers['X-SAB-Grant'] = this.grant
            const response = await fetch('/sab-ui/' + path, {
                method, body: body ? JSON.stringify(body) : undefined,
                headers, credentials: 'same-origin', redirect: 'error', cache: 'no-store', signal: task.signal,
            })
            if (!response.ok) {
                const error = [409, 422].includes(response.status) ? await response.json() : {}
                throw Object.assign(new Error(), { status: response.status, fields: error.errors, notice: error.message })
            }
            const data = response.status === 204 ? null : await response.json()
            if (this.active !== task) throw new Error()
            return data
        },
        async run(action) {
            this.active?.abort()
            const task = this.active = new AbortController()
            this.busy = true
            this.notice = ''
            const timeout = setTimeout(() => task.abort(), 18000)
            try {
                await action(task)
            } catch (error) {
                if (task !== this.active) return
                if (!navigator.onLine) return this.disconnect()
                const message = messages[error.status] || 'No se pudo conectar con SAB. Revisa la conexión y reintenta.'
                if (this.grant || !error.status || error.status === 419) this.lock(message)
                else this.notice = message
            } finally {
                clearTimeout(timeout)
                if (task === this.active) this.busy = false
            }
        },
        connect() {
            if (!navigator.onLine) return this.disconnect()
            this.online = true
            this.lock()
            if (!this.sameCompany) return
            return this.run(async task => {
                const result = await this.request('contexto', null, task)
                if (result.company !== hostCompany || !result.csrf) throw new Error()
                this.csrf = result.csrf
                this.ready = true
            })
        },
        submit() {
            if (this.busy || !this.online) return
            const label = company(this.label)
            if (!label) {
                this.notice = 'Escribe solo el subdominio de la empresa, sin puntos ni espacios.'
                return
            }
            this.saveCompany()
            if (!this.sameCompany) {
                const protocol = this.suffix.endsWith('.localhost') ? location.protocol : 'https:'
                location.assign(protocol + '//' + label + this.suffix + (this.suffix.endsWith('.localhost') && location.port ? ':' + location.port : '') + '/sab-pwa/')
                return
            }
            if (!this.ready) return
            this.access = true
            this.$nextTick(() => {
                if (!this.access) return
                this.workspace = tenant(this.$refs.tenant, '', () => this.connect(),
                    status => this.lock(messages[status] || 'No se pudo abrir el acceso de SAB.'),
                    text => { this.notice = text }, {
                        login: (email, password) => this.login(email, password),
                        remember: this.remember,
                        setRemember: value => { this.remember = value; this.saveCompany() },
                    })
                this.workspace.open('/sab-ui/acceso')
            })
        },
        login(email, password) {
            if (this.busy || !this.online || !this.sameCompany || !this.ready || !this.access) return
            const credentials = { company: hostCompany, email, password }
            this.run(async task => {
                const result = await this.request('login', credentials, task)
                if (!result.grant || !result.csrf) throw new Error()
                this.workspace.close()
                this.access = false
                this.grant = result.grant
                this.csrf = result.csrf
                this.channel?.postMessage('changed')
                await this.$nextTick()
                if (task.signal.aborted) return
                this.expiry = setTimeout(() => this.lock('La sesión venció. Vuelve a conectar.'),
                    Math.min(result.lifetime * 1000, 2147483647))
                this.workspace = tenant(this.$refs.tenant, this.grant, () => this.logout(),
                    status => this.lock(messages[status] || 'No se pudo abrir la pantalla de SAB.'),
                    text => { this.notice = text })
                await this.workspace.open(result.start)
            })
        },
        async logout() {
            const token = this.csrf
            this.lock()
            this.csrf = token
            this.channel?.postMessage('closing')
            let confirmed = false
            await this.run(async task => {
                await this.request('logout', {}, task)
                confirmed = true
            })
            this.channel?.postMessage('closed')
            if (confirmed) await this.connect()
            else this.notice = 'Acceso local cerrado. No se confirmó el cierre en el servidor.'
        },
    },
}
</script>

<style>
*{box-sizing:border-box}
body{margin:0;background:#f3f6fc;color:#192d59;font:16px/1.5 system-ui,sans-serif}
header,.tools,strong,.domain,.search,nav{display:flex;align-items:center;gap:14px}
header,nav{justify-content:space-between}
header{padding:17px 5%;background:white;border-bottom:1px solid #dde4f0}
strong{font-size:22px;letter-spacing:.05em;gap:9px}
img{width:38px;border-radius:10px}
.tools,nav,footer{font-size:14px}
.tools span{color:#107363}
.tools span:before{content:'';display:inline-block;border-radius:50%;background:currentColor;width:8px;height:8px;margin-right:6px}
.tools .offline,[role=status]{color:#974217}
main{margin:6vh auto 32px;width:min(92%,960px)}
.login{max-width:434px;margin-top:9vh}
h1{margin:5px 0 8px;font-size:clamp(29px,4vw,37px);letter-spacing:-.035em;line-height:1.2}
p{margin:0;color:#576980}
small{color:#3264b5;font-weight:650;letter-spacing:.06em;font-size:12px}
.login form,.panel{margin-top:24px;border:1px solid #dbe3ef;border-radius:18px;padding:28px;background:white;box-shadow:0 12px 38px #1221460a}
label{display:block;font-weight:600;font-size:14px;margin:16px 0 6px}
label:first-child{margin-top:0}
.domain,input,button{font:inherit;border:1px solid #b8c5d8;border-radius:9px;padding:11px 13px;min-width:0;color:inherit;background:white}
input{width:100%}
.domain{padding:0 12px 0 0;gap:0;color:#576980}
.domain input{border:none;color:#192d59}
:focus-visible,.domain:focus-within{outline:3px solid #749cf4;outline-offset:2px}
.domain input:focus{outline:none}
.remember{display:flex;gap:8px;align-items:center;font-weight:400;color:#52637a}
.remember input{width:17px;height:17px;margin:0}
button{background:#2155b2;color:white;border:0;cursor:pointer;font-weight:600}
button:hover{filter:brightness(.92)}
button:disabled{opacity:.55;cursor:default}
.light{background:#eaf0fc;color:#214c93;padding:9px 13px}
.login button{width:100%;margin-top:22px}
[role=status]{margin-top:16px;font-size:14px}
.warning{position:fixed;bottom:1rem;left:5%;right:5%;padding:1rem;background:white;box-shadow:0 2px 15px #0003}
.tenant,.tenant iframe{display:block;width:100%;height:100dvh;border:0}
.sab-return{position:fixed;bottom:8px;left:8px;z-index:10;padding:6px 12px;border-radius:20px;font-size:13px}
.tenant iframe.preparing{position:fixed;inset:0;opacity:0;pointer-events:none}
.sab-transition{display:none}
.tenant[aria-busy="true"] + .sab-transition{position:fixed;inset:0;display:flex;align-items:flex-start;justify-content:center;
    margin:0;padding:18px;background:rgba(21,36,59,.08);cursor:progress;color:#fff;font-weight:600}
.sab-transition::before{content:"";position:absolute;top:9px;width:128px;height:36px;border-radius:18px;
    box-shadow:0 2px 10px #0002;background:#192d59;z-index:-1}
.tenant[aria-busy="true"] + .sab-transition{z-index:2}
@media(max-width:540px){header{flex-wrap:wrap}.login{margin-top:4vh}.login form{padding:18px}}
</style>
