const fs = require('node:fs')
const vm = require('node:vm')
const babel = require('@babel/core')
const cache = new Map()
module.exports = function exactRuntime(name) {
    if (name === '@components/deferredDialog') {
        return require('../helpers/load-module.cjs')(require('node:path').resolve('resources/js/components/deferredDialog.js'))
    }
    if (name.endsWith('/pos-scale-prices') || name.endsWith('/pos-dialog-payment')) {
        const file = name.split('/').at(-1)
        if (!cache.has(file)) cache.set(file, require('../helpers/load-module.cjs')(require('node:path').resolve(`resources/js/helpers/${file}.js`)))
        return cache.get(file)
    }
    const file = ['invoice-edit-state','pos-invoice-line','invoice-lots','dashboard-originals','exact-commercial','exact-document','exchange-rate-math','document-creation','sale-note-conversion','payment-classification','pos-exchange-rate'].find(file=>name.includes(file))
    if (!file) return null
    if (!cache.has(file)) {
        const exports = {}
        const source = fs.readFileSync(`resources/js/helpers/${file}.js`, 'utf8')
        const code = babel.transformSync(source, {configFile: false, babelrc: false, plugins: ['@babel/plugin-transform-modules-commonjs']}).code
        vm.runInNewContext(code, {exports, require: dependency => module.exports(dependency)})
        cache.set(file, exports)
    }
    return cache.get(file)
}
