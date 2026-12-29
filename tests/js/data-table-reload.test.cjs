const {test} = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const vm = require('node:vm')
const compiler = require('vue-template-compiler')
const parser = require('@babel/parser')
const generate = require('@babel/generator').default

test('DataTable espera la columna inicial al recibir reloadData durante el montaje', async () => {
    const source = compiler.parseComponent(fs.readFileSync('resources/js/components/DataTable.vue', 'utf8'))
    const ast = parser.parse(source.script.content, {sourceType:'module'})
    const hooks = ast.program.body.find(n=>n.type==='ExportDefaultDeclaration').declaration.properties
        .filter(n=>['created','mounted'].includes(n.key?.name))
    const component = vm.runInNewContext('({' + hooks.map(h=>generate(h).code).join(',') + '})', {
        localStorage:{getItem:()=>null}, _:require('lodash')
    })
    let reload, finish
    const columns = new Promise(resolve=>{ finish = resolve })
    const queries = []
    const table = {
        resource:'person-types', search:{column:null}, $root:{$refs:{}},
        getShowDisabledStorageKey(){}, getListValueStorageKey(){},
        $eventHub:{$on(event,handler){ if (event==='reloadData') reload = handler }},
        $http:{get:()=>columns}, $nextTick(){},
        getRecords(){ queries.push(this.search.column) }
    }
    component.created.call(table)
    const mounted = component.mounted.call(table)
    reload()
    assert.deepEqual(queries,[])
    finish({data:{description:'Descripción'}})
    await mounted
    assert.deepEqual(queries,['description'])
    reload()
    assert.deepEqual(queries,['description','description'])
})
