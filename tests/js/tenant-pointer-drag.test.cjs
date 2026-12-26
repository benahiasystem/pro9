const assert = require('node:assert/strict');
const test = require('node:test');

for (const ending of ['pointerup', 'pointercancel', 'lostpointercapture']) {
    test('El arrastre ignora otros punteros y termina una vez con ' + ending, async () => {
        const { trackPointer } = await import('../../resources/js/helpers/pointer-drag.mjs');
        const handle = new EventTarget();
        let captured;
        handle.setPointerCapture = id => { captured = id; };
        const events = [];
        const emit = (type, pointerId) => handle.dispatchEvent(Object.assign(new Event(type), { pointerId }));
        trackPointer({ currentTarget: handle, pointerId: 4 },
            e => events.push(e.type), () => events.push('end'));
        assert.equal(captured, 4);
        emit('pointermove', 8);
        emit(ending, 8);
        emit('pointermove', 4);
        emit(ending, 4);
        emit('pointermove', 4);
        emit('lostpointercapture', 4);
        assert.deepEqual(events, ['pointermove', 'end']);
    });
}
