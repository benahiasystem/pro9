const { test } = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const vm = require('node:vm')

test('La sucursal devuelta por Laravel sustituye el valor anterior en Vuex y en el almacenamiento', () => {
    const source = fs.readFileSync(path.resolve(__dirname, '../../resources/js/store/mutations.js'), 'utf8')
    const entries = new Map()
    const localStorage = {
        setItem: (key, value) => entries.set(key, value),
        removeItem: key => entries.delete(key),
    }
    const mutations = vm.runInNewContext(source.replace('export default {', 'const mutations = {') + '\nmutations', { localStorage })
    const state = { establishment: null }
    for (const id of [1, 2]) {
        mutations.setEstablishment(state, { id })
        assert.equal(state.establishment.id, id)
        assert.equal(JSON.parse(entries.get('establishment')).id, id)
    }
    mutations.setEstablishment(state, undefined)
    assert.equal(state.establishment, null)
    assert.equal(entries.has('establishment'), false)
})
