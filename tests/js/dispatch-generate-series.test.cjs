const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const compiler = require('vue-template-compiler');

const source = fs.readFileSync('resources/js/views/tenant/dispatches/generate-document.vue', 'utf8');
const script = compiler.parseComponent(source).script.content;
const methodsSource = script.split('    methods: {')[1].split('\n    },\n};')[0];
const box = { documentNumberFull: () => '' };
vm.runInNewContext(`methods = {${methodsSource}}`, box);

test('dispatch generation selects an ordinary series for the invoice type', () => {
    const context = {
        all_series: [
            { id: 8, document_type_id: '01', number: 'QAC1', contingency: true },
            { id: 9, document_type_id: '01', number: '001', contingency: false },
            { id: 10, document_type_id: '03', number: 'NC01', contingency: false },
        ],
        document: { document_type_id: '01', series_id: 8 },
    };

    box.methods.filterSeries.call(context);

    assert.deepEqual(context.series.map(series => series.id), [9]);
    assert.equal(context.document.series_id, 9);
});

test('dispatch generation leaves the series empty when only contingency exists', () => {
    const context = {
        all_series: [{ id: 8, document_type_id: '01', number: 'QAC1', contingency: true }],
        document: { document_type_id: '01', series_id: 8 },
    };

    box.methods.filterSeries.call(context);

    assert.deepEqual(context.series, []);
    assert.equal(context.document.series_id, null);
});

test('dispatch submission prepares the selected ordinary series code for backend validation', () => {
    const context = {
        series: [{ id: 9, number: 'QAC2', contingency: false }],
        document: { series_id: 9, is_contingency: true },
    };

    assert.equal(box.methods.prepareOrdinarySeries.call(context), true);
    assert.equal(context.document.series, 'QAC2');
    assert.equal(context.document.is_contingency, false);
});

test('dispatch submission rejects an unselected or contingency series', () => {
    const context = {
        series: [{ id: 8, number: 'QAC1', contingency: true }],
        document: { series_id: null, is_contingency: false },
    };

    assert.equal(box.methods.prepareOrdinarySeries.call(context), false);
    assert.equal(context.document.series, undefined);
    assert.equal(context.document.is_contingency, false);
});
