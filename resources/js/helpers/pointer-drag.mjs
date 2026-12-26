// Mantener el arrastre aunque el puntero salga del asa o se cancele el gesto.
export function trackPointer(event, onMove, onEnd = () => {}) {
    const { currentTarget: handle, pointerId } = event;
    handle.setPointerCapture(pointerId);
    const move = e => {
        if (e.pointerId === pointerId) onMove(e);
    };
    const endings = ['pointerup', 'pointercancel', 'lostpointercapture'];
    const end = e => {
        if (e.pointerId !== pointerId) return;
        handle.removeEventListener('pointermove', move);
        endings.forEach(type => handle.removeEventListener(type, end));
        onEnd();
    };
    handle.addEventListener('pointermove', move);
    endings.forEach(type => handle.addEventListener(type, end));
}
