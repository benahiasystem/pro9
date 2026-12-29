const test = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')

const root = path.resolve(__dirname, '../..')
const registry = fs.readFileSync(path.join(root, 'resources/js/tenant-components.js'), 'utf8')
const config = fs.readFileSync(path.join(root, 'vite.config.js'), 'utf8')
const aliases = new Map(
    [...config.matchAll(/'(@\w+)'\s*: path.resolve\(__dirname, '([^']+)'\)/g)].map(([, alias, target]) => [
        alias,
        target,
    ])
)

test('Cada etiqueta tiene un único registro y las vistas diferidas existen', () => {
    const tags = [...registry.matchAll(/^Vue.component\('([^']+)'/gm)].map((match) => match[1])
    assert.equal(new Set(tags).size, tags.length)
    for (const [, source] of registry.matchAll(/import\('([^']+)'\)/g)) {
        const [alias, ...rest] = source.split('/')
        const file = source.startsWith('@')
            ? path.resolve(root, aliases.get(alias), ...rest)
            : path.resolve(root, 'resources/js', source)
        assert.ok(fs.existsSync(file), source)
    }
})

test('El menú y los controles de acceso están disponibles al montar las raíces de Vue', () => {
    for (const tag of [
        'tenant-sidebar-search',
        'tenant-sidebar-menu-config',
        'tenant-multi-users-change-client',
        'tenant-restaurant-mozo-access-modal',
        'tenant-notifications-header',
    ]) {
        const name = registry.match(new RegExp("Vue.component\\('" + tag + "', (\\w+)\\)"))?.[1]
        assert.ok(name && registry.includes('import ' + name + ' from '), tag)
    }
})

test('Las vistas principales se registran mediante importación dinámica', () => {
    for (const tag of [
        'tenant-dashboard-index',
        'tenant-items-index',
        'tenant-documents-invoice-generate',
        'tenant-pos-index',
        'tenant-report-sales-consolidated-index',
    ]) {
        assert.ok(registry.includes("Vue.component('" + tag + "', () => import("), tag)
    }
})

test('El primer montaje conserva la configuración inicial y los siguientes leen la configuración guardada', () => {
    const vm = require('node:vm')
    const initial = fs.readFileSync(path.join(root, 'resources/js/store/state.js'), 'utf8')
    const actions = fs.readFileSync(path.join(root, 'resources/js/store/actions.js'), 'utf8')
    const state = vm.runInNewContext(initial.replace('export const initialTenantState', 'const initialTenantState').replace('export default', 'const state =') + '\nstate')
    const data = new Map()
    const { loadConfiguration } = vm.runInNewContext(
        actions.replace("import state from './state'", '').replace('export default', 'const actions =') + '\nactions',
        { state, localStorage: { getItem: key => data.get(key) ?? null } }
    )
    const defaults = state.config
    assert.ok(defaults)
    for (const value of [null, 'null', 'undefined']) {
        data.set('config', value)
        loadConfiguration()
        assert.equal(state.config, defaults)
    }
    data.set('config', JSON.stringify({ typeUser: 'seller', enable_consigned: false }))
    loadConfiguration()
    assert.equal(state.config.typeUser, 'seller')
    assert.equal(state.config.enable_consigned, false)
})
