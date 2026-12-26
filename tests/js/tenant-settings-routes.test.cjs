const { test } = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')

const read = file => fs.readFileSync(path.resolve(__dirname, '../../modules', file), 'utf8')

for (const [moduleName, prefix] of [['Suscription', 'suscription'], ['FullSuscription', 'full_suscription']]) {
    test(moduleName + ' consulta el catálogo desde la raíz del módulo incluso en rutas anidadas', () => {
        for (const page of ['clients', 'plans', 'payments']) {
            const source = read(moduleName + '/Resources/assets/js/' + page + '/index.vue')
            const url = source.match(/\$http\.post\(['"]([^'"]*CommonData)['"]/)?.[1]
            assert.equal(url, '/' + prefix + '/CommonData', page)
        }
    })
}

test('Ecommerce contiene Otras configuraciones dentro de la vista principal', () => {
    const view = read('Ecommerce/Resources/views/configuration/index.blade.php')
    assert.match(view, /<tenant-ecommerce-configuration-info>/)
    assert.doesNotMatch(view, /<tenant-ecommerce-other-settings/)
    assert.match(read('Ecommerce/Resources/assets/js/views/configuration/index.vue'), /label="Otras configuraciones"/)
})
