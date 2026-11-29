const assert = require('node:assert/strict')
const { createHash } = require('node:crypto')
const { readFileSync } = require('node:fs')
const { resolve } = require('node:path')
const root = resolve(__dirname,'..')
const dependency = name => require(resolve(root,'node_modules',name))
const { parse } = dependency('@babel/parser')
const traverse = dependency('@babel/traverse').default
const { parseComponent } = dependency('vue-template-compiler')
const hash = value => createHash('sha256').update(value).digest('hex')
const containers = new Set(['FunctionDeclaration','ObjectMethod','ClassMethod'])
const relations = new Set(['<','<=','>','>=','===','!==','==','!='])

function isSameReference(path, binding) {
    return path.isIdentifier({name:binding.identifier.name}) && path.scope.getBinding(path.node.name)===binding
}
function isNativeMethod(path, owner, method) {
    return path.isCallExpression() && path.get('callee').isMemberExpression({computed:false})
        && path.get('callee.property').isIdentifier({name:method})
        && path.get('callee.object').isIdentifier({name:owner}) && !path.scope.getBinding(owner)
}
function conditionType(condition, truth, binding) {
    if (condition.isUnaryExpression({operator:'!'})) return conditionType(condition.get('argument'),!truth,binding)
    if (condition.isLogicalExpression({operator:truth?'&&':'||'})) {
        return conditionType(condition.get('left'),truth,binding) || conditionType(condition.get('right'),truth,binding)
    }
    if (truth && isNativeMethod(condition,'Array','isArray') && condition.node.arguments.length===1
        && isSameReference(condition.get('arguments.0'),binding)) return 'Array.isArray'
    if (condition.isBinaryExpression() && ['===','!=='].includes(condition.node.operator)
        && truth===(condition.node.operator==='===')) {
        const left=condition.get('left'),right=condition.get('right')
        for (const [type,value] of [[left,right],[right,left]]) {
            if (type.isUnaryExpression({operator:'typeof'}) && isSameReference(type.get('argument'),binding)
                && value.isStringLiteral({value:'string'})) return 'typeof string'
        }
    }
    return null
}
function initializerType(value) {
    if (value.isArrayExpression()) return 'array literal'
    if (value.isStringLiteral() || value.isTemplateLiteral()) return 'text literal'
    if (['keys','values','entries'].some(name=>isNativeMethod(value,'Object',name))) return 'Object keys or values'
    if (isNativeMethod(value,'Array','from')) return 'Array.from'
    if (!value.isConditionalExpression()) return null
    const consequent=value.get('consequent'),alternate=value.get('alternate')
    if (initializerType(consequent) && initializerType(alternate)) return 'typed ternary'
    if (consequent.isIdentifier() && alternate.isArrayExpression()) {
        const branch=consequent.scope.getBinding(consequent.node.name)
        if (branch && conditionType(value.get('test'),true,branch)==='Array.isArray') return 'array or empty literal'
    }
    return null
}
function provenType(path) {
    const own=initializerType(path)
    if (own) return own
    if (!path.isIdentifier()) return null
    const binding=path.scope.getBinding(path.node.name)
    if (!binding?.constant) return null
    const declaration=binding.path
    if (declaration.isVariableDeclarator() && declaration.get('id').isIdentifier() && declaration.node.init
        && declaration.node.end<path.node.start) {
        const proof=initializerType(declaration.get('init'))
        if (proof) return proof
    }
    for (let child=path; child.parentPath; child=child.parentPath) {
        const parent=child.parentPath
        if (parent.isFunction() || parent.isProgram()) break
        if (parent.isLogicalExpression() && parent.node.right===child.node) {
            if (parent.node.operator==='??') continue
            const proof=conditionType(parent.get('left'),parent.node.operator==='&&',binding)
            if (proof) return proof
        }
        if ((parent.isConditionalExpression() || parent.isIfStatement()) && parent.node.test!==child.node) {
            const proof=conditionType(parent.get('test'),parent.node.consequent===child.node,binding)
            if (proof) return proof
        }
        if (parent.isBlockStatement() && Number.isInteger(child.key)) {
            for (const statement of parent.get('body').slice(0,child.key)) {
                if (!statement.isIfStatement() || statement.node.alternate) continue
                let rejection=statement.get('consequent')
                if (rejection.isBlockStatement() && rejection.node.body.length===1) rejection=rejection.get('body.0')
                if (!rejection.isReturnStatement() && !rejection.isThrowStatement()) continue
                const proof=conditionType(statement.get('test'),false,binding)
                if (proof) return proof
            }
        }
    }
    return null
}
function prove(code,offset=0,context='{file}') {
    const ast=parse(code,{sourceType:'unambiguous',plugins:['typescript','jsx']})
    const proof=[]
    let dynamic=false
    traverse(ast,{
        WithStatement(){dynamic=true},
        CallExpression(path){if(path.get('callee').isIdentifier({name:'eval'})) dynamic=true},
        BinaryExpression(path){
            if (!relations.has(path.node.operator)) return
            const left=path.get('left'),right=path.get('right')
            for (const [length,literal] of [[left,right],[right,left]]) {
                if (!literal.isNumericLiteral() || !/^(0|[1-9]\d*)$/.test(literal.node.extra?.raw)
                    || !Number.isSafeInteger(literal.node.value)) continue
                if (!length.isMemberExpression({computed:false}) || !length.get('property').isIdentifier({name:'length'})) continue
                const kind=provenType(length.get('object'))
                if (!kind) continue
                const chain=path.getAncestry().slice(1).reverse().filter(parent=>containers.has(parent.node.type))
                    .map(({node})=>node.id?.name||node.key?.name||'{anonymous}')
                proof.push({line:path.node.loc.start.line+offset,symbol:chain.join('::')||context,
                    operation:'native_'+path.node.operator,expression:code.slice(path.node.start,path.node.end).trim().replace(/\s+/g,' '),kind})
            }
        },
    })
    return dynamic?[]:proof
}
const positive=[
    'const rows=[1,2]; rows.length > 1',
    'function foo(rows){return !Array.isArray(rows) || rows.length > 3}',
    'function foo(rows){return Array.isArray(rows) && rows.length > 3}',
    'function foo(rows){if (!Array.isArray(rows)) return false; return rows.length !== 0}',
    'function foo(text){return typeof text==="string" ? text.length > 0 : false}',
    'function foo(input){const rows=Array.isArray(input)?input:[]; return rows.length === 2}',
    'const keys=Object.keys(obj); 1 < keys.length',
]
const negative=[
    'function foo(amount){return amount.length > 3}',
    'function foo(rows){return Array.isArray(rows) || rows.length > 3}',
    'function foo(rows){return !Array.isArray(rows) && rows.length > 3}',
    'function foo(rows){if (!Array.isArray(rows)) log(rows); return rows.length > 3}',
    'function foo(rows){if (!Array.isArray(rows)) return false; rows=amount;return rows.length > 3}',
    'function foo(rows){return !Array.isArray(other) || rows.length > 3}',
    'function foo(rows){if(!Array.isArray(rows)) return; return ()=>rows.length > 3}',
    'function foo(Object){return Object.keys(obj).length > 3}',
    'const a=[]; a["length"] > 0',
    'const a=[]; a.length > 0.5',
    'const a=[]; a.length + price > 3',
    'const a=[]; eval(source); a.length > 3',
    'function foo(Array, rows){return !Array.isArray(rows) || rows.length > 3}',
]
for (const example of positive) assert.equal(prove(example).length,1,example)
for (const example of negative) assert.equal(prove(example).length,0,example)
const report=JSON.parse(readFileSync(process.argv[2],'utf8'))
const billing=new Set(report.scope.scanned_files)
const key=row=>[row.line,row.symbol,row.operation,row.expression].join('|')
const files=Map.groupBy(report.javascript_review.filter(row=>billing.has(row.file) && /\.length\s*|\s*\.length/.test(row.expression)),row=>row.file)
const cases={}
for (const [file,rows] of files) {
    if (!/\.(js|vue)$/.test(file)) continue
    const source=readFileSync(resolve(root,file),'utf8')
    const digest=hash(source)
    assert.equal(digest,report.source_hashes[file],file)
    const script=file.endsWith('.vue') ? parseComponent(source).script : null
    if (!script && file.endsWith('.vue')) continue
    const verified=prove(script?script.content:source,script?source.slice(0,script.start).split('\n').length-1:0,script?'{script}':'{file}')
    for (const [position,proofs] of Map.groupBy(verified,key)) {
        const matches=rows.filter(row=>key(row)===position)
        assert.equal(matches.length,proofs.length,file+' '+position)
        for (const {id,status,...row} of matches) {
            if (status!=='pending') continue
            cases[id]={...proofs[0],file,sha256:digest}
        }
    }
}
assert.ok(Object.keys(cases).length)
console.log(JSON.stringify({cases,positive_controls:positive.length,negative_controls:negative.length},null,2))
