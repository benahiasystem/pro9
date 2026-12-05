const test = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const { postInvoiceWithSaleNoteIgtf } = require('./helpers/load-module.cjs')(
    path.resolve(__dirname, '../../resources/js/helpers/collect-sale-note-igtf.js')
);

const challenge = confirmation => ({ response: { data: {
    code: 'SALE_NOTE_IGTF_REQUIRED', collection: { currency: 'USD', amount: '0.06', method: 'Efectivo USD', confirmation },
} } });

test('confirms only the new tax receipt while resending the original principal intact', async () => {
    const payload = { sale_note_id: 9, payments: [{ original_amount: '2.00', source_sale_note_payment_id: '5' }] };
    const requests = [];
    const vm = {
        $http: { post: async (url, data) => {
            requests.push(data);
            if (requests.length === 1) throw challenge('quote');
            return { data: { success: true } };
        } },
        $confirm: async message => assert.match(message, /USD 0\.06/),
    };
    assert.equal((await postInvoiceWithSaleNoteIgtf(vm, '/documents', payload)).data.success, true);
    assert.deepEqual(requests.map(row => ({ ...row })), [payload, { ...payload, sale_note_igtf_confirmation: 'quote' }]);
});

test('cancelling confirmation leaves the note unconverted', async () => {
    let requests = 0;
    const vm = {
        $http: { post: async () => { requests++; throw challenge('quote'); } },
        $confirm: async () => { throw new Error('cancel'); },
    };
    assert.equal(await postInvoiceWithSaleNoteIgtf(vm, '/documents', {}), null);
    assert.equal(requests, 1);
});

test('a changed quote after confirmation does not ask for another collection automatically', async () => {
    let requests = 0;
    let prompts = 0;
    const changed = challenge('new-quote');
    const vm = {
        $http: { post: async () => { throw ++requests === 1 ? challenge('quote') : changed; } },
        $confirm: async () => { prompts++; },
    };
    await assert.rejects(postInvoiceWithSaleNoteIgtf(vm, '/documents', {}), error => {
        assert.match(error.response.data.message, /Revise el efectivo recibido/);
        return true;
    });
    assert.equal(prompts, 1);
    assert.equal(requests, 2);
});
